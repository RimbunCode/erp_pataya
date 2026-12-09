<?php

namespace App\Services\Finances;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;

/**
 * Jatuh tempo termin otomatis: faktur yang diajukan tanpa jadwal pembayaran mendapat satu termin 100% yang jatuh tempo
 * 30 hari sesudah TANGGAL FAKTUR, bukan sesudah waktu pengajuan (Finance Fase 5, Task 13, U-5-29, disetujui pemilik
 * produk 6 Desember 2026).
 *
 * Hari faktur dibaca dengan aturan yang sama dengan jurnal, kurs, dan pajak (`FiscalPeriodService::documentDay`, zona
 * waktu perusahaan). Hari jatuh tempo disimpan pada pukul 12.00 zona perusahaan (instan zona penyimpanan), sama dengan
 * tanggal pembukuan, supaya terbaca sebagai hari yang sama baik di zona perusahaan maupun di zona penyimpanan.
 */
class InvoiceDefaultDueDate {
    public const TERM_DAYS = 30;

    public function __construct(private FiscalPeriodService $periods) {}

    /**
     * @param  \DateTimeInterface|string|null  $invoiceDate  null = hari ini (zona perusahaan)
     */
    public function for(\DateTimeInterface|string|null $invoiceDate): CarbonImmutable {
        return CarbonImmutable::parse($this->periods->documentDay($invoiceDate), $this->periods->companyTimezone())
            ->addDays(self::TERM_DAYS)
            ->setTime(12, 0)
            ->setTimezone((string) config('app.timezone'));
    }
}
