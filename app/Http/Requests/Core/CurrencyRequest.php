<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class CurrencyRequest extends BaseFormRequest {
    protected bool $tagsBranch = false;

    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'code'   => ['required', 'string', 'max:10', 'alpha:ascii', Rule::unique('currencies', 'code')->ignore($this->route('currency'), 'code')],
            'name'          => ['required', 'string', 'max:255'],
            'symbol'        => ['nullable', 'string', 'max:10'],
            // Pola angka: `#`/`0` dengan pemisah, mis. `#,###.##` atau `#.###`.
            'number_format' => ['nullable', 'string', 'max:20', 'regex:/^[#0]+([^#0\p{L}\p{N}<>]?[#0]+)*$/u'],
        ];
    }
}
