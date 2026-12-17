<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

class GasSale extends Model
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
        'quantity_kg',
        'rate',
        'total_amount',      // what the customer has to pay (after the discount)
        'discount',          // rupees taken off this bill
        'products_amount',
        'service_charges',   // optional service / repair charges on this bill
        'service_note',
        'paid_amount',
        'payment_method',
        'reference_no',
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

    // Which open cylinder(s) this sale took its gas from
    public function allocations()
    {
        return $this->hasMany(GasSaleAllocation::class);
    }

    // Products sold on this bill (regulator, pipe ...)
    public function productItems()
    {
        return $this->hasMany(SaleProductItem::class);
    }
}
