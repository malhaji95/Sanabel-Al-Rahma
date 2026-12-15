<?php

use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-472 — two decisions of the association, 15 December, carried to the live
 | database. The seeder is never run there, and `sanabel:permissions-add-missing`
 | adds grants and never takes one away, so the grants that must go are taken
 | here:
 |
 |  · (10) «يرجى إلغاء الصلاحيات التي تمت إضافتها مؤخراً لمدير النظام على
 |    الحملات، وإعادتها إلى وضعها السابق» — `manage_campaigns`, which the T-457
 |    migration gave the technical account on 14 December.
 |
 |  · (6) «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء والمدير التنفيذي
 |    ونائبه فقط، وتتم إعادة تفعيل الحسابات عن طريق مدير النظام» —
 |    `suspend_account` stays with the chairman, the executive director and his
 |    deputy, and `reactivate_account` with the technical account. The new key
 |    itself arrives through `sanabel:permissions-add-missing`, which runs after
 |    the migrations; should a database already hold it elsewhere, that grant
 |    goes too.
 |
 | Only those grants: every other row of the matrix, and every scope the
 | association set, is left as it is. Each grant taken is written to the audit
 | trail as the command writes its own (flat, one field per key, the system as
 | the actor). Run twice, the second run finds nothing to take. A fresh
 | database has no roles yet at this point and is left to the seeder.
 |
 | The permission's Arabic name is brought up to date as well: it read
 | «إيقاف حساب من تنبيه سلوك غير معتاد», and the key now covers every path.
 */
return new class extends Migration
{
    /** permission key => the only roles that may keep it. */
    private const HOLDERS = [
        'suspend_account' => ['board_director', 'executive_director', 'deputy_executive_director'],
        'reactivate_account' => ['admin'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            $this->revoke('manage_campaigns', fn (string $roleKey) => $roleKey === 'admin');

            foreach (self::HOLDERS as $key => $holders) {
                $this->revoke($key, fn (string $roleKey) => ! in_array($roleKey, $holders, true));
            }

            DB::table('permissions')
                ->where('key', 'suspend_account')
                ->where('name_ar', '!=', 'إيقاف حساب')
                ->update(['name_ar' => 'إيقاف حساب', 'updated_at' => now()]);
        });
    }

    /** Takes the key from every role the test names, and writes each down. */
    private function revoke(string $key, Closure $refused): void
    {
        $grants = DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.key', $key)
            ->orderBy('roles.id')
            ->get(['permission_role.id', 'roles.id as role_id', 'roles.key as role_key', 'permission_role.scope']);

        foreach ($grants as $grant) {
            if (! $refused($grant->role_key)) {
                continue;
            }

            DB::table('permission_role')->where('id', $grant->id)->delete();

            AuditLog::create([
                'actor_id' => null,
                'actor_role' => null,
                'action' => 'updated',
                'entity_type' => Role::class,
                'entity_id' => $grant->role_id,
                'before_json' => ['key' => $grant->role_key, $key => $grant->scope],
                'after_json' => ['key' => $grant->role_key, $key => null],
            ]);
        }
    }

    public function down(): void
    {
        // A grant the association took back is not handed out again by a
        // rollback; giving it is a decision, made on the matrix.
    }
};
