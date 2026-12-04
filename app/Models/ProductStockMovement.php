<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * One stock in / stock out entry of a product in a branch.
 */
class ProductStockMovement extends Model
{
    use BelongsToBranch;

    public const TYPE_IN = 'in';
    public const TYPE_OUT = 'out';

    protected $fillable = [
        'branch_id',
        'product_id',
        'type',
        'quantity',
        'balance_after',
        'movement_date',
        'note',
        'user_id',
        'sale_id',
        'gas_sale_id',
        'product_sale_id',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'balance_after' => 'integer',
        'movement_date' => 'date:Y-m-d',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
