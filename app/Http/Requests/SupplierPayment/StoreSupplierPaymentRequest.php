<?php

namespace App\Http\Requests\SupplierPayment;

use App\Models\SupplierTransaction;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => 'required|exists:suppliers,id',
            // Which branch's cash paid it (for the Day Book). Branch users always get their own branch.
            'branch_id' => 'nullable|exists:branches,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'payment_method' => ['required', Rule::in(SupplierTransaction::PAYMENT_METHODS)],
            'reference_no' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',

        ];
    }
}
