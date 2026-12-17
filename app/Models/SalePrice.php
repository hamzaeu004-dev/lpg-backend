<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Sale price of gas per kg (cylinder_size_id empty) or of one cylinder. The newest row is the price now. */
class SalePrice extends Model
{
    protected $fillable = [
        'cylinder_size_id',
        'price',
        'cost',         // purchase cost when this price was set
        'created_by',
    ];

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
