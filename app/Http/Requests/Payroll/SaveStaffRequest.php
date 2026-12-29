<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

class SaveStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:100',
            'phone' => 'nullable|string|max:20',
            'designation' => 'nullable|string|max:50',
            'branch_id' => 'nullable|exists:branches,id',
            'monthly_salary' => 'required|numeric|min:0|max:999999999',
            'joined_on' => 'nullable|date',
            'note' => 'nullable|string|max:255',
            'status' => 'sometimes|boolean',
        ];
    }
}
