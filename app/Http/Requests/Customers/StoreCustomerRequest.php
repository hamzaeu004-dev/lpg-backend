<?php

namespace App\Http\Requests\Customers;

use App\Models\Customer;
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
            'name' => 'required|string|max:255',
            'type' => ['required', Rule::in(Customer::TYPES)],   // domestic or commercial
            'phone' => 'required|string|max:20|unique:customers,phone',   // one ledger per phone number
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'notes' => 'nullable|string|max:1000',
            'cylinder_ownership' => ['sometimes', Rule::in(Customer::OWNERSHIP)],   // not sent = own
            'issued_cylinders' => 'sometimes|integer|min:0',
            'security_deposit' => 'sometimes|numeric|min:0',
            'status' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.unique' => 'This phone number is already registered to another customer.',
        ];
    }
}
