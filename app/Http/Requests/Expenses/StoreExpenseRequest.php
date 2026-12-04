<?php

namespace App\Http\Requests\Expenses;

use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => 'nullable|exists:branches,id',   // empty = general expense
            'title' => 'required|string|max:255',
            'category' => 'required|string|max:100',       // e.g. Transport & Fuel, Staff Salary
            'amount' => 'required|numeric|min:0.01',
            'expense_date' => 'required|date',
            'payment_method' => ['required', Rule::in(Expense::PAYMENT_METHODS)],
            'reference_no' => 'nullable|string|max:255',
            'description' => 'nullable|string',
        ];
    }
}
