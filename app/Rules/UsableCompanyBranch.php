<?php

namespace App\Rules;

use App\Services\Core\BranchAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Cabang dokumen harus cabang perusahaan yang boleh dipakai pengguna (pengguna cabang utama bebas). Nilai tersimpan yang
 * tidak diubah tetap diterima.
 */
class UsableCompanyBranch implements ValidationRule {
    public function __construct(private readonly ?string $stored = null) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        if ($this->stored !== null && $value === $this->stored) {
            return;
        }

        $user = Auth::user();
        if (! $user || ! \is_string($value)
            || ! DB::table('branches')->where('id', $value)->whereNull('branchable_type')->whereNull('deleted_at')->exists()
            || ! (BranchAccess::isMainBranchUser($user) || BranchAccess::canSwitchTo($user, $value))) {
            $fail('validation.exists')->translate();
        }
    }
}
