<?php

namespace App\Http\Requests\CustomerPayment;

use App\Models\CustomerTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // customer_id is intentionally not here: a payment's customer cannot be changed.
        return [
            'branch_id' => 'sometimes|required|exists:branches,id',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'payment_date' => 'sometimes|required|date',
            'payment_method' => ['sometimes', 'required', Rule::in(CustomerTransaction::PAYMENT_METHODS)],
            'reference_no' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
        ];
    }
}
