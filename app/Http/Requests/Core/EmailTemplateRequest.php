<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class EmailTemplateRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        parent::prepareForValidation();
        $this->dropNullFlags(['is_default']);

        OwnImageGuard::assert('body_html', $this->input('body_html'), $this->input('body_json'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'name'             => ['required', 'string', 'min:3', 'max:255', Rule::unique('email_templates', 'name')->whereNull('deleted_at')->ignore($this->route('emailTemplate'))],
            'permission'       => ['required', 'array'],
            'permission.id'    => ['nullable', 'string', 'max:255'],
            'permission.model' => ['required', 'bail', 'string', 'max:255', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_subclass_of($value, Model::class)) {
                    $fail('validation.exists')->translate();
                }
            }, Rule::exists('permissions', 'model')->whereNull('deleted_at')],
            'permission.name'  => ['nullable', 'string', 'max:255'],
            'permission.*'     => ['nullable'],
            'is_default'       => ['nullable', 'boolean'],
            'subject'          => ['required', 'string', 'max:255'],
            'body_html'        => ['required', 'string'],
            'body_json'        => ['nullable', 'array'],
            'default_language' => ['nullable', 'string', 'max:255'],
            'recipient_path'   => ['nullable', 'string', 'max:255'],
        ];
    }
}
