<?php

namespace App\Http\Requests\Finances;

use App\Models\Finances\SalesInvoice;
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

    /**
     * Tanggal Faktur Pajak yang akan diganti. Bila sasaran belum dapat ditentukan, tidak ada batas bawah di sini; service
     * menolaknya dengan pesan keadaan (`tax_invoice`).
     */
    protected function minimumDate(SalesInvoice $invoice): ?string {
        $entry = app(SalesInvoiceTaxInvoiceService::class)->replacementTarget($invoice)['entry'];

        return $entry?->tax_invoice_date?->toDateString() ?? '0001-01-01';
    }
}
