#!/usr/bin/env bash
#
# T-342 — the release command for this server, written against how it actually
# deploys rather than how I assumed it did.
#
#   bash scripts/deploy-cloudways.sh
#
# IT DOES NOT PULL. Cloudways' own Git Deployment pulls into ~/git_repo and
# copies into the application directory on every push, which is why there is no
# .git here and why the first version of this script failed on its third line.
# By the time anybody runs this, the code is already in place; what is missing
# is everything the panel does not do — the backup, the build, the migration,
# the caches and the workers.
#
# That split is also the hazard: a push puts new code on a live site against an
# old database and last release's assets, and nothing says so. Until the
# automatic deployment is switched off in the panel, this must be run after
# every push, and the check below is what tells you whether it was.
#
# Safe to re-run. It changes no row the application did not change itself: it
# backs up, migrates forward, and never drops, seeds or truncates anything.
umask 022
set -euo pipefail

APP_DIR="${APP_DIR:-$HOME/public_html}"
WORK="$HOME/tmp"
PHP="${PHP_BINARY:-php}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

cd "$APP_DIR"
[ -f artisan ] || { echo "no artisan in $APP_DIR" >&2; exit 1; }

say()  { printf '\n\033[1m==> %s\033[0m\n' "$1"; }
warn() { printf '\033[1;33m    %s\033[0m\n' "$1"; }

# Composer and npm write under the home directory, which this server's
# application user cannot. Both are pointed somewhere it can.
export COMPOSER_CACHE_DIR="$WORK/composer-cache" npm_config_cache="$WORK/npm-cache"
export XDG_CONFIG_HOME="$WORK/xdg/config" XDG_DATA_HOME="$WORK/xdg/data" XDG_CACHE_HOME="$WORK/xdg/cache"
mkdir -p "$COMPOSER_CACHE_DIR" "$npm_config_cache" "$XDG_CONFIG_HOME" "$XDG_DATA_HOME" "$XDG_CACHE_HOME"

# Backups live inside the application, not in ~/tmp. ~/tmp is swept, and a
# backup in a directory that gets swept is not a backup.
BACKUPS="$APP_DIR/storage/backups"
BK="$BACKUPS/$STAMP"
mkdir -p "$BK"

# The passphrase `scripts/backup.sh` requires, generated once rather than
# typed. Typed, it travels through whatever carried the command.
#
# What it protects: a backup copied off this server. What it does not: this
# server, where the key sits beside what it encrypts. Download it once, keep it
# in a password manager, and later runs will take BACKUP_PASSPHRASE from the
# environment instead.
# The key from the earlier script in ~/tmp is taken over rather than replaced.
# Generating a fresh one would leave every backup written before today
# undecryptable, which is the same as not having them.
PASS_FILE="$BACKUPS/.passphrase"
OLD_PASS_FILE="$WORK/sanabel-backup-pass"

if [[ -z "${BACKUP_PASSPHRASE:-}" ]]; then
    if [[ ! -s "$PASS_FILE" && -s "$OLD_PASS_FILE" ]]; then
        cp "$OLD_PASS_FILE" "$PASS_FILE"
        chmod 600 "$PASS_FILE"
        warn "carried the existing backup passphrase over from $OLD_PASS_FILE"
    fi

    if [[ ! -s "$PASS_FILE" ]]; then
        openssl rand -base64 32 > "$PASS_FILE"
        chmod 600 "$PASS_FILE"
        warn "a new backup passphrase was written to $PASS_FILE — download it"
    fi

    BACKUP_PASSPHRASE="$(cat "$PASS_FILE")"
fi
export BACKUP_PASSPHRASE

say "1/8  What is actually here"
printf '    code     %s\n' "$($PHP artisan --version 2>/dev/null | tail -1)"
PENDING="$($PHP artisan migrate:status 2>/dev/null | grep -c Pending || true)"
printf '    database %s migration(s) pending\n' "$PENDING"
printf '    assets   built %s\n' "$(stat -c '%y' public/build/manifest.json 2>/dev/null | cut -d. -f1 || echo 'never')"

say "2/8  Backing up, before anything moves"
scripts/backup.sh "$BK"
cp .env "$BK/env.backup"
chmod 700 "$BK"; chmod 600 "$BK"/*
printf '    %s\n' "$BK"
# Nothing here is ever deleted: a release script that quietly removes backups
# is a release script nobody can trust with a live database. The total is
# reported instead, and pruning is a decision somebody makes with their eyes
# open.
printf '    storage/backups is now %s across %s release(s)\n' \
    "$(du -sh "$BACKUPS" | cut -f1)" \
    "$(find "$BACKUPS" -mindepth 1 -maxdepth 1 -type d | wc -l)"

say "3/8  PHP packages"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

say "4/8  Building the front end"
if command -v npm >/dev/null 2>&1; then
    npm ci --no-audit --no-fund
    npm run build
elif [[ ! -f public/build/manifest.json ]]; then
    echo "no npm here and no public/build — upload a build and re-run" >&2
    exit 1
else
    warn "no npm on this server; keeping the build already in place"
fi
# Whatever the mask was when this ran, www-data reads these. A deploy once left
# them at rw------- and the home page served unstyled for an hour.
# `[[ ... ]] && cmd` on its own line returns 1 when the test fails, and under
# `set -e` that ends the deploy. A first release, with no build directory yet,
# would have stopped here.
if [[ -d public/build ]]; then
    chmod -R a+rX public/build
fi
[[ -f public/build/manifest.json ]] || { echo "manifest.json missing after the build" >&2; exit 1; }

say "5/8  Migrating"
$PHP artisan down --render="errors::503" --retry=15 || true
trap 'printf "\n\033[1;31m!! failed — bringing the site back up\033[0m\n"; cd "$APP_DIR" && $PHP artisan up || true' ERR

$PHP artisan optimize:clear
$PHP artisan migrate --force

# T-443 — the roles and permission keys this release added, and only those.
# The seeder would put back every grant the association removed, so it is
# never run here; this adds what is missing and leaves every existing grant
# exactly as it is. A failure stops the release, with the site brought back
# up by the trap, rather than going live with screens nobody can open.
$PHP artisan sanabel:permissions-add-missing \
    || { echo "adding the new roles and permission keys failed — the release stopped here" >&2; false; }

say "6/8  Caches"
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache

say "7/8  Workers and permissions"
# Supervisor starts it again once it exits, so this is what makes the worker
# pick up the new code.
$PHP artisan queue:restart
find storage bootstrap/cache -type d -exec chmod 775 {} +
find storage bootstrap/cache -type f -exec chmod 664 {} +

# T-413 — the public disk (campaign, banner and news pictures) is served
# through public/storage, and nothing in this script ever made that link: a
# picture saved from the panel was stored and then never shown. Made once,
# never replaced — an existing link or folder is left exactly as it is.
[ -e public/storage ] || $PHP artisan storage:link

$PHP artisan up
trap - ERR

say "8/8  Did it take"
#
# T-333 renamed a committee, reported `Ran`, and changed nothing: it matched on
# a whole string that had been edited by hand months earlier. A migration that
# runs is not a migration that did something, so this asks the application what
# is true now rather than trusting the step above.
#
LEFT="$($PHP artisan migrate:status 2>/dev/null | grep -c Pending || true)"
printf '    migrations pending   %s  (expected 0)\n' "$LEFT"
printf '    assets built         %s\n' "$(stat -c '%y' public/build/manifest.json | cut -d. -f1)"
printf '    backup               %s\n' "$BK"
curl -s -o /dev/null -w '    health check /up     %{http_code}\n' \
    -H "Host: $(sed -n 's#^APP_URL=https\?://##p' .env | tr -d '/\r' | head -1)" \
    http://127.0.0.1/up || true

[[ "$LEFT" == "0" ]] || { echo "migrations are still pending — do not walk away" >&2; exit 1; }

printf '\n\033[1mStill by hand: purge Varnish from the Cloudways panel.\033[0m\n'
