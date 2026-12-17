<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cash In / Out that is not a sale, payment or expense.
 * - in / out: cash from / to a person, home or the bank, in branch_id's drawer
 * - transfer: out of branch_id's drawer and into to_branch_id's drawer (one row for both)
 */
class CashEntry extends Model
{
    use BelongsToBranch, LockedByDayBook;

    // Closed (sent / approved) day book days cannot be changed
    protected $dayBookDateColumn = 'entry_date';

    public const KIND_IN = 'in';
    public const KIND_OUT = 'out';
    public const KIND_TRANSFER = 'transfer';

    public const PARTY_PERSON = 'person';
    public const PARTY_HOME = 'home';
    public const PARTY_BANK = 'bank';

    protected $fillable = [
        'branch_id',
        'to_branch_id',
        'kind',
        'party',
        'person_name',
        'amount',
        'entry_date',
        'note',
        'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // LockedByDayBook checks branch_id; a transfer also changes the receiving branch's day
        static::saving(function (CashEntry $entry) {
            if ($entry->exists) {
                $entry->ensureDayOpen($entry->getOriginal('to_branch_id'), $entry->getOriginal('entry_date'), true);
            }
            $entry->ensureDayOpen($entry->to_branch_id, $entry->entry_date, false);
        });

        static::deleting(function (CashEntry $entry) {
            $entry->ensureDayOpen($entry->getOriginal('to_branch_id'), $entry->getOriginal('entry_date'), true);
        });
    }

    /** Entries that touch this branch's drawer, as giver or receiver (null = all branches) */
    public function scopeTouchingBranch(Builder $query, ?int $branchId): Builder
    {
        return $query->withoutGlobalScope('user_branch')
            ->when($branchId, fn ($q) => $q->where(
                fn ($q) => $q->where('branch_id', $branchId)->orWhere('to_branch_id', $branchId)
            ));
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function toBranch()
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
