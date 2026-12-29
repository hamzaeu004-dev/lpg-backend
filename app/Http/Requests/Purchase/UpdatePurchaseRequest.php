<?php

namespace App\Http\Requests\Purchase;

use App\Models\Stock;
use App\Models\SupplierTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // invoice_number and supplier_id are intentionally not here:
        // they cannot be changed, so validated() will always drop them.
        return [
            'purchase_date' => 'sometimes|required|date',
            'rate_per_kg' => 'nullable|numeric|min:0.01',
            // per_kg: rate_per_kg for all rows; per_cylinder: items.*.rate_per_cylinder for each row
            'rate_type' => 'nullable|in:per_kg,per_cylinder',
            'description' => 'nullable|string',

            // Items are optional, but if sent, every item must be complete
            'items' => 'sometimes|required|array|min:1',
            'items.*.cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.rate_per_cylinder' => 'nullable|numeric|min:0.01',

            // Send paid_amount to change the payment made at purchase time (0 removes it)
            'paid_amount' => 'sometimes|numeric|min:0',
            'payment_method' => [
                'nullable',
                Rule::requiredIf(fn () => $this->has('paid_amount') && (float) $this->input('paid_amount') > 0),
                Rule::in(SupplierTransaction::PAYMENT_METHODS),
            ],
            'reference_no' => 'nullable|string|max:255',
        ];
    }
}