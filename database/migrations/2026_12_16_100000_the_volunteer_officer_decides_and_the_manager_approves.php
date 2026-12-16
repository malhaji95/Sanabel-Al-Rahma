<?php

use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-493 — the association, 16 December, on the volunteer path: «يكون قبول
 | ورفض المتطوعين والتشغيل اليومي ومتابعة الحملات والتكليفات من اختصاص مسؤول
 | المسار، بينما مدير المسار يكون دوره إشرافي وتطويري ومتابعة المشاريع
 | والشراكات والاعتمادات ضمن صلاحياته».
 |
 | Carried to the live database, where the seeder is never run and
 | `sanabel:permissions-add-missing` adds a new key to its holders and never
 | moves an existing one:
 |
 |  · `decide_volunteering` (accepting and refusing volunteers and their
 |    applications) is taken from «مدير المسار التطوعي» and given to «مسؤول
 |    المسار التطوعي»; the executive director and his deputy keep it as
 |    «المدير المختص» (ت04: «إلى (المدير التنفيذي) عند غياب مدير المسار»);
 |  · `manage_volunteering` (drafting, closing, cancelling, the hours) is
 |    taken from the manager: the day-to-day is the officer's;
 |  · `approve_volunteering`, the manager's approvals, is a new key and
 |    reaches him, the two directors and the chairman through the command.
 |
 | Only those grants; every other row, and every scope, is left. Each grant
 | taken or given is one audit row, flat, the system as the actor, as T-472's
 | migration writes its own. Run twice, the second run finds nothing to do. A
 | fresh database has no roles yet at this point and is left to the seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $this->revoke('decide_volunteering', ['volunteer_path_manager']);
            $this->revoke('manage_volunteering', ['volunteer_path_manager']);
            $this->grant('decide_volunteering', 'volunteer_path_officer');

            DB::table('permissions')
                ->where('key', 'decide_volunteering')
                ->where('name_ar', '!=', 'المسار التطوعي: قبول المتطوعين وطلبات التطوع ورفضها')
                ->update(['name_ar' => 'المسار التطوعي: قبول المتطوعين وطلبات التطوع ورفضها', 'updated_at' => now()]);
        });
    }

    /** @param  list<string>  $roleKeys */
    private function revoke(string $key, array $roleKeys): void
    {
        $grants = DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.key', $key)
            ->whereIn('roles.key', $roleKeys)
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
        // Who decides on the path is the association's decision, made on the
        // matrix; a rollback does not hand the grants back.
    }
};
