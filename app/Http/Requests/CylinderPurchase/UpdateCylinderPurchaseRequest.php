<?php

namespace App\Http\Requests\CylinderPurchase;

use App\Models\Stock;
use App\Models\SupplierTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * supplier_id, branch_id and invoice_number are not here, so they cannot be changed.
 */
class UpdateCylinderPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'purchase_date' => 'sometimes|required|date',
            'description' => 'nullable|string',

            'items' => 'sometimes|required|array|min:1',
            'items.*.cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.condition' => 'required|in:filled,empty',
            'items.*.quantity' => 'required|integer|min:1',
            // Required for a priced purchase (checked in the controller); a "price pending" one has no prices
            'items.*.cylinder_price' => 'nullable|numeric|min:0',
            'items.*.gas_price' => 'nullable|numeric|min:0',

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
