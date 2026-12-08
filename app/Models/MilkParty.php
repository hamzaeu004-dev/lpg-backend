<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * A milk customer (monthly account) or a milk supplier. Separate from the gas ledgers.
 */
class MilkParty extends Model
{
    use BelongsToBranch;

    protected $fillable = ['branch_id', 'type', 'name', 'phone', 'address', 'opening_balance', 'status'];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'status' => 'boolean',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function entries()
    {
        return $this->hasMany(MilkEntry::class);
    }

    public function payments()
    {
        return $this->hasMany(MilkPayment::class);
    }
}
