<?php

namespace App\Http\Requests\CustomerPayment;

use App\Models\CustomerTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_id' => 'required|exists:customers,id',
            'branch_id' => 'required|exists:branches,id',   // branch where the money was received
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'payment_method' => ['required', Rule::in(CustomerTransaction::PAYMENT_METHODS)],
            'reference_no' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
        ];
    }
}
