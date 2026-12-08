<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates the permission list and the default roles from config/rbac.php.
 * Safe to run again: it adds new permissions/roles. A role that already exists keeps the
 * permissions set from the app; it only gets a permission that is brand new (created in this run)
 * and is in that role's default list, e.g. a new page added in config/rbac.php.
 *
 *   php artisan db:seed --class=RbacSeeder
 */
class RbacSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            // 1. Permissions: one row per page + action
            $order = 0;
            $newKeys = []; // permissions created in this run
            foreach (config('rbac.pages') as $page => $info) {
                foreach ($info['actions'] as $action) {
                    $permission = Permission::updateOrCreate(
                        ['key' => "{$page}.{$action}"],
                        [
                            'page' => $page,
                            'page_label' => $info['label'],
                            'action' => $action,
                            'sort_order' => $order++,
                        ]
                    );

                    if ($permission->wasRecentlyCreated) {
                        $newKeys[] = $permission->key;
                    }
                }
            }

            // 2. Roles, with their default permissions only when first created
            $allPermissions = Permission::all();

            foreach (config('rbac.roles') as $slug => $info) {
                $role = Role::firstOrCreate(
                    ['slug' => $slug],
                    [
                        'name' => $info['name'],
                        'description' => $info['description'],
                        'is_system' => $info['is_system'],
                    ]
                );

                // The Owner role (system, '*') always gets every permission, including new ones
                if ($role->is_system && $info['permissions'] === '*') {
                    $role->permissions()->sync($allPermissions->pluck('id'));
                    $role->forgetPermissionCache();

                    continue;
                }

                // The role's default permissions from the config
                if ($info['permissions'] === '*') {
                    $defaults = $allPermissions
                        ->reject(fn ($p) => in_array($p->action, $info['except_actions'] ?? []))
                        ->reject(fn ($p) => in_array($p->page, $info['except_pages'] ?? []));
                } else {
                    $defaults = $allPermissions->whereIn('key', $info['permissions']);
                }

                if ($role->wasRecentlyCreated) {
                    $role->permissions()->sync($defaults->pluck('id'));
                } else {
                    // Existing role: add only brand-new permissions from its defaults, keep everything else as set in the app
                    $add = $defaults->whereIn('key', $newKeys)->pluck('id');
                    if ($add->isNotEmpty()) {
                        $role->permissions()->syncWithoutDetaching($add);
                    }
                }
                $role->forgetPermissionCache();
            }
        });

        $this->command?->info('Permissions: '.Permission::count().', Roles: '.Role::count());
    }
}
