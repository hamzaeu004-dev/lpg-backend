<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    // Branch users only see their own branch rows
    use BelongsToBranch, LockedByDayBook;

    // Closed (sent / approved) day book days cannot be changed
    protected $dayBookDateColumn = 'expense_date';

    // Same payment methods as customer / supplier payments
    public const PAYMENT_METHODS = ['cash', 'bank_transfer', 'cheque', 'jazzcash', 'easypaisa'];

    protected $fillable = [
        'branch_id',      // null = general expense (not for one branch)
        'title',
        'category',
        'amount',
        'expense_date',
        'payment_method',
        'reference_no',
        'description',
        'status',
    ];

    protected $casts = [
        'expense_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'status' => 'boolean',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
