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
        'is_main',   // head office: branch day books come here, its own day book is closed here
    ];

    protected $casts = [
        'status' => 'boolean',
        'is_main' => 'boolean',
    ];

    /** Id of the main branch (head office), or null if none is set */
    public static function mainId(): ?int
    {
        $id = static::where('is_main', true)->value('id');

        return $id ? (int) $id : null;
    }
}
