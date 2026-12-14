<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-423 — «تدقيق إلزامي لاحق، وتقارير الاستثناءات», and the acceptance line
 | «أي وصول استثنائي ينتهي تلقائيًا ويظهر في تقرير مستقل».
 |
 | Two kinds of exceptional access end by themselves already: a break-glass
 | grant (T-356) and a conflict-of-interest waiver (T-318/T-420). What neither
 | had is somebody reading it again once it ended, nor one place that lists
 | both. So each table gains the same four nullable columns, and one view
 | reads the two together.
 |
 | The two rules of a review are written into the database, not only into the
 | service, because the service is one way in:
 |
 |   · whole — who, when and a note, all three or none;
 |   · independent — not the person who held it, not the person who gave it.
 |
 | The view holds no now() or CURRENT_DATE: whether a row is open is asked in
 | PHP against the application's clock, as everywhere else.
 |
 | A waiver's last day is inside its term (ConflictWaiver::hasRunOut), so it
 | ends at midnight after `expires_on`. A waiver granted before T-420 with no
 | date never ends, and the view says so with an empty end.
 |
 | Additive only: nullable columns, constraints every existing row satisfies,
 | and a view. A later migration that changes a column of either table must
 | drop the view first and create it again.
 */
return new class extends Migration
{
    private const TABLES = ['break_glass_grants', 'conflict_waivers'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            /*
             | T-453 — the live database is MariaDB. Its first run of this
             | migration added these columns to break_glass_grants and then
             | stopped at `btrim`, which MariaDB does not have; DDL there is
             | not rolled back. So each column, its key and each check is
             | added only where it is missing, and a second run finishes the
             | first one's work.
             */
            $has = fn (string $column) => Schema::hasColumn($table, $column);
            $keyed = collect(Schema::getForeignKeys($table))
                ->contains(fn (array $key) => $key['columns'] === ['reviewed_by']);

            Schema::table($table, function (Blueprint $t) use ($has, $keyed) {
                if (! $has('reviewed_at')) {
                    $t->timestamp('reviewed_at')->nullable();
                }
                if (! $has('reviewed_by')) {
                    $t->foreignId('reviewed_by')->nullable()->constrained('users');
                } elseif (! $keyed) {
                    $t->foreign('reviewed_by')->references('id')->on('users');
                }
                if (! $has('review_note_ar')) {
                    $t->text('review_note_ar')->nullable();
                }
                // The one reminder sent when a review is overdue, so the desk
                // is told once and not every morning.
                if (! $has('review_alerted_at')) {
                    $t->timestamp('review_alerted_at')->nullable();
                }
            });

            // `trim`, which both engines have; PostgreSQL's `btrim` is the same thing.
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_review_is_whole");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_review_is_whole CHECK ("
                .'(reviewed_at IS NULL AND reviewed_by IS NULL AND review_note_ar IS NULL)'
                .' OR (reviewed_at IS NOT NULL AND reviewed_by IS NOT NULL AND length(trim(review_note_ar)) > 0))');

            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_review_is_independent");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_review_is_independent CHECK ("
                .'reviewed_by IS NULL OR (reviewed_by <> user_id AND reviewed_by <> granted_by))');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE VIEW exceptional_accesses AS
                SELECT 'break_glass-' || id AS ref, 'break_glass'::varchar AS kind, id AS source_id,
                       user_id, granted_by, permission_key, NULL::bigint AS beneficiary_id, reason_ar,
                       starts_at, expires_at AS ends_at, COALESCE(revoked_at, expires_at) AS ended_at,
                       revoked_at, revoked_by, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
                FROM break_glass_grants WHERE deleted_at IS NULL
                UNION ALL
                SELECT 'conflict_waiver-' || id, 'conflict_waiver'::varchar, id,
                       user_id, granted_by, NULL::varchar, beneficiary_id, reason_ar,
                       granted_at, (expires_on + 1)::timestamp, (expires_on + 1)::timestamp,
                       NULL::timestamp, NULL::bigint, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
                FROM conflict_waivers WHERE deleted_at IS NULL
                SQL);

            return;
        }

        // T-453 — the same view in MariaDB's words: CONCAT for ||, CAST for ::.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE VIEW exceptional_accesses AS
            SELECT CONCAT('break_glass-', id) AS ref, CAST('break_glass' AS CHAR(32)) AS kind, id AS source_id,
                   user_id, granted_by, permission_key, CAST(NULL AS UNSIGNED) AS beneficiary_id, reason_ar,
                   starts_at, expires_at AS ends_at, COALESCE(revoked_at, expires_at) AS ended_at,
                   revoked_at, revoked_by, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
            FROM break_glass_grants WHERE deleted_at IS NULL
            UNION ALL
            SELECT CONCAT('conflict_waiver-', id), 'conflict_waiver', id,
                   user_id, granted_by, NULL, beneficiary_id, reason_ar,
                   granted_at, TIMESTAMP(expires_on + INTERVAL 1 DAY), TIMESTAMP(expires_on + INTERVAL 1 DAY),
                   NULL, NULL, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
            FROM conflict_waivers WHERE deleted_at IS NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS exceptional_accesses');

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_review_is_whole");
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_review_is_independent");

            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('reviewed_by');
                $t->dropColumn(['reviewed_at', 'review_note_ar', 'review_alerted_at']);
            });
        }
    }
};
