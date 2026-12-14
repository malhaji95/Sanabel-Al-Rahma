<?php

use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-457 — 14 December: «اعطي صلاحية لمدير النظام» to edit the campaigns.
 |
 | `sanabel:permissions-add-missing` gives an existing role only the keys that
 | are new in its run, and `manage_campaigns` is not new, so the live database
 | is given this one grant here. Added only where it is missing, never
 | changed where the association already set it, and written to the audit
 | trail as the command writes its own. A fresh database has no roles yet at
 | this point and is left to the seeder, whose matrix now holds the grant.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('key', 'admin')->value('id');
        $permissionId = DB::table('permissions')->where('key', 'manage_campaigns')->value('id');

        if ($roleId === null || $permissionId === null) {
            return;
        }

        $held = DB::table('permission_role')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->exists();

        if ($held) {
            return;
        }

        DB::table('permission_role')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'scope' => 'all',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLog::create([
            'actor_id' => null,
            'actor_role' => null,
            'action' => 'updated',
            'entity_type' => Role::class,
            'entity_id' => $roleId,
            'before_json' => null,
            'after_json' => ['key' => 'admin', 'manage_campaigns' => 'all'],
        ]);
    }

    public function down(): void
    {
        // A grant the association may since have relied on is not taken back
        // by a rollback; removing it is a decision, made on the matrix.
    }
};
