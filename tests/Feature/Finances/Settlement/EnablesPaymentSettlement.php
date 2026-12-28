<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\SettlementReadiness;

trait EnablesPaymentSettlement {
    /** Menyalakan sakelar dengan syarat aktivasi yang dinyatakan terpenuhi (pemeriksa asli diuji `SettlementReadinessTest`). */
    protected function enableSettlement(): void {
        $this->app->bind(SettlementReadiness::class, fn () => new class implements SettlementReadiness
        {
            public function blockers(): array {
                return [];
            }

            public function notices(): array {
                return [];
            }
        });
        app(PaymentSettlementSwitch::class)->enable();
    }

    /**
     * Pembayaran valas yang disetujui selagi sakelar mati, seperti data sebelum keputusan 26 Desember 2026 (no. 1) yang kini
     * menolaknya. Datanya masih ada, jadi jurnal, daftar riwayat campuran, dan pembatalannya tetap diuji.
     */
    protected function approveLegacy(PaymentEntry $payment): PaymentEntry {
        $service = new class extends PaymentEntryService
        {
            protected function assertCurrencyCanBePosted(PaymentEntry $paymentEntry): void {}
        };
        $service->onApproved($payment->fresh());

        return $payment->fresh();
    }
}
