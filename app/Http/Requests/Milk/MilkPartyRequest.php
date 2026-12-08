<?php

namespace App\Http\Requests\Milk;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit a milk customer / supplier. The branch is set once, when added.
 */
class MilkPartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isNew = ! $this->route('id');

        return [
            'branch_id' => $isNew ? ['required', Rule::exists('branches', 'id')->where('status', true)] : 'exclude',
            'name' => ($isNew ? '' : 'sometimes|').'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:255',
            'opening_balance' => 'sometimes|numeric|min:0|max:99999999',
            'status' => 'sometimes|boolean',
        ];
    }
}
