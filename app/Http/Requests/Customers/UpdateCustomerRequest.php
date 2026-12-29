<?php

namespace App\Http\Requests\Customers;

use App\Models\Customer;
use App\Models\Stock;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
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
            // Admin can move a customer to another branch
            'branch_id' => ['sometimes', 'required', Rule::exists('branches', 'id')],
            'name' => 'sometimes|required|string|max:255',
            'type' => ['sometimes', 'required', Rule::in(Customer::TYPES)],
            'phone' => ['sometimes', 'required', 'string', 'max:20', Rule::unique('customers', 'phone')->ignore($this->route('id'))],
            'email' => 'sometimes|nullable|email|max:255',
            'address' => 'sometimes|nullable|string',
            'notes' => 'sometimes|nullable|string|max:1000',
            'cylinder_ownership' => ['sometimes', 'required', Rule::in(Customer::OWNERSHIP)],
            'own_regulator' => 'sometimes|nullable|integer|in:'.implode(',', Stock::REGULATORS),
            'issued_cylinders' => 'sometimes|integer|min:0',
            'security_deposit' => 'sometimes|numeric|min:0',
            'status' => 'sometimes|boolean',
            // Change the old dues (0 removes them)
            'opening_balance' => 'sometimes|nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.unique' => 'This phone number is already registered to another customer (maybe in another branch).',
        ];
    }
}
