<?php

namespace App\Http\Requests\Purchase;

use App\Models\Stock;
use App\Models\SupplierTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'supplier_id' => 'required|exists:suppliers,id',
            'branch_id' => 'required|exists:branches,id',   // branch that received the gas
            'invoice_number' => 'nullable|string|max:255|unique:purchases,invoice_number', // empty = next number
            'purchase_date' => 'required|date',
            // Empty, or sent by someone without the "Set price" permission = saved as "price pending"
            'rate_per_kg' => 'nullable|numeric|min:0.01',
            // per_kg: rate_per_kg for all rows; per_cylinder: items.*.rate_per_cylinder for each row
            'rate_type' => 'nullable|in:per_kg,per_cylinder',
            'description' => 'nullable|string',

            // Each item = how many empty cylinders of a size + regulator were refilled.
            // Weight, kg and price are calculated on the server.
            'items' => 'required|array|min:1',
            'items.*.cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.rate_per_cylinder' => 'nullable|numeric|min:0.01',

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