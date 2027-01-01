<?php

namespace App\Rules;

use App\Services\Finances\Settlement\FinanceBranchAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Dokumen finance yang dirujuk dari input (mis. faktur yang diretur) harus berada di cabang yang boleh diakses pengguna
 * (P3, `FinanceBranchAccess`). Dokumen cabang lain dijawab dengan pesan yang sama seperti id yang tidak ada, supaya
 * keberadaannya tidak bocor. Dipasang sesudah `ExistsExcludingTrashed` dengan `bail`.
 */
class AccessibleFinanceDocument implements ValidationRule {
    /**
     * @param  class-string<Model>  $class
     */
    public function __construct(private readonly string $class) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $access = app(FinanceBranchAccess::class);
        if (! $access->isUnrestricted() && ! $access->canAccessDocument($this->class, $value)) {
            $fail('validation.exists')->translate();
        }
    }
}
