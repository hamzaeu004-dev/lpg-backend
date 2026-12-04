<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class CylinderUsage extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'cylinder_size_id',
        'regulator_number',
        'quantity',
        'usage_date',
        'description',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'usage_date' => 'date:Y-m-d',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }
}
