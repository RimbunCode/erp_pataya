<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Backfill pihak (`partyable_type`/`partyable_id`) pada baris `general_ledgers` akun kontrol yang dibuat sebelum
 * Finance Fase 4 (Task 5.3; keputusan pemilik produk 2 Desember 2026, K4 dan K8; 3 Desember 2026). SATU-SATUNYA jalur
 * yang menulis `partyable_*` pada baris GL yang sudah ada.
 *
 * Jalur tulis (K4): guard `GeneralLedger::updating` menolak setiap update lewat model pada baris ber-`journal_id`
 * (kolom itu kini wajib), jadi UPDATE dilakukan lewat query builder. Guard model TIDAK dilonggarkan. Syarat
 * `whereNull('partyable_type')` berada di dalam UPDATE itu sendiri, sehingga jalan ulang dan balapan dengan posting
 * baru tidak pernah menimpa pihak yang sudah ada. Yang ditulis hanya `partyable_type`, `partyable_id`, dan
 * `updated_at`; `debit`, `credit`, dan kolom lain TIDAK disentuh. Service ini terdaftar di `ALLOWED_BULK_MUTATIONS`
 * pada `LedgerWriteAllowlistTest`, yang juga menolak kolom lain pada UPDATE di berkas ini.
 *
 * Kriteria baris (K8):
 * - `account_id` termasuk `ControlAccountSet` (satu titik kode yang sama dengan `PartyLedgerService`);
 * - `referenceable` adalah Sales Invoice, Purchase Invoice, atau Payment Entry; pihak diambil dari dokumen sumber
 *   (`customer_id`, `supplier_id`, atau `partyable_*` Payment Entry). Dokumen dibaca tanpa global scope dan termasuk
 *   yang di-soft-delete;
 * - baris yang kedua kolom pihaknya kosong; baris yang sudah berpihak tidak pernah ditimpa, dan baris yang hanya salah
 *   satu kolomnya kosong tidak diisi (dihitung pada `inconsistent_party`);
 * - baris soft-deleted IKUT diisi (tidak memengaruhi saldo karena saldo hanya baris aktif, dan menjaga konsistensi
 *   dengan baris pembaliknya).
 *
 * Tidak ada syarat sisi debit/kredit (retur dan pembalik menukar sisi), sama dengan hasil posting baru
 * (`PostingService::resolveLines`, K3), yang berbasis akun. Tidak ada batas waktu: baris posting baru pada akun kontrol
 * yang sengaja tanpa pihak dapat ikut diisi (disengaja, keputusan 3 Desember 2026).
 *
 * "Tak teratribusi" (tidak diisi, dilaporkan): dokumen sumber tidak ditemukan, dokumen tanpa pihak, dokumen tanpa akun
 * pihak (kolom akun kontrol dokumen kosong; untuk Payment Entry termasuk `internal_transfer` yang tidak punya sisi
 * pihak), dan baris akun kontrol yang bersumber dokumen lain (mis. Journal Voucher manual).
 *
 * Dibaca per jendela primary key (`id > kursor ORDER BY id LIMIT chunk`, TANPA saringan lain, lalu disaring di PHP),
 * sehingga biayanya sebanding dengan ukuran tabel dan tidak bergantung pada indeks yang dipilih database. Tiap jendela
 * ditulis dalam satu transaksi. Setiap baris yang diubah dicatat ke `PartyLineBackfillLog` sebelum transaksi disimpan.
 * Idempoten dan dapat dilanjutkan. `--dry-run` hanya membaca. Jalankan di luar jam transaksi bila ingin laporan yang
 * konsisten; keamanan data tidak bergantung padanya.
 */
final class PartyLineBackfillService {
    private const SOURCE_TYPES = [SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class];

    public function __construct(
        private readonly ControlAccountSet $controlAccounts,
        private readonly PaymentPartyOwnership $ownership,
    ) {}

    /**
     * @param  int  $chunk  jumlah baris `general_ledgers` yang dibaca per jendela
     * @param  int|null  $limit  batas jumlah baris yang diisi (atau yang akan diisi pada dry-run); null = tanpa batas
     * @param  PartyLineBackfillLog|null  $log  catatan baris yang diubah; null = berkas baru. Tidak dipakai pada dry-run
     * @return array{
     *     dry_run: bool,
     *     control_accounts: int,
     *     examined: int,
     *     filled: int,
     *     soft_deleted_filled: int,
     *     skipped: array{already_assigned: int, concurrent: int},
     *     inconsistent_party: int,
     *     unattributed: array{document_missing: int, party_missing: int, account_missing: int, other_source: int},
     *     unattributed_total: int,
     *     excluded_document_accounts: list<array{account_id: string, account_number: string|null, account_name: string|null, account_type: string|null, sources: list<string>}>,
     *     mismatched_payment_entries: list<string>,
     *     log_path: string|null,
     *     limit_reached: bool
     * }
     */
    public function run(bool $dryRun = false, int $chunk = 1000, ?int $limit = null, ?PartyLineBackfillLog $log = null): array {
        $accountIds = $this->controlAccounts->ids();
        $log        = $dryRun ? null : ($log ?? app(PartyLineBackfillLog::class));

        $report = [
            'dry_run'                    => $dryRun,
            'control_accounts'           => \count($accountIds),
            'examined'                   => 0,
            'filled'                     => 0,
            'soft_deleted_filled'        => 0,
            'skipped'                    => ['already_assigned' => 0, 'concurrent' => 0],
            'inconsistent_party'         => 0,
            'unattributed'               => ['document_missing' => 0, 'party_missing' => 0, 'account_missing' => 0, 'other_source' => 0],
            'unattributed_total'         => 0,
            'excluded_document_accounts' => $this->controlAccounts->excludedDocumentAccounts(),
            'mismatched_payment_entries' => $this->ownership->mismatchedPaymentEntryIds(),
            'log_path'                   => null,
            'limit_reached'              => false,
        ];

        if ($accountIds === []) {
            return $report;
        }

        $report['skipped']['already_assigned'] = $this->controlRows($accountIds)->whereIn('referenceable_type', self::SOURCE_TYPES)->whereNotNull('partyable_type')->whereNotNull('partyable_id')->count();
        $report['inconsistent_party']          = $this->controlRows($accountIds)
            ->where(fn (Builder $half) => $half
                ->where(fn (Builder $query) => $query->whereNull('partyable_type')->whereNotNull('partyable_id'))
                ->orWhere(fn (Builder $query) => $query->whereNotNull('partyable_type')->whereNull('partyable_id')))
            ->count();
        $report['unattributed']['other_source'] = $this->controlRows($accountIds)
            ->whereNull('partyable_type')
            ->whereNull('partyable_id')
            ->where(fn (Builder $query) => $query->whereNull('referenceable_type')->orWhereNotIn('referenceable_type', self::SOURCE_TYPES))
            ->count();

        $isControl = array_fill_keys(array_map(strtolower(...), $accountIds), true);
        $after     = null;
        $window    = 0;

        while (true) {
            // Hanya primary key yang disaring: rencana query tidak bisa jatuh ke indeks lain lalu menyortir ulang tiap putaran.
            $scanned = DB::table('general_ledgers')
                ->when($after !== null, fn (Builder $query) => $query->where('id', '>', $after))
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', 'account_id', 'referenceable_type', 'referenceable_id', 'partyable_type', 'partyable_id', 'deleted_at']);

            if ($scanned->isEmpty()) {
                break;
            }

            $after = (string) $scanned->last()->id;
            $rows  = $scanned->filter(fn (object $row): bool => $row->partyable_type === null
                && $row->partyable_id === null
                && isset($isControl[strtolower((string) $row->account_id)])
                && \in_array($row->referenceable_type, self::SOURCE_TYPES, true))->values();

            if ($rows->isEmpty()) {
                continue;
            }

            $report['examined'] += $rows->count();

            $this->processWindow(++$window, $rows, $limit, $log, $report);

            if ($report['limit_reached']) {
                break;
            }
        }

        $report['unattributed_total'] = array_sum($report['unattributed']);
        $report['log_path']           = $log?->hasEntries() ? $log->path() : null;

        return $report;
    }

    /**
     * @param  Collection<int, object{id: string, referenceable_type: string, referenceable_id: string}>  $rows
     * @param  PartyLineBackfillLog|null  $log  null = dry-run
     * @param  array<string, mixed>  $report
     */
    private function processWindow(int $window, Collection $rows, ?int $limit, ?PartyLineBackfillLog $log, array &$report): void {
        $documents = $this->documentParties($rows);

        /** @var array<string, array{type: string, id: string, ids: list<string>, trashed: int}> $plan */
        $plan    = [];
        $planned = 0;

        foreach ($rows as $row) {
            $key   = $row->referenceable_type . '|' . $row->referenceable_id;
            $party = $documents[$key] ?? 'document_missing';

            if (\is_string($party)) {
                $report['unattributed'][$party]++;

                continue;
            }

            if ($limit !== null && $limit <= $report['filled'] + $planned) {
                $report['limit_reached'] = true;

                break;
            }

            $groupKey = $party['type'] . '|' . $party['id'];
            $plan[$groupKey] ??= ['type' => $party['type'], 'id' => $party['id'], 'ids' => [], 'trashed' => 0];
            $plan[$groupKey]['ids'][] = (string) $row->id;
            $plan[$groupKey]['trashed'] += $row->deleted_at !== null ? 1 : 0;
            $planned++;
        }

        if ($plan === []) {
            return;
        }

        if ($log === null) {
            foreach ($plan as $group) {
                $report['filled'] += \count($group['ids']);
                $report['soft_deleted_filled'] += $group['trashed'];
            }

            return;
        }

        // Bukan arrow function: `$report` harus ditangkap by reference agar hitungan dari `write` tidak hilang.
        $written = DB::transaction(function () use ($window, $plan, $log, &$report): bool {
            return $this->write($window, $plan, $log, $report);
        });

        if ($written) {
            $log->markCommitted($window);
        }
    }

    /**
     * Mengunci baris yang masih tanpa pihak, mencatatnya ke berkas log, lalu mengisinya. Dipanggil di dalam transaksi:
     * bila catatan gagal ditulis, tidak ada baris yang berubah.
     *
     * @param  array<string, array{type: string, id: string, ids: list<string>}>  $plan
     * @param  array<string, mixed>  $report
     * @return bool true bila ada baris yang dicatat
     */
    private function write(int $window, array $plan, PartyLineBackfillLog $log, array &$report): bool {
        $now     = now();
        $targets = [];
        $entries = [];

        foreach ($plan as $groupKey => $group) {
            $locked = DB::table('general_ledgers')->whereIn('id', $group['ids'])->whereNull('partyable_type')->whereNull('partyable_id')->lockForUpdate()->get(['id', 'deleted_at']);

            $report['skipped']['concurrent'] += \count($group['ids']) - $locked->count();
            if ($locked->isEmpty()) {
                continue;
            }

            $targets[$groupKey] = $locked;
            foreach ($locked as $row) {
                $entries[] = ['id' => (string) $row->id, 'partyable_type' => $group['type'], 'partyable_id' => $group['id']];
            }
        }

        if ($entries === []) {
            return false;
        }

        $log->recordRows($window, $entries);

        foreach ($targets as $groupKey => $locked) {
            $group = $plan[$groupKey];
            $ids   = $locked->pluck('id')->all();

            // Syarat `whereNull` di dalam UPDATE: baris yang keburu diberi pihak (balapan/jalan paralel) tidak ditimpa.
            $affected = DB::table('general_ledgers')->whereIn('id', $ids)->whereNull('partyable_type')->whereNull('partyable_id')->update(['partyable_type' => $group['type'], 'partyable_id' => $group['id'], 'updated_at' => $now]);

            $report['filled'] += $affected;
            $report['skipped']['concurrent'] += \count($ids) - $affected;
            $report['soft_deleted_filled'] += min($affected, $locked->whereNotNull('deleted_at')->count());
        }

        return true;
    }

    /**
     * Pihak per dokumen sumber pada jendela ini: `['type' => ..., 'id' => ...]`, atau alasan tak teratribusi
     * (`document_missing`, `party_missing`, `account_missing`). Kunci `referenceable_type|referenceable_id`.
     *
     * @param  Collection<int, object{referenceable_type: string, referenceable_id: string}>  $rows
     * @return array<string, array{type: string, id: string}|string>
     */
    private function documentParties(Collection $rows): array {
        $idsByType = $rows->groupBy('referenceable_type')->map(fn (Collection $group) => $group->pluck('referenceable_id')->unique()->values()->all());
        $result    = [];

        foreach (self::SOURCE_TYPES as $type) {
            $ids = $idsByType->get($type, []);
            if ($ids === []) {
                continue;
            }

            $documents = match ($type) {
                SalesInvoice::class    => DB::table('sales_invoices')->whereIn('id', $ids)->get(['id', 'customer_id as party_id', 'debit_account_id as account_id'])->keyBy('id'),
                PurchaseInvoice::class => DB::table('purchase_invoices')->whereIn('id', $ids)->get(['id', 'supplier_id as party_id', 'credit_account_id as account_id'])->keyBy('id'),
                PaymentEntry::class    => DB::table('payment_entries')->whereIn('id', $ids)->get(['id', 'partyable_type', 'partyable_id as party_id', 'payment_type', 'account_paid_from_id', 'account_paid_to_id'])->keyBy('id'),
            };

            foreach ($ids as $id) {
                $document = $documents->get($id);

                $result[$type . '|' . $id] = $document === null ? 'document_missing' : $this->partyOf($type, $document);
            }
        }

        return $result;
    }

    /**
     * @return array{type: string, id: string}|string
     */
    private function partyOf(string $type, object $document): array|string {
        [$partyType, $accountId] = match ($type) {
            SalesInvoice::class    => [Customer::class, $document->account_id],
            PurchaseInvoice::class => [Supplier::class, $document->account_id],
            // Sisi pihak Payment Entry mengikuti arahnya (sama dengan `ControlAccountSet`): `receive` = `account_paid_from_id`,
            // `pay` = `account_paid_to_id`; `internal_transfer` tidak punya sisi pihak.
            PaymentEntry::class => [
                $document->partyable_type,
                match ($document->payment_type) {
                    'receive' => $document->account_paid_from_id,
                    'pay'     => $document->account_paid_to_id,
                    default   => null,
                },
            ],
        };

        if ($document->party_id === null || $partyType === null || $partyType === '') {
            return 'party_missing';
        }

        if ($accountId === null) {
            return 'account_missing';
        }

        return ['type' => (string) $partyType, 'id' => (string) $document->party_id];
    }

    /**
     * Semua baris akun kontrol (tanpa scope apa pun, soft-deleted ikut).
     *
     * @param  list<string>  $accountIds
     */
    private function controlRows(array $accountIds): Builder {
        return DB::table('general_ledgers')->whereIn('account_id', $accountIds);
    }
}
