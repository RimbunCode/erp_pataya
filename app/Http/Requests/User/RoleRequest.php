<?php

namespace App\Http\Requests\User;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class RoleRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'name'                  => ['required', 'string', 'min:3', 'max:255', Rule::unique('roles', 'name')->ignore($this->route('role'))->withoutTrashed()],
            'description'           => ['nullable', 'string'],
            'is_disabled'           => ['nullable', 'boolean'],
            'rules'                 => ['nullable', 'array'],
            'rules.*.id'            => ['required', 'string'],
            'rules.*.permission_id' => ['required', 'string', new ExistsExcludingTrashed('permissions')],
            'rules.*.level'         => ['required', 'integer', 'between:0,255'],
            'rules.*.only_creator'  => ['required', 'boolean'],
            'rules.*.permissions'   => ['required', 'array'],
        ];
    }
}
