<?php

namespace Tests\Unit\Finances\Settlement;

use App\Exceptions\Finances\UnsupportedCurrencyCombinationException;
use App\Services\Finances\Settlement\SettlementAmounts;
use App\Services\Finances\Settlement\SettlementCalculator;
use Brick\Math\BigDecimal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Finance Fase 4, Task 6.2 (Requirement 7.4, 7.5, 7.7; P-2): tabel kasus `SettlementCalculator`.
 */
class SettlementCalculatorTest extends TestCase {
    private function calculate(
        string $direction = 'receive',
        string $invoiceCurrency = 'USD',
        string $paymentCurrency = 'USD',
        string $allocated = '1000',
        ?string $paid = null,
        string $invoiceRate = '15500',
        string $paymentRate = '15800',
        int $minorUnit = 2,
        string $base = 'IDR',
    ): SettlementAmounts {
        return (new SettlementCalculator)->calculate($direction, $invoiceCurrency, $paymentCurrency, $base, $allocated, $paid ?? $allocated, $invoiceRate, $paymentRate, $minorUnit);
    }

    /**
     * Argumen: arah, mata uang invoice, mata uang pembayaran, dialokasikan, jumlah bayar, kurs invoice, kurs bayar,
     * minor unit dasar, lalu harapan base_at_invoice, base_at_payment, realized_fx.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: int, 8: string, 9: string, 10: string}>
     */
    public static function cases(): array {
        return [
            'dasar receive'                  => ['receive', 'IDR', 'IDR', '1000000', '1000000', '1', '1', 2, '1000000.00', '1000000.00', '0.00'],
            'dasar pay'                      => ['pay', 'IDR', 'IDR', '250000.5', '250000.5', '1', '1', 2, '250000.50', '250000.50', '0.00'],
            'dasar mengabaikan kurs masukan' => ['receive', 'IDR', 'IDR', '100', '100', '15000', '15000', 2, '100.00', '100.00', '0.00'],
            'G1 receive untung'              => ['receive', 'USD', 'USD', '1000', '1000', '15500', '15800', 2, '15500000.00', '15800000.00', '300000.00'],
            'G2 receive rugi'                => ['receive', 'USD', 'USD', '1000', '1000', '15500', '15200', 2, '15500000.00', '15200000.00', '-300000.00'],
            'pay kurs naik = rugi'           => ['pay', 'USD', 'USD', '1000', '1000', '15500', '15800', 2, '15500000.00', '15800000.00', '-300000.00'],
            'pay kurs turun = untung'        => ['pay', 'USD', 'USD', '1000', '1000', '15500', '15200', 2, '15500000.00', '15200000.00', '300000.00'],
            'kurs sama = nol'                => ['receive', 'USD', 'USD', '12.34', '12.34', '15500', '15500', 2, '191270.00', '191270.00', '0.00'],
            'asing dibayar dasar, untung'    => ['receive', 'USD', 'IDR', '1000', '15750000', '15500', '999', 2, '15500000.00', '15750000.00', '250000.00'],
            'asing dibayar dasar, pay rugi'  => ['pay', 'USD', 'IDR', '1000', '15750000', '15500', '999', 2, '15500000.00', '15750000.00', '-250000.00'],
            'minor unit 0, HALF_UP'          => ['receive', 'USD', 'USD', '1', '1', '100.5', '101.4999', 0, '101', '101', '0'],
            'minor unit 0 pay'               => ['pay', 'USD', 'USD', '3', '3', '0.5', '0.1', 0, '2', '0', '2'],
            'pembulatan sebelum selisih'     => ['receive', 'USD', 'USD', '1', '1', '1.005', '1.0149', 2, '1.01', '1.01', '0.00'],
            'kurs 8 desimal'                 => ['receive', 'USD', 'USD', '100', '100', '15432.12345678', '15432.12345679', 4, '1543212.3457', '1543212.3457', '0.0000'],
        ];
    }

    #[DataProvider('cases')]
    public function test_amounts_per_currency_combination_and_direction(
        string $direction,
        string $invoiceCurrency,
        string $paymentCurrency,
        string $allocated,
        string $paid,
        string $invoiceRate,
        string $paymentRate,
        int $minorUnit,
        string $baseAtInvoice,
        string $baseAtPayment,
        string $realizedFx,
    ): void {
        $result = $this->calculate($direction, $invoiceCurrency, $paymentCurrency, $allocated, $paid, $invoiceRate, $paymentRate, $minorUnit);

        $this->assertSame($baseAtInvoice, $result->baseAtInvoiceRate);
        $this->assertSame($baseAtPayment, $result->baseAtPaymentRate);
        $this->assertSame($realizedFx, $result->realizedFx);
    }

    public function test_base_currency_sides_always_store_rate_one(): void {
        $base = $this->calculate(invoiceCurrency: 'IDR', paymentCurrency: 'IDR', invoiceRate: '0', paymentRate: '15000');
        $this->assertSame(['1.00000000', '1.00000000'], [$base->invoiceRate, $base->paymentRate]);

        $converted = $this->calculate(paymentCurrency: 'IDR', paid: '15750000', paymentRate: '0');
        $this->assertSame(['15500.00000000', '1.00000000'], [$converted->invoiceRate, $converted->paymentRate]);
    }

    /**
     * P-2: untuk kombinasi acak berseed, selisih kas dan piutang/utang tepat sama dengan `realized_fx` bertanda menurut
     * arah, dan nol bila kurs sama.
     */
    public function test_p2_realized_fx_is_the_exact_signed_difference_for_random_inputs(): void {
        mt_srand(20261204);

        try {
            for ($i = 0; $i < 300; $i++) {
                $direction = mt_rand(0, 1) === 1 ? 'receive' : 'pay';
                $minorUnit = [0, 2][mt_rand(0, 1)];
                $allocated = mt_rand(1, 5_000_000) . '.' . str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT);
                $invoice   = mt_rand(1, 20000) . '.' . str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT);
                $payment   = mt_rand(0, 4) === 0 ? $invoice : mt_rand(1, 20000) . '.' . str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT);

                $result     = $this->calculate($direction, 'USD', 'USD', $allocated, null, $invoice, $payment, $minorUnit);
                $difference = BigDecimal::of($result->baseAtPaymentRate)->minus($result->baseAtInvoiceRate);
                $expected   = $direction === 'receive' ? $difference : $difference->negated();

                $this->assertTrue($expected->isEqualTo($result->realizedFx), "Kasus {$i}: {$expected} != {$result->realizedFx}");
                if ($payment === $invoice) {
                    $this->assertTrue(BigDecimal::of($result->realizedFx)->isZero(), "Kasus {$i}: kurs sama harus nol.");
                }
            }
        } finally {
            mt_srand();
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unsupportedCombinations(): array {
        return [
            'tiga mata uang'              => ['USD', 'EUR'],
            'invoice dasar dibayar asing' => ['IDR', 'USD'],
        ];
    }

    #[DataProvider('unsupportedCombinations')]
    public function test_unsupported_currency_combinations_are_rejected(string $invoiceCurrency, string $paymentCurrency): void {
        $this->expectException(UnsupportedCurrencyCombinationException::class);

        $this->calculate(invoiceCurrency: $invoiceCurrency, paymentCurrency: $paymentCurrency);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidInputs(): array {
        return [
            'arah tak dikenal'               => [['direction' => 'internal_transfer']],
            'alokasi nol'                    => [['allocated' => '0']],
            'alokasi negatif'                => [['allocated' => '-1']],
            'jumlah bayar nol'               => [['paymentCurrency' => 'IDR', 'paid' => '0']],
            'bukan angka'                    => [['allocated' => '1e3']],
            'kurs invoice asing nol'         => [['invoiceRate' => '0']],
            'kurs pembayaran asing negatif'  => [['paymentRate' => '-1']],
            'mata uang sama, jumlah beda'    => [['allocated' => '10', 'paid' => '11']],
            'minor unit di luar skala kolom' => [['minorUnit' => 5]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_inputs_are_rejected(array $overrides): void {
        $this->expectException(InvalidArgumentException::class);

        $this->calculate(...$overrides);
    }
}
