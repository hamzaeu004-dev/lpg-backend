<?php

namespace App\Http\Requests\Vehicle;

use App\Models\Vehicle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** New vehicle or changes to one */
class SaveVehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:100',
            'plate_number' => ['required', 'string', 'max:30', Rule::unique('vehicles', 'plate_number')->ignore($this->route('id'))],
            'type' => ['required', Rule::in(Vehicle::TYPES)],
            'driver_name' => 'nullable|string|max:100',
            'driver_phone' => 'nullable|string|max:30',
            'purchase_price' => 'nullable|numeric|min:0|max:999999999',
            'purchase_date' => 'nullable|date_format:Y-m-d',
            'note' => 'nullable|string|max:255',
            'status' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'plate_number.unique' => 'A vehicle with this number is already saved.',
        ];
    }

    public function vehicleData(): array
    {
        $data = $this->validated();
        $data['plate_number'] = strtoupper(trim($data['plate_number']));
        $data['purchase_price'] = $data['purchase_price'] ?? 0;

        return $data;
    }
}
