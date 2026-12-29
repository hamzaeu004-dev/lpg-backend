<?php

namespace App\Http\Requests\Customers;

use App\Models\Customer;
use App\Models\Stock;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRequest extends FormRequest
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
            // Branch users always get their own branch (UseUserBranch middleware); admin picks one
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('status', true)],
            'name' => 'required|string|max:255',
            'type' => ['required', Rule::in(Customer::TYPES)],   // domestic or commercial
            'phone' => 'required|string|max:20|unique:customers,phone',   // one ledger per phone number
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'notes' => 'nullable|string|max:1000',
            'cylinder_ownership' => ['sometimes', Rule::in(Customer::OWNERSHIP)],   // not sent = own
            'own_regulator' => 'sometimes|nullable|integer|in:'.implode(',', Stock::REGULATORS),
            'issued_cylinders' => 'sometimes|integer|min:0',
            'security_deposit' => 'sometimes|numeric|min:0',
            'status' => 'sometimes|boolean',
            // Old dues from before the software (manual records); 0 / empty = none
            'opening_balance' => 'nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'branch_id.required' => 'Select the branch of this customer.',
            'phone.unique' => 'This phone number is already registered to another customer (maybe in another branch).',
        ];
    }
}
