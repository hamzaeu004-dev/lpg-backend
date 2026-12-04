<?php

namespace App\Http\Requests\Product;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Stock in / stock out of a product in a branch.
 * For a user tied to a branch, branch_id is forced to their branch (UseUserBranch middleware).
 */
class StoreProductStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'branch_id' => 'required|exists:branches,id',
            'type' => 'required|in:in,out',
            'quantity' => 'required|integer|min:1',
            'movement_date' => 'required|date|before_or_equal:today',
            'note' => 'nullable|string|max:255',
        ];
    }
}
