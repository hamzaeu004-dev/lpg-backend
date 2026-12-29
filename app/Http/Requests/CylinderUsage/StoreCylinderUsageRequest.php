<?php

namespace App\Http\Requests\CylinderUsage;

use App\Models\Stock;
use Illuminate\Foundation\Http\FormRequest;

class StoreCylinderUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => 'required|exists:branches,id',
            'cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'quantity' => 'required|integer|min:1',
            'usage_date' => 'required|date',
            'description' => 'nullable|string|max:255',
        ];
    }
}
