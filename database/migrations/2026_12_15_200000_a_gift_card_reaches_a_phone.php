<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-469 — «نعتمد إضافة رابط البطاقة ضمن الإشعار الذي يصل للمهدي، وبالنسبة
 | للمتبرع بدون حساب يتم إرسال رابط البطاقة لجواله بعد تأكيد التبرع، دون
 | إلزامه بإنشاء حساب. ونحتاج إضافة خيار اختياري لإرسال البطاقة مباشرة
 | للمهدى إليه برسالة قصيرة», 15 December.
 |
 | Two short messages go to somebody with no account: a giver who gave
 | without signing in, and the person the card is for. So a notification
 | row may now be addressed to a gift instead of a user. The number is never
 | written on the row (rule 10): it is read from the gift (the recipient's,
 | encrypted on the gift) or from the giver's donor record (encrypted there)
 | at the moment of sending, as T-438 reads an account's.
 |
 | One row per card, template and channel, held by a unique index: issuing a
 | card twice cannot send its messages twice. Rows not about a gift keep a
 | null there and are not held by it.
 |
 | No CHECK that a row has one address or the other: MariaDB refuses a CHECK
 | on `recipient_id`, whose foreign key cascades on delete (CLAUDE.md §1).
 |
 | `gifts.sms_to_recipient` is the giver's tick on the form, off unless ticked.
 |
 | Additive, and one column relaxed: every existing row keeps its recipient.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gifts', function (Blueprint $table) {
            $table->boolean('sms_to_recipient')->default(false);
        });

        Schema::table('app_notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('recipient_id')->nullable()->change();
            $table->foreignId('gift_id')->nullable()->constrained('gifts');

            $table->unique(['gift_id', 'template_key', 'channel']);
        });
    }

    public function down(): void
    {
        // The foreign key first: MariaDB lets it lean on the unique index.
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropForeign(['gift_id']);
        });

        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropUnique(['gift_id', 'template_key', 'channel']);
            $table->dropColumn('gift_id');
        });

        Schema::table('gifts', function (Blueprint $table) {
            $table->dropColumn('sms_to_recipient');
        });
    }
};
