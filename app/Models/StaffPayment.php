<?php

namespace App\Models;

use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

class StaffPayment extends Model
{
    // With a branch the money is in that branch's Day Book; closed days cannot be changed
    use LockedByDayBook;

    protected $dayBookDateColumn = 'payment_date';

    public const ADVANCE = 'advance';

    public const SALARY = 'salary';

    protected $fillable = [
        'staff_id',
        'branch_id',
        'type',
        'salary_month',
        'monthly_salary',
        'amount',
        'advance_deducted',
        'bonus',
        'deduction',
        'payment_date',
        'payment_method',
        'note',
        'created_by',
    ];

    protected $casts = [
        'monthly_salary' => 'decimal:2',
        'amount' => 'decimal:2',
        'advance_deducted' => 'decimal:2',
        'bonus' => 'decimal:2',
        'deduction' => 'decimal:2',
        'payment_date' => 'date:Y-m-d',
    ];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Salary rows of a date range as an expense: the money paid plus the advance cut from it.
     * (An advance alone is not an expense yet, the staff still owes it.)
     */
    public static function expenseBetween(string $from, string $to, $branchId = null)
    {
        return static::query()
            ->where('type', self::SALARY)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('payment_date', [$from, $to]);
    }
}
