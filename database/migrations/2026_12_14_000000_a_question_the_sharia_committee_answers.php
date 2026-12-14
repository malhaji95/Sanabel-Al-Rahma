<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-432 — «اللجنة الشرعية: الاطلاع على المسائل المحالة إليها وتوثيق الرأي
 | والقرارات الشرعية».
 |
 | Nothing like it existed, so this is the smallest thing that answers: a
 | question, who put it, what it is about if anything, and the committee's
 | written answer. The rules a service could forget are written here:
 |
 |   · the question is not empty, and its link is whole and of a known kind;
 |   · an opinion is whole — text, who and when, all three or none;
 |   · independent — the hand that referred it does not answer it.
 |
 | Additive only: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sharia_referrals')) {
            return;
        }

        Schema::create('sharia_referrals', function (Blueprint $t) {
            $t->id();
            $t->string('subject_ar', 255);
            $t->text('body_ar');
            $t->nullableMorphs('linked');
            $t->foreignId('referred_by')->constrained('users');
            $t->string('status')->default('open');
            $t->text('opinion_ar')->nullable();
            $t->foreignId('opinion_by')->nullable()->constrained('users');
            $t->timestamp('opined_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index('status');
        });

        DB::statement('ALTER TABLE sharia_referrals ADD CONSTRAINT sharia_referrals_question_not_empty CHECK ('
            .'length(btrim(subject_ar)) > 0 AND length(btrim(body_ar)) > 0)');

        DB::statement('ALTER TABLE sharia_referrals ADD CONSTRAINT sharia_referrals_status_known CHECK ('
            ."status IN ('open', 'answered'))");

        DB::statement('ALTER TABLE sharia_referrals ADD CONSTRAINT sharia_referrals_link_is_whole CHECK ('
            .'(linked_type IS NULL) = (linked_id IS NULL))');

        DB::statement('ALTER TABLE sharia_referrals ADD CONSTRAINT sharia_referrals_link_kind CHECK ('
            ."linked_type IS NULL OR linked_type IN ('App\\Models\\Beneficiary', 'App\\Models\\Campaign', 'App\\Models\\Complaint'))");

        DB::statement('ALTER TABLE sharia_referrals ADD CONSTRAINT sharia_referrals_opinion_is_whole CHECK ('
            ."(status = 'open' AND opinion_ar IS NULL AND opinion_by IS NULL AND opined_at IS NULL)"
            // T-448 — IS NOT NULL first: length(btrim(NULL)) is NULL, and a
            // CHECK that comes out NULL passes, so an answer with no text did.
            ." OR (status = 'answered' AND opinion_ar IS NOT NULL AND length(btrim(opinion_ar)) > 0"
            .' AND opinion_by IS NOT NULL AND opined_at IS NOT NULL))');

        DB::statement('ALTER TABLE sharia_referrals ADD CONSTRAINT sharia_referrals_opinion_is_independent CHECK ('
            .'opinion_by IS NULL OR opinion_by <> referred_by)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sharia_referrals');
    }
};
