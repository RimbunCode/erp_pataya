<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Models\Inventory\Category;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class CategoryRequest extends BaseFormRequest {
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
            'name'            => ['required', 'string', 'min:3', 'max:255', Rule::unique('categories', 'name')->where('type', $this->input('type'))->whereNull('deleted_at')->ignore($this->route('category'))],
            'type'            => ['required', 'string', Rule::in(array_filter([...Category::TYPES, $this->route('category')?->type]))],
            'default_unit.id' => ['nullable', 'string', new ExistsExcludingTrashed('units')],
        ];
    }
}
