<?php

namespace App\Http\Requests\Concerns;

use App\Services\Finances\Settlement\DerivedDocumentBranch;
use Illuminate\Validation\Validator;

/**
 * Pemeriksaan cabang dokumen turunan di dalam FormRequest (keputusan pemilik produk 11 Desember 2026): referensi yang
 * lintas cabang, di luar jangkauan pengguna, atau milik cabang nonaktif ditolak bersama galat isian lain, dengan kunci dan
 * teks yang sama dengan aturan `exists` (keberadaan dokumen cabang lain tidak bocor walau isian lain salah). Controller
 * tetap memanggil penentu yang sama untuk memperoleh cabangnya.
 */
trait ValidatesDerivedBranch {
    /**
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     * @param  'forPurchaseReceipt'|'forDeliveryNote'|'forSalesInvoice'|'forPurchaseInvoice'|'forPaymentEntry'  $resolverMethod
     */
    protected function validateDerivedBranch($validator, string $resolverMethod): void {
        $validator->after(fn ($validator) => $this->checkDerivedBranch($validator, $resolverMethod));
    }

    /**
     * Pemeriksaan yang sama, dijalankan langsung (untuk dipanggil dari dalam hook `after()` yang sudah berjalan; hook yang
     * didaftarkan dari dalam hook lain tidak pernah dieksekusi oleh Laravel).
     *
     * @param  Validator  $validator
     */
    protected function checkDerivedBranch($validator, string $resolverMethod): void {
        $derived = app(DerivedDocumentBranch::class);
        $derived->addErrorsTo($validator, $this->all(), fn (array $input): ?string => $derived->{$resolverMethod}($input));
    }
}
