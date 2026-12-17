<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * A shop cylinder opened to sell loose gas (see the open_cylinders migration).
 */
class OpenCylinder extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch;

    public const STATUS_OPEN = 'open';
    public const STATUS_EMPTY = 'empty';

    protected $fillable = [
        'branch_id',
        'cylinder_size_id',
        'regulator_number',
        'total_kg',
        'remaining_kg',
        'loss_kg',
        'status',
        'opened_on',
        'closed_on',
        'description',
    ];

    protected $casts = [
        'total_kg' => 'decimal:3',
        'remaining_kg' => 'decimal:3',
        'opened_on' => 'date:Y-m-d',
        'closed_on' => 'date:Y-m-d',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }

    public function allocations()
    {
        return $this->hasMany(GasSaleAllocation::class);
    }
}
