<?php

use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Role;
use App\Services\ComplaintService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-499 — the association's promise of 19 December, after a confidential
 | report on the executive director (CMP-26-00002) reached the executive
 | director:
 |
 |   «البلاغ السري والملاحظة الرقابية ما بيوصلوا إلا للجنة الرقابة والتدقيق
 |    ولرئيس مجلس الأمناء، وما بيشوفهن المدير التنفيذي ولا نائبه. بنضيف خيار
 |    «الشكوى بحق» وقت تقديم الشكوى …».
 |
 | Two columns, both nullable and additive:
 |
 |  · `against_office` — the reporter's «الشكوى بحق» (Complaint::AGAINST_OFFICES),
 |    written on every filing; a row filed before this has none;
 |  · `status_changed_at` — when the status last moved, for «آخر تحديث» on the
 |    reporter's own list. A datetime: MariaDB's TIMESTAMP ends in 2038. Old
 |    rows take it from the last audit row that moved their status, or the
 |    day they were filed.
 |
 | And the two confidential keys, on the live database where the seeder is
 | never run and `sanabel:permissions-add-missing` moves no existing grant:
 | taken from every role but the oversight committee and the chairman (the
 | executive director and his deputy, and the chairman's deputy, who uses the
 | chairman's keys under a delegation), and given to those two. Each grant
 | taken or given is one audit row, flat, the system as the actor, as T-493's
 | migration writes its own.
 |
 | And the confidential tickets those roles held: an owner who may no longer
 | handle one (the directors, the complaints officer, the chairman's deputy
 | with no delegation open) is released, and a held ticket goes back to new,
 | so a held ticket still names its holder (T-427). The same system
 | correction the `sanabel:complaint-against` command makes
 | (ComplaintService::releaseIfBarred), saved through the model, which writes
 | one audit row per ticket with the system as the actor and stamps
 | `status_changed_at`. Run twice, the second run finds nothing to do.
 */
return new class extends Migration
{
    private const KEYS = ['read_confidential_complaint', 'handle_confidential_complaint'];

    private const HOLDERS = ['oversight_director', 'board_director'];

    public function up(): void
    {
        Schema::table('complaints', function (Blueprint $table) {
            if (! Schema::hasColumn('complaints', 'against_office')) {
                $table->string('against_office', 40)->nullable();
            }

            if (! Schema::hasColumn('complaints', 'status_changed_at')) {
                $table->dateTime('status_changed_at')->nullable();
            }
        });

        $this->backfillStatusChangedAt();

        DB::transaction(function () {
            foreach (self::KEYS as $key) {
                $this->revokeFromAllBut($key, self::HOLDERS);

                foreach (self::HOLDERS as $roleKey) {
                    $this->grant($key, $roleKey);
                }
            }

            $this->releaseBarredOwners();
        });
    }

    private function releaseBarredOwners(): void
    {
        $service = app(ComplaintService::class);

        $held = Complaint::withTrashed()
            ->where('is_confidential', true)
            ->whereNotNull('owner_id')
            ->orderBy('id')
            ->get();

        foreach ($held as $complaint) {
            Complaint::asSystem(function () use ($service, $complaint) {
                if ($service->releaseIfBarred($complaint)) {
                    $complaint->save();
                }
            });
        }
    }

    private function backfillStatusChangedAt(): void
    {
        DB::table('complaints')->whereNull('status_changed_at')->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $moved = DB::table('audit_log')
                        ->where('entity_type', Complaint::class)
                        ->where('entity_id', $row->id)
                        ->whereIn('action', ['created', 'updated'])
                        ->whereNotNull('after_json->status')
                        ->max('created_at');

                    $at = $moved ?? $row->created_at;

                    if ($at !== null) {
                        DB::table('complaints')->where('id', $row->id)->update(['status_changed_at' => $at]);
                    }
                }
            });
    }

    /** @param  list<string>  $keep */
    private function revokeFromAllBut(string $key, array $keep): void
    {
        $grants = DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.key', $key)
            ->whereNotIn('roles.key', $keep)
            ->orderBy('roles.id')
            ->get(['permission_role.id', 'roles.id as role_id', 'roles.key as role_key', 'permission_role.scope']);

        foreach ($grants as $grant) {
            DB::table('permission_role')->where('id', $grant->id)->delete();

            $this->audit($grant->role_id, $grant->role_key, $key, $grant->scope, null);
        }
    }

    private function grant(string $key, string $roleKey): void
    {
        $role = DB::table('roles')->where('key', $roleKey)->first(['id']);
        $permission = DB::table('permissions')->where('key', $key)->first(['id']);

        if ($role === null || $permission === null) {
            return;
        }

        $held = DB::table('permission_role')
            ->where('role_id', $role->id)
            ->where('permission_id', $permission->id)
            ->exists();

        if ($held) {
            return;
        }

        DB::table('permission_role')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
            'scope' => 'all',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit($role->id, $roleKey, $key, null, 'all');
    }

    private function audit(int $roleId, string $roleKey, string $key, ?string $before, ?string $after): void
    {
        AuditLog::create([
            'actor_id' => null,
            'actor_role' => null,
            'action' => 'updated',
            'entity_type' => Role::class,
            'entity_id' => $roleId,
            'before_json' => ['key' => $roleKey, $key => $before],
            'after_json' => ['key' => $roleKey, $key => $after],
        ]);
    }

    public function down(): void
    {
        // Who reads a confidential report is the association's promise; a
        // rollback does not hand the keys back. The two columns stay: they
        // hold what reporters wrote.
    }
};
