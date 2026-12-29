<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class Stock extends Model
{
    /** Regulator numbers the shop uses. Add a new number here only, the forms read it from the API rules. */
    public const REGULATORS = [20, 21, 22];

    // Branch users only see their own branch rows
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'cylinder_size_id',
        'regulator_number',
        'filled_quantity',
        'empty_quantity',
    ];

    protected $casts = [
        'filled_quantity' => 'integer',
        'empty_quantity' => 'integer',
    ];

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
