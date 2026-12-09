<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-381 — «عند اختيار إهداء عام، تظهر بطاقات الإهداء العام فقط», 8 December.
 |
 | «الهدف إنه ما نشتت المستخدم بعرض جميع البطاقات». Right, and the page could
 | not do it: a gift card carried a name, a picture, a publication switch and
 | an order, and nothing that said which of the two kinds of gift it belongs
 | to. Twelve cards were drawn whichever kind was chosen, because twelve was
 | all there was.
 |
 | One column, and three values rather than two: a card may be for a general
 | gift, for a gift aimed at a project, or for both. The third is what every
 | card already written is, and it is the only honest default — all twelve are
 | occasions («تقبل الله طاعتك», «صدقة عن روح أبي») and none of them is about
 | a project. Defaulting them to «عام» would empty the project list the day
 | this ships.
 |
 | So nothing changes on the page until the association says which card is
 | which, from the screen it already edits them on. What changes today is that
 | saying so becomes possible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gift_cards', function (Blueprint $table) {
            $table->string('kind')->default('both')->after('name_ar');
        });
    }

    public function down(): void
    {
        Schema::table('gift_cards', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
