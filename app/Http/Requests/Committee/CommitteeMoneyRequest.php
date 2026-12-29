<?php

namespace App\Http\Requests\Committee;

use App\Models\CommitteePayment;
use App\Services\CommitteeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Installment received from a member, or committee money given to a member */
class CommitteeMoneyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CommitteeService::today()->toDateString()],
            'payment_method' => ['required', Rule::in(CommitteePayment::PAYMENT_METHODS)],
            'note' => 'nullable|string|max:255',
            // Collect only: the member pays many installments (or the whole committee) at once
            'advance' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'date.before_or_equal' => 'The date cannot be in the future.',
        ];
    }
}
