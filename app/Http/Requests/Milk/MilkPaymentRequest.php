<?php

namespace App\Http\Requests\Milk;

use App\Models\MilkPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MilkPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'payment_method' => ['required', Rule::in(MilkPayment::PAYMENT_METHODS)],
            'reference_no' => 'nullable|string|max:255',
        ];
    }
}
