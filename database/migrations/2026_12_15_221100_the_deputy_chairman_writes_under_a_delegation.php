<?php

use App\Models\AuditLog;
use App\Models\Role;
use App\Services\PermissionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-473 — the association, 15 December: «تكون صلاحيات نائب رئيس مجلس الأمناء
 | مماثلة لصلاحيات رئيس مجلس الأمناء ضمن تفويض … مع إمكانية منحه صلاحيات إضافية
 | محددة بموجب تفويض».
 |
 | The deputy chairman's row was 'all', the chairman's own, so a delegation
 | added nothing. His row is now the chairman's read keys, and every write he
 | uses comes from an open delegation. The seeder is never run on the live
 | database and `sanabel:permissions-add-missing` adds grants and never takes
 | one away, so his write grants are taken here.
 |
 | Only the write keys (PermissionService::WRITE_PERMISSIONS) of that one role:
 | his reads, and every other row, are left as they are. Each grant taken is
 | written to the audit trail as T-472's migration writes its own (flat, one
 | field per key, the system as the actor). Run twice, the second run finds
 | nothing to take. A fresh database has no roles yet at this point and is
 | left to the seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $grants = DB::table('permission_role')
                ->join('roles', 'roles.id', '=', 'permission_role.role_id')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('roles.key', 'deputy_board_director')
                ->whereIn('permissions.key', PermissionService::WRITE_PERMISSIONS)
                ->orderBy('permissions.key')
                ->get(['permission_role.id', 'roles.id as role_id', 'roles.key as role_key', 'permissions.key as permission_key', 'permission_role.scope']);

            foreach ($grants as $grant) {
                DB::table('permission_role')->where('id', $grant->id)->delete();

                AuditLog::create([
                    'actor_id' => null,
                    'actor_role' => null,
                    'action' => 'updated',
                    'entity_type' => Role::class,
                    'entity_id' => $grant->role_id,
                    'before_json' => ['key' => $grant->role_key, $grant->permission_key => $grant->scope],
                    'after_json' => ['key' => $grant->role_key, $grant->permission_key => null],
                ]);
            }
        });
    }

    public function down(): void
    {
        // A write the association put under a delegation is not handed back
        // by a rollback; giving it is a decision, made on the matrix.
    }
};
