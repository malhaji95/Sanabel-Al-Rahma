<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-437 — phase two, item 25: «تنبيه عند سلوك غير معتاد».
 |
 | One account searching by national ID many times in an hour, or one delegate
 | opening many new files in a day, is told to the security desk. The alert
 | stops nothing by itself. The association added «نحتاج خيار إيقافه»: an
 | authorised person may stop the account from the alert, with a reason.
 |
 | What the database holds:
 |
 |   · one alert per account, per rule, per window — the unique index, so
 |     two requests in the same second cannot raise two;
 |   · the rule is one of the two the association approved;
 |   · a suspension is whole — when, by whom and a written reason, or none.
 |
 | The count and the threshold are copied as they were when the alert was
 | raised: a later edit to the setting does not rewrite past alerts.
 |
 | Additive only, and safe to run twice. No existing table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('behaviour_alerts')) {
            Schema::create('behaviour_alerts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users');
                $t->foreignId('region_id')->nullable()->constrained('regions');
                $t->string('rule', 40);
                $t->timestamp('window_start');
                $t->timestamp('window_end');
                $t->unsignedInteger('count');
                $t->unsignedInteger('threshold');
                $t->timestamp('suspended_at')->nullable();
                $t->foreignId('suspended_by')->nullable()->constrained('users');
                $t->text('suspend_reason_ar')->nullable();
                $t->timestamps();

                $t->unique(['user_id', 'rule', 'window_start'], 'behaviour_alerts_one_per_window');
                $t->index('created_at');
            });
        }

        DB::statement('ALTER TABLE behaviour_alerts DROP CONSTRAINT IF EXISTS behaviour_alerts_rule_known');
        DB::statement("ALTER TABLE behaviour_alerts ADD CONSTRAINT behaviour_alerts_rule_known CHECK (rule IN ('national_id_searches', 'new_files'))");

        DB::statement('ALTER TABLE behaviour_alerts DROP CONSTRAINT IF EXISTS behaviour_alerts_suspension_is_whole');
        DB::statement('ALTER TABLE behaviour_alerts ADD CONSTRAINT behaviour_alerts_suspension_is_whole CHECK ('
            .'(suspended_at IS NULL AND suspended_by IS NULL AND suspend_reason_ar IS NULL)'
            .' OR (suspended_at IS NOT NULL AND suspended_by IS NOT NULL'
            .' AND suspend_reason_ar IS NOT NULL AND length(btrim(suspend_reason_ar)) > 0))');
    }

    public function down(): void
    {
        Schema::dropIfExists('behaviour_alerts');
    }
};
