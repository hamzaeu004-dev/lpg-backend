<?php

namespace App\Http\Requests\Stock;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $activeBranch = Rule::exists('branches', 'id')->where('status', true);

        return [
            // Sending branch (a branch user always sends from their own branch, see UseUserBranch)
            'branch_id' => ['required', 'integer', $activeBranch],
            'to_branch_id' => ['required', 'integer', 'different:branch_id', $activeBranch],
            'cylinder_size_id' => 'required|integer|exists:cylinder_sizes,id',
            'regulator_number' => 'required|integer|in:20,22',
            'condition' => 'required|in:filled,empty',
            'quantity' => 'required|integer|min:1|max:100000',
            'note' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'to_branch_id.different' => 'Choose a different branch to send to.',
        ];
    }
}
