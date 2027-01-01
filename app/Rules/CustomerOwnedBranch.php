<?php

namespace App\Rules;

use App\Models\Sales\Customer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\PotentiallyTranslatedString;

/** Cabang pelanggan harus milik pelanggan di dokumen. Yang nonaktif hanya diterima bila sudah dipakai dokumen ini atau sumbernya. */
class CustomerOwnedBranch implements ValidationRule {
    /**
     * @param  list<string|null>  $stored  cabang tersimpan pada dokumen ini dan dokumen sumbernya
     */
    public function __construct(
        private readonly mixed $customerId,
        private readonly array $stored = [],
    ) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $branch = \is_string($value) && \is_string($this->customerId)
            ? DB::table('branches')->where('id', $value)->whereNull('deleted_at')
                ->where('branchable_type', Customer::class)->where('branchable_id', $this->customerId)
                ->first(['is_disabled'])
            : null;

        if (! $branch || ($branch->is_disabled && ! \in_array($value, $this->stored, true))) {
            $fail('validation.exists')->translate();
        }
    }
}
