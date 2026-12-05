<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-370 — «تأكد انه التبرع حسب الملفات او العائلات بنفس الشكل بحيث يمكن تتبعه
 | ولا يذهب لتبرع عام», 5 December.
 |
 | They were right to ask. T-367 answered the campaign; the family had the
 | same hole in two places and a worse one in a third.
 |
 |   /cases, to a visitor: «تبرع الآن» pointed at the general donation page
 |   with nothing in the address, so the money arrived tied to no family and
 |   that family's bar stayed where it was.
 |
 |   The family's own page — the page a shared link lands on — pointed
 |   «تبرع الآن» at the basket without putting the family in it. A donor who
 |   followed a link about one household reached an empty basket.
 |
 | One nullable column, the twin of `campaign_id`. A donation may say which
 | file it was given for, and `allocate()` reads it on verification with the
 | machinery that is already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->foreignId('beneficiary_id')->nullable()->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('beneficiary_id');
        });
    }
};
