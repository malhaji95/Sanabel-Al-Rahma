<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-498 — the association, 19 December: «نحتاج إضافة خيارين مستقلين في واجهة
 | التبرع: ١- تحمّل أجور الدفع والتحويل … ٢- سهم في استدامة الخير … وفصلها
 | ماليًا ومحاسبيًا عن التبرع الأساسي».
 |
 | One transfer stays one donation row, and `amount` stays what it always was:
 | the donation itself, the figure every coverage, campaign, point and impact
 | total reads. The two extras the donor may add are columns of their own,
 | never folded into it:
 |
 |  · `fee_cover_amount` — what the donor added to cover the channel's fee;
 |  · `sustain_amount` — «سهم في استدامة الخير», for the association's own work.
 |
 | What arrived is the three added up; that is the figure a bill is opened
 | for and a statement line is matched against.
 |
 | Additive and safe to run twice. Existing rows read zero for both, which is
 | the truth of them.
 |
 | Each is held between zero and a thousand million million (10^15) by the
 | database. The forms hold a donation to 10^12 and a share to the settings'
 | ceiling below that; this bound is the floor under them, so that the three
 | added up can never outgrow a 64-bit integer whatever path wrote the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['fee_cover_amount', 'sustain_amount'] as $column) {
            if (! Schema::hasColumn('donations', $column)) {
                Schema::table('donations', function (Blueprint $table) use ($column) {
                    $table->bigInteger($column)->default(0);
                });
            }

            DB::statement("ALTER TABLE donations DROP CONSTRAINT IF EXISTS donations_{$column}_in_range");
            DB::statement("ALTER TABLE donations ADD CONSTRAINT donations_{$column}_in_range CHECK ({$column} >= 0 AND {$column} <= 1000000000000000)");
        }
    }

    public function down(): void
    {
        foreach (['fee_cover_amount', 'sustain_amount'] as $column) {
            DB::statement("ALTER TABLE donations DROP CONSTRAINT IF EXISTS donations_{$column}_in_range");

            if (Schema::hasColumn('donations', $column)) {
                Schema::table('donations', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
