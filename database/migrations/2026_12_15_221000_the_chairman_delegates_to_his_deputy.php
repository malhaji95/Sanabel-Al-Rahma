<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-473 — the association, 15 December: «تكون صلاحيات نائب رئيس مجلس الأمناء
 | مماثلة لصلاحيات رئيس مجلس الأمناء ضمن تفويض … مع إمكانية منحه صلاحيات إضافية
 | محددة بموجب تفويض من رئيس مجلس الأمناء عند الحاجة، وتوثيق التفويض في السجل
 | الرقابي».
 |
 | One row per delegation: the chairman who gave it, the deputy who holds it,
 | either every key the chairman holds (permission_keys NULL) or the ones he
 | chose, from when, until when, and why. Not break_glass_grants: a grant is
 | one key for a few hours, to anybody a named role picks, and it is read
 | again after it ends; a delegation is the chairman's own keys, to his own
 | deputy, for days or weeks.
 |
 | A new table, so nothing already written changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('delegations')) {
            return;
        }

        Schema::create('delegations', function (Blueprint $table) {
            $table->id();

            // The deputy who acts under it.
            $table->foreignId('user_id')->constrained('users');

            // The chairman who gave it.
            $table->foreignId('granted_by')->constrained('users');

            // NULL is «every key the chairman holds»; otherwise the keys chosen.
            $table->json('permission_keys')->nullable();

            $table->text('reason_ar');

            $table->timestamp('starts_at');

            // Required: a delegation with no end is a role.
            $table->timestamp('expires_at');

            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users');

            $table->timestamps();
            $table->softDeletes();

            // Asked on every permission check of a deputy.
            $table->index(['user_id', 'expires_at']);
        });

        DB::statement('ALTER TABLE delegations ADD CONSTRAINT delegations_ends_after_it_starts CHECK (expires_at > starts_at)');

        // Who ended it and when, both or neither.
        DB::statement('ALTER TABLE delegations ADD CONSTRAINT delegations_ending_is_whole CHECK ('
            .'(revoked_at IS NULL AND revoked_by IS NULL) OR (revoked_at IS NOT NULL AND revoked_by IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('delegations');
    }
};
