<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-496 — «ليش ما عم يحسب الزوجة من المعالين وما يحسبها من المبلغ … لازم
 | بمجرد ما يتم اختيار متزوج أو متزوجة يتم احتسابه مباشرة من ضمن المعالين،
 | ويتم حساب مبلغ له», 19 December.
 |
 | The applicant's spouse is written on the applicant (T-128, T-172), not as a
 | member row, so the engine never priced them. A married applicant's spouse
 | is now a person of the family on their own; this is their «معال» (T-482),
 | ON for every file already written and for every file written after.
 |
 | A plain boolean with a default: the same statement on PostgreSQL and
 | MariaDB, and a second run changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('beneficiaries', 'spouse_counted_in_need')) {
            Schema::table('beneficiaries', function (Blueprint $t) {
                $t->boolean('spouse_counted_in_need')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('beneficiaries', 'spouse_counted_in_need')) {
            Schema::table('beneficiaries', function (Blueprint $t) {
                $t->dropColumn('spouse_counted_in_need');
            });
        }
    }
};
