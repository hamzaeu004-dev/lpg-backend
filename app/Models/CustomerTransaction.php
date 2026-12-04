<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerTransaction extends Model
{
    // Same payment methods as supplier payments
    public const PAYMENT_METHODS = SupplierTransaction::PAYMENT_METHODS;

    protected $fillable = [
        'customer_id',
        'branch_id',
        'sale_id',
        'gas_sale_id',
        'product_sale_id',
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

    /**
     * Payments screen only: a branch user sees and edits only payments taken in their branch.
     * (Not a global scope: the customer ledger and balance must always count every branch.)
     */
    public function scopeOfUserBranch($query)
    {
        $branchId = Sale::lockedBranchId();

        return $branchId ? $query->where('customer_transactions.branch_id', $branchId) : $query;
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function gasSale()
    {
        return $this->belongsTo(GasSale::class);
    }
}
