<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One kind of cylinder in a transfer, e.g. 2 filled Domestic with regulator 22 */
class StockTransferItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['stock_transfer_id', 'cylinder_size_id', 'regulator_number', 'condition', 'quantity'];

    protected $casts = [
        'regulator_number' => 'integer',
        'quantity' => 'integer',
    ];

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }
}
