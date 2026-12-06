<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Retur yang disetujui tetapi tidak punya nota kredit aktif (Finance Fase 4, Requirement 9.1(e), 10.5, 12.2(e)): satu
 * daftar calon untuk backfill, rekonsiliasi, dan readiness. Penilaiannya milik `PaymentAllocationService`. Read-only.
 * Tanpa saringan data contoh dan cabang; retur terhapus atau dibatalkan tidak termasuk.
 */
final class ReturnCreditAudit {
    private const TYPES = [SalesInvoice::class, PurchaseInvoice::class];

    /**
     * Urut jenis lalu id, dibaca per kelompok.
     *
     * @return iterable<Model>
     */
    public function candidates(int $chunk = 500): iterable {
        foreach (self::TYPES as $type) {
            $table = (new $type)->getTable();

            foreach ($this->query($type)->lazyById($chunk, "{$table}.id", 'id') as $return) {
                yield $return;
            }
        }
    }

    /**
     * Retur satu jenis invoice yang disetujui tanpa nota kredit aktif.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $type
     * @return EloquentBuilder<Model>
     */
    public function query(string $type): EloquentBuilder {
        $table = (new $type)->getTable();

        return $type::query()
            ->withoutGlobalScope('exclude_example_data')
            ->withoutGlobalScope('branch')
            ->whereNotNull("{$table}.return_against_id")
            ->whereJsonContains("{$table}.status", FormStatus::RETURNED->value)
            ->whereJsonDoesntContain("{$table}.status", FormStatus::CANCELED->value)
            ->whereNotExists(fn (Builder $credits) => $credits->select(DB::raw('1'))
                ->from('payment_allocations as pa')
                ->whereColumn('pa.source_id', "{$table}.id")
                ->where('pa.source_type', (new $type)->getMorphClass())
                ->where('pa.kind', PaymentAllocation::KIND_CREDIT_NOTE)
                ->where('pa.status', PaymentAllocation::STATUS_ACTIVE));
    }

    /** Satu baris laporan: retur, faktur asalnya, dan alasannya. */
    public function describe(Model $return, ReturnCreditAssessment $assessment): string {
        $reason = match ($assessment->status) {
            ReturnCreditAssessment::MOVABLE => __('finances/paymentAllocation.backfill.return.movable', ['amount' => $assessment->amount]),
            ReturnCreditAssessment::MOVED   => __('finances/paymentAllocation.backfill.return.moved', ['amount' => $assessment->amount]),
            default                         => __("finances/paymentAllocation.backfill.return.{$assessment->reason}", ['message' => (string) $assessment->message]),
        };
        $original = DB::table($return->getTable())->where('id', $return->getAttribute('return_against_id'))->value('code');

        return __('finances/paymentAllocation.backfill.return_line', [
            'type'     => class_basename($return),
            'return'   => (string) ($return->getAttribute('code') ?? $return->getKey()),
            'original' => (string) ($original ?? $return->getAttribute('return_against_id')),
            'reason'   => $reason,
        ]);
    }
}
