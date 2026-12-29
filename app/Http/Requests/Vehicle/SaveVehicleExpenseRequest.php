<?php

namespace App\Http\Requests\Vehicle;

use App\Models\Expense;
use App\Models\VehicleExpense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One expense of a vehicle. The extra fields depend on the kind. */
class SaveVehicleExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(VehicleExpense::KINDS)],
            'amount' => 'required|numeric|min:1|max:99999999',
            // Old expenses have no branch and stay out of the Day Book when edited
            'branch_id' => [$this->isMethod('post') ? 'required' : 'sometimes', 'nullable', 'exists:branches,id'],
            'payment_method' => ['required', Rule::in(Expense::PAYMENT_METHODS)],
            'expense_date' => 'required|date_format:Y-m-d',
            'title' => 'nullable|required_if:kind,repair,document|string|max:100',
            'vendor' => 'nullable|string|max:100',
            'litres' => 'nullable|required_if:kind,fuel|numeric|gt:0|max:99999',
            'meter_reading' => 'nullable|integer|min:0|max:9999999',
            'expires_on' => 'nullable|date_format:Y-m-d',
            'salary_month' => 'nullable|required_if:kind,salary|date_format:Y-m',
            'note' => 'nullable|string|max:255',
            // The trip it was spent on: only a trip of the same vehicle. Left out = not changed.
            'vehicle_income_id' => ['sometimes', 'nullable', 'integer', Rule::exists('vehicle_incomes', 'id')->where('vehicle_id', $this->vehicleId())],
        ];
    }

    private function vehicleId(): ?int
    {
        return $this->route('vehicleId') ?? VehicleExpense::whereKey($this->route('id'))->value('vehicle_id');
    }

    public function messages(): array
    {
        return [
            'branch_id.required' => 'Select the branch whose cash paid this.',
            'title.required_if' => 'Write what was repaired or which document it is.',
            'litres.required_if' => 'Write the litres of the fuel.',
            'salary_month.required_if' => 'Select the month of the salary.',
        ];
    }

    /** Only the fields that belong to the kind are saved */
    public function expenseData(): array
    {
        $data = $this->validated();
        $kind = $data['kind'];

        $keep = [
            'fuel' => ['litres', 'meter_reading', 'vendor'],
            'repair' => ['title', 'vendor'],
            'document' => ['title', 'expires_on'],
            'salary' => ['salary_month'],
            'other' => ['title'],
        ][$kind];

        foreach (['title', 'vendor', 'litres', 'meter_reading', 'expires_on', 'salary_month'] as $field) {
            if (! in_array($field, $keep, true)) {
                $data[$field] = null;
            }
        }

        // A document or the driver salary is not the cost of one trip
        if (in_array($kind, ['document', 'salary'], true) && array_key_exists('vehicle_income_id', $data)) {
            $data['vehicle_income_id'] = null;
        }

        return $data;
    }
}
