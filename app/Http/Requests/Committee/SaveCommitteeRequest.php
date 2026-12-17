<?php

namespace App\Http\Requests\Committee;

use Illuminate\Foundation\Http\FormRequest;

/** New committee or changes to one, always with the full list of members */
class SaveCommitteeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $members = is_array($this->input('members')) ? count($this->input('members')) : 0;

        return [
            'name' => 'required|string|max:100',
            'installment_amount' => 'required|numeric|min:1|max:99999999',
            // Daily committee: days from one parchi to the next. Empty = monthly
            'round_days' => 'nullable|integer|between:1,365',
            'start_date' => 'required|date_format:Y-m-d',
            'note' => 'nullable|string|max:255',

            'members' => 'required|array|min:2|max:100',
            'members.*.id' => 'nullable|integer|distinct', // empty = new member
            'members.*.name' => 'required|string|max:100',
            'members.*.phone' => 'nullable|string|max:30',
            // As many turns as members, each one used once
            'members.*.turn' => "required|integer|distinct|between:1,{$members}",
        ];
    }

    public function messages(): array
    {
        return [
            'round_days.between' => 'The parchi days must be between 1 and 365.',
            'members.min' => 'A committee needs at least 2 members.',
            'members.*.name.required' => 'Write the name of every member.',
            'members.*.turn.distinct' => 'Two members have the same turn.',
            'members.*.turn.between' => 'A turn must be between 1 and the number of members.',
        ];
    }

    /** Columns of the committees table */
    public function committeeData(): array
    {
        $data = $this->validated();

        return [
            'name' => $data['name'],
            'installment_amount' => $data['installment_amount'],
            'round_days' => $data['round_days'] ?? null,
            // A monthly committee always starts on the first day of the month
            'start_date' => empty($data['round_days']) ? substr($data['start_date'], 0, 8).'01' : $data['start_date'],
            'note' => $data['note'] ?? null,
        ];
    }
}
