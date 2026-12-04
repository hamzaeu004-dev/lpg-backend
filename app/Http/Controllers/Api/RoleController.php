<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Role\StoreRoleRequest;
use App\Http\Requests\Role\UpdateRoleRequest;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Roles and what each role is allowed to do.
 * Rules: the Owner role cannot be changed or deleted, a role with users cannot be deleted,
 * and nobody can give a role a permission they do not have themselves.
 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            $roles = Role::withCount(['users', 'permissions'])->orderBy('id')->get();

            return response()->json([
                'status' => true,
                'message' => 'Roles retrieved successfully.',
                'data' => $roles,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch roles.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // Every permission grouped by page, for the checkbox table in the role form
    public function permissions(): JsonResponse
    {
        try {
            $pages = Permission::orderBy('sort_order')->get(['id', 'key', 'page', 'page_label', 'action'])
                ->groupBy('page')
                ->map(fn ($items, $page) => [
                    'page' => $page,
                    'label' => $items->first()->page_label,
                    'actions' => $items->map(fn ($p) => ['id' => $p->id, 'key' => $p->key, 'action' => $p->action])->values(),
                ])
                ->values();

            return response()->json([
                'status' => true,
                'message' => 'Permissions retrieved successfully.',
                'data' => $pages,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch permissions.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $role = Role::withCount('users')->findOrFail($id);
            $role->permission_ids = $role->permissions()->pluck('permissions.id');

            return response()->json([
                'status' => true,
                'message' => 'Role retrieved successfully.',
                'data' => $role,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Role not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch role.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $notHeld = $request->user()->permissionsNotHeld($validated['permission_ids']);
            if ($notHeld) {
                return response()->json([
                    'status' => false,
                    'message' => 'You cannot give permissions you do not have: '.implode(', ', $notHeld),
                ], 403);
            }

            $role = DB::transaction(function () use ($validated) {
                // Slug is made once from the name and never changes (code uses it, not the name)
                $slug = Str::slug($validated['name']) ?: 'role';
                $base = $slug;
                $n = 2;
                while (Role::where('slug', $slug)->exists()) {
                    $slug = $base.'-'.$n++;
                }

                $role = Role::create([
                    'name' => $validated['name'],
                    'slug' => $slug,
                    'description' => $validated['description'] ?? null,
                    'is_system' => false,
                ]);

                $role->permissions()->sync($validated['permission_ids']);

                return $role;
            });

            return response()->json([
                'status' => true,
                'message' => 'Role created successfully.',
                'data' => $role->loadCount(['users', 'permissions']),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create role.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateRoleRequest $request, $id): JsonResponse
    {
        $validated = $request->validated();

        try {
            $role = Role::findOrFail($id);

            if ($role->is_system) {
                return response()->json([
                    'status' => false,
                    'message' => 'The '.$role->name.' role always has full access and cannot be changed.',
                ], 422);
            }

            if (array_key_exists('permission_ids', $validated)) {
                // Only newly added permissions are checked; removing is always allowed
                $current = $role->permissions()->pluck('permissions.id')->all();
                $added = array_values(array_diff($validated['permission_ids'], $current));

                $notHeld = $request->user()->permissionsNotHeld($added);
                if ($notHeld) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You cannot give permissions you do not have: '.implode(', ', $notHeld),
                    ], 403);
                }
            }

            DB::transaction(function () use ($role, $validated) {
                $role->update(collect($validated)->only(['name', 'description'])->all());

                if (array_key_exists('permission_ids', $validated)) {
                    $role->permissions()->sync($validated['permission_ids']);
                }
            });

            // Users of this role get the new permissions on their next request
            $role->forgetPermissionCache();

            return response()->json([
                'status' => true,
                'message' => 'Role updated successfully.',
                'data' => $role->loadCount(['users', 'permissions']),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Role not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update role.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $role = Role::withCount('users')->findOrFail($id);

            if ($role->is_system) {
                return response()->json([
                    'status' => false,
                    'message' => 'The '.$role->name.' role cannot be deleted.',
                ], 422);
            }

            if ($role->users_count > 0) {
                return response()->json([
                    'status' => false,
                    'message' => "This role has {$role->users_count} user(s). Give them another role first.",
                ], 409);
            }

            $role->forgetPermissionCache();
            $role->delete();

            return response()->json([
                'status' => true,
                'message' => 'Role deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Role not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete role.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
