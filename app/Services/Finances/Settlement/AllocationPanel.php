<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\FxEngine;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * Isi panel alokasi pada halaman detail Payment Entry dan invoice (Finance Fase 4, Requirement 11.3; Task 10): alokasi,
 * selisih kurs terealisasi, jurnal pembayaran, dan aksi yang berlaku (pakai uang muka, pakai kredit retur, balik).
 *
 * Baris disaring oleh global scope cabang `PaymentAllocation` (UI-1); `hidden` memberi tahu bahwa ada baris yang tidak
 * boleh dilihat pengguna ini. Pemanggil wajib sudah memeriksa bahwa pengguna boleh membuka dokumennya.
 */
final class AllocationPanel {
    private const SCALE          = 4;
    private const DOCUMENT_SLUGS = [
        SalesInvoice::class    => 'salesInvoice',
        PurchaseInvoice::class => 'purchaseInvoice',
        PaymentEntry::class    => 'paymentEntry',
    ];

    public function __construct(
        private readonly AllocationAccess $access,
        private readonly FinanceBranchAccess $branches,
        private readonly PaymentAllocationService $allocations,
        private readonly FxEngine $fx,
    ) {}

    /**
     * Props halaman detail. Panel hanya didaftarkan (deferred) bila berlaku: pengguna boleh melihat alokasi dan cabang
     * dokumennya, serta sakelar pelunasan nyala atau dokumennya sudah punya alokasi. Keduanya closure, sehingga
     * pemeriksaan relevansi tidak berjalan pada partial reload prop lain.
     *
     * @return array<string, mixed>
     */
    public function pageProps(PaymentEntry|SalesInvoice|PurchaseInvoice $document): array {
        $relevant   = null;
        $isRelevant = function () use ($document, &$relevant): bool {
            return $relevant ??= $this->isRelevant($document);
        };

        return [
            'allocationPanelVisible' => $isRelevant,
            'allocationPanel'        => fn () => $isRelevant() ? Inertia::defer(
                fn (): array => $document instanceof PaymentEntry ? $this->forPayment($document) : $this->forInvoice($document),
                'allocationPanel',
            ) : null,
        ];
    }

    private function isRelevant(PaymentEntry|SalesInvoice|PurchaseInvoice $document): bool {
        if (! $this->access->canViewAllocations() || ! $this->branches->canAccess($document->getAttribute('branch_id'))) {
            return false;
        }
        if (app(PaymentSettlementSwitch::class)->isEnabled()) {
            return true;
        }
        $query = PaymentAllocation::query()->withoutGlobalScopes();
        $this->constraint($document)($query);

        return $query->exists();
    }

    /** Baris alokasi milik sebuah dokumen: pembayarannya, atau faktur sebagai tujuan maupun sumber. */
    private function constraint(PaymentEntry|SalesInvoice|PurchaseInvoice $document): \Closure {
        $id = (string) $document->getKey();
        if ($document instanceof PaymentEntry) {
            return fn (Builder $query) => $query->where('payment_entry_id', $id);
        }
        $type = $document->getMorphClass();

        return fn (Builder $query) => $query->where(fn (Builder $ends) => $ends
            ->where(fn (Builder $target) => $target->where('allocatable_type', $type)->where('allocatable_id', $id))
            ->orWhere(fn (Builder $source) => $source->where('source_type', $type)->where('source_id', $id)));
    }

    /** @return array<string, mixed> */
    public function forPayment(PaymentEntry $payment): array {
        if (! $this->access->canViewAllocations() || ! $this->branches->canAccess($payment->branch_id)) {
            return ['forbidden' => true];
        }

        $panel = $this->panel($this->constraint($payment));

        $available        = $this->access->canApplyAdvance($payment) ? $this->allocations->availableAdvance($payment) : null;
        $panel['advance'] = $available === null ? null : [
            'available'     => $available,
            'currency_code' => $payment->currency_code,
            'payment_type'  => $payment->payment_type,
            'party_id'      => $payment->partyable_id,
            // Kurs tersirat di luar toleransi hanya boleh dipakai pengguna berizin (keputusan 17 Desember 2026).
            'can_override_rate' => FinancePermission::allows(PaymentEntry::class, PaymentRateOverride::PERMISSION, $payment),
        ];
        $panel['journals'] = $this->journals($payment, $panel['rows']);

        return $panel;
    }

    /** @return array<string, mixed> */
    public function forInvoice(SalesInvoice|PurchaseInvoice $invoice): array {
        if (! $this->access->canViewAllocations() || ! $this->branches->canAccess($invoice->getAttribute('branch_id'))) {
            return ['forbidden' => true];
        }

        $panel = $this->panel($this->constraint($invoice));

        $available       = $this->access->canAllocateCredit($invoice) ? $this->allocations->availableCredit($invoice) : null;
        $panel['credit'] = $available === null ? null : [
            'available'     => $available,
            'currency_code' => $invoice->getAttribute('currency_code') ?: $this->fx->baseCurrency(),
        ];

        return $panel;
    }

    /**
     * @param  \Closure(Builder): mixed  $constrain
     * @return array{forbidden: false, hidden: bool, base_currency_code: ?string, rows: list<array<string, mixed>>, total_realized_fx: string}
     */
    private function panel(\Closure $constrain): array {
        $query = PaymentAllocation::query()->orderBy('allocated_at')->orderBy('id');
        $constrain($query);
        $rows = $query->get();

        $all = PaymentAllocation::query()->withoutGlobalScopes();
        $constrain($all);

        $payments  = $this->records(PaymentEntry::class, $rows->pluck('payment_entry_id'));
        $documents = [];
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $class) {
            $documents[$class] = $this->records($class, $rows->where('allocatable_type', $class)->pluck('allocatable_id')
                ->concat($rows->where('source_type', $class)->pluck('source_id')));
        }
        $journals = $this->records(Journal::class, $rows->pluck('journal_id'));
        $canRead  = $this->canReadJournals();
        $base     = $this->fx->baseCurrency();
        $realized = BigDecimal::zero();

        $result = [];
        foreach ($rows as $row) {
            $target  = $documents[$row->allocatable_type][$row->allocatable_id] ?? null;
            $payment = $payments[$row->payment_entry_id] ?? null;
            if ($row->status === PaymentAllocation::STATUS_ACTIVE) {
                $realized = $realized->plus((string) $row->realized_fx);
            }
            $journal = $canRead ? ($journals[$row->journal_id] ?? null) : null;

            $result[] = [
                'id'                    => (string) $row->id,
                'kind'                  => $row->kind,
                'status'                => $row->status,
                'allocated_at'          => $row->allocated_at?->format('Y-m-d'),
                'reversed_at'           => $row->reversed_at?->format('Y-m-d'),
                'payment'               => $row->payment_entry_id === null ? null : $this->link(PaymentEntry::class, $row->payment_entry_id, $payment),
                'source'                => $row->source_type === null ? null : $this->link($row->source_type, $row->source_id, $documents[$row->source_type][$row->source_id] ?? null),
                'target'                => $this->link($row->allocatable_type, $row->allocatable_id, $target),
                'currency_code'         => $target?->getAttribute('currency_code') ?: $base,
                'payment_currency_code' => ($payment ?? $target)?->getAttribute('currency_code') ?: $base,
                'allocated_amount'      => (string) $row->allocated_amount,
                'payment_amount'        => (string) $row->payment_amount,
                'invoice_rate'          => $row->invoice_rate === null ? null : (string) $row->invoice_rate,
                'payment_rate'          => $row->payment_rate === null ? null : (string) $row->payment_rate,
                'realized_fx'           => (string) $row->realized_fx,
                'journal'               => $journal === null ? null : ['id' => (string) $journal->getKey(), 'code' => $journal->getAttribute('code')],
                'can_reverse'           => $this->access->canReverse(
                    $row,
                    $row->kind === PaymentAllocation::KIND_CREDIT_NOTE ? ($documents[$row->source_type][$row->source_id] ?? null) : $payment,
                    $target,
                ),
            ];
        }

        return [
            'forbidden'          => false,
            'hidden'             => $all->count() > $rows->count(),
            'base_currency_code' => $base,
            'rows'               => $result,
            'total_realized_fx'  => (string) $realized->toScale(self::SCALE),
        ];
    }

    /**
     * Jurnal pembayaran dan jurnal alokasinya; null bila pengguna tanpa izin membaca jurnal.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{id: string, code: ?string, transaction_date: ?string, status: ?string}>|null
     */
    private function journals(PaymentEntry $payment, array $rows): ?array {
        if (! $this->canReadJournals()) {
            return null;
        }
        $linked = array_values(array_filter(array_map(fn (array $row): ?string => $row['journal']['id'] ?? null, $rows)));

        return Journal::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $source) => $source->where('source_type', $payment->getMorphClass())->where('source_id', $payment->getKey()))
                ->orWhereIn('id', $linked))
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get()
            ->map(fn (Journal $journal): array => [
                'id'               => (string) $journal->getKey(),
                'code'             => $journal->code,
                'transaction_date' => $journal->transaction_date?->toDateString(),
                'status'           => $journal->status instanceof \BackedEnum ? $journal->status->value : $journal->status,
            ])
            ->values()
            ->all();
    }

    /** Izin `read` jurnal penuh; izin "hanya milik sendiri" tidak cukup karena jurnal dibuat sistem. */
    private function canReadJournals(): bool {
        return FinancePermission::onlyCreator(Journal::class, 'read') === false;
    }

    /**
     * @param  class-string<Model>  $class
     * @param  Collection<int, mixed>  $ids
     * @return array<string, Model>
     */
    private function records(string $class, Collection $ids): array {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? [] : $class::query()->whereIn('id', $ids->all())->get()->keyBy('id')->all();
    }

    /** @return array{type: ?string, id: string, code: ?string} */
    private function link(string $class, mixed $id, ?Model $record): array {
        return ['type' => self::DOCUMENT_SLUGS[$class] ?? null, 'id' => (string) $id, 'code' => $record?->getAttribute('code')];
    }
}
