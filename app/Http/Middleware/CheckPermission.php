<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route usage:
 *   ->middleware('permission:customers.create')
 *   ->middleware('permission:customers.view|cylinder-sales.create')   (any one is enough)
 */
class CheckPermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'status' => false,
                'message' => 'Your session has ended. Please log in again.',
            ], 401);
        }

        if (! $user->is_super_admin && ! $user->status) {
            return response()->json([
                'status' => false,
                'message' => 'Your account is disabled. Please contact the owner.',
            ], 403);
        }

        foreach (explode('|', $permissions) as $key) {
            if ($user->hasPermission(trim($key))) {
                return $next($request);
            }
        }

        return response()->json([
            'status' => false,
            'message' => 'You do not have permission to do this.',
        ], 403);
    }
}
