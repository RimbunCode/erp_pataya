<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class ApprovalSchemeRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_active']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'name'                              => ['required', 'string', 'min:3', 'max:255', "unique:approval_schemes,name,{$this->id}"],
            'permission.id'                     => ['required', 'string', new ExistsExcludingTrashed('permissions')],
            'permission.*'                      => ['nullable'],
            'is_active'                         => ['nullable', 'boolean'],
            'steps'                             => ['required', 'array', 'min:1'],
            'steps.*.id'                        => ['nullable', 'string'],
            'steps.*.is_advanced'               => ['nullable', 'boolean'],
            'steps.*.approver_type'             => ['required_unless:steps.*.is_advanced,true', 'nullable', 'string', 'in:role,user'],
            'steps.*.approver.id'               => ['required_unless:steps.*.is_advanced,true', 'nullable', 'string'],
            'steps.*.approvers'                 => ['required_if:steps.*.is_advanced,true', 'nullable', 'array', 'min:1'],
            'steps.*.approvers.*.id'            => ['nullable', 'string'],
            'steps.*.approvers.*.approver_type' => ['required_with:steps.*.approvers', 'nullable', 'string', 'in:role,user'],
            'steps.*.approvers.*.approver.id'   => ['required_with:steps.*.approvers', 'nullable', 'string'],
        ];
    }

    /** Penyetuju harus pengguna atau peran yang ada; tanpa itu dokumen menunggu tanpa ada yang bisa memutuskan. */
    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            foreach ((array) $this->input('steps') as $index => $step) {
                if (! \is_array($step)) {
                    continue;
                }
                $approvers = empty($step['is_advanced'])
                    ? ["steps.{$index}.approver.id" => $step]
                    : collect((array) ($step['approvers'] ?? []))->mapWithKeys(fn ($row, $key) => ["steps.{$index}.approvers.{$key}.approver.id" => $row])->all();

                foreach ($approvers as $attribute => $row) {
                    $id    = data_get($row, 'approver.id');
                    $table = data_get($row, 'approver_type') === 'role' ? 'roles' : 'users';
                    if (! \is_string($id) || DB::table($table)->where('id', $id)->whereNull('deleted_at')->doesntExist()) {
                        $validator->errors()->add($attribute, __('validation.exists', ['attribute' => $attribute]));
                    }
                }
            }
        });
    }
}
