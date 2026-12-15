<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-481 — a family with no active account heard nothing: the notices written
 | for a family (a transfer to confirm, a health path card issued or
 | declined, a complaint registered) went to the file's account and nowhere
 | else, and a file without one was skipped.
 |
 | Such a notice is now one SMS row addressed to the file itself, as T-469
 | addressed a row to a gift card. The number is never written on the row
 | (rule 10): it is read from the file's own phone, encrypted there, at the
 | moment of sending.
 |
 | `event_ref` names what the message is about — one transfer, one health
 | path request, one complaint — and the unique index holds one message per
 | file, notice, channel and event: a step repeated cannot text a family
 | twice about the same thing. Rows not addressed to a file keep a null
 | there and are not held by it.
 |
 | No CHECK that a row has one address: MariaDB refuses a CHECK on
 | `recipient_id`, whose foreign key cascades on delete (CLAUDE.md §1).
 |
 | Additive: every existing row keeps its address.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded step by step: MariaDB keeps a column added before a later
        // step of the same run failed, and a second run must finish the work.
        if (! Schema::hasColumn('app_notifications', 'beneficiary_id')) {
            Schema::table('app_notifications', function (Blueprint $table) {
                $table->foreignId('beneficiary_id')->nullable()->constrained('beneficiaries');
            });
        }

        if (! Schema::hasColumn('app_notifications', 'event_ref')) {
            Schema::table('app_notifications', function (Blueprint $table) {
                $table->string('event_ref', 64)->nullable();
            });
        }

        if (! Schema::hasIndex('app_notifications', 'app_notifications_family_event_unique')) {
            Schema::table('app_notifications', function (Blueprint $table) {
                // Named: the generated name passes MariaDB's 64 characters.
                $table->unique(['beneficiary_id', 'template_key', 'channel', 'event_ref'], 'app_notifications_family_event_unique');
            });
        }
    }

    public function down(): void
    {
        // The foreign key first: MariaDB lets it lean on the unique index.
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropForeign(['beneficiary_id']);
        });

        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropUnique('app_notifications_family_event_unique');
            $table->dropColumn(['beneficiary_id', 'event_ref']);
        });
    }
};
