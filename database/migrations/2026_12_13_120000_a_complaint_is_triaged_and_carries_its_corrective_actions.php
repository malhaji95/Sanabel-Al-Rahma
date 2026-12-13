<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-427 — phase two, item 3: «Triage … مهلة تصعيد … إجراءات تصحيحية».
 |
 | Two additions and nothing changed under them. A priority the desk sets when
 | it takes a ticket in, defaulted so every row already there reads as an
 | ordinary one; its values are data (lang), like the status, so no check
 | constraint. And the corrective actions a decision leaves behind: each one
 | has somebody who owes it and a day it is owed by, and the database refuses
 | a row without either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complaints', fn (Blueprint $table) => $table
            ->string('priority')->default('normal')->after('category'));

        Schema::create('corrective_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('complaint_id')->index()->constrained('complaints');
            $table->text('description_ar');
            $table->foreignId('owner_id')->constrained('users');
            $table->date('due_on');
            $table->timestamp('done_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corrective_actions');
        Schema::table('complaints', fn (Blueprint $table) => $table->dropColumn('priority'));
    }
};
