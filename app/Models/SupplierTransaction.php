<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierTransaction extends Model
{
   
    public const PAYMENT_METHODS = [
        'cash',
        'bank_transfer',
        'cheque',
        'jazzcash',
        'easypaisa',
    ];

    protected $fillable = [
        'supplier_id',
        'purchase_id',
        'type',
        'amount',
        'transaction_date',
        'payment_method',
        'reference_no',
        'description',
    ];

    protected $casts = [
        'transaction_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }
}