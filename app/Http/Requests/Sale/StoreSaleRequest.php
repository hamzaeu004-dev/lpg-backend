<?php

namespace App\Http\Requests\Sale;

use App\Models\Stock;
use App\Models\CustomerTransaction;
use App\Models\SaleItem;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Only active branches and customers can be used for new sales
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('status', true)],
            'customer_id' => ['required', Customer::inBranchRule($this->input('branch_id'), true)],
            'sale_date' => 'required|date',
            'description' => 'nullable|string',

            'items' => 'required|array|min:1',
            'items.*.cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.sale_for' => 'required|in:home,shop',   // this cylinder is for the customer's home or shop
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.rate_type' => ['required', Rule::in(SaleItem::RATE_TYPES)],
            'items.*.rate' => 'required|numeric|min:0.01',
            // Empties received cannot be more than filled cylinders given in the same line
            'items.*.empty_returned' => 'required|integer|min:0|lte:items.*.quantity',
            // Record only: the cylinder the customer gave (empty = same size and regulator as sold)
            'items.*.empty_cylinder_size_id' => 'nullable|exists:cylinder_sizes,id',
            'items.*.empty_regulator_number' => 'nullable|integer|in:'.implode(',', Stock::REGULATORS),

            // Products sold on the same bill (optional). If sent, they replace the old products ([] removes all).
            // Optional service / repair charges on the same bill
            'discount' => 'nullable|numeric|min:0',   // rupees off the bill, not a percentage
            'service_charges' => 'nullable|numeric|min:0',
            'service_note' => 'nullable|string|max:255',
            'products' => 'sometimes|array',
            'products.*.product_id' => 'required|distinct|exists:products,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.rate' => 'required|numeric|min:0',

            // Optional payment at the time of sale (the rest goes to the customer's ledger)
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => [
                'nullable',
                Rule::requiredIf(fn () => (float) $this->input('paid_amount', 0) > 0),
                Rule::in(CustomerTransaction::PAYMENT_METHODS),
            ],
            'reference_no' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'products.*.product_id.distinct' => 'The same product is added twice. Increase the quantity instead.',
            'branch_id.exists' => 'The selected branch does not exist or is inactive.',
            'customer_id.exists' => 'This customer does not belong to the selected branch or is inactive.',
            'items.*.empty_returned.lte' => 'Empty cylinders returned cannot be more than the quantity sold.',
        ];
    }
}
