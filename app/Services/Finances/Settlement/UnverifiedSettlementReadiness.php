<?php

namespace App\Services\Finances\Settlement;

/**
 * Pemeriksa bawaan sebelum Task 9: `finance:reconcile-subledger` dan `finance:backfill-allocations` belum ada, jadi
 * syarat Requirement 12.2 tidak dapat dibuktikan dan aktivasi selalu ditolak. Task 9 mengganti binding
 * `SettlementReadiness` di `AppServiceProvider` dengan pemeriksa yang membuktikan semuanya; jangan membuat kelas ini
 * mengembalikan daftar kosong.
 */
final class UnverifiedSettlementReadiness implements SettlementReadiness {
    public function blockers(): array {
        return [
            __('finances/paymentAllocation.activation.reconciliation_unverified'),
            __('finances/paymentAllocation.activation.backfill_unverified'),
        ];
    }
}
