<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-435 — phase two, item 22: a line in the accountant's statement that
 | matches no donation.
 |
 | «يبقى معلّقاً، ويجوز للمحاسب تسجيله تبرّعاً عامّاً باسم "متبرع غير معروف"
 | بسببٍ مكتوب وموافقة شخصٍ ثانٍ.»
 |
 | The statement migration of 24 November said nothing there creates a
 | donation, because a bank line names no donor. The association has now
 | named one: the unknown donor. This is the half the database holds:
 |
 |   · a proposal is whole — who, when and a written reason, or none of them;
 |   · an approval is by somebody else, and names the donation it wrote;
 |   · there is at most one unknown donor.
 |
 | No row is inserted: the unknown donor is created the first time a line is
 | approved, not here.
 |
 | Additive only, and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donation_import_rows', function (Blueprint $t) {
            if (! Schema::hasColumn('donation_import_rows', 'unknown_reason_ar')) {
                $t->text('unknown_reason_ar')->nullable();
            }

            if (! Schema::hasColumn('donation_import_rows', 'unknown_proposed_by')) {
                $t->foreignId('unknown_proposed_by')->nullable()->constrained('users');
            }

            if (! Schema::hasColumn('donation_import_rows', 'unknown_proposed_at')) {
                $t->timestamp('unknown_proposed_at')->nullable();
            }

            if (! Schema::hasColumn('donation_import_rows', 'unknown_approved_by')) {
                $t->foreignId('unknown_approved_by')->nullable()->constrained('users');
            }

            if (! Schema::hasColumn('donation_import_rows', 'unknown_approved_at')) {
                $t->timestamp('unknown_approved_at')->nullable();
            }
        });

        DB::statement('ALTER TABLE donation_import_rows DROP CONSTRAINT IF EXISTS donation_import_rows_unknown_proposal_is_whole');
        DB::statement('ALTER TABLE donation_import_rows ADD CONSTRAINT donation_import_rows_unknown_proposal_is_whole CHECK ('
            .'(unknown_proposed_by IS NULL AND unknown_proposed_at IS NULL AND unknown_reason_ar IS NULL)'
            .' OR (unknown_proposed_by IS NOT NULL AND unknown_proposed_at IS NOT NULL'
            .' AND unknown_reason_ar IS NOT NULL AND length(trim(unknown_reason_ar)) > 0))');

        DB::statement('ALTER TABLE donation_import_rows DROP CONSTRAINT IF EXISTS donation_import_rows_unknown_approval_is_whole');
        // T-453 — MariaDB refuses a check on a column whose foreign key acts
        // on delete, and donation_id is set null on delete (2026_11_24_010000).
        // There the approval still writes the donation in the same transaction
        // (AccountantStatement::approveUnknown); the database holds the rest.
        $donationHeld = DB::getDriverName() === 'pgsql' ? ' AND donation_id IS NOT NULL' : '';
        DB::statement('ALTER TABLE donation_import_rows ADD CONSTRAINT donation_import_rows_unknown_approval_is_whole CHECK ('
            .'unknown_approved_by IS NULL OR (unknown_approved_at IS NOT NULL AND unknown_proposed_by IS NOT NULL'
            .$donationHeld.' AND unknown_approved_by <> unknown_proposed_by))');

        if (! Schema::hasColumn('donors', 'is_unknown')) {
            Schema::table('donors', fn (Blueprint $t) => $t->boolean('is_unknown')->default(false));
        }

        // T-453 — MariaDB has no partial index: a virtual column that is 1
        // for the unknown donor and null for everyone else carries it.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS donors_one_unknown_donor ON donors (is_unknown) WHERE is_unknown');
        } elseif (! Schema::hasColumn('donors', 'unknown_key')) {
            DB::statement('ALTER TABLE donors ADD COLUMN unknown_key tinyint'
                .' GENERATED ALWAYS AS (CASE WHEN is_unknown THEN 1 END) VIRTUAL');
            DB::statement('CREATE UNIQUE INDEX donors_one_unknown_donor ON donors (unknown_key)');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS donors_one_unknown_donor');

        if (Schema::hasColumn('donors', 'is_unknown')) {
            Schema::table('donors', fn (Blueprint $t) => $t->dropColumn('is_unknown'));
        }

        DB::statement('ALTER TABLE donation_import_rows DROP CONSTRAINT IF EXISTS donation_import_rows_unknown_approval_is_whole');
        DB::statement('ALTER TABLE donation_import_rows DROP CONSTRAINT IF EXISTS donation_import_rows_unknown_proposal_is_whole');

        Schema::table('donation_import_rows', function (Blueprint $t) {
            foreach (['unknown_proposed_by', 'unknown_approved_by'] as $column) {
                if (Schema::hasColumn('donation_import_rows', $column)) {
                    $t->dropConstrainedForeignId($column);
                }
            }

            foreach (['unknown_reason_ar', 'unknown_proposed_at', 'unknown_approved_at'] as $column) {
                if (Schema::hasColumn('donation_import_rows', $column)) {
                    $t->dropColumn($column);
                }
            }
        });
    }
};
