<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-442 — «رابط الأسرة», phase one: an activation link for a family that
 | already has a file. The registration link for a family without one is
 | phase two and has no table here.
 |
 | What the database holds:
 |
 |   · the token only as its sha256, so a copy of this table opens nothing;
 |   · one open link per file at a time, by a partial unique index — issuing
 |     a new one revokes the old one first;
 |   · a link ends one way only: used, revoked or locked, never two.
 |
 | Additive only, and safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('family_activation_links')) {
            Schema::create('family_activation_links', function (Blueprint $t) {
                $t->id();
                $t->foreignId('beneficiary_id')->constrained('beneficiaries');
                $t->string('token_hash', 64)->unique();
                $t->foreignId('issued_by')->constrained('users');
                $t->timestamp('expires_at');
                $t->string('status', 16)->default('open');
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->timestamp('used_at')->nullable();
                // The account the family made with it.
                $t->foreignId('user_id')->nullable()->constrained('users');
                $t->timestamp('revoked_at')->nullable();
                $t->foreignId('revoked_by')->nullable()->constrained('users');
                $t->timestamp('locked_at')->nullable();
                $t->timestamps();
            });
        }

        DB::statement('ALTER TABLE family_activation_links DROP CONSTRAINT IF EXISTS family_activation_links_status_known');
        DB::statement("ALTER TABLE family_activation_links ADD CONSTRAINT family_activation_links_status_known CHECK (status IN ('open', 'used', 'revoked', 'locked'))");

        // Each ending carries its own time, and only its own.
        DB::statement('ALTER TABLE family_activation_links DROP CONSTRAINT IF EXISTS family_activation_links_ending_is_whole');
        DB::statement('ALTER TABLE family_activation_links ADD CONSTRAINT family_activation_links_ending_is_whole CHECK ('
            ."(status = 'open' AND used_at IS NULL AND revoked_at IS NULL AND locked_at IS NULL)"
            ." OR (status = 'used' AND used_at IS NOT NULL AND user_id IS NOT NULL AND revoked_at IS NULL AND locked_at IS NULL)"
            ." OR (status = 'revoked' AND revoked_at IS NOT NULL AND used_at IS NULL AND locked_at IS NULL)"
            ." OR (status = 'locked' AND locked_at IS NOT NULL AND used_at IS NULL AND revoked_at IS NULL))");

        // T-453 — MariaDB has no partial index: a virtual column that holds
        // the file only while the link is open carries it.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS family_activation_links_one_open_per_file ON family_activation_links (beneficiary_id) WHERE status = 'open'");
        } elseif (! Schema::hasColumn('family_activation_links', 'open_file_key')) {
            DB::statement('ALTER TABLE family_activation_links ADD COLUMN open_file_key bigint unsigned'
                ." GENERATED ALWAYS AS (CASE WHEN status = 'open' THEN beneficiary_id END) VIRTUAL");
            DB::statement('CREATE UNIQUE INDEX family_activation_links_one_open_per_file ON family_activation_links (open_file_key)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('family_activation_links');
    }
};
