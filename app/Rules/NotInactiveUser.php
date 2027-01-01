<?php

namespace App\Rules;

use App\Enums\FormStatus;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Pengguna nonaktif tidak bisa dipilih baru; nilai yang sudah tersimpan tetap diterima. Keberadaan datanya diperiksa
 * aturan lain, jadi id peran (`assignables`) lolos.
 */
class NotInactiveUser implements ValidationRule {
    /** @param  array<int, mixed>  $stored  id pengguna yang sudah tersimpan pada dokumen ini */
    public function __construct(private readonly array $stored = []) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        if (! \is_string($value) || \in_array($value, $this->stored, true)) {
            return;
        }

        if (self::isInactive($value)) {
            $fail('validation.inactive_user')->translate();
        }
    }

    public static function isInactive(string $userId): bool {
        return DB::table('users')->where('id', $userId)->where('status', FormStatus::INACTIVE->value)->exists();
    }
}
