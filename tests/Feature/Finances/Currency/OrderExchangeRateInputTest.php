<?php

namespace Tests\Feature\Finances\Currency;

use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Http\Requests\Sales\SalesOrderRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Kurs PO/SO memakai `ExchangeRateInputRules` seperti faktur (keputusan pemilik produk 13 Desember 2026): kurs PO kini
 * menentukan taksiran layer stok dan nilai aset, kurs SO memengaruhi nilai dasar faktur penjualan.
 */
class OrderExchangeRateInputTest extends TestCase {
    use RefreshDatabase;

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function rates(): array {
        return [
            'kosong'         => [null, true],
            'valid'          => ['15000.12345678', true],
            'nol'            => [0, false],
            'negatif'        => [-5, false],
            'terlalu besar'  => ['1000000000000', false],
            'sembilan digit' => ['1.123456789', false],
            'notasi ilmiah'  => ['1e3', false],
        ];
    }

    #[DataProvider('rates')]
    public function test_purchase_order_exchange_rate_rule(mixed $rate, bool $valid): void {
        $this->assertSame($valid, $this->passes(PurchaseOrderRequest::class, $rate));
    }

    #[DataProvider('rates')]
    public function test_sales_order_exchange_rate_rule(mixed $rate, bool $valid): void {
        $this->assertSame($valid, $this->passes(SalesOrderRequest::class, $rate));
    }

    /**
     * @param  class-string  $request
     */
    private function passes(string $request, mixed $rate): bool {
        $instance = $request::create('/', 'POST', ['exchange_rate' => $rate]);
        $instance->setContainer(app());

        return Validator::make(['exchange_rate' => $rate], ['exchange_rate' => $instance->rules()['exchange_rate']])->passes();
    }
}
