<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-434 — «فائضة الحملة لا يرد. يرد مبلغ الخطأ. او عند الغاء. ويتحمل
 | المتبرع رسوم إعادة المبلغ. ويبقى بالصندوق العام ألا اذا طلب المتبرع رده.»
 |
 | A refund is prepared by one hand, reviewed by a second and executed by a
 | third. The rules a service could forget are written here:
 |
 |   · the figures are whole and add up: net = gross − fee, and something
 |     reaches the donor;
 |   · three different people;
 |   · an executed refund carries who, the transfer's reference and the
 |     reversal row it wrote;
 |   · one live refund per donation, and one reversal row per donation.
 |
 | And a campaign remembers when it was cancelled, because the donor's
 | window to ask runs from that day.
 |
 | Additive only, and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('donation_refunds')) {
            Schema::create('donation_refunds', function (Blueprint $t) {
                $t->id();
                $t->foreignId('donation_id')->constrained('donations')->restrictOnDelete();
                $t->string('reason', 32);
                $t->text('note_ar')->nullable();
                $t->date('requested_on');
                $t->string('channel', 32);
                $t->text('wallet_encrypted');
                $t->bigInteger('gross_amount');
                $t->bigInteger('fee_amount');
                $t->bigInteger('net_amount');
                $t->string('currency', 3);
                $t->string('status')->default('prepared');
                $t->foreignId('prepared_by')->constrained('users');
                $t->timestamp('prepared_at');
                $t->foreignId('reviewed_by')->nullable()->constrained('users');
                $t->timestamp('reviewed_at')->nullable();
                $t->text('review_note_ar')->nullable();
                $t->foreignId('executed_by')->nullable()->constrained('users');
                $t->timestamp('executed_at')->nullable();
                $t->string('transfer_ref')->nullable();
                $t->unsignedBigInteger('proof_media_id')->nullable();
                $t->foreignId('reversal_donation_id')->nullable()->unique()->constrained('donations');
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->softDeletes();
                $t->index('status');
            });

            DB::statement('ALTER TABLE donation_refunds ADD CONSTRAINT donation_refunds_figures_add_up CHECK ('
                .'gross_amount > 0 AND fee_amount >= 0 AND net_amount > 0 AND net_amount = gross_amount - fee_amount)');

            DB::statement('ALTER TABLE donation_refunds ADD CONSTRAINT donation_refunds_reason_known CHECK ('
                ."reason IN ('wrong_amount', 'donation_cancelled', 'campaign_cancelled'))");

            DB::statement('ALTER TABLE donation_refunds ADD CONSTRAINT donation_refunds_status_known CHECK ('
                ."status IN ('prepared', 'approved', 'rejected', 'executed'))");

            DB::statement('ALTER TABLE donation_refunds ADD CONSTRAINT donation_refunds_reviewer_is_another CHECK ('
                .'reviewed_by IS NULL OR reviewed_by <> prepared_by)');

            DB::statement('ALTER TABLE donation_refunds ADD CONSTRAINT donation_refunds_executor_is_a_third CHECK ('
                .'executed_by IS NULL OR (executed_by <> prepared_by AND executed_by <> reviewed_by))');

            DB::statement('ALTER TABLE donation_refunds ADD CONSTRAINT donation_refunds_executed_is_whole CHECK ('
                ."status <> 'executed' OR (executed_by IS NOT NULL AND transfer_ref IS NOT NULL AND reversal_donation_id IS NOT NULL))");
        }

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS donation_refunds_one_live ON donation_refunds (donation_id)'
            ." WHERE status IN ('prepared', 'approved', 'executed') AND deleted_at IS NULL");

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS donations_one_reversal_each ON donations (reversal_of_id)'
            .' WHERE reversal_of_id IS NOT NULL');

        if (! Schema::hasColumn('campaigns', 'cancelled_at')) {
            Schema::table('campaigns', fn (Blueprint $t) => $t->timestamp('cancelled_at')->nullable());

            DB::statement("UPDATE campaigns SET cancelled_at = updated_at WHERE status = 'cancelled' AND cancelled_at IS NULL");
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS donations_one_reversal_each');

        if (Schema::hasColumn('campaigns', 'cancelled_at')) {
            Schema::table('campaigns', fn (Blueprint $t) => $t->dropColumn('cancelled_at'));
        }

        Schema::dropIfExists('donation_refunds');
    }
};
