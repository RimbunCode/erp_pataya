<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Services\Core\CustomChartSource\CustomChartSourceRegistry;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class NumberCardRequest extends BaseFormRequest {
    use ValidatesWidgetSource;

    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        parent::prepareForValidation();
        $this->dropNullFlags(['show_full_number', 'show_percentage_stats', 'is_shared_all']);

        OwnImageGuard::assert('description', $this->input('description.html'), $this->input('description.json'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'label'                         => ['required', 'string', 'max:100'],
            'icon'                          => ['nullable', 'string', 'max:255'],
            'description'                   => ['nullable', 'array'],
            'description.html'              => ['nullable', 'string'],
            'description.json'              => ['nullable', 'array'],
            'source_type'                   => ['required', 'string', 'in:document_type,custom'],
            'function'                      => ['nullable', 'string', 'in:count,sum,average,minimum,maximum'],
            'aggregate_function_based_on'   => ['nullable', 'string', 'max:255'],
            'model.id'                      => ['required_if:source_type,document_type', new ExistsExcludingTrashed('permissions')],
            'model.model'                   => ['required_if:source_type,document_type', 'string'],
            'filters'                       => ['nullable', 'array'],
            'currency'                      => ['nullable', 'string', 'max:10'],
            'color'                         => ['nullable', 'string', 'max:32'],
            'background_color'              => ['nullable', 'string', 'max:32'],
            'show_full_number'              => ['nullable', 'boolean'],
            'show_percentage_stats'         => ['nullable', 'boolean'],
            'stats_time_interval'           => ['required_if:show_percentage_stats,true', 'nullable', 'string', 'in:daily,weekly,monthly,yearly'],
            'method'                        => ['nullable', 'string', 'max:100'],
            'is_shared_all'                 => ['nullable', 'boolean'],
            'assignables'                   => ['nullable', 'array'],
            'assignables.*.assignable'      => ['required_with:assignables', 'array'],
            'assignables.*.assignable.type' => ['required_with:assignables', 'string', 'in:role,user'],
            'assignables.*.assignable.id'   => ['required_with:assignables', 'string', new NotInactiveUser($this->route('numberCard')?->assignables()->pluck('assignable_id')->all() ?? [])],
        ];
    }

    /**
     * Requirement 1.2: function!=count wajib aggregate_function_based_on.
     * Requirement 7.2: method (source=custom) wajib terdaftar registry.
     */
    public function attributes(): array {
        return [
            'function'                    => __('settings/number_card.columns.function'),
            'aggregate_function_based_on' => __('settings/number_card.columns.aggregate_function_based_on'),
        ];
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator) {
            if ($this->input('source_type') === 'document_type'
                && $this->input('function') !== 'count'
                && ! $this->filled('aggregate_function_based_on')) {
                if (! $this->filled('function')) {
                    $validator->errors()->add('function', __('validation.required', ['attribute' => __('settings/number_card.columns.function')]));
                } else {
                    $validator->errors()->add('aggregate_function_based_on', __('validation.required', ['attribute' => __('settings/number_card.columns.aggregate_function_based_on')]));
                }
            }

            if ($this->input('source_type') === 'document_type') {
                $class = $this->validateSourceModel($validator);
                if ($class !== null && $this->input('function') !== 'count') {
                    $this->validateSourceColumn($validator, $class, 'aggregate_function_based_on');
                }
            }

            if ($this->input('source_type') === 'custom') {
                $method = $this->input('method');
                if (! $method || ! app(CustomChartSourceRegistry::class)->isRegistered($method)) {
                    $validator->errors()->add('method', 'Custom source tidak terdaftar.');
                }
            }
        });
    }
}
