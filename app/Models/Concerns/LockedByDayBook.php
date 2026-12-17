<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\DayBook;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Money records of a day whose Day Book is sent or approved cannot be added, changed or deleted.
 * When the manager sends the day book back for review, the day opens again.
 *
 * The model sets protected $dayBookDateColumn (e.g. 'sale_date') and may override
 * countsInDayBook() to skip rows that are not money (e.g. a bill row or an opening balance).
 */
trait LockedByDayBook
{
    public static function bootLockedByDayBook(): void
    {
        static::saving(function ($model) {
            // The old branch/day (when edited) and the new one must both be open
            if ($model->exists) {
                $model->ensureDayOpen($model->getOriginal('branch_id'), $model->getOriginal($model->dayBookDateColumn), true);
            }
            $model->ensureDayOpen($model->branch_id, $model->{$model->dayBookDateColumn}, false);
        });

        static::deleting(function ($model) {
            $model->ensureDayOpen($model->getOriginal('branch_id'), $model->getOriginal($model->dayBookDateColumn), true);
        });
    }

    /** Rows that are not cash movement (e.g. a bill / debit row) can say false here */
    public function countsInDayBook(bool $original = false): bool
    {
        return true;
    }

    protected function ensureDayOpen($branchId, $date, bool $original): void
    {
        if (! $branchId || ! $date || ! $this->countsInDayBook($original)) {
            return;
        }

        $day = Carbon::parse($date)->toDateString();

        $closed = DayBook::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->whereDate('book_date', $day)
            ->whereIn('status', [DayBook::STATUS_SENT, DayBook::STATUS_APPROVED])
            ->exists();

        if ($closed) {
            throw ValidationException::withMessages([
                'day_book' => 'The Day Book of '.Carbon::parse($day)->format('d M Y').' is closed for '.(Branch::whereKey($branchId)->value('name') ?? 'this branch').'. '
                    .'Entries of that day cannot be added, changed or deleted unless the manager sends it back for review.',
            ]);
        }
    }
}
