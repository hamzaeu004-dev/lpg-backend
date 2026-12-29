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
        return [
            'name' => 'required|string|max:100',
            'installment_amount' => 'required|numeric|min:1|max:99999999', // usual amount of a member
            // Daily committee: days from one committee to the next. Empty = monthly
            'round_days' => 'nullable|integer|between:1,365',
            'total_rounds' => 'required|integer|between:1,600',
            'start_date' => 'required|date_format:Y-m-d',
            'note' => 'nullable|string|max:255',

            'members' => 'required|array|min:1|max:200',
            'members.*.id' => 'nullable|integer|distinct', // empty = new member
            'members.*.name' => 'required|string|max:100',
            'members.*.phone' => 'nullable|string|max:30',
            'members.*.installment_amount' => 'required|numeric|min:1|max:99999999',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ((int) $this->input('round_days') * (int) $this->input('total_rounds') > 3660) {
                $validator->errors()->add('total_rounds', 'The committee cannot be longer than 10 years.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'round_days.between' => 'The committee days must be between 1 and 365.',
            'total_rounds.required' => 'Write how many times the committee comes out.',
            'members.min' => 'Add at least one member.',
            'members.*.name.required' => 'Write the name of every member.',
            'members.*.installment_amount.required' => 'Write the installment of every member.',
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
            'total_rounds' => $data['total_rounds'],
            // A monthly committee always starts on the first day of the month
            'start_date' => empty($data['round_days']) ? substr($data['start_date'], 0, 8).'01' : $data['start_date'],
            'note' => $data['note'] ?? null,
        ];
    }
}
