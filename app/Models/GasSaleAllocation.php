<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Gas a gas sale took from one open cylinder.
 */
class GasSaleAllocation extends Model
{
    protected $fillable = [
        'gas_sale_id',
        'open_cylinder_id',
        'quantity_kg',
    ];

    protected $casts = [
        'quantity_kg' => 'decimal:3',
    ];

    public function gasSale()
    {
        return $this->belongsTo(GasSale::class);
    }

    public function openCylinder()
    {
        return $this->belongsTo(OpenCylinder::class);
    }
}
