<?php

namespace App\Http\Requests\DayBook;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendDayBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Branch users always get their own branch (user.branch middleware)
            'branch_id' => ['required', Rule::exists('branches', 'id')],
            'date' => 'required|date',
            'counted_cash' => 'required|numeric|min:0',
            // counted cash = given to the main branch + kept in the branch (checked in the controller)
            'handed_over' => 'required|numeric|min:0',
            'kept_cash' => 'required|numeric|min:0',
            // Required in the controller when counted cash does not match
            'reason' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'counted_cash.required' => 'Enter the cash you counted in the drawer.',
            'handed_over.required' => 'Enter the cash given to the main branch (0 if none).',
            'kept_cash.required' => 'Enter the cash kept in the branch (0 if none).',
        ];
    }
}
