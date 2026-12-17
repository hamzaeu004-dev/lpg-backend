<?php

namespace App\Http\Requests\CashEntry;

use App\Models\CashEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Add and edit send the full form, so both use these rules */
class SaveCashEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // "  Ali   Khan " and "Ali Khan" must be the same person
        $this->merge(['person_name' => trim(preg_replace('/\s+/', ' ', (string) $this->input('person_name'))) ?: null]);
    }

    public function rules(): array
    {
        $transfer = CashEntry::KIND_TRANSFER;

        return [
            'kind' => 'required|in:in,out,transfer',
            'branch_id' => 'required|exists:branches,id',   // transfer: the branch that gives
            'to_branch_id' => ["required_if:kind,$transfer", "exclude_unless:kind,$transfer", 'exists:branches,id', 'different:branch_id'],
            'party' => ["required_unless:kind,$transfer", "exclude_if:kind,$transfer", Rule::in([CashEntry::PARTY_PERSON, CashEntry::PARTY_HOME, CashEntry::PARTY_BANK])],
            'person_name' => ["exclude_if:kind,$transfer", 'exclude_unless:party,person', 'required', 'string', 'max:100'],
            'amount' => 'required|numeric|min:0.01|max:9999999999',
            'entry_date' => 'required|date',
            'note' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'branch_id.required' => 'Select a branch.',
            'to_branch_id.required_if' => 'Select the branch that gets the cash.',
            'to_branch_id.different' => 'Select two different branches.',
            'person_name.required' => 'Write the name of the person.',
        ];
    }

    /** Validated data with the fields that do not belong to this kind emptied (matters on edit) */
    public function entryData(): array
    {
        return $this->validated() + ['to_branch_id' => null, 'party' => null, 'person_name' => null, 'note' => null];
    }
}
