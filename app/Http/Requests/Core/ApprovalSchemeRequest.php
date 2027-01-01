<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\ApprovalScheme;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
            'name'                              => ['required', 'string', 'min:3', 'max:255', Rule::unique('approval_schemes', 'name')->ignore($this->route('approvalScheme'))],
            'permission'                        => ['required', 'array'],
            'permission.id'                     => ['required', 'string', new ExistsExcludingTrashed('permissions')],
            'permission.name'                   => ['nullable', 'string', 'max:255'],
            'permission.*'                      => ['nullable'],
            'is_active'                         => ['nullable', 'boolean'],
            'steps'                             => ['required', 'array', 'min:1'],
            'steps.*'                           => ['required', 'array'],
            'steps.*.id'                        => ['nullable', 'string'],
            'steps.*.is_advanced'               => ['nullable', 'boolean'],
            'steps.*.approver_type'             => ['required_unless:steps.*.is_advanced,true', 'nullable', 'string', 'in:role,user'],
            'steps.*.approver'                  => ['nullable', 'array'],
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
            $stored = $this->storedApproverIds();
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
                    } elseif ($table === 'users' && ! \in_array($id, $stored, true) && NotInactiveUser::isInactive($id)) {
                        $validator->errors()->add($attribute, __('validation.inactive_user', ['attribute' => $attribute]));
                    }
                }
            }
        });
    }

    /** Penyetuju yang sudah tersimpan pada skema ini tetap boleh walau kini nonaktif. */
    private function storedApproverIds(): array {
        $scheme = $this->route('approvalScheme');
        if (! $scheme instanceof ApprovalScheme) {
            return [];
        }

        return $scheme->steps()->with('approvers')->get()
            ->flatMap(fn ($step) => [$step->approverable_id, ...$step->approvers->pluck('approverable_id')])
            ->all();
    }
}
