<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-331 — «عند الضغط على رجوع من متصفح الجوال يرجعه كصفحة وليس كرجوع
 | والمعلومات كلها تنحذف», 30 November.
 |
 | The study is a wizard of eleven steps and it lived entirely in memory, so
 | the back button, a refresh, a dropped connection or a phone that locked
 | took the whole visit with it. The team is in the field, far from the
 | office, and starting over is not a small thing there.
 |
 | One column answers it. The file is written to the database as soon as the
 | first step validates — every column the database insists on is on that
 | step — and `draft_step` holds the step the delegate had reached. It is the
 | resume point and the incompleteness marker at once: a file still being
 | filled in has a number here, and a finished one has null.
 |
 | A number here is not a status. The file is a draft either way; this says
 | only that its form was never finished, which is what keeps a half-filled
 | visit out of a supervisor's queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->unsignedSmallInteger('draft_step')->nullable()->after('status');

            // Every list filters on it, so it is read far more than written.
            $table->index(['draft_step', 'region_id']);
        });
    }

    public function down(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->dropIndex(['draft_step', 'region_id']);
            $table->dropColumn('draft_step');
        });
    }
};
