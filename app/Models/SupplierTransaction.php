<?php

namespace App\Models;

use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

class SupplierTransaction extends Model
{
    use LockedByDayBook;

    // Only payments (credit rows) are cash; a closed (sent / approved) day book day cannot be changed
    protected $dayBookDateColumn = 'transaction_date';

    public function countsInDayBook(bool $original = false): bool
    {
        $get = fn ($key) => $original ? $this->getOriginal($key) : $this->getAttribute($key);

        return $get('type') === 'credit';
    }

   
    public const PAYMENT_METHODS = [
        'cash',
        'bank_transfer',
        'cheque',
        'jazzcash',
        'easypaisa',
    ];

    protected static function boot()
    {
        // A purchase payment / bill always belongs to the purchase's branch.
        // Registered before parent::boot() so it runs before the Day Book lock check.
        static::saving(function ($t) {
            if ($t->purchase_id) {
                $t->branch_id = Purchase::withoutGlobalScope('user_branch')->whereKey($t->purchase_id)->value('branch_id');
            }
        });

        parent::boot();
    }

    protected $fillable = [
        'supplier_id',
        'purchase_id',
        'branch_id',
        'type',
        'amount',
        'transaction_date',
        'payment_method',
        'reference_no',
        'description',
        'is_opening',     // old dues from before the software
    ];

    protected $casts = [
        'transaction_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'is_opening' => 'boolean',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }
}