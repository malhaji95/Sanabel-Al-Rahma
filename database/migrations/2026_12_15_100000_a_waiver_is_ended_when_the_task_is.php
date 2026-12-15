<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-466 — the association, 15 December, on conflict of interest:
 | «موافقون على مدة 30 يوماً كحد أقصى للاستثناء، مع توثيق السبب والاعتماد
 | وإنهاء الاستثناء عند انتهاء المهمة، ومراجعة الملف من شخص مستقل».
 |
 | «وإنهاء الاستثناء عند انتهاء المهمة»: a waiver ended its term by itself
 | and in no other way. A break-glass grant has been closable early since
 | T-356 (revoked_at, revoked_by); a waiver gains the same two columns, under
 | the same names, so the exceptions report reads both kinds alike.
 |
 | The view is dropped and made again, as T-423 said a change to either table
 | must: a waiver's end is now the earlier of the day it was ended and the
 | midnight after its last day, which is what makes an ended waiver open to
 | its review at once.
 |
 | Additive: two nullable columns, a check every existing row satisfies (both
 | empty), and the view.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS exceptional_accesses');

        Schema::table('conflict_waivers', function (Blueprint $t) {
            if (! Schema::hasColumn('conflict_waivers', 'revoked_at')) {
                $t->timestamp('revoked_at')->nullable();
            }
            if (! Schema::hasColumn('conflict_waivers', 'revoked_by')) {
                $t->foreignId('revoked_by')->nullable()->constrained('users');
            }
        });

        // Who and when, both or neither.
        DB::statement('ALTER TABLE conflict_waivers DROP CONSTRAINT IF EXISTS conflict_waivers_ending_is_whole');
        DB::statement('ALTER TABLE conflict_waivers ADD CONSTRAINT conflict_waivers_ending_is_whole CHECK ('
            .'(revoked_at IS NULL AND revoked_by IS NULL) OR (revoked_at IS NOT NULL AND revoked_by IS NOT NULL))');

        $this->view(withEnding: true);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS exceptional_accesses');
        DB::statement('ALTER TABLE conflict_waivers DROP CONSTRAINT IF EXISTS conflict_waivers_ending_is_whole');

        Schema::table('conflict_waivers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('revoked_by');
            $t->dropColumn('revoked_at');
        });

        $this->view(withEnding: false);
    }

    /** The view of 2026_12_13_000000, with or without a waiver's early end. */
    private function view(bool $withEnding): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';

        $end = $pgsql ? '(expires_on + 1)::timestamp' : 'TIMESTAMP(expires_on + INTERVAL 1 DAY)';
        $ended = $withEnding ? "COALESCE(revoked_at, {$end})" : $end;
        $revokedAt = $withEnding ? 'revoked_at' : ($pgsql ? 'NULL::timestamp' : 'NULL');
        $revokedBy = $withEnding ? 'revoked_by' : ($pgsql ? 'NULL::bigint' : 'NULL');

        if ($pgsql) {
            DB::statement(<<<SQL
                CREATE VIEW exceptional_accesses AS
                SELECT 'break_glass-' || id AS ref, 'break_glass'::varchar AS kind, id AS source_id,
                       user_id, granted_by, permission_key, NULL::bigint AS beneficiary_id, reason_ar,
                       starts_at, expires_at AS ends_at, COALESCE(revoked_at, expires_at) AS ended_at,
                       revoked_at, revoked_by, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
                FROM break_glass_grants WHERE deleted_at IS NULL
                UNION ALL
                SELECT 'conflict_waiver-' || id, 'conflict_waiver'::varchar, id,
                       user_id, granted_by, NULL::varchar, beneficiary_id, reason_ar,
                       granted_at, {$end}, {$ended},
                       {$revokedAt}, {$revokedBy}, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
                FROM conflict_waivers WHERE deleted_at IS NULL
                SQL);

            return;
        }

        DB::statement(<<<SQL
            CREATE VIEW exceptional_accesses AS
            SELECT CONCAT('break_glass-', id) AS ref, CAST('break_glass' AS CHAR(32)) AS kind, id AS source_id,
                   user_id, granted_by, permission_key, CAST(NULL AS UNSIGNED) AS beneficiary_id, reason_ar,
                   starts_at, expires_at AS ends_at, COALESCE(revoked_at, expires_at) AS ended_at,
                   revoked_at, revoked_by, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
            FROM break_glass_grants WHERE deleted_at IS NULL
            UNION ALL
            SELECT CONCAT('conflict_waiver-', id), 'conflict_waiver', id,
                   user_id, granted_by, NULL, beneficiary_id, reason_ar,
                   granted_at, {$end}, {$ended},
                   {$revokedAt}, {$revokedBy}, reviewed_at, reviewed_by, review_note_ar, review_alerted_at
            FROM conflict_waivers WHERE deleted_at IS NULL
            SQL);
    }
};
