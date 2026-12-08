<?php

namespace App\Http\Requests\DayBook;

use Illuminate\Foundation\Http\FormRequest;

class ReviewDayBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'review_note' => 'required|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'review_note.required' => 'Write what the branch has to check or fix.',
        ];
    }
}
