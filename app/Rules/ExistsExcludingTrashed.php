<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\PotentiallyTranslatedString;

class ExistsExcludingTrashed implements ValidationRule {
    public function __construct(
        private readonly string $table,
        private readonly string $column = 'id',
    ) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        // Array dan objek: query builder diam-diam memakai elemen pertamanya, lalu kode berikutnya gagal dengan galat 500.
        if (! \is_scalar($value)) {
            $fail('validation.exists')->translate();

            return;
        }

        // Dibandingkan sebagai teks: MySQL menganggap angka 1 sama dengan ULID berawalan `01`.
        $exists = DB::table($this->table)
            ->where($this->column, (string) $value)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            $fail('validation.exists')->translate();
        }
    }
}
