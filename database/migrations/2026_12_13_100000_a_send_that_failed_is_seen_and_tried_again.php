<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-425 — «مركز الإشعارات متعدد القنوات», and the acceptance line «فشل
 | الإرسال يظهر ويعاد حسب سياسة Retry».
 |
 | A send the mail transport refused used to crash the command and leave the
 | row `queued` forever, tried every minute with no count and no reason. So a
 | row now carries how many times it was tried, what kind of error stopped the
 | last try, and when it is due again.
 |
 | `last_error` holds an exception's class name and nothing else: a transport
 | message names the recipient's address, and that is personal data (rule 10).
 |
 | The statuses are written into the database, not only into the service: a
 | stray value would be a row the sender never picks up and no screen lists.
 |
 | T-429 — `sending_until` is the lease a sender takes on a row before it
 | sends: while it is in the future no other caller may take the row, so a
 | «retry now» pressed during a slow send does not send it a second time. A
 | sender that dies mid-send leaves the lease to run out, and the row is free.
 |
 | Additive only: three nullable columns, one defaulted to zero, an index, and
 | a constraint every existing row (`queued` or `sent`) satisfies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 120)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sending_until')->nullable();

            $table->index(['status', 'next_attempt_at']);
        });

        DB::statement('ALTER TABLE app_notifications ADD CONSTRAINT app_notifications_status_check'
            ." CHECK (status IN ('queued', 'sent', 'retrying', 'failed', 'read'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app_notifications DROP CONSTRAINT app_notifications_status_check');

        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropIndex(['status', 'next_attempt_at']);
            $table->dropColumn(['attempts', 'last_error', 'next_attempt_at', 'sending_until']);
        });
    }
};
