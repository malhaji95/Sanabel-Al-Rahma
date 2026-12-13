<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-438 — the SMS channel through MTN Syria's gateway.
 |
 | Nobody has yet seen what that gateway answers, so a row keeps the first
 | sixty-four characters of its reply: the provider's words about the send,
 | never the message, the number or the address it was sent to. Once the
 | real replies are known the success rule is tightened from them
 | (docs/07-decisions.md).
 |
 | Additive only: one nullable column. The channel column is a plain string,
 | so «sms» needs no change to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->string('provider_reply', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropColumn('provider_reply');
        });
    }
};
