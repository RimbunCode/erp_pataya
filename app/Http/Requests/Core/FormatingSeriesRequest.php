<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\FormatingSeries;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class FormatingSeriesRequest extends BaseFormRequest {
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
            'format' => [
                'bail',
                'required',
                'string',
                // Tanpa karakter kontrol dan `< > " ' \`: kode dokumen dipakai di URL, cetakan, dan nama berkas.
                'max:100',
                'not_regex:/[<>"\'\\\\\x00-\x1F]/',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $model   = $this->route('formatingSeries')?->model;
                    $unknown = $model === null ? [] : FormatingSeries::unknownTokens($model, (string) $value);
                    if ($unknown !== []) {
                        $fail(__('core/errors.series_unknown_token', ['token' => "@[{$unknown[0]}]"]));
                    }
                },
                // Dua jenis dokumen tidak boleh memakai format yang sama (GAPA-110); format lama yang tidak diubah tetap boleh disimpan.
                ...($this->input('format') === $this->route('formatingSeries')?->format ? [] : [Rule::unique('formating_series', 'format')]),
                'regex:/^(?:(?=.*@\[(mm|mmm|mmmm)\])(?=.*@\[(yy|yyyy)\])|(?=.*@\[(yy|yyyy)\])|(?!.*@\[(?:mm|mmm|mmmm|yy|yyyy)\]))(?=.*@\[(i+)\]).*$/',
            ],
        ];
    }

    public function messages(): array {
        return ['format.unique' => __('core/errors.series_format_taken')];
    }
}
