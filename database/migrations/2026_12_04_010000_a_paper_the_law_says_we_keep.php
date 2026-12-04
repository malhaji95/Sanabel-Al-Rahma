<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-357 — ت-٣: الحفظ القانوني على الوثائق الطبية.
 |
 | A family may ask for their data to be erased, and T-75 built the machinery
 | that carries it out: the file is swept, and every paper hanging off it is
 | deleted from the disk. That is the right default and it stays the default.
 |
 | But a document named in a dispute — a medical report a court has asked
 | about, a paper an auditor has to see — may not be destroyed while that
 | lasts, and the association committed to the flag that says so. A hold is
 | therefore a small, deliberate exception to the strongest promise this
 | system makes to a family, and it is written like one:
 |
 |   · it names who placed it, when, and why, in words somebody typed;
 |   · it is released rather than removed, so the record keeps both ends;
 |   · it never hides. An erasure that leaves papers behind says how many it
 |     left and why, in the same breath as what it cleared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->timestamp('legal_hold_at')->nullable();
            $table->foreignId('legal_hold_by')->nullable()->constrained('users');
            $table->text('legal_hold_reason_ar')->nullable();

            // Released, not cleared: the two ends of a hold are both part of
            // the record, and a column set back to null says neither.
            $table->timestamp('legal_hold_released_at')->nullable();
            $table->foreignId('legal_hold_released_by')->nullable()->constrained('users');

            // The question the erasure asks of every paper it is about to
            // destroy.
            $table->index(['legal_hold_at', 'legal_hold_released_at']);
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropConstrainedForeignId('legal_hold_by');
            $table->dropConstrainedForeignId('legal_hold_released_by');
            $table->dropIndex(['legal_hold_at', 'legal_hold_released_at']);
            $table->dropColumn(['legal_hold_at', 'legal_hold_reason_ar', 'legal_hold_released_at']);
        });
    }
};
