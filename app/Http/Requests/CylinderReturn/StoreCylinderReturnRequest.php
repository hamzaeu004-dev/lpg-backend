<?php

namespace App\Http\Requests\CylinderReturn;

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
            'customer_id' => 'required|exists:customers,id',
            'branch_id' => 'required|exists:branches,id',   // branch that receives the empties
            'cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'regulator_number' => 'required|integer|in:20,22',
            'quantity' => 'required|integer|min:1',
            'return_date' => 'required|date',
            'description' => 'nullable|string|max:255',
        ];
    }
}
