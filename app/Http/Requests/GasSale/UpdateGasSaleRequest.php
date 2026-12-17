<?php

namespace App\Http\Requests\GasSale;

use App\Models\CustomerTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGasSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // branch_id and customer_id are intentionally not here: they cannot be changed.
        return [
            'sale_date' => 'sometimes|required|date',
            'quantity_kg' => 'sometimes|required|numeric|min:0',   // 0 = only products on this bill
            // price per kg; can be 0 only on a products-only bill (0 kg)
            'rate' => 'sometimes|required|numeric|min:'.((float) $this->input('quantity_kg', 1) > 0 ? '0.01' : '0'),
            'description' => 'nullable|string',

            // Products sold on the same bill (optional). If sent, they replace the old products ([] removes all).
            // Optional service / repair charges on the same bill
            'discount' => 'sometimes|nullable|numeric|min:0',   // rupees off the bill, not a percentage
            'service_charges' => 'sometimes|nullable|numeric|min:0',
            'service_note' => 'sometimes|nullable|string|max:255',
            'products' => 'sometimes|array',
            'products.*.product_id' => 'required|distinct|exists:products,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.rate' => 'required|numeric|min:0',

            // Only used for registered customers (walk-in always pays in full)
            'paid_amount' => 'sometimes|numeric|min:0',
            'payment_method' => [
                'nullable',
                Rule::requiredIf(fn () => $this->has('paid_amount') && (float) $this->input('paid_amount') > 0),
                Rule::in(CustomerTransaction::PAYMENT_METHODS),
            ],
            'reference_no' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'products.*.product_id.distinct' => 'The same product is added twice. Increase the quantity instead.',
        ];
    }
}
