<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-480 — «نحتاج تأكيد إمكانية تعديل النصوص وتفعيل وإيقاف كل إشعار والتحكم
 | بقنوات إرساله من لوحة التحكم», 15 December.
 |
 | One row per notification template: whether it is sent at all, on which
 | channels, and a text that replaces the default in lang/ar/notifications.php
 | (null keeps the default, so a changed default still reaches a template
 | nobody edited).
 |
 | Filled here with what is sent today, so nothing changes on the live server:
 | every template on, in-app and email as every caller sends them, and SMS for
 | the templates the settings list `sms_types` named (or its default, the
 | household's «money was sent to you»). The card to the person it is for
 | goes by SMS only, as T-469 sends it. The card's notice to its giver
 | (`gift_card_ready`) follows the list like every other template: a giver
 | with no account gets it by SMS while the template is on, whatever its SMS
 | box says (NotificationTemplate::carries). From here the rows are the one
 | source; the settings list is no longer read.
 |
 | Idempotent: a template that already has its row is left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            Schema::create('notification_templates', function (Blueprint $table) {
                $table->id();
                $table->string('key', 64)->unique();
                $table->string('subject')->nullable();
                $table->text('body')->nullable();
                $table->boolean('enabled')->default(true);
                $table->json('channels');
                $table->timestamps();
            });
        }

        $listed = json_decode((string) DB::table('settings')->where('key', 'sms_types')->value('value_json'), true);
        $sms = is_array($listed) ? $listed : ['disbursement_to_confirm'];

        foreach ((array) trans('notifications', [], 'ar') as $key => $template) {
            if (! is_array($template) || ! isset($template['subject'])) {
                continue;
            }

            if (DB::table('notification_templates')->where('key', $key)->exists()) {
                continue;
            }

            $channels = match (true) {
                (bool) ($template['sms_by_giver'] ?? false) => ['sms'],
                in_array($key, $sms, true) => ['in_app', 'email', 'sms'],
                default => ['in_app', 'email'],
            };

            DB::table('notification_templates')->insert([
                'key' => $key,
                'subject' => null,
                'body' => null,
                'enabled' => true,
                'channels' => json_encode($channels),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_templates');
    }
};
