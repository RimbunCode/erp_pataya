<?php

namespace App\Services\Finances\Settlement;

use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Referensi dokumen turunan yang tidak boleh dijangkau pengguna atau tidak ada. Galatnya selalu `exists` pada isian yang
 * sama, tanpa membedakan kedua sebab itu (keberadaan dokumen cabang lain tidak bocor). Membawa nama isiannya supaya
 * `FormRequest` dapat membuat pesannya lewat validator-nya sendiri (teks identik dengan aturan `exists` yang gagal).
 */
class UnreachableReferenceException extends ValidationException {
    public function __construct(public readonly string $field) {
        $validator = new Validator(app('translator'), [], []);
        $validator->addFailure($field, 'exists');

        parent::__construct($validator);
    }
}
