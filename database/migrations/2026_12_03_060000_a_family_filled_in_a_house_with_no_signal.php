<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-351 — the family a delegate filled in with no signal, arriving.
 |
 | `client_uuid` is what makes the push idempotent, exactly as it does for a
 | visit since T-14: the device makes the identifier before it writes anything,
 | keeps the file until the server confirms it, and a retried or duplicated
 | push finds the row that already exists rather than making a second family.
 |
 | Nullable, because every family filed from a desk has none and never will.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable()->unique()->after('file_number');
        });
    }

    public function down(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->dropUnique(['client_uuid']);
            $table->dropColumn('client_uuid');
        });
    }
};
