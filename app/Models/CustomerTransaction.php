<?php

namespace App\Models;

use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

class CustomerTransaction extends Model
{
    use LockedByDayBook;

    // Only payments (credit rows) are cash; a closed (sent / approved) day book day cannot be changed
    protected $dayBookDateColumn = 'transaction_date';

    public function countsInDayBook(bool $original = false): bool
    {
        $get = fn ($key) => $original ? $this->getOriginal($key) : $this->getAttribute($key);

        return $get('type') === 'credit' && ! $get('is_opening');
    }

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
        'is_opening',
    ];

    protected $casts = [
        'transaction_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'is_opening' => 'boolean',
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

    public function productSale()
    {
        return $this->belongsTo(ProductSale::class);
    }
}
