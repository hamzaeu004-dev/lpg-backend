<?php

namespace App\Http\Requests\CylinderPurchase;

use App\Models\Stock;
use App\Models\SupplierTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCylinderPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'supplier_id' => 'required|exists:suppliers,id',   // plant or any cylinder vendor
            'branch_id' => 'required|exists:branches,id',      // branch that received the cylinders
            'invoice_number' => 'nullable|string|max:255|unique:purchases,invoice_number', // empty = next number
            'purchase_date' => 'required|date',
            'description' => 'nullable|string',

            // Each item = new cylinders of one size + regulator, filled or empty
            'items' => 'required|array|min:1',
            'items.*.cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.condition' => 'required|in:filled,empty',
            'items.*.quantity' => 'required|integer|min:1',
            // Price of one cylinder body (or the full combined price if the supplier gives one price)
            // Empty, or sent by someone without the "Set price" permission = saved as "price pending"
            'items.*.cylinder_price' => 'nullable|numeric|min:0',
            // Price of the gas in one cylinder, only for filled cylinders when billed separately
            'items.*.gas_price' => 'nullable|numeric|min:0',

            // Optional payment at the time of purchase
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => [
                'nullable',
                Rule::requiredIf(fn () => (float) $this->input('paid_amount', 0) > 0),
                Rule::in(SupplierTransaction::PAYMENT_METHODS),
            ],
            'reference_no' => 'nullable|string|max:255',
        ];
    }
}
