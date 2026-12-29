<?php

namespace App\Http\Requests\Stock;

use App\Models\Stock;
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
            'note' => 'nullable|string|max:255',

            // Each item = cylinders of one weight + regulator, filled or empty
            'items' => 'required|array|min:1|max:100',
            'items.*.cylinder_size_id' => 'required|integer|exists:cylinder_sizes,id',
            'items.*.regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'items.*.condition' => 'required|in:filled,empty',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
        ];
    }

    public function messages(): array
    {
        return [
            'to_branch_id.different' => 'Choose a different branch to send to.',
        ];
    }
}
