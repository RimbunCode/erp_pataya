<?php

namespace Tests\Unit\Finances\Settlement;

use App\Enums\FormStatus;
use App\Services\Finances\Settlement\PaymentStatusResolver;
use PHPUnit\Framework\TestCase;

/**
 * Status pembayaran dihitung dengan desimal presisi: selisih biner float tidak menggeser status.
 */
class PaymentStatusResolverTest extends TestCase {
    public function test_settled_adds_without_binary_drift(): void {
        $this->assertSame('0.3000', (string) PaymentStatusResolver::settled(0.1, 0.2));
        $this->assertSame('0.3000', (string) PaymentStatusResolver::settled('0.1', '0.2'));
        $this->assertSame('100.0000', (string) PaymentStatusResolver::settled(33.3333, 66.6667));
    }

    public function test_small_binary_difference_still_counts_as_fully_paid(): void {
        $this->assertSame(FormStatus::PAID, PaymentStatusResolver::resolve(PaymentStatusResolver::settled(0.1, 0.2), 0.3));
        $this->assertSame(FormStatus::PAID, PaymentStatusResolver::resolve(0.1 + 0.2, 0.3));
    }

    public function test_partial_unpaid_and_overpaid_cases(): void {
        $this->assertSame(FormStatus::PARTIALLY_PAID, PaymentStatusResolver::resolve('0.2999', '0.3'));
        $this->assertSame(FormStatus::UNPAID, PaymentStatusResolver::resolve(0, 100));
        $this->assertSame(FormStatus::UNPAID, PaymentStatusResolver::resolve('0.00004', 100));
        $this->assertSame(FormStatus::PAID, PaymentStatusResolver::resolve(150, 100));
        $this->assertSame(FormStatus::PAID, PaymentStatusResolver::resolve('99.99996', '100'));
    }

    public function test_null_amounts_are_treated_as_zero(): void {
        $this->assertSame(FormStatus::PAID, PaymentStatusResolver::resolve(null, null));
        $this->assertSame('5.0000', (string) PaymentStatusResolver::settled(null, 5));
    }
}
