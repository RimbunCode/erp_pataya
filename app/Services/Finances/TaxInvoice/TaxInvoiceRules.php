<?php

namespace App\Services\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\TaxInvoiceAmounts;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bersama pencatatan Faktur Pajak hasil Coretax pada Sales dan Purchase Invoice (spek finance-tax-invoice-issue):
 * status pasca-persetujuan, format nomor, batas tanggal, dan nilai DPP/PPN. Nomor diketik dari Coretax (U-FP-2), jadi
 * format resminya tidak dikodekan; hanya karakter dan panjang yang diperiksa.
 */
final class TaxInvoiceRules {
    /** Kolom nomor Faktur Pajak yang boleh dipakai `whereSerialIs` (nama kolom masuk ke SQL mentah). */
    public const SERIAL_COLUMNS = ['tax_invoice_serial_number', 'serial_number'];

    /** Status faktur pasca-persetujuan (sama dengan `DocumentCoverageMatrix`); faktur `canceled` tidak termasuk. */
    public const POST_APPROVAL = [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID, FormStatus::OVERDUE, FormStatus::RETURNED];

    public const SERIAL_MAX_LENGTH = 32;
    public const SERIAL_PATTERN    = '/^[0-9.\-]+$/';

    /** Kode transaksi yang boleh dicatat tanpa PPN (tidak dipungut, dibebaskan; U-FP-6). */
    public const ZERO_PPN_CODES = ['07', '08'];

    /**
     * Faktur sudah lewat persetujuan dan belum dibatalkan.
     *
     * @param  array<int, FormStatus|string>  $statuses
     */
    public static function isPostApproval(array $statuses): bool {
        $values = array_map(fn ($status) => $status instanceof FormStatus ? $status->value : (string) $status, $statuses);
        if (\in_array(FormStatus::CANCELED->value, $values, true)) {
            return false;
        }

        foreach (self::POST_APPROVAL as $status) {
            if (\in_array($status->value, $values, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Periksa karakter dan panjang nomor yang diketik (titik dan strip masih boleh sebagai pemisah), lalu normalkan
     * menjadi angka saja (keputusan pemilik produk 18 Desember 2026): pemisah dibuang sebelum cek duplikat dan sebelum
     * disimpan, jadi penulisan berbeda dari nomor yang sama dikenali sebagai satu nomor.
     *
     * @throws ValidationException pada `tax_invoice_serial_number`
     */
    public static function normalizeSerial(string $serial): string {
        $serial = trim($serial);
        if ($serial === '' || mb_strlen($serial) > self::SERIAL_MAX_LENGTH || preg_match(self::SERIAL_PATTERN, $serial) !== 1) {
            throw ValidationException::withMessages(['tax_invoice_serial_number' => __('finances/taxInvoice.errors.serial_format')]);
        }

        $digits = preg_replace('/\D+/', '', $serial) ?? '';
        if ($digits === '') {
            throw ValidationException::withMessages(['tax_invoice_serial_number' => __('finances/taxInvoice.errors.serial_format')]);
        }

        return $digits;
    }

    /**
     * Pembanding nomor untuk cek duplikat: kolom nomor yang tersimpan (data lama bisa memuat titik atau strip) disamakan
     * dengan nomor ternormalisasi `$digits`.
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    public static function whereSerialIs($query, string $column, string $digits): void {
        // Nama kolom disisipkan ke SQL mentah, jadi hanya kolom nomor Faktur Pajak yang dikenal yang boleh lewat.
        if (! \in_array($column, self::SERIAL_COLUMNS, true)) {
            throw new \InvalidArgumentException("Kolom nomor Faktur Pajak tidak dikenal: {$column}");
        }

        $query->whereRaw("REPLACE(REPLACE(REPLACE({$column}, '.', ''), '-', ''), ' ', '') = ?", [$digits]);
    }

    /**
     * @throws ValidationException pada `tax_invoice_transaction_code`
     */
    public static function assertTransactionCode(string $code): void {
        if (! \in_array($code, TaxInvoiceSerialAllocator::TRANSACTION_CODES, true)) {
            throw ValidationException::withMessages(['tax_invoice_transaction_code' => __('finances/taxInvoice.errors.code_invalid')]);
        }
    }

    /**
     * Batas tanggal Faktur Pajak sebagai hari kalender zona waktu perusahaan: paling awal tanggal faktur (`$min`) dan paling
     * akhir hari ini (`$max`), keduanya `Y-m-d` (U-FP-3).
     *
     * @return array{0: string, 1: string}
     */
    public static function dateBounds(CarbonInterface $invoiceDate): array {
        $periods = app(FiscalPeriodService::class);

        return [
            $periods->businessDay($invoiceDate),
            CarbonImmutable::now($periods->companyTimezone())->toDateString(),
        ];
    }

    /**
     * @throws ValidationException pada `tax_invoice_date`
     */
    public static function assertDateWithinBounds(string $day, CarbonInterface $invoiceDate): void {
        [$min, $max] = self::dateBounds($invoiceDate);
        if ($day < $min) {
            throw ValidationException::withMessages(['tax_invoice_date' => __('finances/taxInvoice.errors.date_before_invoice', ['date' => $min])]);
        }
        if ($day > $max) {
            throw ValidationException::withMessages(['tax_invoice_date' => __('finances/taxInvoice.errors.date_in_future')]);
        }
    }

    /**
     * Hari ini menurut zona waktu perusahaan (`Y-m-d`): bawaan dan batas atas tanggal Faktur Pajak pengganti.
     */
    public static function today(): string {
        return CarbonImmutable::now(app(FiscalPeriodService::class)->companyTimezone())->toDateString();
    }

    /**
     * Tanggal Faktur Pajak pengganti: tanggal pembuatan pengganti di Coretax (PER-11/PJ/2025 Pasal 48 ayat 5, menurut sumber sekunder), jadi tidak
     * sebelum tanggal Faktur Pajak yang diganti (`$replacedDay`, `Y-m-d`) dan tidak sesudah hari ini. Batas "tidak sebelum
     * tanggal faktur" milik Faktur Pajak normal tidak berlaku (U-FP-18, 14 Desember 2026).
     *
     * @throws ValidationException pada `tax_invoice_date`
     */
    public static function assertReplacementDateWithinBounds(string $day, string $replacedDay): void {
        if ($day < $replacedDay) {
            throw ValidationException::withMessages(['tax_invoice_date' => __('finances/taxInvoice.errors.date_before_replaced', ['date' => $replacedDay])]);
        }
        if ($day > self::today()) {
            throw ValidationException::withMessages(['tax_invoice_date' => __('finances/taxInvoice.errors.date_in_future')]);
        }
    }

    /**
     * Nilai kolom `tax_invoice_date` faktur: awal hari kalender zona perusahaan sebagai instan zona penyimpanan.
     */
    public static function storedDate(string $day): string {
        return app(FiscalPeriodService::class)->storageDayStart($day);
    }

    /**
     * DPP dan PPN Faktur Pajak (mata uang faktur): komponen PPN `tax_breakdown` bila terklasifikasi, selain itu jumlah item
     * (Fase 3, Requirement 9; menggantikan `assignTaxInvoice` yang sudah dihapus).
     *
     * @return array{dpp: float, ppn: float}
     */
    public static function amounts(SalesInvoice|PurchaseInvoice $invoice): array {
        $invoice->loadMissing('items');
        $fromBreakdown = TaxInvoiceAmounts::fromBreakdown($invoice->tax_breakdown);

        return [
            'dpp' => (float) ($fromBreakdown['dpp'] ?? $invoice->items->sum('dpp_amount')),
            'ppn' => (float) ($fromBreakdown['ppn'] ?? $invoice->items->sum('tax_amount')),
        ];
    }

    /**
     * Faktur tanpa PPN hanya boleh dicatat dengan kode 07 atau 08 (U-FP-6).
     *
     * @throws ValidationException pada `tax_invoice_transaction_code`
     */
    public static function assertPpnPresent(float $ppn, string $code): void {
        if (abs($ppn) < 0.005 && ! \in_array($code, self::ZERO_PPN_CODES, true)) {
            throw ValidationException::withMessages(['tax_invoice_transaction_code' => __('finances/taxInvoice.errors.zero_ppn')]);
        }
    }

    /**
     * Tanggal tidak boleh sesudah hari ini (zona waktu perusahaan); dipakai Faktur Pajak Masukan, yang tidak dibatasi
     * tanggal faktur pembelian (Requirement 5.2).
     *
     * @throws ValidationException pada `tax_invoice_date`
     */
    public static function assertNotInFuture(string $day): void {
        if (self::isFuture($day)) {
            throw ValidationException::withMessages(['tax_invoice_date' => __('finances/taxInvoice.errors.date_in_future')]);
        }
    }

    /**
     * Hari (`Y-m-d`) jatuh sesudah hari ini menurut zona waktu perusahaan.
     */
    public static function isFuture(string $day): bool {
        return $day > CarbonImmutable::now(app(FiscalPeriodService::class)->companyTimezone())->toDateString();
    }

    /**
     * Nilai kolom `tax_invoice_*` faktur yang dikosongkan (nomor, kode, tanggal null; nilai 0).
     *
     * @return array<string, mixed>
     */
    public static function emptyColumns(): array {
        return [
            'tax_invoice_transaction_code' => null,
            'tax_invoice_serial_number'    => null,
            'tax_invoice_date'             => null,
            'tax_invoice_dpp_amount'       => 0,
            'tax_invoice_ppn_amount'       => 0,
            'tax_invoice_ppnbm_amount'     => 0,
        ];
    }

    /**
     * Pesan generik pelanggaran keunikan nomor (tanpa menyebut kode faktur lain).
     */
    public static function duplicateSerial(): ValidationException {
        return ValidationException::withMessages(['tax_invoice_serial_number' => __('finances/taxInvoice.errors.serial_duplicate')]);
    }
}
