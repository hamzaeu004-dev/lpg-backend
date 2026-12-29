<?php

namespace App\Http\Requests\Vehicle;

use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A trip (job) of a vehicle, with its expenses. A new one can come with the money received at the same time. */
class SaveVehicleIncomeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Money moves when something is received now or a new expense row is added
        $newExpense = collect($this->input('expenses'))->contains(fn ($row) => empty($row['id']));
        $money = (float) $this->input('received') > 0 || $newExpense;

        return [
            'income_date' => 'required|date_format:Y-m-d',
            'party_name' => 'required|string|max:100',
            'party_phone' => 'nullable|string|max:30',
            'title' => 'nullable|string|max:255',
            'total_amount' => 'required|numeric|min:1|max:99999999',
            'note' => 'nullable|string|max:255',
            // Only used for a new job: the rest stays as udhaar
            'received' => 'nullable|numeric|min:0|lte:total_amount',
            'branch_id' => ['nullable', Rule::requiredIf($money), 'exists:branches,id'],
            'payment_method' => ['nullable', Rule::requiredIf($money), Rule::in(Expense::PAYMENT_METHODS)],
            // What was spent on the trip. Left out = the saved expenses are not touched.
            'expenses' => 'sometimes|array|max:20',
            'expenses.*.id' => 'nullable|integer',
            'expenses.*.kind' => 'required|in:fuel,repair,other',
            'expenses.*.amount' => 'required|numeric|min:1|max:99999999',
            'expenses.*.title' => 'nullable|string|max:100',
            'expenses.*.litres' => 'nullable|numeric|gt:0|max:99999',
            'expenses.*.meter_reading' => 'nullable|integer|min:0|max:9999999',
        ];
    }

    public function messages(): array
    {
        return [
            'received.lte' => 'The money received cannot be more than the total.',
            'branch_id.required' => 'Select the branch whose cash gets or pays the money.',
            'expenses.*.amount.required' => 'Write the amount of every expense.',
        ];
    }

    /** Columns of the vehicle_incomes table */
    public function incomeData(): array
    {
        return collect($this->validated())->only(['income_date', 'party_name', 'party_phone', 'title', 'total_amount', 'note'])->all();
    }
}
