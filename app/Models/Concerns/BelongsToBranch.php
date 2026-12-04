<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * For records that belong to one branch (sales, purchases, stock ...).
 * A logged-in user who is tied to a branch only ever sees and touches that branch's rows:
 * lists, totals, show, update and delete all get "where branch_id = user's branch" automatically.
 * The Owner, users with no branch, and terminal commands see everything.
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('user_branch', function (Builder $query) {
            $branchId = static::lockedBranchId();

            if ($branchId) {
                $query->where($query->getModel()->getTable().'.branch_id', $branchId);
            }
        });
    }

    /**
     * The branch the current user is locked to, or null when they can see all branches.
     */
    public static function lockedBranchId(): ?int
    {
        $user = auth()->user();

        if (! $user || $user->is_super_admin || ! $user->branch_id) {
            return null;
        }

        return (int) $user->branch_id;
    }
}
