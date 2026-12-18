<?php

namespace App\Services\Finances\TaxInvoice;

use App\Events\Core\AuditableModelSaved;
use App\Models\Finances\PurchaseInvoice;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Tax\TaxPeriodLockService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mencatat Faktur Pajak Masukan dari dokumen pemasok pada Purchase Invoice (spek finance-tax-invoice-issue, Requirement 5):
 * nomor dan tanggal diketik dari dokumen pemasok, DPP dan PPN dihitung dari faktur pembelian. Boleh dipanggil lagi untuk
 * mengubah data yang sudah tercatat (U-FP-9); tiap panggilan diaudit dengan nilai sebelum dan sesudah. Tanpa tabel riwayat
 * (di luar cakupan).
 *
 * Seperti `SalesInvoiceTaxInvoiceService`: transaksi dengan kunci baris faktur, pemeriksaan ulang pada baris terkunci,
 * kolom ditulis lewat query builder supaya `submitted_at` tidak bergeser, dan tanpa jurnal.
 */
class PurchaseInvoiceTaxInvoiceService {
    /**
     * @param  string  $day  tanggal Faktur Pajak `Y-m-d` (zona waktu perusahaan)
     */
    public function record(PurchaseInvoice $invoice, string $transactionCode, string $serialNumber, string $day): PurchaseInvoice {
        TaxInvoiceRules::assertTransactionCode($transactionCode);
        $serial = TaxInvoiceRules::normalizeSerial($serialNumber);
        TaxInvoiceRules::assertNotInFuture($day);

        try {
            return DB::transaction(function () use ($invoice, $transactionCode, $serial, $day): PurchaseInvoice {
                $locked = PurchaseInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
                app(FinanceBranchAccess::class)->assertCanActOn($locked, 'tax_invoice', __('finances/purchaseInvoice.validation.branch_forbidden'));

                if ($locked->return_against_id !== null) {
                    throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.is_return')]);
                }
                if (! TaxInvoiceRules::isPostApproval((array) $locked->status)) {
                    throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.status_not_allowed')]);
                }
                // Tanggal baru dan tanggal Faktur Pajak Masukan yang sudah tercatat (diubah) tidak boleh berada pada masa terkunci.
                $taxLock = app(TaxPeriodLockService::class);
                $taxLock->assertTaxInvoiceDateOpen($day);
                $taxLock->assertStoredDateOpen(empty($locked->tax_invoice_serial_number) ? null : $locked->tax_invoice_date);
                if ($this->serialUsedByOther($locked, $serial)) {
                    throw TaxInvoiceRules::duplicateSerial();
                }

                $amounts = TaxInvoiceRules::amounts($locked);
                $before  = $this->columnsOf($locked);
                $after   = [
                    'tax_invoice_transaction_code' => $transactionCode,
                    'tax_invoice_serial_number'    => $serial,
                    'tax_invoice_date'             => TaxInvoiceRules::storedDate($day),
                    'tax_invoice_dpp_amount'       => $amounts['dpp'],
                    'tax_invoice_ppn_amount'       => $amounts['ppn'],
                    'tax_invoice_ppnbm_amount'     => 0,
                ];

                DB::table('purchase_invoices')->where('id', $locked->getKey())->update([...$after, 'updated_at' => now()]);

                event(new AuditableModelSaved($locked, 'tax_invoice_input_recorded', $before, $after));

                return $invoice->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw TaxInvoiceRules::duplicateSerial();
        }
    }

    /**
     * Faktur boleh diberi Faktur Pajak Masukan: sudah disetujui, belum dibatalkan, bukan retur.
     */
    public function isRecordable(PurchaseInvoice $invoice): bool {
        return TaxInvoiceRules::isPostApproval((array) $invoice->status) && $invoice->return_against_id === null;
    }

    /**
     * Nomor dipakai faktur pembelian lain, termasuk yang di-soft-delete (satu Faktur Pajak untuk beberapa faktur tidak didukung).
     */
    private function serialUsedByOther(PurchaseInvoice $invoice, string $serial): bool {
        return DB::table('purchase_invoices')
            ->where('id', '!=', $invoice->getKey())
            ->tap(fn ($query) => TaxInvoiceRules::whereSerialIs($query, 'tax_invoice_serial_number', $serial))
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function columnsOf(PurchaseInvoice $invoice): array {
        return [
            'tax_invoice_transaction_code' => $invoice->getRawOriginal('tax_invoice_transaction_code'),
            'tax_invoice_serial_number'    => $invoice->getRawOriginal('tax_invoice_serial_number'),
            'tax_invoice_date'             => $invoice->getRawOriginal('tax_invoice_date'),
            'tax_invoice_dpp_amount'       => (float) $invoice->getRawOriginal('tax_invoice_dpp_amount'),
            'tax_invoice_ppn_amount'       => (float) $invoice->getRawOriginal('tax_invoice_ppn_amount'),
            'tax_invoice_ppnbm_amount'     => (float) $invoice->getRawOriginal('tax_invoice_ppnbm_amount'),
        ];
    }
}
