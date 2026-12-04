<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class CylinderReturn extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch;

    protected $fillable = [
        'customer_id',
        'branch_id',
        'cylinder_size_id',
        'regulator_number',
        'quantity',
        'return_date',
        'description',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'return_date' => 'date:Y-m-d',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }
}
