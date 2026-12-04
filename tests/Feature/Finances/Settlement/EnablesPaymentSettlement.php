<?php

namespace Tests\Feature\Finances\Settlement;

use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\SettlementReadiness;

trait EnablesPaymentSettlement {
    /** Menyalakan sakelar dengan syarat aktivasi yang dinyatakan terpenuhi (pemeriksa asli baru ada di Task 9). */
    protected function enableSettlement(): void {
        $this->app->bind(SettlementReadiness::class, fn () => new class implements SettlementReadiness
        {
            public function blockers(): array {
                return [];
            }
        });
        app(PaymentSettlementSwitch::class)->enable();
    }
}
