<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Login with email + password and get an API token (Laravel Sanctum).
 * The frontend sends this token as "Authorization: Bearer <token>" on every request.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        // Outside try: missing fields return Laravel's normal 422 response
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        try {
            $user = User::where('email', $credentials['email'])->first();

            // Same message for wrong email and wrong password (does not reveal which emails exist)
            if (! $user || ! Hash::check($credentials['password'], $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Wrong email or password.',
                ], 401);
            }

            if (! $user->is_super_admin && ! $user->status) {
                return response()->json([
                    'status' => false,
                    'message' => 'Your account is disabled. Please contact the owner.',
                ], 403);
            }

            $token = $user->createToken('erp-frontend')->plainTextToken;

            return response()->json([
                'status' => true,
                'message' => 'Logged in successfully.',
                'data' => [
                    'token' => $token,
                    // Includes role, branch and the permission keys the frontend uses to show/hide pages
                    'user' => $user->authData(),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to log in.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // The logged-in user with fresh permissions (frontend calls it on page load)
    public function me(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'User retrieved successfully.',
                'data' => $request->user()->authData(),
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch user.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // Delete the current token so it cannot be used again
    public function logout(Request $request): JsonResponse
    {
        try {
            $request->user()->currentAccessToken()->delete();

            return response()->json([
                'status' => true,
                'message' => 'Logged out successfully.',
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to log out.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
