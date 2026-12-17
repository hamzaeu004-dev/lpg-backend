<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * A branch's closed day: cash in / out, counted cash and the manager's approval.
 */
class DayBook extends Model
{
    use BelongsToBranch;

    public const STATUS_SENT = 'sent';
    public const STATUS_REVIEW = 'review';
    public const STATUS_APPROVED = 'approved';

    protected $fillable = [
        'branch_id',
        'book_date',
        'opening_cash',
        'cash_in',
        'cash_out',
        'expected_cash',
        'counted_cash',
        'difference',
        'other_in',
        'other_out',
        'handed_over',
        'kept_cash',
        'received_on',   // main branch day that counts handed_over as Cash in (set on approve)
        'reason',
        'status',
        'sent_by',
        'sent_at',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    protected $casts = [
        'book_date' => 'date:Y-m-d',
        'opening_cash' => 'decimal:2',
        'cash_in' => 'decimal:2',
        'cash_out' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'counted_cash' => 'decimal:2',
        'difference' => 'decimal:2',
        'other_in' => 'decimal:2',
        'other_out' => 'decimal:2',
        'handed_over' => 'decimal:2',
        'kept_cash' => 'decimal:2',
        'received_on' => 'date:Y-m-d',
        'sent_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
