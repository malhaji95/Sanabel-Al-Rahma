<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-488 — سفير سنابل الوفاء: the correction by three hands, and the year closed.
 |
 | V4.1 §13: «مسؤول المسار يطلب التصحيح، مراجع مستقل يتحقق، معتمد ثالث يقرر؛
 | النظام يسجل الفرق فقط». Three different people, held by the database as
 | well as by the model. The three user columns carry foreign keys with no
 | action on delete, which is what lets MariaDB accept the CHECK on them.
 |
 | §12: «إقفال 31 ديسمبر ومراجعة 30 يومًا؛ المؤشر يبدأ من جديد سنويًا». A
 | closed year is written once, one row per ambassador, and never changed.
 |
 | DATETIME rather than TIMESTAMP: a TIMESTAMP ends in 2038.
 |
 | Additive only, and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ambassador_point_corrections')) {
            Schema::create('ambassador_point_corrections', function (Blueprint $t) {
                $t->id();
                $t->foreignId('ambassador_id')->constrained('ambassadors');
                $t->foreignId('donor_id')->nullable()->constrained('donors');
                $t->foreignId('donation_id')->nullable()->constrained('donations');
                // attribution | points
                $t->string('kind', 16);
                $t->json('payload_json')->nullable();
                $t->text('reason_ar');
                // requested | verified | approved | rejected
                $t->string('status', 16)->default('requested');
                $t->foreignId('requested_by')->constrained('users');
                $t->foreignId('verified_by')->nullable()->constrained('users');
                $t->foreignId('decided_by')->nullable()->constrained('users');
                $t->dateTime('verified_at')->nullable();
                $t->dateTime('decided_at')->nullable();
                $t->text('decision_note_ar')->nullable();
                // When the approved correction moved its tag or wrote its line:
                // a correction is used once.
                $t->dateTime('applied_at')->nullable();
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
                $t->dateTime('deleted_at')->nullable();

                $t->index(['status', 'ambassador_id']);
            });
        }

        DB::statement('ALTER TABLE ambassador_point_corrections DROP CONSTRAINT IF EXISTS ambassador_point_corrections_three_hands');
        DB::statement('ALTER TABLE ambassador_point_corrections ADD CONSTRAINT ambassador_point_corrections_three_hands CHECK ('
            .'(verified_by IS NULL OR verified_by <> requested_by)'
            .' AND (decided_by IS NULL OR (decided_by <> requested_by AND verified_by IS NOT NULL AND decided_by <> verified_by)))');

        DB::statement('ALTER TABLE ambassador_point_corrections DROP CONSTRAINT IF EXISTS ambassador_point_corrections_status_is_whole');
        DB::statement('ALTER TABLE ambassador_point_corrections ADD CONSTRAINT ambassador_point_corrections_status_is_whole CHECK ('
            ."(status = 'requested' AND verified_by IS NULL AND decided_by IS NULL)"
            ." OR (status = 'verified' AND verified_by IS NOT NULL AND verified_at IS NOT NULL AND decided_by IS NULL)"
            ." OR (status = 'approved' AND decided_by IS NOT NULL AND decided_at IS NOT NULL)"
            ." OR (status = 'rejected' AND (decided_by IS NOT NULL OR verified_by IS NOT NULL)))");

        if (! Schema::hasTable('ambassador_annual_results')) {
            Schema::create('ambassador_annual_results', function (Blueprint $t) {
                $t->id();
                $t->unsignedSmallInteger('year');
                $t->foreignId('ambassador_id')->constrained('ambassadors');
                $t->integer('financial_points');
                $t->unsignedInteger('new_count');
                $t->unsignedTinyInteger('qualifying_months');
                $t->unsignedInteger('returning_count');
                $t->unsignedInteger('unique_qualified');
                // The index out of 100, times 100: 87.25 is 8725.
                $t->unsignedInteger('index_score');
                $t->unsignedInteger('rank');
                $t->string('award', 96)->nullable();
                $t->dateTime('consent_at_close')->nullable();
                $t->foreignId('closed_by')->constrained('users');
                $t->dateTime('closed_at');

                $t->unique(['year', 'ambassador_id']);
            });
        }

        // The correction a ledger line or a moved tag was written under.
        foreach (['ambassador_points', 'donation_assignments'] as $table) {
            $has = collect(Schema::getForeignKeys($table))
                ->contains(fn (array $fk) => $fk['columns'] === ['correction_id']);

            if (! $has) {
                Schema::table($table, fn (Blueprint $t) => $t->foreign('correction_id')
                    ->references('id')->on('ambassador_point_corrections'));
            }
        }
    }

    public function down(): void
    {
        foreach (['ambassador_points', 'donation_assignments'] as $table) {
            if (collect(Schema::getForeignKeys($table))->contains(fn (array $fk) => $fk['columns'] === ['correction_id'])) {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign(['correction_id']));
            }
        }

        Schema::dropIfExists('ambassador_annual_results');
        Schema::dropIfExists('ambassador_point_corrections');
    }
};
