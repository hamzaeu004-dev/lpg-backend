<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

/**
 * A bill with only products (spare parts etc.), no gas or cylinder.
 */
class ProductSale extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch, LockedByDayBook;

    // Closed (sent / approved) day book days cannot be changed
    protected $dayBookDateColumn = 'sale_date';

    protected $fillable = [
        'branch_id',
        'customer_id',
        'invoice_seq',
        'invoice_number',
        'sale_date',
        'total_amount',      // what the customer has to pay (after the discount)
        'discount',          // rupees taken off this bill
        'paid_amount',
        'payment_method',
        'reference_no',
        'description',
        'user_id',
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

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Products sold on this bill
    public function productItems()
    {
        return $this->hasMany(SaleProductItem::class);
    }
}
