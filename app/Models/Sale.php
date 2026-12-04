<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'customer_id',
        'invoice_seq',
        'invoice_number',
        'sale_date',
        'total_amount',
        'products_amount',
        'description',
    ];

    protected $casts = [
        'sale_date' => 'date:Y-m-d',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    /**
     * Payment received at the time of sale (credit entry linked to this sale).
     */
    public function payment()
    {
        return $this->hasOne(CustomerTransaction::class)->where('type', 'credit');
    }

    // Products sold on this bill (regulator, pipe ...)
    public function productItems()
    {
        return $this->hasMany(SaleProductItem::class);
    }
}
