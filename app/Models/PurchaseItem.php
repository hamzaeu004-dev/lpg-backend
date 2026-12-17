<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseItem extends Model
{
    protected $fillable = [
        'purchase_id',
        'cylinder_size_id',
        'regulator_number',
        'condition',
        'quantity',
        'weight',
        'total_kg',
        'rate_per_cylinder',   // gas refill priced per cylinder
        'cylinder_price',
        'gas_price',
        'total_price',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }
}
