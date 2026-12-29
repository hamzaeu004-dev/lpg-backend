<?php

namespace App\Http\Requests\GasSale;

use App\Models\Customer;
use App\Models\CustomerTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGasSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('status', true)],
            // Optional: empty = unregistered walk-in, set = registered customer (ledger allowed)
            'customer_id' => ['nullable', Customer::inBranchRule($this->input('branch_id'), true)],

            // Or register the walk-in right here (name + phone) so the sale can go to their ledger
            'new_customer' => 'nullable|array|prohibits:customer_id',
            'new_customer.name' => 'required_with:new_customer|string|max:255',
            'new_customer.phone' => 'required_with:new_customer|string|max:20|unique:customers,phone',
            'new_customer.type' => ['nullable', Rule::in(Customer::TYPES)],
            'new_customer.address' => 'nullable|string',
            'new_customer.opening_balance' => 'nullable|numeric|min:0|max:99999999', // old dues from before
            'sale_date' => 'required|date',
            'quantity_kg' => 'required|numeric|min:0',   // e.g. 0.5, 1, 5 (0 = only products on this bill)
            // price per kg; can be 0 only on a products-only bill (0 kg)
            'rate' => 'required|numeric|min:'.((float) $this->input('quantity_kg', 1) > 0 ? '0.01' : '0'),          // price per kg
            'description' => 'nullable|string',

            // Products sold on the same bill (optional). If sent, they replace the old products ([] removes all).
            // Optional service / repair charges on the same bill
            'discount' => 'nullable|numeric|min:0',   // rupees off the bill, not a percentage
            'service_charges' => 'nullable|numeric|min:0',
            'service_note' => 'nullable|string|max:255',
            'products' => 'sometimes|array',
            'products.*.product_id' => 'required|distinct|exists:products,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.rate' => 'required|numeric|min:0',

            // Walk-in always pays in full (paid_amount is ignored). Customer may pay part or nothing.
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => [
                'nullable',
                Rule::requiredIf(fn () => (! $this->input('customer_id') && ! $this->input('new_customer'))
                    || (float) $this->input('paid_amount', 0) > 0),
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
            'new_customer.prohibits' => 'Send either customer_id or new_customer, not both.',
            'new_customer.phone.unique' => 'This phone number is already registered (maybe in another branch). Select that customer instead.',
        ];
    }
}
