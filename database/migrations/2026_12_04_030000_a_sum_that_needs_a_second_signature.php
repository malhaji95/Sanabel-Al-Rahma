<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-359 — ت-٥: سقف الاعتماد بالمبلغ.
 |
 | The disbursement path already keeps the hands apart: whoever raises an
 | order cannot approve it, and the file is checked again at the moment of
 | signing (T-234, T-237). What it does not do is treat a large order
 | differently from a small one — a transfer of a hundred thousand is signed
 | exactly as a transfer of a thousand is.
 |
 | Above a figure the association sets, one signature is not an approval. The
 | first is recorded in its own two columns and the order stays where it is;
 | the second, by a different person, is the one that moves it.
 |
 | `approved_by` therefore keeps meaning what it has always meant: the
 | signature that completed the approval. Nothing downstream has to learn a
 | new word.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disbursement_orders', function (Blueprint $table) {
            $table->foreignId('first_approved_by')->nullable()->constrained('users');
            $table->timestamp('first_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('disbursement_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('first_approved_by');
            $table->dropColumn('first_approved_at');
        });
    }
};
