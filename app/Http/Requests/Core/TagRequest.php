<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class TagRequest extends BaseFormRequest {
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
            'name' => [
                'required',
                'string',
                'max:255',
                'min:3',
            ],
            // Memasang tag lama wajib menunjuk tag yang ada; nama tag baru yang sudah dipakai memakai tag itu.
            'id'    => [Rule::excludeIf(fn (): bool => $this->boolean('isNew') || $this->boolean('new')), 'required', 'string', new ExistsExcludingTrashed('tags')],
            'isNew' => ['nullable', 'boolean'],
        ];
    }
}
