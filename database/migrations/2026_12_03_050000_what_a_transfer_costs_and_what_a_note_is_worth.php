<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-346 — what a transfer costs, and what a foreign note is worth, in one
 | place for every path.
 |
 | «نرجو دراسة بناء مكون مركزي للرسوم وأسعار الصرف يخدم جميع المسارات، بدلا من
 | معالجته داخل كل مسار بصورة مستقلة», 3 December — and the answer the same
 | day: «منبنيه مرة وحدة وبيخدم كل المسارات، وهو نفسو يلي كانت نقاط السفير
 | معلقة عليه».
 |
 | The ambassador document's clause 13 is what needs it: points are earned on
 | «صافي أصل التبرع بعد الاسترداد دون الرسوم، بسعر صرف مثبت للتأكيد». Neither
 | the fee nor the rate existed anywhere in this system, so that clause could
 | not be built — and nor could the equivalent clause in any path that follows.
 |
 | Both tables are versioned by the date a value starts applying, exactly as
 | `region_rates` and `scoring_weights` already are. A rate is read as of a
 | date and never «the latest», because a donation confirmed in March must
 | keep March's rate when somebody opens it in June.
 |
 | Rule 9 — money is an integer in the smallest unit, and that holds here too.
 | A rate is how many base units one unit of the foreign currency is worth, as
 | a whole number; a percentage is in basis points, so 1.5% is 150 and nothing
 | is ever a float.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();

            // The currency being converted FROM. The base is config, and never
            // a row here: the database refuses any other currency on an amount
            // (T-343), and this table is for reading a figure, not storing one.
            $table->string('currency', 8);

            // How many base-currency units one unit of `currency` is worth.
            // An integer, because rule 9 does not bend for a ratio either.
            $table->bigInteger('rate_to_base');

            $table->date('effective_from');

            // Where the number came from: a bank's board, a ministry's notice.
            // The association is asked about a rate, and «the system said so»
            // is not an answer.
            $table->string('source_ar')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['currency', 'effective_from']);
            $table->index(['currency', 'effective_from']);
        });

        Schema::create('fee_rules', function (Blueprint $table) {
            $table->id();

            // The channel the money arrived through: a wallet, a bank, a hand.
            $table->string('channel', 32);

            // Basis points: 150 is 1.5%. An integer, for the same reason.
            $table->unsignedInteger('percent_bp')->default(0);

            // And the flat part, in base-currency units.
            $table->bigInteger('fixed_amount')->default(0);

            $table->date('effective_from');
            $table->string('note_ar')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['channel', 'effective_from']);
            $table->index(['channel', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_rules');
        Schema::dropIfExists('exchange_rates');
    }
};
