<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\FinanceSetting;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Currency\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * Sakelar jurnal pelunasan `finance_payment_allocation_enabled` dan toleransi `finance_payment_tolerance` (Finance
 * Fase 4, Requirement 7.8, 12.1-12.2). Mati (default): Payment Entry diposting rule Fase 2. Nyala: rule
 * `payment_settlement`.
 *
 * Kedua kolom hanya ditulis lewat `SettingsService::updateInternal()` (bukan form pengaturan umum), yang menolak
 * menyalakan sakelar selama `SettlementReadiness` masih punya penghalang. Mematikan selalu boleh.
 */
final class PaymentSettlementSwitch {
    public function __construct(private readonly SettingsService $settings) {}

    /** Dibaca langsung dari database (tanpa memo) agar perubahan dari proses lain terlihat pada persetujuan berikutnya. */
    public function isEnabled(): bool {
        return (bool) $this->settings->getForRead(FinanceSetting::class)->payment_allocation_enabled;
    }

    /** @return string toleransi dalam mata uang dasar, 4 desimal */
    public function tolerance(): string {
        $value = $this->settings->getForRead(FinanceSetting::class)->payment_tolerance;

        return Decimal::roundHalfUp(Decimal::normalize($value ?? 0), 4);
    }

    /**
     * @throws ValidationException pada `payment_allocation_enabled` bila syarat aktivasi belum terbukti
     */
    public function enable(): void {
        $this->settings->updateInternal(FinanceSetting::class, ['payment_allocation_enabled' => true]);
    }

    public function disable(): void {
        $this->settings->updateInternal(FinanceSetting::class, ['payment_allocation_enabled' => false]);
    }

    /**
     * @throws ValidationException bila bukan angka tidak negatif dengan paling banyak 4 desimal
     */
    public function setTolerance(string $tolerance): void {
        $this->settings->updateInternal(FinanceSetting::class, ['payment_tolerance' => $tolerance]);
    }
}
