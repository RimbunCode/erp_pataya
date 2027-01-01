<?php

namespace Tests\Feature\Finances;

use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 1 Januari 2027: nomor faktur pemasok (`supplier_invoice`) wajib diisi pada Purchase Invoice
 * (termasuk retur) dengan batas panjang sesuai kolom VARCHAR(255) database.
 */
class PurchaseInvoiceSupplierInvoiceTest extends TestCase {
    /** @return array<string, mixed> */
    private function supplierInvoiceRule(): array {
        return ['supplier_invoice' => (new PurchaseInvoiceRequest)->rules()['supplier_invoice']];
    }

    public function test_supplier_invoice_is_required_and_bounded_to_column_length(): void {
        $rules = $this->supplierInvoiceRule();

        foreach ([
            'hilang'  => [],
            'null'    => ['supplier_invoice' => null],
            'kosong'  => ['supplier_invoice' => ''],
            'array'   => ['supplier_invoice' => ['INV-1']],
            'panjang' => ['supplier_invoice' => str_repeat('A', 256)],
        ] as $case => $payload) {
            $validator = Validator::make($payload, $rules);
            $this->assertTrue($validator->fails(), "Kasus {$case} harus ditolak.");
            $this->assertArrayHasKey('supplier_invoice', $validator->errors()->toArray(), "Galat kasus {$case} harus pada supplier_invoice.");
        }

        foreach ([
            'normal'    => ['supplier_invoice' => 'INV/SUP/2027/0001'],
            'batas_255' => ['supplier_invoice' => str_repeat('A', 255)],
        ] as $case => $payload) {
            $validator = Validator::make($payload, $rules);
            $this->assertFalse($validator->fails(), "Kasus {$case} harus diterima: " . json_encode($validator->errors()->toArray()));
        }
    }

    public function test_return_purchase_invoice_also_requires_supplier_invoice(): void {
        $request = PurchaseInvoiceRequest::create('/', 'POST', [
            'is_return'      => true,
            'return_against' => ['id' => '01j00000000000000000000000'],
        ]);

        $validator = Validator::make(
            ['is_return' => true, 'return_against' => ['id' => '01j00000000000000000000000']],
            ['supplier_invoice' => $request->rules()['supplier_invoice']],
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('supplier_invoice', $validator->errors()->toArray());
    }

    public function test_supplier_invoice_error_uses_localized_attribute_label(): void {
        $rules = $this->supplierInvoiceRule();

        foreach (['id' => 'faktur pemasok', 'en' => 'supplier invoice'] as $locale => $expectedLabel) {
            App::setLocale($locale);
            $validator = Validator::make([], $rules);

            $this->assertTrue($validator->fails());
            $this->assertStringContainsString($expectedLabel, $validator->errors()->first('supplier_invoice'));
        }
    }
}
