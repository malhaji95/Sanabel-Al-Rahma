<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-426 — «يمكن استخراج تسلسل كامل لملف أو عملية دون تغيير السجل».
 |
 | T-360 gave every row the id of the act that wrote it, and nothing ever
 | looked a row up by it. The audit screen now does, so it gets the index the
 | entity columns already have. An index only: no row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->index('request_id');
        });
    }

    public function down(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->dropIndex(['request_id']);
        });
    }
};
