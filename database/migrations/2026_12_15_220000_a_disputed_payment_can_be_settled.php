<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-474 — «ولا تحتسب ضمن المساعدات المؤكد وصولها حتى معالجة الاعتراض وتأكيد
 | الاستلام», 15 December.
 |
 | Who recorded that a family's objection was settled, when, and what they
 | wrote about it. The status itself goes back to `received`; these say how it
 | got there. A dateTime, not a timestamp: a TIMESTAMP ends in 2038 on MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disbursements', function (Blueprint $table) {
            $table->foreignId('dispute_settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('dispute_settled_at')->nullable();
            $table->text('dispute_settlement_ar')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('disbursements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dispute_settled_by');
            $table->dropColumn(['dispute_settled_at', 'dispute_settlement_ar']);
        });
    }
};
