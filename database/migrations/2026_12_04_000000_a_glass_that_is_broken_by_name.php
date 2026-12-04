<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-356 — «كسر الزجاج»: باسم فاعله ومدة وسبب.
 |
 | A permission the role does not hold, given to one named person, for a
 | stated number of hours, for a reason somebody wrote down. Every word of
 | that sentence is a column here, and the table is the point: the association
 | asked for break glass, and break glass without a record is simply a wider
 | permission.
 |
 | What it deliberately is not:
 |
 |   · not a role change — a role is who somebody is, and this is what they
 |     were allowed to do for four hours on a Thursday;
 |   · not open-ended — `expires_at` is NOT NULL, so a grant that nobody
 |     remembers to close closes itself;
 |   · not quiet — the grant is audited when it is written (rule 4), and the
 |     first time a request leans on it the system says so again, in the same
 |     log the auditor already reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('break_glass_grants', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // One key, not a role's worth of them. «صلاحية واحدة باسمها».
            $table->string('permission_key');

            // Written by the person who opened it, never chosen from a list:
            // a reason picked from a menu is a reason nobody had to think of.
            $table->text('reason_ar');

            $table->foreignId('granted_by')->constrained('users');

            $table->timestamp('starts_at');

            /*
             | Not nullable, and that is the whole of it. A grant with no end
             | is a role, and the association asked for the opposite of a
             | role. The ceiling on how far ahead this may be set is a
             | settings row, because four hours is a starting value and
             | theirs to change.
             */
            $table->timestamp('expires_at');

            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users');

            // What it was actually used for, so «فُتح ولم يُستعمل» is a thing
            // the record can say.
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // The question asked on every permission check: what is open for
            // this person right now.
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('break_glass_grants');
    }
};
