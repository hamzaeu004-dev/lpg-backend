<?php

namespace App\Http\Requests\Assets;

use Illuminate\Foundation\Http\FormRequest;

class SaveAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:100',
            'category' => 'nullable|string|max:50',
            'quantity' => 'required|integer|min:1|max:1000000',
            'unit_value' => 'required|numeric|min:0|max:999999999',
            'purchase_date' => 'nullable|date',
            'note' => 'nullable|string|max:255',
        ];
    }
}
