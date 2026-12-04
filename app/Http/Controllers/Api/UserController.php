<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Staff logins. Rules:
 * - nobody can change their own role, branch or status (or delete themselves)
 * - only the Owner can edit or delete an Owner login
 * - you can only give a role whose permissions you have yourself
 * - the Owner flag (is_super_admin) is never set here, only by: php artisan app:create-admin
 */
class UserController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            $users = User::with(['role:id,name,slug', 'branch:id,name'])
                ->orderByDesc('is_super_admin')
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role_id', 'branch_id', 'is_super_admin', 'status', 'created_at']);

            return response()->json([
                'status' => true,
                'message' => 'Users retrieved successfully.',
                'data' => $users,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch users.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $user = User::with(['role:id,name,slug', 'branch:id,name'])
                ->findOrFail($id, ['id', 'name', 'email', 'role_id', 'branch_id', 'is_super_admin', 'status', 'created_at']);

            return response()->json([
                'status' => true,
                'message' => 'User retrieved successfully.',
                'data' => $user,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'User not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch user.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $role = Role::findOrFail($validated['role_id']);
            $notHeld = $request->user()->permissionsNotHeld($role->permissions()->pluck('permissions.id')->all());

            if ($notHeld) {
                return response()->json([
                    'status' => false,
                    'message' => 'You cannot give the '.$role->name.' role: it has permissions you do not have.',
                ], 403);
            }

            // The "hashed" cast on the User model hashes the password
            $user = User::create($validated);

            return response()->json([
                'status' => true,
                'message' => 'User created successfully.',
                'data' => $user->load(['role:id,name,slug', 'branch:id,name']),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create user.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateUserRequest $request, $id): JsonResponse
    {
        $validated = $request->validated();
        $me = $request->user();

        try {
            $user = User::findOrFail($id);

            if ($user->is_super_admin && ! $me->is_super_admin) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only the owner can change an owner login.',
                ], 403);
            }

            // Your own role, branch and status can only be changed by someone else
            if ($user->id === $me->id) {
                foreach (['role_id', 'branch_id', 'status'] as $field) {
                    if (array_key_exists($field, $validated) && $validated[$field] != $user->{$field}) {
                        return response()->json([
                            'status' => false,
                            'message' => 'You cannot change your own role, branch or status.',
                        ], 403);
                    }
                }
            }

            if (isset($validated['role_id']) && $validated['role_id'] != $user->role_id) {
                $role = Role::findOrFail($validated['role_id']);
                $notHeld = $me->permissionsNotHeld($role->permissions()->pluck('permissions.id')->all());

                if ($notHeld) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You cannot give the '.$role->name.' role: it has permissions you do not have.',
                    ], 403);
                }
            }

            // Empty password = keep the old one
            if (empty($validated['password'])) {
                unset($validated['password']);
            }

            $user->update($validated);

            // A disabled user is logged out everywhere
            if (array_key_exists('status', $validated) && ! $user->status) {
                $user->tokens()->delete();
            }

            return response()->json([
                'status' => true,
                'message' => 'User updated successfully.',
                'data' => $user->load(['role:id,name,slug', 'branch:id,name']),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'User not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update user.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $me = $request->user();

        try {
            $user = User::findOrFail($id);

            if ($user->id === $me->id) {
                return response()->json([
                    'status' => false,
                    'message' => 'You cannot delete your own login.',
                ], 403);
            }

            if ($user->is_super_admin && ! $me->is_super_admin) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only the owner can delete an owner login.',
                ], 403);
            }

            $user->tokens()->delete();
            $user->delete();

            return response()->json([
                'status' => true,
                'message' => 'User deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'User not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete user.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
