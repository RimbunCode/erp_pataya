<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class CountryRequest extends BaseFormRequest {
    protected bool $tagsBranch = false;

    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'code'        => ['required', 'string', 'size:2', 'alpha:ascii', Rule::unique('countries', 'code')->ignore($this->route('country'), 'code')],
            'name'        => ['required', 'string', 'max:255'],
            'lang_code'   => ['nullable', 'string', 'max:20'],
            'url_flag'    => ['nullable', 'string', 'max:500'],
            'timezones'   => ['nullable', 'array'],
            'timezones.*' => ['string'],
        ];
    }
}
