<?php

namespace App\Http\Requests\Vehicle;

use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Udhaar received later for a vehicle's job */
class VehicleReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => 'required|numeric|min:1|max:99999999',
            'payment_date' => 'required|date_format:Y-m-d',
            'branch_id' => 'required|exists:branches,id',
            'payment_method' => ['required', Rule::in(Expense::PAYMENT_METHODS)],
            'note' => 'nullable|string|max:255',
        ];
    }
}
