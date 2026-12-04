<?php

namespace App\Http\Requests\Role;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('roles', 'name')->ignore($this->route('id'))],
            'description' => 'sometimes|nullable|string|max:255',
            // Full list of permissions the role should have (replaces the old list)
            'permission_ids' => 'sometimes|array',
            'permission_ids.*' => 'integer|distinct|exists:permissions,id',
        ];
    }
}
