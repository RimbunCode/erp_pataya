<?php

namespace App\Rules;

use App\Models\User\User;
use App\Services\Core\BranchAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Afiliasi baru pengguna hanya boleh ke cabang perusahaan (SEC-11). Afiliasi ke alamat pelanggan/pemasok yang sudah
 * tersimpan tetap boleh dikirim ulang, supaya data lama bisa disimpan.
 */
class AssignableUserBranch implements ValidationRule {
    /** @param  User|null  $target  pengguna yang diedit; null untuk pengguna baru */
    public function __construct(private readonly ?User $target) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $assignable = \is_string($value)
            && (BranchAccess::isCompanyBranch($value) || $this->target?->branches()->whereKey($value)->exists());

        if (! $assignable) {
            $fail('validation.exists')->translate();
        }
    }
}
