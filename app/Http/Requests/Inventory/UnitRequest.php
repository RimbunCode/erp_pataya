<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class UnitRequest extends BaseFormRequest {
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
            'group' => ['required', 'string', 'min:2', 'max:255'],
            'code'  => [
                'required',
                'string',
                'min:2',
                'max:20',
                'regex:/^[\w\-\.]*$/',
                Rule::unique('units')->whereNull('deleted_at')->ignore($this->route('unit')),
            ],
            'name'              => ['required', 'string', 'min:2', 'max:255'],
            'customable'        => ['nullable', 'boolean'],
            'conversion_factor' => [
                $this->customable == true ? 'nullable' : 'required',
                'numeric',
                'gt:0',
                InputBounds::QUANTITY,
            ],
        ];
    }
}
