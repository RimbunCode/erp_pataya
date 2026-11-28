<?php

namespace App\Http\Requests\Finances\Rules;

/**
 * Aturan masukan `exchange_rate` dokumen (Finance Fase 4): desimal biasa (tanpa notasi ilmiah, `.5`, atau `5.`) dengan
 * paling banyak 8 digit desimal (kolom `decimal(20,8)`), lebih besar dari 0, dan di bawah 1.000.000.000.000 (batas
 * `decimal(20,8)` yang sama dengan master Kurs). Payment Entry memakai `$allowZero` karena default kolomnya 0 (= kosong,
 * diganti kurs master oleh `DocumentExchangeRateResolver`).
 */
final class ExchangeRateInputRules {
    /**
     * @return list<string>
     */
    public static function make(bool $allowZero = false): array {
        return [
            'nullable',
            'numeric',
            $allowZero ? 'min:0' : 'gt:0',
            'lt:1000000000000',
            'regex:/^\d+(\.\d{1,8})?$/',
        ];
    }
}
