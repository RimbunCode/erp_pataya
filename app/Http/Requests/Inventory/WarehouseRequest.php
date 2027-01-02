<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Rules\UsableCompanyBranch;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class WarehouseRequest extends BaseFormRequest {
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
            'branch'    => ['nullable', 'array', 'required_array_keys:id'],
            'branch.id' => ['nullable', 'string', new ExistsExcludingTrashed('branches'), new UsableCompanyBranch($this->route('warehouse')?->branch_id)],
            'code'      => ['required', 'string', 'min:2', 'max:20', 'regex:/^[\w\-\.\\\\\/]*$/', Rule::unique('warehouses')->whereNull('deleted_at')->ignore($this->route('warehouse'))],
            'name'      => ['required', 'string', 'min:3', 'max:255'],
            'pic'       => ['nullable', 'array', 'required_array_keys:id'],
            'pic.id'    => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser([$this->route('warehouse')?->user_id])],
        ];
    }
}
