#!/usr/bin/env bash
#
# T-338 — one command that puts a release on the live Cloudways server.
#
#   bash scripts/deploy-cloudways.sh [branch]
#
# `scripts/deploy.sh` is the general script and stays as it is. This one is for
# this server, and differs from it in four places, each of which cost us a live
# incident or a near miss:
#
#   1. `umask 022` on the first line. A deploy here once ran under `umask 077`,
#      so `npm run build` wrote `public/build` as `rw-------`, www-data could
#      not read the stylesheet, and the home page served unstyled for an hour.
#      The mask is set here and the permissions are set again afterwards.
#
#   2. It builds the assets. The general script refuses to, on the reading that
#      a Cloudways server has no Node — this one does. Not building is worse
#      than failing: `public/build/manifest.json` from the last release passes
#      every check and serves the previous front end against the new Blade.
#
#   3. The backup passphrase is generated once and kept in a file, not typed.
#      Typed, it travels through whatever carried the command. Read the trade
#      in `passphrase()` below before trusting it with the only copy.
#
#   4. The database is backed up BEFORE the code moves, not after. Between a
#      pull and a migration the new code is running against the old schema, and
#      that window is exactly when a backup is worth having.
#
# Safe to re-run. It changes no row the application did not change itself: it
# backs up, migrates forward, and never drops, seeds or truncates anything.
umask 022
set -euo pipefail

# The pull below rewrites this file while bash is still reading it, so run from
# a copy. Identical bytes today; not identical the release after this one.
if [[ "${SANABEL_DEPLOY_RELOCATED:-}" != '1' ]]; then
    COPY="$(mktemp "${TMPDIR:-$HOME/tmp}/sanabel-deploy.XXXXXX")"
    cp "${BASH_SOURCE[0]}" "$COPY"
    trap 'rm -f "$COPY"' EXIT
    SANABEL_DEPLOY_RELOCATED=1 bash "$COPY" "$@"
    exit $?
fi

BRANCH="${1:-claude/project-build-0rlsw7}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"

PHP="${PHP_BINARY:-php}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BK="$APP_DIR/storage/backups/$STAMP"

# Composer and npm write to the home directory, which this server's application
# user cannot. Both are pointed at a directory it can.
export COMPOSER_HOME="${COMPOSER_HOME:-$APP_DIR/storage/app/.composer}"
export npm_config_cache="${npm_config_cache:-$APP_DIR/storage/app/.npm}"
mkdir -p "$COMPOSER_HOME" "$npm_config_cache" "$BK"

say() { printf '\n\033[1m==> %s\033[0m\n' "$1"; }
die() { printf '\n\033[1;31m!! %s\033[0m\n' "$1" >&2; exit 1; }

# The passphrase `scripts/backup.sh` requires, generated once and kept beside
# the backups it protects.
#
# What this protects: a backup copied off the server — downloaded, emailed,
# left on a laptop. What it does not protect: this server. Anyone who can read
# the backup here can read the key here. Download the file once, keep it in a
# password manager, delete it, and later runs will take BACKUP_PASSPHRASE from
# the environment instead.
passphrase() {
    local file="$APP_DIR/storage/backups/.passphrase"

    if [[ ! -f "$file" ]]; then
        openssl rand -base64 32 > "$file"
        chmod 600 "$file"
        printf '   a new passphrase was written to %s — download it\n' "$file"
    fi

    cat "$file"
}

say "1/9  Backing up, before anything moves"
export BACKUP_PASSPHRASE="${BACKUP_PASSPHRASE:-$(passphrase)}"
scripts/backup.sh "$BK"
cp .env "$BK/env.backup"
git rev-parse HEAD > "$BK/commit-before.txt"

# `umask 022` is set for www-data's sake and leaves these world-readable. The
# database dump is encrypted, `env.backup` is not, and neither belongs to
# anybody else with an account on this server.
chmod 700 "$BK"
chmod 600 "$BK"/*

printf '   %s\n' "$BK"

# `scripts/backup.sh` archives the media on the local disk as well, because a
# delivery proof is part of the record. That is right for a nightly backup and
# it accumulates here, on a server whose disk is finite — so the total is
# reported and nothing is ever deleted. A deploy script that quietly removes
# backups is a deploy script nobody can trust with a live database.
printf '   storage/backups is now %s across %s release(s)\n' \
    "$(du -sh "$APP_DIR/storage/backups" | cut -f1)" \
    "$(find "$APP_DIR/storage/backups" -mindepth 1 -maxdepth 1 -type d | wc -l)"

say "2/9  Maintenance mode"
$PHP artisan down --render="errors::503" --retry=15 || true
trap 'printf "\n\033[1;31m!! failed — bringing the site back up\033[0m\n"; cd "$APP_DIR" && $PHP artisan up || true' ERR

say "3/9  Fetching $BRANCH"
git fetch origin "$BRANCH"

# A file edited by hand on the server is kept as a patch rather than lost. It
# is not re-applied: a hand edit on live is something somebody has to look at.
if ! git diff --quiet; then
    git diff > "$BK/local-changes.patch"
    printf '   tracked files had been edited here; kept as %s\n' "$BK/local-changes.patch"
fi

git reset --hard "origin/$BRANCH"
git rev-parse HEAD > "$BK/commit-after.txt"

say "4/9  PHP packages"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

say "5/9  Building the front end"
if command -v npm >/dev/null 2>&1; then
    npm ci --no-audit --no-fund
    npm run build
elif [[ ! -f public/build/manifest.json ]]; then
    die "no npm on this server and no public/build — upload the build and re-run"
else
    printf '   no npm here; keeping the build already in place\n'
fi

# Whatever the mask was, www-data reads these.
[[ -d public/build ]] && chmod -R a+rX public/build

[[ -f public/build/manifest.json ]] || die "public/build/manifest.json is missing after the build"

say "6/9  Migrating"
$PHP artisan migrate --force

say "7/9  Caches"
$PHP artisan optimize:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache

say "8/9  Workers"
# Supervisor starts it again once it exits, so this is what makes the worker
# pick up the new code.
$PHP artisan queue:restart

say "9/9  Back up"
$PHP artisan up
trap - ERR

say "Done"
printf '   before  %s\n   after   %s\n   backup  %s\n\n' \
    "$(cat "$BK/commit-before.txt")" "$(cat "$BK/commit-after.txt")" "$BK"
printf 'Still by hand:\n'
printf '  - purge Varnish (Cloudways: Application → Settings → Varnish)\n'
printf '  - to go back:  git reset --hard %s  then restore from %s\n\n' \
    "$(cat "$BK/commit-before.txt")" "$BK"
$PHP artisan about --only=environment
