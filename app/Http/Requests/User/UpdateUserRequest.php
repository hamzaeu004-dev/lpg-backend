<?php

namespace App\Http\Requests\User;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->route('id'))],
            // Leave empty to keep the old password
            'password' => 'sometimes|nullable|string|min:8|max:100',
            'role_id' => 'sometimes|required|integer|exists:roles,id',
            'branch_id' => 'sometimes|nullable|integer|exists:branches,id',
            'status' => 'sometimes|boolean',
        ];
    }
}
