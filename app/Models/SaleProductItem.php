<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One product line on a cylinder sale or gas sale bill.
 */
class SaleProductItem extends Model
{
    protected $fillable = [
        'sale_id',
        'gas_sale_id',
        'product_sale_id',
        'product_id',
        'quantity',
        'rate',
        'purchase_price',
        'total_price',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
