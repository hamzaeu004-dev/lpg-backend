<?php

namespace App\Http\Requests\CylinderReturn;

use App\Models\Stock;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;

class StoreCylinderReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['required', Customer::inBranchRule($this->input('branch_id'))],
            'branch_id' => 'required|exists:branches,id',   // branch that receives the empties
            'cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'quantity' => 'required|integer|min:1',
            'return_date' => 'required|date',
            'description' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'customer_id.exists' => 'This customer does not belong to the selected branch.',
        ];
    }
}
