<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    /**
     * A user tied to a branch only sees that one branch in lists and dropdowns.
     * (Not a global scope, so ledgers can still show the branch name of every entry.)
     */
    public function scopeOfUserBranch($query)
    {
        $branchId = Sale::lockedBranchId();

        return $branchId ? $query->where('branches.id', $branchId) : $query;
    }

    protected $fillable = [
        'name',
        'code',
        'phone',
        'address',
        'status',
    ];
}
