<?php

namespace App\Services;

use App\Models\Staff;
use App\Models\StaffPayment;
use Illuminate\Support\Collection;

class PayrollService
{
    /**
     * One staff member's salary of one month, from the salary payments of that month.
     * The rate saved with the payment is kept, so a later raise does not change old months.
     */
    public function month(Staff $staff, Collection $payments): array
    {
        $rate = (float) ($payments->sortBy('id')->last()?->monthly_salary ?? $staff->monthly_salary);
        $bonus = (float) $payments->sum('bonus');
        $deduction = (float) $payments->sum('deduction');
        $paid = (float) $payments->sum('amount');
        $advance = (float) $payments->sum('advance_deducted');
        $payable = round($rate + $bonus - $deduction, 2);

        return [
            'salary' => round($rate, 2),
            'bonus' => round($bonus, 2),
            'deduction' => round($deduction, 2),
            'payable' => $payable,
            'paid' => round($paid, 2),
            'advance_deducted' => round($advance, 2),
            'remaining' => round(max(0, $payable - $paid - $advance), 2),
        ];
    }

    /** Salary payments of one month of this staff member */
    public function monthPayments(Staff $staff, string $month): Collection
    {
        return $staff->payments()->where('type', StaffPayment::SALARY)->where('salary_month', $month)->get();
    }
}
