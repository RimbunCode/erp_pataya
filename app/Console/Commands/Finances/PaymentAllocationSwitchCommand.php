<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\SettlementReadiness;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Jalur operator untuk sakelar jurnal pelunasan (Finance Fase 4, Requirement 12.1-12.2; Rollout langkah 4): melihat,
 * menyalakan, mematikan, dan mengatur toleransi selisih kecil. Menyalakan ditolak selama syarat aktivasi belum terbukti.
 */
class PaymentAllocationSwitchCommand extends Command {
    protected $signature = 'finance:payment-allocation
        {action=status : status, enable, atau disable}
        {--tolerance= : Toleransi selisih kecil dalam mata uang dasar (finance_payment_tolerance); 0 = tidak aktif}';
    protected $description = 'Lihat atau ubah sakelar jurnal pelunasan (finance_payment_allocation_enabled) dan toleransinya';

    public function handle(PaymentSettlementSwitch $switch): int {
        $action = (string) $this->argument('action');
        if (! \in_array($action, ['status', 'enable', 'disable'], true)) {
            $this->error('Aksi tidak dikenal; gunakan status, enable, atau disable.');

            return self::INVALID;
        }

        try {
            if ($this->option('tolerance') !== null) {
                $switch->setTolerance((string) $this->option('tolerance'));
            }
            match ($action) {
                'enable'  => $switch->enable(),
                'disable' => $switch->disable(),
                default   => null,
            };
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }

        $this->info('finance_payment_allocation_enabled: ' . ($switch->isEnabled() ? 'true' : 'false'));
        $this->info('finance_payment_tolerance: ' . $switch->tolerance());
        $this->report($action, $switch->isEnabled(), app(SettlementReadiness::class));

        return self::SUCCESS;
    }

    /**
     * `status` selagi sakelar mati menampilkan penghalang aktivasi saat ini; `status` dan `enable` menampilkan hal yang
     * tidak menghalangi (retur yang tidak mungkin mengurangi faktur asalnya).
     */
    private function report(string $action, bool $enabled, SettlementReadiness $readiness): void {
        if ($action === 'status' && ! $enabled) {
            $blockers = $readiness->blockers();
            if ($blockers === []) {
                $this->info('Tidak ada penghalang aktivasi.');
            } else {
                $this->warn('Penghalang aktivasi:');
                foreach ($blockers as $blocker) {
                    $this->line($blocker);
                }
            }
        }
        if ($action === 'enable' || ($action === 'status' && ! $enabled)) {
            foreach ($readiness->notices() as $notice) {
                $this->line($notice);
            }
        }
    }
}
