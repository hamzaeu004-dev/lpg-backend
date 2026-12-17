<?php

namespace App\Models;
use App\Models\Supplier;
use App\Models\CylinderSize;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class Purchase extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch;

    // refill = empty cylinders refilled at the plant, new_cylinder = new cylinders bought
    public const TYPE_REFILL = 'refill';
    public const TYPE_NEW_CYLINDER = 'new_cylinder';

    // completed = price set and in the supplier ledger; pending_price = stock added, price not set yet
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PENDING_PRICE = 'pending_price';

    // Gas purchase price: one rate per kg, or a rate per cylinder for each row
    public const RATE_PER_KG = 'per_kg';
    public const RATE_PER_CYLINDER = 'per_cylinder';

    protected $fillable = [
    'purchase_type',
    'supplier_id',
    'branch_id',
    'invoice_number',
    'purchase_date',
    'rate_per_kg',
    'rate_type',
    'total_kg',
    'total_amount',
    'description',
    'status',
];

/**
 * Next invoice number of a branch, e.g. NB-PL0001 (gas refill) or NB-NC0001 (new cylinders).
 * Pass $lock = true inside the saving transaction, so two purchases saved at once get different numbers.
 */
public static function nextInvoiceNumber(int $branchId, string $type, bool $lock = false): string
{
    $branch = Branch::whereKey($branchId)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    $prefix = strtoupper($branch->code).'-'.($type === self::TYPE_NEW_CYLINDER ? 'NC' : 'PL');

    // Highest number used so far (numbers typed by hand in another style are skipped)
    $last = static::withoutGlobalScope('user_branch')
        ->where('invoice_number', 'like', $prefix.'%')
        ->pluck('invoice_number')
        ->map(fn ($number) => preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/', $number, $m) ? (int) $m[1] : 0)
        ->max();

    return $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
}

public function supplier()
{
    return $this->belongsTo(Supplier::class);
}

public function branch()
{
    return $this->belongsTo(Branch::class);
}

public function items()
{
    return $this->hasMany(PurchaseItem::class);
}

public function transactions()
{
    return $this->hasMany(SupplierTransaction::class);
}

/**
 * Payment made at the time of purchase (credit entry linked to this purchase).
 */
public function payment()
{
    return $this->hasOne(SupplierTransaction::class)->where('type', 'credit');
}
}
