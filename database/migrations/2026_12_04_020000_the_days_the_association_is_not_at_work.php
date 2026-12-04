<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-358 — ت-٤: تقويم العطل الرسمية.
 |
 | T-240 gave the association a working week: «نعتمد مدة يومين عمل بدل ٣ أيام»,
 | and Friday and Saturday are theirs to set. The arithmetic that counts those
 | two days already skips the weekend; it does not skip Eid.
 |
 | So a request that lands on the eve of a four-day holiday falls due in the
 | middle of it, the desk is marked late for days nobody was at work, and the
 | alert that fires teaches people to ignore alerts.
 |
 | A date and a name. Nothing else: a holiday is not a range, because a range
 | is a second way to say the same four rows and the first thing anybody asks
 | of it is which days it actually covers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('official_holidays', function (Blueprint $table) {
            $table->id();

            // One row per day, and the database says so: two desks entering
            // «عيد الفطر» twice would otherwise be two rows that look like a
            // mistake nobody made.
            $table->date('holiday_on')->unique();

            $table->string('name_ar');

            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('official_holidays');
    }
};
