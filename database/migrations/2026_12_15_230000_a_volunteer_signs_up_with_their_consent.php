<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-487 — المسار التطوعي, ت17: «يسجل المتطوع اسمه وهاتفه برمز تحقق ومنطقته
 | وقريته ومهاراته وتوافره وإمكان تنقله، مع إتاحة المهنة والخبرة والمؤهل
 | والتفرغ الأسبوعي والشهري للفرز».
 |
 | One profile per account (the unique user_id), never two people merged by a
 | shared phone: phone_hash is indexed and not unique, so a shared phone is
 | flagged on the list for «مسؤول البيانات» to check (ت17). Only the hash of the
 | phone code is kept, never the code.
 |
 | dateTime and not timestamp, for the 2038 limit. No CHECK on a column a
 | foreign key acts on. Additive and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('volunteers')) {
            Schema::create('volunteers', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
                $t->string('name_ar', 120);
                $t->text('phone_encrypted');
                $t->string('phone_hash', 64)->index();
                $t->dateTime('phone_verified_at')->nullable();
                // Null beside a date: verified by the code. An account: by a call.
                $t->foreignId('phone_verified_by')->nullable()->constrained('users');
                $t->text('phone_verify_note_ar')->nullable();
                $t->string('phone_code_hash', 64)->nullable();
                $t->dateTime('phone_code_expires_at')->nullable();
                $t->unsignedSmallInteger('phone_code_attempts')->default(0);
                $t->foreignId('region_id')->constrained('regions');
                $t->unsignedSmallInteger('birth_year');
                $t->boolean('can_travel')->default(false);
                $t->string('profession_ar', 160)->nullable();
                $t->text('experience_ar')->nullable();
                $t->string('qualification_ar', 160)->nullable();
                $t->unsignedSmallInteger('weekly_hours')->nullable();
                $t->unsignedSmallInteger('monthly_hours')->nullable();
                $t->json('availability_json')->nullable();
                $t->dateTime('consent_at');
                $t->string('consent_version', 40);
                $t->string('status', 20)->default('pending');
                $t->foreignId('decided_by')->nullable()->constrained('users');
                $t->dateTime('decided_at')->nullable();
                $t->text('decision_reason_ar')->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users');
                $t->timestamps();
                $t->softDeletes();

                $t->index('status');
            });
        }

        DB::statement('ALTER TABLE volunteers DROP CONSTRAINT IF EXISTS volunteers_status_known');
        DB::statement("ALTER TABLE volunteers ADD CONSTRAINT volunteers_status_known CHECK (status IN ('pending', 'accepted', 'rejected', 'suspended'))");

        if (! Schema::hasTable('volunteer_skills')) {
            Schema::create('volunteer_skills', function (Blueprint $t) {
                $t->id();
                $t->foreignId('volunteer_id')->constrained('volunteers')->restrictOnDelete();
                $t->string('skill', 80);
                $t->foreignId('verified_by')->nullable()->constrained('users');
                $t->dateTime('verified_at')->nullable();
                $t->date('valid_until')->nullable();
                $t->text('verify_note_ar')->nullable();
                $t->timestamps();
                $t->softDeletes();

                $t->unique(['volunteer_id', 'skill'], 'volunteer_skills_one_each');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('volunteer_skills');
        Schema::dropIfExists('volunteers');
    }
};
