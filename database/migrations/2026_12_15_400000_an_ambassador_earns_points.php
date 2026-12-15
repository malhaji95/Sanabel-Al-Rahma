<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-485 — سفير سنابل الوفاء, stage two: the points ledger.
 |
 | V4.1 §09, §13 and §14, with the association's answers of 15 December
 | (docs/07-decisions.md, T-468):
 |
 |   · «لا تعديل مباشر أو حذف لسجل النقاط» — the ledger is append-only. A
 |     change is a new row carrying the difference; the model refuses every
 |     update but pending → approved, and every delete.
 |   · «قيود فريدة … ومكافأة الجديد» with §09 «مرة مؤسسيًا» — one positive
 |     new-donor bonus per donor, whichever ambassador, held by the database.
 |   · answer (2) — a point is pending until it settles, so a row carries
 |     its status and when it settles.
 |   · answer (3) — an instalment counts under the sponsorship's original
 |     attribution for twelve months, so a sponsorship remembers who brought
 |     it and when.
 |
 | DATETIME rather than TIMESTAMP: a TIMESTAMP ends in 2038.
 |
 | Additive only, and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ambassador_points')) {
            Schema::create('ambassador_points', function (Blueprint $t) {
                $t->id();
                $t->foreignId('ambassador_id')->constrained('ambassadors');
                $t->foreignId('donor_id')->constrained('donors');
                // financial | reach | new | adjustment
                $t->string('source', 16);
                // «2026-12» for a month, «2026» for a year, «2026-12-15» for a first confirmation.
                $t->string('period', 10);
                $t->integer('points');
                // pending | approved
                $t->string('status', 16)->default('pending');
                $t->dateTime('settles_at')->nullable();
                $t->dateTime('approved_at')->nullable();
                // formula | refund | reversal | correction | reconciliation
                $t->string('reason', 24);
                $t->json('basis_json')->nullable();
                $t->unsignedBigInteger('correction_id')->nullable();
                $t->dateTime('created_at')->nullable();

                $t->index(['ambassador_id', 'status']);
                $t->index('donor_id');
                $t->index(['ambassador_id', 'donor_id', 'source', 'period'], 'ambassador_points_key_index');
            });
        }

        DB::statement('ALTER TABLE ambassador_points DROP CONSTRAINT IF EXISTS ambassador_points_status_is_known');
        DB::statement('ALTER TABLE ambassador_points ADD CONSTRAINT ambassador_points_status_is_known CHECK ('
            ."(status = 'pending' AND approved_at IS NULL) OR (status = 'approved' AND approved_at IS NOT NULL))");

        // «مكافأة الجديد» once per donor, across every ambassador. MariaDB
        // has no partial index (T-259, T-453): a virtual column that holds the
        // donor only on a positive bonus row.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS ambassador_points_one_new_bonus'
                ." ON ambassador_points (donor_id) WHERE source = 'new' AND points > 0");
        } elseif (! Schema::hasColumn('ambassador_points', 'new_bonus_donor')) {
            DB::statement('ALTER TABLE ambassador_points ADD COLUMN new_bonus_donor bigint unsigned'
                ." GENERATED ALWAYS AS (CASE WHEN source = 'new' AND points > 0 THEN donor_id END) VIRTUAL");
            DB::statement('CREATE UNIQUE INDEX ambassador_points_one_new_bonus ON ambassador_points (new_bonus_donor)');
        }

        Schema::table('ambassadors', function (Blueprint $t) {
            foreach (['first_link_opened_at', 'last_link_opened_at', 'points_held_at',
                'first_donation_notified_at', 'recognition_consent_at'] as $column) {
                if (! Schema::hasColumn('ambassadors', $column)) {
                    $t->dateTime($column)->nullable();
                }
            }

            if (! Schema::hasColumn('ambassadors', 'points_held_by')) {
                $t->foreignId('points_held_by')->nullable()->constrained('users');
            }

            if (! Schema::hasColumn('ambassadors', 'points_hold_reason_ar')) {
                $t->text('points_hold_reason_ar')->nullable();
            }

            if (! Schema::hasColumn('ambassadors', 'sunbulas_notified')) {
                $t->unsignedInteger('sunbulas_notified')->default(0);
            }

            if (! Schema::hasColumn('ambassadors', 'level_notified')) {
                $t->string('level_notified', 16)->nullable();
            }
        });

        // T-486 — «إشعار السفير عند اكتمال فرصة شاركها», said once per campaign.
        Schema::table('campaigns', function (Blueprint $t) {
            if (! Schema::hasColumn('campaigns', 'ambassadors_told_funded_at')) {
                $t->dateTime('ambassadors_told_funded_at')->nullable();
            }
        });

        Schema::table('sponsorships', function (Blueprint $t) {
            if (! Schema::hasColumn('sponsorships', 'ambassador_id')) {
                $t->foreignId('ambassador_id')->nullable()->constrained('ambassadors');
            }

            if (! Schema::hasColumn('sponsorships', 'ambassador_attributed_at')) {
                $t->dateTime('ambassador_attributed_at')->nullable();
            }
        });

        Schema::table('donation_assignments', function (Blueprint $t) {
            if (! Schema::hasColumn('donation_assignments', 'via')) {
                // link | code — how the donor named the ambassador.
                $t->string('via', 8)->nullable();
            }

            if (! Schema::hasColumn('donation_assignments', 'correction_id')) {
                $t->unsignedBigInteger('correction_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('donation_assignments', function (Blueprint $t) {
            foreach (['via', 'correction_id'] as $column) {
                if (Schema::hasColumn('donation_assignments', $column)) {
                    $t->dropColumn($column);
                }
            }
        });

        Schema::table('campaigns', function (Blueprint $t) {
            if (Schema::hasColumn('campaigns', 'ambassadors_told_funded_at')) {
                $t->dropColumn('ambassadors_told_funded_at');
            }
        });

        Schema::table('sponsorships', function (Blueprint $t) {
            if (Schema::hasColumn('sponsorships', 'ambassador_id')) {
                $t->dropConstrainedForeignId('ambassador_id');
            }

            if (Schema::hasColumn('sponsorships', 'ambassador_attributed_at')) {
                $t->dropColumn('ambassador_attributed_at');
            }
        });

        Schema::table('ambassadors', function (Blueprint $t) {
            if (Schema::hasColumn('ambassadors', 'points_held_by')) {
                $t->dropConstrainedForeignId('points_held_by');
            }

            foreach (['first_link_opened_at', 'last_link_opened_at', 'points_held_at', 'points_hold_reason_ar',
                'sunbulas_notified', 'level_notified', 'first_donation_notified_at', 'recognition_consent_at'] as $column) {
                if (Schema::hasColumn('ambassadors', $column)) {
                    $t->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('ambassador_points');
    }
};
