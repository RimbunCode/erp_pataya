<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use App\Utils;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class PrintTemplateRequest extends BaseFormRequest {
    private const array PAPER_OPTIONS       = ['A4', 'A5', 'Letter', 'Legal', 'Tabloid', 'F4', 'custom'];
    private const array ORIENTATION_OPTIONS = ['portrait', 'landscape'];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_letter_head', 'is_default', 'show_absolute_values']);
        $orientation = $this->input('orientation');
        if (! \is_string($orientation)) {
            return;
        }

        if (strtolower(trim($orientation)) === 'potrait') {
            $this->merge([
                'orientation' => 'portrait',
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        if (! Utils::isInertiaRequest($this)) {

            return [];
        }

        return [
            'name'             => ['required', 'string', 'min:3', 'max:255', "unique:print_templates,name,{$this->id}"],
            'is_letter_head'   => ['nullable', 'boolean'],
            'permission.model' => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! is_subclass_of($value, Model::class)) {
                    $fail('validation.exists')->translate();
                }
            }, Rule::exists('permissions', 'model')->whereNull('deleted_at')],
            'permission.*'         => ['nullable'],
            'is_default'           => ['nullable', 'boolean'],
            'default_language'     => ['nullable', 'string', 'max:255'],
            'letter_head.id'       => ['nullable', new ExistsExcludingTrashed('print_templates')],
            'paper'                => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'string', Rule::in(self::PAPER_OPTIONS)],
            'orientation'          => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'string', Rule::in(self::ORIENTATION_OPTIONS)],
            'width'                => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'numeric', 'gt:0', 'max:5000'],
            'height'               => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'numeric', 'gt:0', 'max:5000'],
            'margin_top'           => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'numeric', 'min:0', 'max:500'],
            'margin_bottom'        => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'numeric', 'min:0', 'max:500'],
            'margin_left'          => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'numeric', 'min:0', 'max:500'],
            'margin_right'         => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'numeric', 'min:0', 'max:500'],
            'page_number'          => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'string', 'max:255'],
            'page_number_format'   => ['nullable', 'string', 'max:255'],
            'show_absolute_values' => ['nullable', 'boolean'],
            'unit'                 => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'string', 'max:255'],
            'font_family'          => ['nullable', Rule::requiredIf(! ($this->is_letter_head ?? false)), 'string', 'max:255'],
        ];
    }
}
