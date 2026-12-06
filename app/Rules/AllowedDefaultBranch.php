<?php

namespace App\Rules;

use App\Models\User\User;
use App\Services\Core\BranchAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * `default_branch_id` mengikuti afiliasi pengguna yang diedit setelah permintaan ini disimpan (SEC-8). Data lama yang
 * tidak diubah (cabang bawaan dan afiliasinya sama dengan yang tersimpan) selalu diterima.
 */
class AllowedDefaultBranch implements ValidationRule {
    /**
     * @param  User|null  $target  pengguna yang diedit; null untuk pengguna baru
     * @param  array<mixed>|null  $submittedBranches  afiliasi yang akan disimpan; null bila permintaan tidak mengubahnya
     */
    public function __construct(private readonly ?User $target, private readonly ?array $submittedBranches) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $stored = $this->target?->branches()->withoutGlobalScope('country')->pluck('branches.id')->all() ?? [];
        $next   = $this->submittedBranches === null
            ? $stored
            : array_values(array_filter($this->submittedBranches, 'is_string'));

        $branchesUnchanged = array_diff($stored, $next) === [] && array_diff($next, $stored) === [];

        if ($this->target !== null && $value === $this->target->default_branch_id && $branchesUnchanged) {
            return;
        }

        if (! \is_string($value) || ! BranchAccess::canBeDefault($next, $value)) {
            $fail('validation.exists')->translate();
        }
    }
}
