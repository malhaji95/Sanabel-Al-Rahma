<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-462 — «الاسم مايجي في البطاقة», 15 December.
 |
 | Every design the association sent on 23 November (T-309) leaves a blank
 | for a name: «إلى الغالي: ____» in a box beside the phrase, or, on the five
 | «صدقة عن روح …» designs, a label over a line across the card. The system
 | never wrote into it — the names went into a sentence under the picture —
 | so the card arrived with its blank empty.
 |
 | Where the blank sits belongs to the design, so it is a column on the
 | design: `box`, `line`, or null for a design with no blank, which keeps the
 | sentence under the picture and writes nothing over the artwork. The
 | positions of the two blanks are in `sanabel.gift_name_slots`.
 |
 | The seeded designs are named by their own pictures, which is how T-309
 | keyed them. A design the association uploaded itself is left null until
 | they say where its blank is.
 */
return new class extends Migration
{
    private const MEMORIAL = [
        'images/gift-cards/general-13-a.webp',
        'images/gift-cards/special-13-a.webp',
        'images/gift-cards/special-14-a.webp',
        'images/gift-cards/special-15-a.webp',
        'images/gift-cards/special-16-a.webp',
    ];

    public function up(): void
    {
        Schema::table('gift_cards', function (Blueprint $table) {
            $table->string('name_slot')->nullable()->after('kind');
        });

        DB::table('gift_cards')
            ->where('image_path', 'like', 'images/gift-cards/%')
            ->whereNotIn('image_path', self::MEMORIAL)
            ->update(['name_slot' => 'box']);

        DB::table('gift_cards')
            ->whereIn('image_path', self::MEMORIAL)
            ->update(['name_slot' => 'line']);
    }

    public function down(): void
    {
        Schema::table('gift_cards', function (Blueprint $table) {
            $table->dropColumn('name_slot');
        });
    }
};
