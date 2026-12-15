<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-489 — المسار التطوعي, ت18 and ت21 at their foundation: an opportunity the
 | association publishes, a volunteer's application to it, and the hours
 | recorded against an accepted application.
 |
 |   · an opportunity is a public place in a locality, never a family's home
 |     (ت19); it ends after it starts and has at least one seat;
 |   · one application per volunteer per opportunity (ت01: applying twice
 |     returns the first);
 |   · one hours row per application (ت21: «يُمنع … العد المكرر»), with more
 |     than zero minutes, recorded by one hand and reviewed by another.
 |
 | dateTime and not timestamp, for the 2038 limit. No CHECK on a column a
 | foreign key acts on. Additive and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('volunteer_opportunities')) {
            Schema::create('volunteer_opportunities', function (Blueprint $t) {
                $t->id();
                $t->string('title_ar', 160);
                $t->text('description_ar')->nullable();
                $t->foreignId('region_id')->constrained('regions');
                $t->string('place_ar', 200);
                $t->dateTime('starts_at');
                $t->dateTime('ends_at');
                $t->unsignedSmallInteger('seats');
                $t->string('skill', 80)->nullable();
                $t->string('status', 20)->default('draft');
                $t->foreignId('published_by')->nullable()->constrained('users');
                $t->dateTime('published_at')->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users');
                $t->timestamps();
                $t->softDeletes();

                $t->index(['status', 'starts_at']);
            });
        }

        DB::statement('ALTER TABLE volunteer_opportunities DROP CONSTRAINT IF EXISTS volunteer_opportunities_status_known');
        DB::statement("ALTER TABLE volunteer_opportunities ADD CONSTRAINT volunteer_opportunities_status_known CHECK (status IN ('draft', 'published', 'closed', 'cancelled'))");
        DB::statement('ALTER TABLE volunteer_opportunities DROP CONSTRAINT IF EXISTS volunteer_opportunities_ends_after_start');
        DB::statement('ALTER TABLE volunteer_opportunities ADD CONSTRAINT volunteer_opportunities_ends_after_start CHECK (ends_at > starts_at)');
        DB::statement('ALTER TABLE volunteer_opportunities DROP CONSTRAINT IF EXISTS volunteer_opportunities_has_seats');
        DB::statement('ALTER TABLE volunteer_opportunities ADD CONSTRAINT volunteer_opportunities_has_seats CHECK (seats > 0)');

        if (! Schema::hasTable('volunteer_applications')) {
            Schema::create('volunteer_applications', function (Blueprint $t) {
                $t->id();
                $t->foreignId('opportunity_id')->constrained('volunteer_opportunities')->restrictOnDelete();
                $t->foreignId('volunteer_id')->constrained('volunteers')->restrictOnDelete();
                $t->string('status', 20)->default('pending');
                $t->foreignId('decided_by')->nullable()->constrained('users');
                $t->dateTime('decided_at')->nullable();
                $t->text('reason_ar')->nullable();
                $t->timestamps();
                $t->softDeletes();

                $t->unique(['opportunity_id', 'volunteer_id'], 'volunteer_applications_one_each');
                $t->index(['volunteer_id', 'status']);
            });
        }

        DB::statement('ALTER TABLE volunteer_applications DROP CONSTRAINT IF EXISTS volunteer_applications_status_known');
        DB::statement("ALTER TABLE volunteer_applications ADD CONSTRAINT volunteer_applications_status_known CHECK (status IN ('pending', 'accepted', 'rejected', 'withdrawn'))");

        if (! Schema::hasTable('volunteer_hours')) {
            Schema::create('volunteer_hours', function (Blueprint $t) {
                $t->id();
                $t->foreignId('application_id')->unique()->constrained('volunteer_applications')->restrictOnDelete();
                $t->dateTime('started_at');
                $t->dateTime('ended_at');
                $t->unsignedInteger('minutes');
                // Only 'manual' for now; the code, the paper sheet and the
                // remote session of ت21–ت22 are later sources.
                $t->string('source', 20)->default('manual');
                $t->foreignId('recorded_by')->constrained('users');
                $t->string('status', 20)->default('pending');
                $t->foreignId('reviewed_by')->nullable()->constrained('users');
                $t->dateTime('reviewed_at')->nullable();
                $t->text('review_note_ar')->nullable();
                $t->timestamps();
                $t->softDeletes();

                $t->index('status');
            });
        }

        DB::statement('ALTER TABLE volunteer_hours DROP CONSTRAINT IF EXISTS volunteer_hours_status_known');
        DB::statement("ALTER TABLE volunteer_hours ADD CONSTRAINT volunteer_hours_status_known CHECK (status IN ('pending', 'approved', 'rejected'))");
        DB::statement('ALTER TABLE volunteer_hours DROP CONSTRAINT IF EXISTS volunteer_hours_source_known');
        DB::statement("ALTER TABLE volunteer_hours ADD CONSTRAINT volunteer_hours_source_known CHECK (source IN ('manual'))");
        DB::statement('ALTER TABLE volunteer_hours DROP CONSTRAINT IF EXISTS volunteer_hours_some_minutes');
        DB::statement('ALTER TABLE volunteer_hours ADD CONSTRAINT volunteer_hours_some_minutes CHECK (minutes > 0 AND ended_at > started_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('volunteer_hours');
        Schema::dropIfExists('volunteer_applications');
        Schema::dropIfExists('volunteer_opportunities');
    }
};
