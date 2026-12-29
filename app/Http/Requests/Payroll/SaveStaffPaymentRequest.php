<?php

namespace App\Http\Requests\Payroll;

use App\Models\StaffPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveStaffPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $salary = $this->input('type') === StaffPayment::SALARY;

        return [
            'type' => ['required', Rule::in([StaffPayment::ADVANCE, StaffPayment::SALARY])],
            // A salary can be 0 cash when the whole of it goes against the advance
            'amount' => ['required', 'numeric', $salary ? 'min:0' : 'gt:0', 'max:999999999'],
            'salary_month' => 'nullable|required_if:type,salary|date_format:Y-m',
            'advance_deducted' => 'nullable|numeric|min:0|max:999999999',
            'bonus' => 'nullable|numeric|min:0|max:999999999',
            'deduction' => 'nullable|numeric|min:0|max:999999999',
            'branch_id' => 'nullable|exists:branches,id',
            'payment_method' => 'required|string|max:30',
            'payment_date' => 'required|date|before_or_equal:today',
            'note' => 'nullable|string|max:255',
        ];
    }
}
