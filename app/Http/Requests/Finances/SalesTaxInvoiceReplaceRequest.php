<?php

namespace App\Http\Requests\Finances;

use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Masukan aksi "Catat Faktur Pajak pengganti" (spek finance-tax-invoice-issue, Requirement 4.4): isian yang sama dengan
 * `SalesTaxInvoiceRequest` ditambah alasan opsional. Tanggal pengganti adalah tanggal pembuatannya di Coretax: tidak
 * sebelum tanggal Faktur Pajak yang diganti dan tidak sesudah hari ini (U-FP-18); batas tanggal faktur tidak berlaku.
 */
class SalesTaxInvoiceReplaceRequest extends SalesTaxInvoiceRequest {
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            ...parent::rules(),
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function beforeMinimumMessageKey(): string {
        return 'finances/taxInvoice.errors.date_before_replaced';
    }

    /**
     * Tanggal Faktur Pajak yang akan diganti. Bila sasaran belum dapat ditentukan, atau berada pada faktur lintas amend yang
     * tidak boleh disentuh pengguna (izin hanya-milik-sendiri), tidak ada batas bawah di sini sehingga tanggalnya tidak
     * terbaca lewat pesan galat; service menolaknya dengan pesan keadaan (`tax_invoice`). Pemeriksaan cabang sasaran tidak
     * dicerminkan di sini: amend menyalin `branch_id`, sehingga sasaran lintas amend selalu satu cabang dengan faktur sendiri.
     */
    protected function minimumDate(SalesInvoice $invoice): ?string {
        $target = app(SalesInvoiceTaxInvoiceService::class)->replacementTarget($invoice);
        $other  = $target['invoice'];
        if ($other !== null && $other->getKey() !== $invoice->getKey() && ! FinancePermission::allows(SalesInvoice::class, 'issue_tax_invoice', $other)) {
            return '0001-01-01';
        }

        return $target['entry']?->tax_invoice_date?->toDateString() ?? '0001-01-01';
    }
}
