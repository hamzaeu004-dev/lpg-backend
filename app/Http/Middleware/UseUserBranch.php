<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user tied to a branch always works in that branch:
 * whatever branch_id the request sends (filter or form field) is replaced with the user's branch.
 * So a branch user cannot list, report on, or save entries for another branch.
 */
class UseUserBranch
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->is_super_admin && $user->branch_id) {
            // As a string, like a normal form/query value (some filters validate it as a string)
            $request->merge(['branch_id' => (string) $user->branch_id]);
        }

        return $next($request);
    }
}
