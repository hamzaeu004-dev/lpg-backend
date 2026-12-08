<?php

namespace App\Http\Requests\Milk;

use App\Models\MilkEntry;
use App\Models\MilkPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit a milk purchase, sale or waste (kind comes from the route).
 * On edit the branch and the customer / supplier stay the same.
 */
class MilkEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $kind = $this->route('kind');
        $isNew = ! $this->route('id');
        $money = $kind !== 'waste';

        return [
            'branch_id' => $isNew ? ['required', Rule::exists('branches', 'id')->where('status', true)] : 'exclude',
            // A purchase needs the supplier; a sale without a customer is a walk-in (paid in full)
            'milk_party_id' => $isNew && $money ? [
                $kind === 'purchase' ? 'required' : 'nullable',
                Rule::exists('milk_parties', 'id')
                    ->where('type', $kind === 'purchase' ? 'supplier' : 'customer')
                    ->where('branch_id', $this->input('branch_id') ?: 0)
                    ->where('status', true),
            ] : 'exclude',
            'milk_type' => ['required', Rule::in(MilkEntry::TYPES)],
            'shift' => ['nullable', Rule::in(MilkEntry::SHIFTS)],
            'entry_date' => 'required|date',
            'quantity_kg' => 'required|numeric|min:0.001|max:99999',
            'rate' => $money ? 'required|numeric|min:0.01|max:99999' : 'exclude',
            'paid_amount' => $money ? 'nullable|numeric|min:0' : 'exclude',
            'payment_method' => $money ? ['nullable', Rule::in(MilkPayment::PAYMENT_METHODS)] : 'exclude',
            'note' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'milk_party_id.required' => 'Select the milk supplier.',
            'milk_party_id.exists' => 'This name does not belong to the selected branch or is inactive.',
        ];
    }
}
