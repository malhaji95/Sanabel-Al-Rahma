<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-449 — a distribution item remembers the day it was handed over.
 |
 | The impact report (T-436) dated an executed item by its `updated_at`, and a
 | duplicate merge or an anonymisation touches the row long after: the
 | family's help moved into the month of the merge, and a report already
 | printed could not be printed again with the same figures.
 |
 | Additive. An item executed before today has no better date than its last
 | change, so that is what it keeps; from today the day is written once, by
 | DistributionService::execute, and nothing else writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('distribution_items', 'executed_at')) {
            return;
        }

        Schema::table('distribution_items', fn (Blueprint $t) => $t->timestamp('executed_at')->nullable());

        DB::statement("UPDATE distribution_items SET executed_at = updated_at WHERE status = 'executed'");
    }

    public function down(): void
    {
        if (Schema::hasColumn('distribution_items', 'executed_at')) {
            Schema::table('distribution_items', fn (Blueprint $t) => $t->dropColumn('executed_at'));
        }
    }
};
