<?php

namespace App\Http\Requests\Sale;

use App\Models\Stock;
use App\Models\CustomerTransaction;
use App\Models\SaleItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // branch_id and customer_id are intentionally not here: they cannot be changed.
        // Wrong branch or customer => delete the sale and create it again.
        return [
            'sale_date' => 'sometimes|required|date',
            'description' => 'nullable|string',

            // Items are optional, but if sent, they replace all old items and every item must be complete
            'items' => 'sometimes|required|array|min:1',
            'items.*.cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.sale_for' => 'required|in:home,shop',   // this cylinder is for the customer's home or shop
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.rate_type' => ['required', Rule::in(SaleItem::RATE_TYPES)],
            'items.*.rate' => 'required|numeric|min:0.01',
            'items.*.empty_returned' => 'required|integer|min:0|lte:items.*.quantity',
            // Record only: the cylinder the customer gave (empty = same size and regulator as sold)
            'items.*.empty_cylinder_size_id' => 'nullable|exists:cylinder_sizes,id',
            'items.*.empty_regulator_number' => 'nullable|integer|in:'.implode(',', Stock::REGULATORS),

            // Products sold on the same bill (optional). If sent, they replace the old products ([] removes all).
            // Optional service / repair charges on the same bill
            'discount' => 'sometimes|nullable|numeric|min:0',   // rupees off the bill, not a percentage
            'service_charges' => 'sometimes|nullable|numeric|min:0',
            'service_note' => 'sometimes|nullable|string|max:255',
            'products' => 'sometimes|array',
            'products.*.product_id' => 'required|distinct|exists:products,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.rate' => 'required|numeric|min:0',

            // Send paid_amount to change the payment received at sale time (0 removes it)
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
            'items.*.empty_returned.lte' => 'Empty cylinders returned cannot be more than the quantity sold.',
        ];
    }
}
