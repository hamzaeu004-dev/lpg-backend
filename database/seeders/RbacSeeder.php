<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates the permission list and the default roles from config/rbac.php.
 * Safe to run again: it adds new permissions/roles but never changes the
 * permissions of a role that already exists (those are managed from the app).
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
            foreach (config('rbac.pages') as $page => $info) {
                foreach ($info['actions'] as $action) {
                    Permission::updateOrCreate(
                        ['key' => "{$page}.{$action}"],
                        [
                            'page' => $page,
                            'page_label' => $info['label'],
                            'action' => $action,
                            'sort_order' => $order++,
                        ]
                    );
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

                if (! $role->wasRecentlyCreated) {
                    continue;
                }

                if ($info['permissions'] === '*') {
                    $ids = $allPermissions
                        ->reject(fn ($p) => in_array($p->action, $info['except_actions'] ?? []))
                        ->reject(fn ($p) => in_array($p->page, $info['except_pages'] ?? []))
                        ->pluck('id');
                } else {
                    $ids = $allPermissions->whereIn('key', $info['permissions'])->pluck('id');
                }

                $role->permissions()->sync($ids);
            }
        });

        $this->command?->info('Permissions: '.Permission::count().', Roles: '.Role::count());
    }
}
