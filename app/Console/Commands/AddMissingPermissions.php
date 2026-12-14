<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Services\PermissionService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * T-443 — the roles and keys a release brings, carried to a live database.
 *
 * The deploy migrates and never seeds, and the seeder sync()s every role, so
 * running it on production would put back every grant the association took
 * away. This adds only what is not there yet, from the seeder's own matrix:
 *
 *   · a permission key that does not exist is created, and given to the roles
 *     the matrix gives it, with the matrix scope;
 *   · a role that does not exist is created, with its whole row of the matrix;
 *   · a grant between a role and a key that both existed before this run is
 *     never added, changed or removed — a missing one may be a decision.
 *
 * Users are not touched. Each row it creates is written to the audit log with
 * the system as the actor, and it prints counts only.
 *
 * T-450 — the audit rows are flat (one field per key or role), so the log's
 * before/after view can print them; and it counts, without changing, the
 * grants between existing roles and existing keys that differ from the
 * matrix, so a release shows how far production has moved from the seeder.
 */
class AddMissingPermissions extends Command
{
    protected $signature = 'sanabel:permissions-add-missing';

    protected $description = 'Add the roles and permission keys the seeder matrix has and this database lacks, without changing existing grants';

    public function handle(): int
    {
        [$keysAdded, $rolesAdded, $grantsAdded, $drift] = DB::transaction(function () {
            $existingKeys = Permission::query()->lockForUpdate()->pluck('key')->all();
            $existingRoles = Role::query()->lockForUpdate()->pluck('key')->all();
            $existingGrants = $this->grants();

            $newKeys = array_values(array_diff(PermissionService::permissionKeys(), $existingKeys));

            foreach ($newKeys as $key) {
                Permission::create(['key' => $key, 'name_ar' => __('sanabel.permissions.keys.'.$key, [], 'ar')]);
            }

            $permissions = Permission::query()->pluck('id', 'key');
            $grantedByKey = array_fill_keys($newKeys, []);
            $rolesAdded = $grantsAdded = 0;

            $matrix = RoleAndPermissionSeeder::matrix($permissions->keys()->all());

            foreach ($matrix as $roleKey => $grants) {
                $isNewRole = ! in_array($roleKey, $existingRoles, true);

                // An existing role gains only the keys that are new in this run.
                $toAttach = $isNewRole ? $grants : array_intersect_key($grants, $grantedByKey);

                if (! $isNewRole && $toAttach === []) {
                    continue;
                }

                $role = $isNewRole
                    ? Role::create(['key' => $roleKey] + RoleAndPermissionSeeder::roleAttributes($roleKey))
                    : Role::query()->where('key', $roleKey)->firstOrFail();

                $role->permissions()->attach(
                    collect($toAttach)->mapWithKeys(fn ($scope, $key) => [$permissions[$key] => ['scope' => $scope]])->all()
                );

                $grantsAdded += count($toAttach);

                foreach (array_intersect_key($toAttach, $grantedByKey) as $key => $scope) {
                    $grantedByKey[$key][$roleKey] = $scope;
                }

                if ($isNewRole) {
                    $rolesAdded++;
                    // One field per key it was given, with its scope.
                    $this->audit(Role::class, $role->getKey(), [
                        'key' => $roleKey,
                        'is_read_only' => (bool) $role->is_read_only,
                    ] + $toAttach);
                }
            }

            foreach ($grantedByKey as $key => $roles) {
                // One field per role it was given to, with its scope.
                $this->audit(Permission::class, $permissions[$key], ['key' => $key] + $roles);
            }

            return [count($newKeys), $rolesAdded, $grantsAdded, $this->drift($matrix, $existingRoles, $existingKeys, $existingGrants)];
        });

        $this->info(__('sanabel.permissions.add_missing_done', [
            'keys' => $keysAdded, 'roles' => $rolesAdded, 'grants' => $grantsAdded, 'drift' => $drift,
        ]));

        return self::SUCCESS;
    }

    /** @return array<string,string> "role|key" => scope, as the database holds them. */
    private function grants(): array
    {
        return DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->get(['roles.key as role', 'permissions.key as permission', 'permission_role.scope'])
            ->mapWithKeys(fn ($row) => [$row->role.'|'.$row->permission => $row->scope])
            ->all();
    }

    /**
     * The pairs of a role and a key that both existed before this run, the
     * key one the app defines, where the database holds another scope than
     * the matrix, or a grant the matrix does not have, or lacks one it has.
     * Counted, never changed.
     *
     * @param  array<string,array<string,string>>  $matrix
     * @param  array<string,string>  $grants
     */
    private function drift(array $matrix, array $existingRoles, array $existingKeys, array $grants): int
    {
        $keys = array_intersect(PermissionService::permissionKeys(), $existingKeys);
        $drift = 0;

        foreach (array_intersect_key($matrix, array_flip($existingRoles)) as $roleKey => $row) {
            foreach ($keys as $key) {
                if (($row[$key] ?? null) !== ($grants[$roleKey.'|'.$key] ?? null)) {
                    $drift++;
                }
            }
        }

        return $drift;
    }

    private function audit(string $entityType, int $entityId, array $after): void
    {
        AuditLog::create([
            'actor_id' => null,
            'actor_role' => null,
            'action' => 'created',
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_json' => null,
            'after_json' => $after,
        ]);
    }
}
