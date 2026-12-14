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
 */
class AddMissingPermissions extends Command
{
    protected $signature = 'sanabel:permissions-add-missing';

    protected $description = 'Add the roles and permission keys the seeder matrix has and this database lacks, without changing existing grants';

    public function handle(): int
    {
        [$keysAdded, $rolesAdded, $grantsAdded] = DB::transaction(function () {
            $existingKeys = Permission::query()->lockForUpdate()->pluck('key')->all();
            $existingRoles = Role::query()->lockForUpdate()->pluck('key')->all();

            $newKeys = array_values(array_diff(PermissionService::permissionKeys(), $existingKeys));

            foreach ($newKeys as $key) {
                Permission::create(['key' => $key, 'name_ar' => __('sanabel.permissions.keys.'.$key, [], 'ar')]);
            }

            $permissions = Permission::query()->pluck('id', 'key');
            $grantedByKey = array_fill_keys($newKeys, []);
            $rolesAdded = $grantsAdded = 0;

            foreach (RoleAndPermissionSeeder::matrix($permissions->keys()->all()) as $roleKey => $grants) {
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
                    $this->audit(Role::class, $role->getKey(), [
                        'key' => $roleKey,
                        'is_read_only' => (bool) $role->is_read_only,
                        'granted' => $toAttach,
                    ]);
                }
            }

            foreach ($grantedByKey as $key => $roles) {
                $this->audit(Permission::class, $permissions[$key], ['key' => $key, 'granted_to' => $roles]);
            }

            return [count($newKeys), $rolesAdded, $grantsAdded];
        });

        $this->info(__('sanabel.permissions.add_missing_done', [
            'keys' => $keysAdded, 'roles' => $rolesAdded, 'grants' => $grantsAdded,
        ]));

        return self::SUCCESS;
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
