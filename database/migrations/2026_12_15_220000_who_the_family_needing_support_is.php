<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-482 — «بالنسبة للمعال: لأفراد الأسرة نحتاجها تلقائياً معتمدة كمعال،
 | ولصاحب الطلب والزوج/ة تلقائياً معتمدة، وفي حال إطفائها لا يتم احتسابه من
 | ضمن الأسرة من بحاجة دعم», 15 December.
 |
 | Whether this person is one of the family the support is for. Every person
 | already on a file is: the column arrives ON for each of them, and the
 | default keeps it ON for every person written after. Switching it off takes
 | the person out of the need, the score and the donor's counts; nothing else.
 |
 | `dependent` is not this. It stays, derived from age and income, and is what
 | the score's dependants ratio reads among the people who are ON.
 |
 | A plain boolean with a default: the same statement on PostgreSQL and
 | MariaDB, and a second run changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['beneficiaries', 'household_members'] as $table) {
            if (! Schema::hasColumn($table, 'counted_in_need')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->boolean('counted_in_need')->default(true);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['beneficiaries', 'household_members'] as $table) {
            if (Schema::hasColumn($table, 'counted_in_need')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('counted_in_need');
                });
            }
        }
    }
};
