<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    public const RATE_TYPES = ['per_kg', 'per_cylinder'];

    protected $fillable = [
        'sale_id',
        'cylinder_size_id',
        'regulator_number',
        'sale_for',       // home or shop: one sale can have both
        'quantity',
        'rate_type',
        'rate',
        'weight',
        'total_kg',
        'total_price',
        'empty_returned',
        'empty_cylinder_size_id',   // record only: size of the customer's empty (null = same as sold)
        'empty_regulator_number',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'empty_returned' => 'integer',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }

    // Size of the empty the customer gave (record only; null = same as the cylinder sold)
    public function emptyCylinderSize()
    {
        return $this->belongsTo(CylinderSize::class, 'empty_cylinder_size_id');
    }
}
