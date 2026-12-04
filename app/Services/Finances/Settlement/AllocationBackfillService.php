<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentAllocation;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Pemindahan data lama ke alokasi (Finance Fase 4, Task 9.1; Requirement 10.1-10.3, 10.5). Mengatur urutan dan laporan
 * saja: seluruh penulisan lewat `PaymentAllocationService`.
 *
 * Urutan: (1) menautkan jurnal pada alokasi `invoice` yang `journal_id`-nya kosong, (2) memindahkan pembayaran lama per
 * dokumen, (3) memindahkan retur menjadi nota kredit. Retur sesudah pembayaran karena sisa dan riwayat faktur asal
 * bergantung pada alokasinya. Dibaca per kelompok dengan kursor, satu transaksi per dokumen atau retur, sehingga aman
 * diulang sesudah gagal di tengah.
 */
final class AllocationBackfillService {
    public function __construct(
        private readonly PaymentAllocationService $allocations,
        private readonly ReturnCreditAudit $returns,
    ) {}

    /**
     * @param  Closure(string): void  $report  satu baris temuan terjemahan; tidak ditahan di memori
     * @param  bool  $restoreReversed  pasang lagi nota kredit yang pernah dibalik (keputusan 4 Desember 2026, J1)
     * @return array{
     *     journals: array{linked: int, unlinked: int},
     *     payments: array{moved: int, skipped: int, with_warnings: int},
     *     returns: array{moved: int, blocked: int, impossible: int, not_posted: int, nothing: int}
     * }
     */
    public function run(bool $dryRun, bool $restoreReversed, int $chunk, Closure $report): array {
        return [
            'journals' => $this->linkJournals($dryRun, $chunk, $report),
            'payments' => $this->movePayments($dryRun, $chunk, $report),
            'returns'  => $this->moveReturns($dryRun, $restoreReversed, $chunk, $report),
        ];
    }

    /**
     * Pembayaran lama yang belum dipindahkan beserta alasannya (Requirement 12.2c; keputusan 4 Desember 2026, R4).
     * Tidak menulis apa pun.
     *
     * @return iterable<string>
     */
    public function pendingPayments(int $chunk = 500): iterable {
        foreach ($this->legacyDocuments($chunk) as [$type, $id]) {
            $plan = $this->allocations->backfillLegacyPayments($type, $id, dryRun: true);
            foreach ($plan['payments'] as $payment) {
                yield $this->paymentLine($type, $id, $plan, $payment, $payment['problem'] ?? 'movable');
            }
        }
    }

    /**
     * @return array{linked: int, unlinked: int}
     */
    private function linkJournals(bool $dryRun, int $chunk, Closure $report): array {
        $summary = ['linked' => 0, 'unlinked' => 0];
        $cursor  = '';
        do {
            $ids = DB::table('payment_allocations')
                ->where('kind', PaymentAllocation::KIND_INVOICE)
                ->where('status', PaymentAllocation::STATUS_ACTIVE)
                ->whereNull('journal_id')
                ->where('payment_entry_id', '>', $cursor)
                ->select('payment_entry_id')
                ->distinct()
                ->orderBy('payment_entry_id')
                ->limit($chunk)
                ->pluck('payment_entry_id');

            foreach ($ids as $id) {
                $cursor  = (string) $id;
                $outcome = $this->allocations->backfillPaymentJournal($cursor, $dryRun);
                if ($outcome === 'linked') {
                    $summary['linked']++;
                } elseif ($outcome !== 'skipped') {
                    $summary['unlinked']++;
                    $report(__('finances/paymentAllocation.backfill.journal_line', [
                        'payment' => (string) (DB::table('payment_entries')->where('id', $cursor)->value('code') ?? $cursor),
                        'reason'  => __("finances/paymentAllocation.backfill.warnings.{$outcome}"),
                    ]));
                }
            }
        } while ($ids->count() === $chunk);

        return $summary;
    }

    /**
     * @return array{moved: int, skipped: int, with_warnings: int}
     */
    private function movePayments(bool $dryRun, int $chunk, Closure $report): array {
        $summary = ['moved' => 0, 'skipped' => 0, 'with_warnings' => 0];
        foreach ($this->legacyDocuments($chunk) as [$type, $id]) {
            $result = $this->allocations->backfillLegacyPayments($type, $id, $dryRun);
            if ($result['warnings'] !== []) {
                $report(__('finances/paymentAllocation.backfill.document_line', [
                    'document' => $this->documentLabel($type, $id, $result['document_code']),
                    'payments' => implode(', ', array_map(fn (array $payment): string => (string) ($payment['code'] ?? $payment['id']), $result['payments'])),
                    'reason'   => $this->warnings($result['warnings'], $result),
                ]));
            }
            foreach ($result['payments'] as $payment) {
                if ($payment['problem'] !== null) {
                    $summary['skipped']++;
                    $report($this->paymentLine($type, $id, $result, $payment, $payment['problem']));

                    continue;
                }
                $summary['moved']++;
                if ($payment['warnings'] !== []) {
                    $summary['with_warnings']++;
                    $report(__('finances/paymentAllocation.backfill.payment_line', [
                        'payment'  => (string) ($payment['code'] ?? $payment['id']),
                        'document' => $this->documentLabel($type, $id, $result['document_code']),
                        'amount'   => $payment['amount'],
                        'reason'   => $this->warnings($payment['warnings'], $result),
                    ]));
                }
            }
        }

        return $summary;
    }

    /**
     * @return array{moved: int, blocked: int, impossible: int, not_posted: int, nothing: int}
     */
    private function moveReturns(bool $dryRun, bool $restoreReversed, int $chunk, Closure $report): array {
        $summary = ['moved' => 0, 'blocked' => 0, 'impossible' => 0, 'not_posted' => 0, 'nothing' => 0];
        // Dry-run tidak menulis, jadi nota kredit yang direncanakan dikurangkan sendiri dari sisa faktur asalnya.
        $planned = [];
        foreach ($this->returns->candidates($chunk) as $return) {
            $original = (string) $return->getAttribute('return_against_id');
            try {
                $assessment = $dryRun
                    ? $this->allocations->assessReturnCredit($return, $planned[$original] ?? null, $restoreReversed, assumeLegacyMigrated: true)
                    : $this->allocations->backfillReturnCredit($return, $restoreReversed);
            } catch (Throwable $e) {
                throw $this->returnFailure($return, $e);
            }
            if ($dryRun && $assessment->status === ReturnCreditAssessment::MOVABLE) {
                $planned[$original] = ($planned[$original] ?? BigDecimal::zero())->plus($assessment->amount);
            }

            $key = match ($assessment->status) {
                ReturnCreditAssessment::MOVABLE, ReturnCreditAssessment::MOVED => 'moved',
                ReturnCreditAssessment::BLOCKED                                => 'blocked',
                ReturnCreditAssessment::IMPOSSIBLE                             => 'impossible',
                ReturnCreditAssessment::NOTHING                                => 'nothing',
                default                                                        => $assessment->reason === 'not_posted' ? 'not_posted' : null,
            };
            if ($key === null) {
                continue;
            }
            $summary[$key]++;
            if ($key !== 'nothing') {
                $report($this->returns->describe($return, $assessment));
            }
        }

        return $summary;
    }

    /** Galat tak terduga pada satu retur, dengan retur yang menyebabkannya. */
    private function returnFailure(Model $return, Throwable $e): RuntimeException {
        $originalId = (string) $return->getAttribute('return_against_id');
        // Database bisa jadi penyebabnya: kegagalan membaca kode faktur asal tidak boleh menutupi galat aslinya.
        $original = rescue(fn () => DB::table($return->getTable())->where('id', $originalId)->value('code'), report: false);

        return new RuntimeException(__('finances/paymentAllocation.backfill.return_failed', [
            'type'     => class_basename($return),
            'return'   => (string) ($return->getAttribute('code') ?? $return->getKey()),
            'original' => (string) ($original ?? $originalId),
            'error'    => $e->getMessage(),
        ]), previous: $e);
    }

    /**
     * Dokumen yang masih punya pembayaran lama, urut jenis lalu id. Kursor keyset: dokumen yang dilewati tidak dibaca
     * ulang pada jalan yang sama.
     *
     * @return iterable<array{0: string, 1: string}>
     */
    private function legacyDocuments(int $chunk): iterable {
        $cursor = null;
        do {
            $documents = $this->allocations->legacyPaymentsQuery()
                ->when($cursor !== null, fn (Builder $query) => $query->where(fn (Builder $after) => $after
                    ->where('p.paymentable_type', '>', $cursor[0])
                    ->orWhere(fn (Builder $same) => $same->where('p.paymentable_type', $cursor[0])->where('p.paymentable_id', '>', $cursor[1]))))
                ->select(['p.paymentable_type', 'p.paymentable_id'])
                ->distinct()
                ->orderBy('p.paymentable_type')
                ->orderBy('p.paymentable_id')
                ->limit($chunk)
                ->get();

            foreach ($documents as $document) {
                $cursor = [(string) $document->paymentable_type, (string) $document->paymentable_id];
                yield $cursor;
            }
        } while ($documents->count() === $chunk);
    }

    /**
     * @param  array{document_code: string|null, paid: string|null, total: string|null}  $result  hasil `backfillLegacyPayments()`
     * @param  array{id: string, code: string|null, amount: string}  $payment
     */
    private function paymentLine(string $type, string $id, array $result, array $payment, string $problem): string {
        return __('finances/paymentAllocation.backfill.payment_line', [
            'payment'  => (string) ($payment['code'] ?? $payment['id']),
            'document' => $this->documentLabel($type, $id, $result['document_code']),
            'amount'   => $payment['amount'],
            'reason'   => __("finances/paymentAllocation.backfill.problems.{$problem}", $this->figures($result)),
        ]);
    }

    /**
     * @param  array{paid: string|null, total: string|null}  $result
     * @return array{paid: string, total: string} total terbayar dokumen dan jumlah alokasi sesudah pemindahan
     */
    private function figures(array $result): array {
        return ['paid' => (string) $result['paid'], 'total' => (string) $result['total']];
    }

    private function documentLabel(string $type, string $id, ?string $code): string {
        return class_basename($type) . ' ' . ($code ?? $id);
    }

    /**
     * @param  list<string>  $warnings
     * @param  array{paid: string|null, total: string|null}  $result
     */
    private function warnings(array $warnings, array $result): string {
        return implode('; ', array_map(fn (string $warning): string => __("finances/paymentAllocation.backfill.warnings.{$warning}", $this->figures($result)), $warnings));
    }
}
