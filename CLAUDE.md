# CLAUDE.md — Sanabel Al-Wafa

## 1. Stack

- Laravel 11 (PHP 8.3) + Redis queues
- Database: **production is MariaDB 10.11** (Cloudways); the test suite runs on PostgreSQL. Every migration and every raw SQL must run on both — no `btrim`, `ilike`, `::` casts, `||` concatenation, partial indexes (use a virtual generated column, as T-259 does) or `pg_*` catalogs; a string literal holding a backslash goes through `DB::getPdo()->quote()`. MariaDB also refuses a CHECK on a column whose foreign key acts on delete, and compares text case- and trailing-space-insensitively.
- The live server disables PHP's `tmpfile()`; Livewire's call to it is answered by `app/Support/livewire-tmpfile.php` (T-458).
- **Filament v3** for all internal panels (admin, association, delegate desk, provider) — do not hand-roll admin CRUD
- Donor portal + public site: Laravel Blade + Livewire + Tailwind (RTL)
- Delegate field app: same Laravel app as a PWA route + IndexedDB (Dexie) for offline
- Storage: S3-compatible, private bucket, signed URLs
- Tests: Pest

Change this section if you pick differently. Nothing in `docs/` depends on the stack.

## 2. Commands

```bash
composer install && npm install
php artisan migrate --seed
php artisan test
# before every push: the migrations on MariaDB as well
DB_CONNECTION=mysql DB_PORT=3306 DB_DATABASE=<mariadb db> php artisan migrate:fresh --seed
npm run dev
```

## 3. Simplicity mandate — read before every task

- Build **only** what the task says. No extra features, no "while I was here".
- **No abstraction until there are three concrete cases.** No interfaces with one implementation, except `PaymentGateway` (§4.7).
- No new packages without asking. Laravel + Filament covers almost everything here.
- Prefer a `status` string column over a state-machine package.
- Prefer a database constraint over application logic.
- Prefer one clear query over a clever one.
- Handle **only** the edge cases written in `docs/`. If you think of another one, add it to `docs/07-decisions.md` and move on — do not implement it.
- If a requirement is unclear, **stop and ask**. Do not invent a rule.
- Write tests only for what `docs/06-tests.md` lists. Do not chase coverage.

## 4. Rules that are never relaxed

1. **`transaction_ref` unique** — database-level unique index on `donations`. A duplicate is rejected with a message asking for review.
2. **Donor output is masked** — donors are served exclusively by `MaskedCaseResource`. It never contains name, national ID, phone, address, landlord, media, or the raw score. Every donor-facing route uses it. A household's wallet is never shown whole, and the 29 Sep 2026 decision stands that a donor never pays a family directly — every transfer goes to the association's fund. On 13 Oct 2026 the association asked for the **last four digits** of a household's account, so a donor can tell that the family they are funding is the family they meant; the resource emits `wallet_last4` and nothing more, the `show_wallet_last4` switch closes it again, and an anonymised file shows nothing.
3. **No hard delete** — `SoftDeletes` on beneficiaries, cases, donations. No `forceDelete` anywhere.
4. **Audit writes** — an `Auditable` trait on beneficiary, case, donation, assessment, payment, permission change. Logs actor, action, entity, before/after, timestamp. Writes only; reads are not logged in phase 1.
5. **Verified money is immutable** — a `verified` donation is never updated. Corrections create a linked reversal row.
6. **Reservations are transactional** — basket holds and campaign pledges use `DB::transaction` with `lockForUpdate`. Never check-then-write outside a transaction.
7. **Payment abstraction** — one `PaymentGateway` interface, one `ManualDriver`. No automatic transfers exist in phase 1; a human moves the money and the system records it.
8. **Assessment snapshot** — when an assessment is computed, store the reference values and weights used in a JSON column. Config edits never change past assessments.
9. **Money is integers** in the smallest unit, with a `currency` column. Never `float`.
10. **Never log personal data** — no IDs, names, phones, wallets in application logs.
11. **No real data in dev/test.** Seeders generate synthetic families.
12. **Never edit `docs/`** unless asked.

## 5. Conventions

- Table and column names exactly as in `docs/02-data-model.md`.
- All user-facing strings in `lang/ar/*.php`. A hardcoded string is a bug.
- Every page `dir="rtl"`, font Tajawal or IBM Plex Sans Arabic.
- Region names, reference amounts, weights: **data, never code**.
- Every list is paginated and filtered by the user's region scope.
- One commit per task, message starts with the task ID.
