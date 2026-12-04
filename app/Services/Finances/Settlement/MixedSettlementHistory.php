<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Accounting\AllocationReclassPoster;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Posting\Rules\PaymentSettlementRule;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Riwayat campuran invoice mata uang asing (Finance Fase 4, Requirement 7.10; keputusan pemilik produk 4 Desember 2026):
 * ada alokasi aktif yang tidak terhubung ke jurnalnya sendiri, mis. dibuat selagi sakelar mati, sebelum Task 7, atau
 * tanpa `journal_id`. Jurnal pelunasan tidak dapat dihitung benar di atas riwayat seperti itu. Jurnal yang sah per
 * jenis alokasi:
 * - `invoice`: jurnal pelunasan (`purpose` `settlement`) pembayarannya;
 * - `advance_application`: jurnal reklasifikasi alokasi itu, bersumber pembayarannya;
 * - `credit_note`: jurnal selisih kurs alokasi itu, bersumber returnya; tanpa selisih kurs memang tidak berjurnal.
 *
 * Satu-satunya pemeriksaan: dipakai persetujuan (`PaymentAllocationService`) untuk satu invoice, dan WAJIB dipakai
 * `SettlementReadiness::blockers()` (Task 9) untuk semua invoice, termasuk yang sudah lunas (keputusan 4 Desember 2026:
 * Q-T7-1). Read-only; invoice mata uang dasar tidak pernah masuk.
 *
 * Pembayaran lama tanpa baris alokasi (sebelum backfill, Task 9) TIDAK terlihat di sini: hasil kosong tidak membuktikan
 * apa pun sebelum backfill selesai. Readiness karena itu wajib menghalangi aktivasi selama masih ada pembayaran seperti
 * itu, sebelum hasil pemeriksaan ini dipakai (keputusan 4 Desember 2026, `tasks.md` Task 9).
 */
final class MixedSettlementHistory {
    private const DOCUMENTS = [SalesInvoice::class, PurchaseInvoice::class];

    /** Jumlah alokasi per kelompok pada pemeriksaan semua invoice. */
    private const BATCH = 500;

    public function __construct(private readonly FxEngine $fx, private readonly int $batch = self::BATCH) {}

    /**
     * Invoice mata uang asing yang riwayatnya campuran, termasuk yang sudah lunas, urut alokasi campuran tertuanya per
     * jenis dokumen. Tanpa `$document`, alokasi dibaca per kelompok sehingga yang ditahan di memori hanya hasilnya.
     *
     * Pembacaan berkunci hanya mengunci baris `payment_allocations` invoice itu (urutan kunci: dokumen, Payment Entry,
     * alokasi; dua yang pertama sudah dipegang pemanggil). Invoice, pembayaran, dan jurnal pembayaran lain tidak dikunci.
     *
     * @param  Model|null  $document  batasi ke satu Sales/Purchase Invoice; null = semuanya
     * @param  string|null  $exceptPaymentId  Payment Entry yang sedang diposting: alokasinya tidak dihitung
     * @param  bool  $locked  pembacaan alokasi berkunci (terkini); hanya di dalam transaksi persetujuan, wajib ber-`$document`
     * @return Collection<int, array{type: class-string<Model>, id: string, code: string|null, payments: list<string>}>
     *                                                                                                                  `payments` = kode (atau id) pembayaran (atau retur) yang alokasinya tidak berjurnal
     *
     * @throws InvalidArgumentException bila `$locked` tanpa `$document`
     */
    public function invoices(?Model $document = null, ?string $exceptPaymentId = null, bool $locked = false): Collection {
        if ($locked && $document === null) {
            throw new InvalidArgumentException('A locked settlement history check needs a document.');
        }

        $baseCurrency = (string) $this->fx->baseCurrency();
        $found        = new Collection;
        if ($baseCurrency === '') {
            return $found;
        }
        // Kolom mata uang kosong berarti mata uang dasar.
        $domestic = ['', $baseCurrency];

        foreach ($document === null ? self::DOCUMENTS : [$document::class] as $type) {
            $invoices = [];
            if ($document === null) {
                $this->allocations($type, $exceptPaymentId)
                    ->join((new $type)->getTable() . ' as d', 'd.id', '=', 'a.allocatable_id')
                    // `NOT IN` juga membuang NULL.
                    ->whereNotIn('d.currency_code', $domestic)
                    ->addSelect('d.code as document_code')
                    ->chunkById($this->batch, function (Collection $rows) use (&$invoices): void {
                        $this->collectUnlinked($invoices, $rows, locked: false);
                    }, 'a.id', 'id');
            } elseif (! \in_array((string) $document->getAttribute('currency_code'), $domestic, true)) {
                // Mata uang dan kode dari model pemanggil (baris terkunci), tanpa join yang ikut terkunci.
                $rows = $this->allocations($type, $exceptPaymentId)
                    ->where('a.allocatable_id', $document->getKey())
                    ->when($locked, fn (Builder $query) => $query->lockForUpdate())
                    ->get()
                    // Diurutkan di PHP: `ORDER BY id` dapat membuat MySQL memindai (dan mengunci) lewat primary key.
                    ->sortBy('id')
                    ->each(fn (object $row) => $row->document_code = $document->getAttribute('code'));
                $this->collectUnlinked($invoices, $rows, $locked);
            }

            foreach ($invoices as $id => $invoice) {
                $found->push(['type' => $type, 'id' => (string) $id, 'code' => $invoice['code'], 'payments' => array_values(array_unique($invoice['payments']))]);
            }
        }

        return $found;
    }

    /**
     * Alokasi aktif atas satu jenis dokumen.
     *
     * @param  class-string<Model>  $type
     */
    private function allocations(string $type, ?string $exceptPaymentId): Builder {
        return DB::table('payment_allocations as a')
            ->where('a.allocatable_type', (new $type)->getMorphClass())
            ->where('a.status', PaymentAllocation::STATUS_ACTIVE)
            // Nota kredit tidak punya Payment Entry, jadi `!=` saja akan membuangnya.
            ->when($exceptPaymentId !== null, fn (Builder $query) => $query->where(fn (Builder $other) => $other
                ->whereNull('a.payment_entry_id')
                ->orWhere('a.payment_entry_id', '!=', $exceptPaymentId)))
            ->select(['a.id', 'a.allocatable_id', 'a.payment_entry_id', 'a.journal_id', 'a.kind', 'a.source_type', 'a.source_id', 'a.realized_fx']);
    }

    /**
     * Menambahkan alokasi yang tidak berjurnal sebagaimana mestinya ke `$invoices`.
     *
     * @param  array<string, array{code: string|null, payments: list<string>}>  $invoices  kunci = id invoice
     * @param  Collection<int, object>  $rows
     */
    private function collectUnlinked(array &$invoices, Collection $rows, bool $locked): void {
        $keys     = $this->postingKeys($rows->pluck('journal_id')->filter()->unique()->values()->all(), $locked);
        $unlinked = $rows->filter(fn (object $row): bool => ! $this->isLinked($row, $keys));
        if ($unlinked->isEmpty()) {
            return;
        }

        $codes = $this->originCodes($unlinked);
        foreach ($unlinked as $row) {
            [$type, $id] = $this->origin($row);
            $invoices[$row->allocatable_id] ??= ['code' => $row->document_code, 'payments' => []];
            $invoices[$row->allocatable_id]['payments'][] = (string) ($codes[$type][$id] ?? $id);
        }
    }

    /**
     * Kunci persis: sekaligus membuktikan jurnalnya milik alokasi dan sumbernya sendiri.
     *
     * @param  array<string, string|null>  $keys  id jurnal => `posting_key`
     */
    private function isLinked(object $row, array $keys): bool {
        $isCredit = $row->kind === PaymentAllocation::KIND_CREDIT_NOTE;
        if ($row->journal_id === null) {
            // Nota kredit tanpa selisih kurs memang tidak berjurnal (Requirement 6.3).
            return $isCredit && BigDecimal::of(Decimal::normalize($row->realized_fx ?? 0))->isZero();
        }

        [$type, $id] = $this->origin($row);
        $expected    = $row->kind === PaymentAllocation::KIND_INVOICE
            ? "{$type}:{$id}:" . PaymentSettlementRule::PURPOSE
            : AllocationReclassPoster::postingKey($type, $id, $row->kind, $row->id);

        return ($keys[$row->journal_id] ?? null) === $expected;
    }

    /**
     * @return array{0: string, 1: string} jenis dan id sumber alokasi: Payment Entry, atau retur pada nota kredit
     */
    private function origin(object $row): array {
        return $row->payment_entry_id !== null
            ? [(new PaymentEntry)->getMorphClass(), (string) $row->payment_entry_id]
            : [(string) $row->source_type, (string) $row->source_id];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array<string, array<string, string>> jenis sumber => id => kode dokumen
     */
    private function originCodes(Collection $rows): array {
        $codes = [];
        foreach ($rows->map(fn (object $row): array => $this->origin($row))->groupBy(0) as $type => $origins) {
            $model = Relation::getMorphedModel($type) ?? $type;
            if (class_exists($model)) {
                $codes[$type] = DB::table((new $model)->getTable())->whereIn('id', $origins->pluck(1)->unique()->values()->all())->pluck('code', 'id')->all();
            }
        }

        return $codes;
    }

    /**
     * `posting_key` per id jurnal, dibaca tanpa kunci. `posting_key` tidak pernah berubah, jadi jurnal yang terlihat
     * selalu cukup. Pengecualian pada pembacaan berkunci: alokasi yang lebih baru daripada snapshot transaksi dapat
     * menunjuk jurnal yang belum terlihat; hanya baris jurnal itu yang dibaca berkunci lewat primary key, supaya
     * alokasi yang sah tidak terbaca campuran.
     *
     * @param  list<string>  $journalIds
     * @return array<string, string|null>
     */
    private function postingKeys(array $journalIds, bool $locked): array {
        if ($journalIds === []) {
            return [];
        }

        $keys   = DB::table('journals')->whereIn('id', $journalIds)->pluck('posting_key', 'id')->all();
        $unseen = array_values(array_diff($journalIds, array_keys($keys)));
        if ($locked && $unseen !== []) {
            $keys += DB::table('journals')->whereIn('id', $unseen)->lockForUpdate()->pluck('posting_key', 'id')->all();
        }

        return $keys;
    }
}
