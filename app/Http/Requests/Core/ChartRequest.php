<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Services\Core\CustomChartSource\CustomChartSourceRegistry;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class ChartRequest extends BaseFormRequest {
    use ValidatesWidgetSource;

    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        parent::prepareForValidation();
        $this->dropNullFlags(['timeseries', 'show_values_over_chart', 'show_full_number', 'is_shared_all']);

        OwnImageGuard::assert('description', $this->input('description.html'), $this->input('description.json'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'chart_name'                    => ['required', 'string', 'max:100'],
            'icon'                          => ['nullable', 'string', 'max:255'],
            'description'                   => ['nullable', 'array'],
            'description.html'              => ['nullable', 'string'],
            'description.json'              => ['nullable', 'array'],
            'chart_source_type'             => ['required', 'string', 'in:count,sum,average,group_by,custom'],
            'visual_type'                   => ['required', 'string', 'in:line,bar,pie,donut,percentage,heatmap'],
            'model.id'                      => ['required_unless:chart_source_type,custom', new ExistsExcludingTrashed('permissions')],
            'model.model'                   => ['required_unless:chart_source_type,custom', 'string'],
            'timeseries'                    => ['nullable', 'boolean'],
            'based_on'                      => ['nullable', 'string', 'max:255'],
            'value_based_on'                => ['nullable', 'string', 'max:255'],
            'timespan'                      => ['nullable', 'string', 'in:last_week,last_month,last_quarter,last_year,custom'],
            'time_interval'                 => ['nullable', 'string', 'in:daily,weekly,monthly,quarterly,yearly'],
            'from_date'                     => ['nullable', 'date', ...InputBounds::DATE],
            'to_date'                       => ['nullable', 'date', ...InputBounds::DATE],
            'group_by_based_on'             => ['nullable', 'string', 'max:255'],
            'group_by_type'                 => ['nullable', 'string', 'in:count,sum,average'],
            'aggregate_function_based_on'   => ['nullable', 'string', 'max:255'],
            'number_of_groups'              => ['nullable', 'integer', 'min:1', 'max:50'],
            'heatmap_year'                  => ['nullable', 'integer', 'between:1970,2037'],
            'color'                         => ['nullable', 'string', 'max:32'],
            'currency'                      => ['nullable', 'string', 'max:10'],
            'show_values_over_chart'        => ['nullable', 'boolean'],
            'show_full_number'              => ['nullable', 'boolean'],
            'custom_options'                => ['nullable', 'array'],
            'method'                        => ['nullable', 'string', 'max:100'],
            'filters'                       => ['nullable', 'array'],
            'is_shared_all'                 => ['nullable', 'boolean'],
            'assignables'                   => ['nullable', 'array'],
            'assignables.*.assignable'      => ['required_with:assignables', 'array'],
            'assignables.*.assignable.type' => ['required_with:assignables', 'string', 'in:role,user'],
            'assignables.*.assignable.id'   => ['required_with:assignables', 'string', new NotInactiveUser($this->route('chart')?->assignables()->pluck('assignable_id')->all() ?? [])],
        ];
    }

    /**
     * Kolom yang dipakai chart hanya boleh kolom model sumber; yang diperiksa hanya isian yang dipakai jenis chart-nya.
     *
     * @param  class-string  $class
     */
    private function validateSourceColumns(Validator $validator, string $class): void {
        if ($this->input('chart_source_type') === 'group_by') {
            if ($this->filled('group_by_based_on')
                && (WidgetSourceAccess::groupByColumn($class, $this->input('group_by_based_on')) === null
                    || ! WidgetSourceAccess::fieldsVisible($this, $class, [$this->input('group_by_based_on')]))) {
                $validator->errors()->add('group_by_based_on', __('validation.exists', ['attribute' => 'group_by_based_on']));
            }
            if ($this->input('group_by_type') !== 'count') {
                $this->validateSourceColumn($validator, $class, 'aggregate_function_based_on');
            }

            return;
        }

        $this->validateSourceColumn($validator, $class, 'based_on');
        if (\in_array($this->input('chart_source_type'), ['sum', 'average'], true)) {
            $this->validateSourceColumn($validator, $class, 'value_based_on');
        }
    }

    /**
     * Requirement 3.2/3.3: field wajib berbeda tergantung group_by vs timeseries.
     * Requirement 7.2: method (source=custom) wajib terdaftar registry.
     */
    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator) {
            if ($this->input('chart_source_type') === 'group_by' && ! $this->filled('group_by_based_on')) {
                $validator->errors()->add('group_by_based_on', __('validation.required', ['attribute' => 'group_by_based_on']));
            }

            if ($this->input('chart_source_type') === 'group_by' && ! $this->filled('group_by_type')) {
                $validator->errors()->add('group_by_type', __('validation.required', ['attribute' => 'group_by_type']));
            }

            if ($this->boolean('timeseries') && ! $this->filled('based_on')) {
                $validator->errors()->add('based_on', __('validation.required', ['attribute' => 'based_on']));
            }

            if ($this->input('chart_source_type') !== 'custom') {
                $class = $this->validateSourceModel($validator);
                if ($class !== null) {
                    $this->validateSourceColumns($validator, $class);
                }
            }

            if ($this->input('chart_source_type') === 'custom') {
                $method = $this->input('method');
                if (! $method || ! app(CustomChartSourceRegistry::class)->isRegistered($method)) {
                    $validator->errors()->add('method', 'Custom source tidak terdaftar.');
                }
            }
        });
    }
}
