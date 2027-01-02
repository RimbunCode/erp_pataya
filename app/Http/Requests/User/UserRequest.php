<?php

namespace App\Http\Requests\User;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\Branch;
use App\Models\User\User;
use App\Rules\AllowedDefaultBranch;
use App\Rules\AssignableUserBranch;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\PhoneNumber;
use App\Services\Core\PermissionChecker;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class UserRequest extends BaseFormRequest {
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
        if ($this->isMethod('post')) {
            return [
                'name'              => ['required', 'string', 'min:3', 'max:255'],
                'email'             => ['required', 'string', 'email:rfc', 'max:255', $this->uniqueEmailRule()],
                'roles'             => ['nullable', 'array'],
                'roles.*'           => ['required', 'string', new ExistsExcludingTrashed('roles')],
                'branches'          => ['nullable', 'array', 'min:1'],
                'branches.*'        => ['required', 'string', new ExistsExcludingTrashed('branches'), new AssignableUserBranch(null)],
                'default_branch_id' => ['nullable', 'string', ...$this->defaultBranchRules()],
            ];
        }

        return [
            'name'      => ['required', 'string', 'min:3', 'max:255'],
            'email'     => ['required', 'string', 'email:rfc', 'max:255', $this->uniqueEmailRule()->ignore($this->editedUser())],
            'username'  => ['nullable', Rule::requiredIf(fn () => $this->isSelfEdit()), 'string', 'regex:/^[\w\-\.]*$/'],
            'gender'    => ['nullable', 'string', 'in:male,female'],
            'birthdate' => ['nullable', 'date'],
            // Nomor lama yang tidak diubah tidak diperiksa lagi: isian ini terkunci bagi admin, jadi akan memblokir simpan.
            'phone'             => ['nullable', 'string', ...($this->input('phone') === $this->editedUser()?->phone ? [] : [new PhoneNumber])],
            'roles'             => ['nullable', 'array'],
            'roles.*'           => ['required', 'string', new ExistsExcludingTrashed('roles')],
            'branches'          => ['nullable', 'array'],
            'branches.*'        => ['nullable', Rule::requiredIf(fn () => ! $this->isSelfEdit()), 'string', new ExistsExcludingTrashed('branches'), new AssignableUserBranch($this->editedUser())],
            'default_branch_id' => ['nullable', Rule::requiredIf(fn () => ! $this->isSelfEdit()), 'string', ...$this->defaultBranchRules()],
        ];
    }

    private function isSelfEdit(): bool {
        return (bool) $this->editedUser()?->is($this->user());
    }

    /** Pengguna terhapus tidak dihitung; huruf besar/kecil mengikuti collation kolom. */
    private function uniqueEmailRule(): Unique {
        return Rule::unique('users', 'email')->where(fn ($query) => $query->whereNull('deleted_at'));
    }

    /** Diambil dari route, bukan `id` di body yang bisa dipalsukan; null untuk pengguna baru. */
    private function editedUser(): ?User {
        $user = $this->route('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * `branches` yang dikirim hanya dipakai bila controller memang menyimpannya (pelaku punya `manage_branches`).
     * Cabang bawaan lama yang sudah dihapus dan tidak diubah tidak diperiksa lagi, supaya data lama tetap bisa disimpan.
     *
     * @return list<ValidationRule>
     */
    private function defaultBranchRules(): array {
        $target = $this->editedUser();
        $value  = $this->input('default_branch_id');

        if ($target !== null && \is_string($value) && $value === $target->default_branch_id && Branch::onlyTrashed()->whereKey($value)->exists()) {
            return [];
        }

        $submitted = $this->input('branches');
        $saved     = PermissionChecker::forUser($this)->canAction(User::class, 'manage_branches')
            ? (\is_array($submitted) ? $submitted : null)
            : null;

        return [new ExistsExcludingTrashed('branches'), new AllowedDefaultBranch($target, $saved)];
    }
}
