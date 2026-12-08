<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

/**
 * Milk money: in = received from a customer, out = paid to a supplier.
 */
class MilkPayment extends Model
{
    use BelongsToBranch, LockedByDayBook;

    public const PAYMENT_METHODS = SupplierTransaction::PAYMENT_METHODS;

    protected $dayBookDateColumn = 'payment_date';

    protected $fillable = [
        'branch_id', 'milk_party_id', 'milk_entry_id', 'direction', 'amount',
        'payment_date', 'payment_method', 'reference_no',
    ];

    protected $casts = [
        'payment_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
    ];

    public function party()
    {
        return $this->belongsTo(MilkParty::class, 'milk_party_id');
    }

    public function entry()
    {
        return $this->belongsTo(MilkEntry::class, 'milk_entry_id');
    }
}
