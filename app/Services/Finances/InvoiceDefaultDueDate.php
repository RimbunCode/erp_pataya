<?php

namespace App\Services\Finances;

use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;

/**
 * Jatuh tempo termin otomatis: faktur yang diajukan tanpa jadwal pembayaran mendapat satu termin 100% yang jatuh tempo
 * 30 hari sesudah TANGGAL FAKTUR, bukan sesudah waktu pengajuan (Finance Fase 5, Task 13, U-5-29, disetujui pemilik
 * produk 6 Desember 2026).
 *
 * Hari faktur dibaca dengan aturan yang sama dengan jurnal, kurs, dan pajak (`FiscalPeriodService::documentDay`, zona
 * waktu perusahaan). Hari jatuh tempo disimpan pada pukul 12.00 zona perusahaan (instan zona penyimpanan), sama dengan
 * tanggal pembukuan, supaya terbaca sebagai hari yang sama di zona perusahaan dan di zona penyimpanan selama selisih
 * zona perusahaan dari UTC tidak melebihi 12 jam (batas yang sama dengan `bookingDate`); pembaca umur selalu mengonversi
 * ke zona perusahaan, jadi hari jatuh tempo tetap benar di zona mana pun.
 *
 * Saat faktur ditolak, termin otomatis yang belum tersentuh dibuang (`discardUntouched`, keputusan pemilik produk
 * 10 Desember 2026) agar pengajuan ulang menghitung dari tanggal faktur terbaru.
 */
class InvoiceDefaultDueDate {
    public const TERM_DAYS = 30;

    public function __construct(private FiscalPeriodService $periods) {}

    /**
     * Deskripsi termin otomatis; penanda satu-satunya yang membedakannya dari termin isian pengguna.
     */
    public static function description(SalesInvoice|PurchaseInvoice $invoice): string {
        $label = $invoice instanceof SalesInvoice ? 'Sales Invoice' : 'Purchase Invoice';

        return "Auto generated from {$label} {$invoice->code}";
    }

    /**
     * Membuang termin otomatis yang belum tersentuh: faktur punya TEPAT satu baris termin, deskripsinya persis deskripsi
     * otomatis faktur ini, porsi 100, dan belum dibayar atau dikreditkan. Selain itu tidak ada yang dihapus (jadwal isian
     * pengguna, lebih dari satu baris, atau sudah terbayar tetap utuh). Dipanggil saat faktur ditolak, bukan saat diajukan:
     * pada draft pengguna mungkin sudah mengubah baris itu.
     *
     * @return bool true bila baris dibuang
     */
    public function discardUntouched(SalesInvoice|PurchaseInvoice $invoice): bool {
        $schedules = $invoice->paymentSchedules()->reorder()->lockForUpdate()->get();
        if ($schedules->count() !== 1) {
            return false;
        }

        /** @var PaymentSchedule $schedule */
        $schedule = $schedules->first();
        if ($schedule->description !== self::description($invoice)
            || abs((float) $schedule->invoice_portion - 100.0) > 1e-9
            || abs((float) $schedule->paid_amount) > 1e-9
            || abs((float) $schedule->credited_amount) > 1e-9) {
            return false;
        }

        $schedule->delete();

        return true;
    }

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
