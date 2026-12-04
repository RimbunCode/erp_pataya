<?php

namespace App\Services\Finances\Settlement;

use App\Services\Finances\Currency\FxEngine;
use Throwable;

/**
 * Syarat aktivasi sakelar jurnal pelunasan (Finance Fase 4, Requirement 12.2). Gagal-tertutup: tiap pemeriksaan yang
 * tidak dapat dijalankan sampai selesai menjadi penghalang. Tidak ada jalan pintas. Read-only.
 *
 * - rekonsiliasi sub-ledger (a)-(d) hijau sampai tanggal transaksi terjauh;
 * - backfill pihak selesai (tidak ada baris yang masih akan diisinya);
 * - tidak ada pembayaran lama tanpa baris alokasi (R3, R4);
 * - tidak ada invoice beriwayat campuran (`MixedSettlementHistory`, termasuk yang lunas; A1, Q-T7-1);
 * - tidak ada retur terposting tanpa nota kredit aktif yang faktur asalnya masih bersisa (D3, Q-T9-3). Yang tidak
 *   mungkin mengurangi faktur asalnya hanya diberitahukan (J2).
 */
final class VerifiedSettlementReadiness implements SettlementReadiness {
    /** Jumlah contoh per syarat pada pesan; jumlah totalnya selalu disebut. */
    private const SAMPLES = 20;

    public function __construct(private readonly FxEngine $fx) {}

    public function blockers(): array {
        $blockers = [];

        $this->prove($blockers, 'base_currency', function (array &$found): void {
            if ((string) $this->fx->baseCurrency() === '') {
                $found[] = __('finances/paymentAllocation.activation.base_currency_missing');
            }
        });

        $this->prove($blockers, 'reconciliation', function (array &$found): void {
            $service = app(SubledgerReconciliationService::class);
            $report  = $service->run($service->latestActivityDay(), includeReturns: false, limit: self::SAMPLES);
            foreach ($report['checks'] as $check => $result) {
                if ($result['count'] > 0) {
                    $heading = __('finances/paymentAllocation.activation.reconciliation', [
                        'check' => __("finances/paymentAllocation.reconciliation.checks.{$check}"),
                        'count' => $result['count'],
                    ]);
                    $this->list($found, $heading, $result['samples'], $result['count']);
                }
            }
        });

        $this->prove($blockers, 'party_backfill', function (array &$found): void {
            $report = app(PartyLineBackfillService::class)->run(dryRun: true);
            if ($report['filled'] > 0) {
                $found[] = __('finances/paymentAllocation.activation.party_backfill', ['count' => $report['filled']]);
            }
        });

        $this->prove($blockers, 'legacy_payments', function (array &$found): void {
            [$count, $samples] = $this->sample(app(AllocationBackfillService::class)->pendingPayments());
            if ($count > 0) {
                $this->list($found, __('finances/paymentAllocation.activation.legacy_payments', ['count' => $count]), $samples, $count);
            }
        });

        // Hasil kosong baru bermakna bila tidak ada pembayaran lama tanpa baris alokasi (diperiksa di atas).
        $this->prove($blockers, 'mixed_history', function (array &$found): void {
            $mixed = app(MixedSettlementHistory::class)->invoices();
            if ($mixed->isNotEmpty()) {
                $lines = $mixed->take(self::SAMPLES)->map(fn (array $invoice): string => __('finances/paymentAllocation.activation.mixed_line', [
                    'invoice'  => class_basename($invoice['type']) . ' ' . ($invoice['code'] ?? $invoice['id']),
                    'payments' => implode(', ', $invoice['payments']),
                ]))->values()->all();
                $this->list($found, __('finances/paymentAllocation.activation.mixed_history', ['count' => $mixed->count()]), $lines, $mixed->count());
            }
        });

        $this->prove($blockers, 'returns', function (array &$found): void {
            [$count, $samples] = $this->returnLines(fn (ReturnCreditAssessment $assessment): bool => $assessment->blocksActivation());
            if ($count > 0) {
                $this->list($found, __('finances/paymentAllocation.activation.returns', ['count' => $count]), $samples, $count);
            }
        });

        return $blockers;
    }

    public function notices(): array {
        $notices = [];
        $this->prove($notices, 'returns', function (array &$found): void {
            [$count, $samples] = $this->returnLines(fn (ReturnCreditAssessment $assessment): bool => $assessment->status === ReturnCreditAssessment::IMPOSSIBLE);
            if ($count > 0) {
                $this->list($found, __('finances/paymentAllocation.activation.impossible_returns', ['count' => $count]), $samples, $count);
            }
        });

        return $notices;
    }

    /**
     * Menjalankan satu pemeriksaan; galat apa pun dilaporkan dan menjadi pesan "tidak dapat dibuktikan".
     *
     * @param  list<string>  $messages
     * @param  callable(list<string>&): void  $run
     */
    private function prove(array &$messages, string $check, callable $run): void {
        try {
            $run($messages);
        } catch (Throwable $e) {
            report($e);
            $messages[] = __('finances/paymentAllocation.activation.check_failed', [
                'check' => __("finances/paymentAllocation.activation.check_names.{$check}"),
                'error' => class_basename($e),
            ]);
        }
    }

    /**
     * @param  callable(ReturnCreditAssessment): bool  $wanted
     * @return array{0: int, 1: list<string>}
     */
    private function returnLines(callable $wanted): array {
        $audit       = app(ReturnCreditAudit::class);
        $allocations = app(PaymentAllocationService::class);
        $count       = 0;
        $samples     = [];
        foreach ($audit->candidates() as $return) {
            $assessment = $allocations->assessReturnCredit($return);
            // Baris laporan (beserta query-nya) hanya dibentuk untuk contoh yang ditampilkan.
            if ($wanted($assessment) && ++$count <= self::SAMPLES) {
                $samples[] = $audit->describe($return, $assessment);
            }
        }

        return [$count, $samples];
    }

    /**
     * @param  iterable<string>  $lines
     * @return array{0: int, 1: list<string>} jumlah seluruhnya dan contoh pertama
     */
    private function sample(iterable $lines): array {
        $count   = 0;
        $samples = [];
        foreach ($lines as $line) {
            if (++$count <= self::SAMPLES) {
                $samples[] = $line;
            }
        }

        return [$count, $samples];
    }

    /**
     * @param  list<string>  $messages
     * @param  list<string>  $samples
     */
    private function list(array &$messages, string $heading, array $samples, int $count): void {
        $messages[] = $heading;
        foreach ($samples as $sample) {
            $messages[] = "- {$sample}";
        }
        if ($count > \count($samples)) {
            $messages[] = __('finances/paymentAllocation.activation.more', ['count' => $count - \count($samples)]);
        }
    }
}
