<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCylinderSizeRequest extends FormRequest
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
            'weight' => 'required|numeric|min:0.01',
            'empty_value' => 'sometimes|numeric|min:0',    // value of one empty cylinder
            'filled_value' => 'sometimes|numeric|min:0',   // value of one filled cylinder
            'for_parchun' => 'sometimes|boolean',
            'parchun_loss_kg' => 'sometimes|numeric|min:0|max:20',
          
            'status' => 'sometimes|boolean',
        ];
    }
}
