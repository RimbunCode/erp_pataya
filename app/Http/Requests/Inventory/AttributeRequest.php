<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AttributeRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    private const int MAX_NUMERIC_VALUES = 1000;

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            if (! $this->is_numeric || $validator->errors()->isNotEmpty()) {
                return;
            }

            $span = abs((float) $this->input('to_range') - (float) $this->input('from_range'));
            $step = (float) $this->input('increment');
            // `range()` melempar galat bila langkah melebihi rentang.
            if ($span > 0 && $step > $span) {
                $validator->errors()->add('increment', __('validation.max.numeric', ['attribute' => 'increment', 'max' => $span]));
            } elseif ($span / $step >= self::MAX_NUMERIC_VALUES) {
                $validator->errors()->add('increment', __('validation.max.array', ['attribute' => 'values', 'max' => self::MAX_NUMERIC_VALUES]));
            }
        });
    }

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_numeric']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        $values = $this->is_numeric ? [
            'from_range' => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'to_range'   => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'increment'  => ['required', 'numeric', 'gt:0', 'between:-1000000000,1000000000'],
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
                Rule::unique('attributes')->whereNull('deleted_at')->ignore($this->route('attribute')),
            ],
            'description' => ['nullable', 'string', 'max:16000'],
            'is_numeric'  => ['nullable', 'boolean'],
            ...$values,
        ];
    }
}
