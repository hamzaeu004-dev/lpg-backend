<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class Customer extends Model
{
    // Each customer belongs to one branch: branch users only see their own branch's customers
    use BelongsToBranch;

    // domestic = buys for home, commercial = buys for a shop / hotel, parchun = loose gas buyer
    public const TYPES = ['domestic', 'commercial', 'parchun'];

    // own = customer's own cylinders, ours = we issued our cylinders to the customer
    public const OWNERSHIP = ['own', 'ours'];

    protected $fillable = [
        'branch_id',
        'name',
        'type',
        'phone',
        'email',
        'address',
        'notes',      // important info about the customer, shown in the sale form
        'cylinder_ownership',
        'own_regulator',      // regulator number of the customer's own cylinder (own cylinders only)
        'issued_cylinders',   // our cylinders the customer keeps permanently
        'security_deposit',   // deposit taken for those cylinders
        'status',
    ];

    protected $casts = [
        'status' => 'boolean',
        'own_regulator' => 'integer',
        'issued_cylinders' => 'integer',
        'security_deposit' => 'decimal:2',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Validation: the customer must exist and belong to this branch
     * (a branch's sale or payment cannot use another branch's customer).
     */
    public static function inBranchRule($branchId, bool $activeOnly = false): Exists
    {
        $rule = Rule::exists('customers', 'id')->where('branch_id', $branchId ?: 0);

        return $activeOnly ? $rule->where('status', true) : $rule;
    }

    public function transactions()
    {
        return $this->hasMany(CustomerTransaction::class);
    }
}
