<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class AttributeRequest extends BaseFormRequest {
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
        $values = $this->is_numeric ? [
            'from_range' => ['required', 'numeric'],
            'to_range'   => ['required', 'numeric'],
            'increment'  => ['required', 'numeric', 'gt:0'],
        ] : [
            'values'         => ['required', 'array', 'min:1'],
            'values.*.value' => ['required', 'string', 'min:1', 'max:255', 'distinct'],
        ];

        return [
            'name' => [
                'required',
                'string',
                'min:3',
                'max:255',
                Rule::unique('attributes')->whereNull('deleted_at')->ignore($this->id),
            ],
            'description' => ['nullable', 'string'],
            'is_numeric'  => ['nullable', 'boolean'],
            ...$values,
        ];
    }
}
