<?php

namespace Tests\Feature\Finances;

use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 13 Desember 2026 (K6): faktur penjualan/pembelian wajib punya pelanggan/pemasok, ditolak
 * saat simpan dengan pesan i18n sendiri (id/en).
 */
class InvoicePartyRequiredTest extends TestCase {
    use RefreshDatabase;

    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function requests(): array {
        return [
            'sales invoice'    => [SalesInvoiceRequest::class, 'customer.id', 'customer_required'],
            'purchase invoice' => [PurchaseInvoiceRequest::class, 'supplier.id', 'supplier_required'],
        ];
    }

    #[DataProvider('requests')]
    public function test_invoice_without_party_is_rejected_with_localized_message(string $requestClass, string $field, string $key): void {
        $file = $requestClass === SalesInvoiceRequest::class ? 'salesInvoice' : 'purchaseInvoice';

        foreach (['id', 'en'] as $locale) {
            App::setLocale($locale);
            $request   = new $requestClass;
            $validator = Validator::make([], $request->rules(), $request->messages());

            $this->assertTrue($validator->fails());
            $this->assertSame(__("finances/{$file}.errors.{$key}"), $validator->errors()->first($field));
            $this->assertNotSame("finances/{$file}.errors.{$key}", $validator->errors()->first($field));
        }
    }
}
