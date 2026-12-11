<?php

namespace App\Services\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\InListLimit;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Pembaca data Rekap Pajak (Finance Fase 5, Task 8.1, Requirement 8). Tiga bagian terpisah, masing-masing satu aturan:
 *
 * 1. `groups()`: baris jurnal berversi aturan pajak (`tax_rule_version_id`) pada masa pajak (tanggal jurnal), dikelompokkan
 *    per sisi (penjualan/pembelian/lainnya), pajak, dan versi. Jumlah ledger selalu dari baris jurnal; DPP dan jumlah
 *    pajak dokumen dari `tax_breakdown` dokumen sumber yang jurnalnya memuat baris itu (populasi yang sama), dibandingkan
 *    per (jurnal, kelompok) agar pembulatan tidak menumpuk. Selisih tidak disembunyikan: rinciannya dipisah menjadi
 *    "tanpa rincian pajak dokumen", "tidak dipisah di ledger", dan sisa yang belum terjelaskan.
 * 2. `faktur()`: rekonsiliasi PPN Keluaran ledger dengan Faktur Pajak (`tax_invoice_ppn_amount`) faktur penjualan menurut
 *    tanggal faktur (`date`), dengan himpunan sebab selisih yang tetap (U-5-44). Dengan `$side` pembelian, rekonsiliasi yang
 *    sama berlaku bagi PPN Masukan ledger dan Faktur Pajak Masukan faktur pembelian (Task 15, 11 Desember 2026).
 * 3. `unsplit()`: faktur dengan jurnal aktif tetapi tanpa baris pajak penambah (pra-cutover, atau tidak dapat dipisah).
 *
 * Cabang (U-G1b-14, diputuskan pemilik produk 10 Desember 2026, menggantikan U-5-39): bagian jurnal (`groups()`) menurut cabang
 * BARIS jurnal, sama dengan Neraca Saldo; bagian faktur (`faktur()`, `unsplit()`) menurut cabang FAKTUR. Jurnal tanpa cabang
 * hanya masuk laporan semua cabang. Izin modul dokumen diperiksa pemanggil; bagian yang bersumber
 * dari dokumen tidak dipanggil tanpa izin itu. Pembacaan per potongan (`CHUNK`): jumlah query tidak bergantung pada
 * jumlah dokumen dalam satu potongan, dan memori hanya menahan satu potongan.
 */
final class TaxSummaryBuilder {
    public const SIDE_SALES    = 'sales';
    public const SIDE_PURCHASE = 'purchase';
    public const SIDE_OTHER    = 'other';

    /** Penyebab selisih Faktur Pajak terhadap ledger (himpunan tetap). */
    public const FAKTUR_NOT_ISSUED = 'not_issued';

    public const FAKTUR_NOT_SPLIT  = 'not_split';
    public const FAKTUR_TIMING     = 'timing';
    public const FAKTUR_AMOUNT     = 'amount';
    public const FAKTUR_RETURN     = 'return';
    public const FAKTUR_REVERSAL   = 'reversal';
    public const FAKTUR_NOT_POSTED = 'not_posted';
    private const CHUNK            = 500;
    private const SIDE_SQL         = "CASE WHEN si.id IS NOT NULL THEN 'sales' WHEN pi.id IS NOT NULL THEN 'purchase' ELSE 'other' END";

    /** Status faktur pasca-persetujuan: satu daftar bersama dengan aksi Faktur Pajak (`TaxInvoiceRules::POST_APPROVAL`). */
    private const POST_APPROVAL = TaxInvoiceRules::POST_APPROVAL;

    /** @var array{0: ?string, 1: int}|null */
    private ?array $base = null;

    public function __construct(
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
        private readonly int $chunk = self::CHUNK,
    ) {}

    /**
     * @param  array{sales: bool, purchase: bool}  $documentSides  sisi yang dokumennya boleh dibaca pemanggil
     * @return array{groups: list<array<string, mixed>>, stats: array<string, mixed>, fakturSources: list<string>|null, inputFakturSources: list<string>|null} `fakturSources`: id faktur penjualan yang
     *                                                                                                                                                         jurnalnya memuat PPN penambah pada masa pajak (bahan `faktur()`; dengan filter cabang tetap tanpa filter
     *                                                                                                                                                         cabang baris, karena populasi faktur menurut cabang faktur), null bila sisi dokumen penjualan tidak dibaca;
     *                                                                                                                                                         `inputFakturSources`: hal yang sama bagi faktur pembelian
     */
    public function groups(TaxSummaryFilter $filter, array $documentSides): array {
        $groups = [];
        $rows   = $this->lineQuery($filter)
            ->selectRaw(self::SIDE_SQL . ' AS side, t.id AS tax_id, t.name AS tax_name, t.category AS category, t.behavior AS behavior, v.id AS version_id, v.version AS version, v.rate AS rate, SUM(l.debit) AS debit, SUM(l.credit) AS credit')
            ->groupByRaw(self::SIDE_SQL . ', t.id, t.name, t.category, t.behavior, v.id, v.version, v.rate')
            ->get();

        foreach ($rows as $row) {
            $side                                                                        = (string) $row->side;
            $debit                                                                       = AccountBalanceBucket::amount($row->debit);
            $credit                                                                      = AccountBalanceBucket::amount($row->credit);
            $groups[$this->key($side, (string) $row->tax_id, (string) $row->version_id)] = [
                'side'        => $side,
                'taxId'       => (string) $row->tax_id,
                'taxName'     => (string) $row->tax_name,
                'category'    => (string) $row->category,
                'behavior'    => (string) $row->behavior,
                'versionId'   => (string) $row->version_id,
                'version'     => (int) $row->version,
                'rate'        => (string) $row->rate,
                'ledger'      => $this->natural($side, (string) $row->behavior, $debit, $credit),
                'dpp'         => $this->readsDocuments($documentSides, $side) ? AccountBalanceBucket::amount(null) : null,
                'document'    => $this->readsDocuments($documentSides, $side) ? AccountBalanceBucket::amount(null) : null,
                'unsplit'     => AccountBalanceBucket::amount(null),
                'noBreakdown' => AccountBalanceBucket::amount(null),
                'rounding'    => AccountBalanceBucket::amount(null),
            ];
        }

        $stats              = ['journals' => 0, 'withoutBreakdown' => 0, 'mismatched' => 0, 'mismatchedAbsolute' => AccountBalanceBucket::amount(null), 'matchedLedger' => AccountBalanceBucket::amount(null), 'matchedDocument' => AccountBalanceBucket::amount(null)];
        $fakturSources      = null;
        $inputFakturSources = null;
        if ($documentSides['sales'] || $documentSides['purchase']) {
            [$stats, $fakturSources, $inputFakturSources] = $this->documentPass($filter, $documentSides, $groups, $stats);
        }

        return ['groups' => array_values($groups), 'stats' => $stats, 'fakturSources' => $fakturSources, 'inputFakturSources' => $inputFakturSources];
    }

    /**
     * Rekonsiliasi Faktur Pajak (Requirement 8.2). Populasi: faktur penjualan pasca-persetujuan bertanggal pada masa pajak
     * yang sudah punya nomor seri Faktur Pajak, ditambah faktur yang jurnalnya memuat PPN pada masa pajak. Setiap faktur
     * menyumbang tepat satu sebab selisih, sehingga jumlah sebab = Faktur Pajak - ledger.
     *
     * `ledger` di sini hanya jumlah PPN faktur yang terbaca; pemanggil menyandingkannya dengan total PPN keluaran bagian
     * jurnal (`groups()`) dan mencatat sisanya sebagai sebab tersendiri, supaya angka kedua blok tidak pernah berbeda diam-diam.
     *
     * Sisi pembelian (Task 15): faktur pembelian dengan Faktur Pajak Masukan (`tax_invoice_ppn_amount`) dibandingkan dengan
     * PPN Masukan (debit dikurangi kredit baris PPN penambah) pada jurnalnya; himpunan sebab, dasar tanggal (`date`), dan
     * cabang (cabang faktur) sama dengan sisi penjualan.
     *
     * @param  list<string>|null  $ppnSources  id faktur sisi itu yang jurnalnya memuat PPN penambah pada masa pajak, sudah dibaca
     *                                         `groups()` (keluarannya `fakturSources` atau `inputFakturSources`); null = dibaca di sini. Daftar kosong
     *                                         berarti "tidak ada faktur ber-PPN pada masa itu" dan dipercaya apa adanya: hanya
     *                                         berikan keluaran `groups()` dengan filter yang sama, jangan `[]` sebagai pengganti null
     * @param  string  $side  `SIDE_SALES` atau `SIDE_PURCHASE`
     * @return array{faktur: BigDecimal, ledger: BigDecimal, components: array<string, BigDecimal>, documents: int, amountDocuments: int, amountAbsolute: BigDecimal}
     */
    public function faktur(TaxSummaryFilter $filter, ?array $ppnSources = null, string $side = self::SIDE_SALES): array {
        $purchase      = $side === self::SIDE_PURCHASE;
        $morph         = $purchase ? (new PurchaseInvoice)->getMorphClass() : (new SalesInvoice)->getMorphClass();
        $table         = $purchase ? 'purchase_invoices' : 'sales_invoices';
        $net           = $purchase ? 'gl.debit - gl.credit' : 'gl.credit - gl.debit';
        [$start, $end] = $this->bounds($filter);
        $zero          = AccountBalanceBucket::amount(null);
        $result        = [
            'faktur'     => $zero,
            'ledger'     => $zero,
            'components' => [
                self::FAKTUR_NOT_ISSUED => $zero, self::FAKTUR_NOT_POSTED => $zero, self::FAKTUR_NOT_SPLIT => $zero, self::FAKTUR_TIMING => $zero,
                self::FAKTUR_AMOUNT     => $zero, self::FAKTUR_RETURN => $zero, self::FAKTUR_REVERSAL => $zero,
            ],
            'documents'       => 0,
            'amountDocuments' => 0,
            'amountAbsolute'  => $zero,
        ];
        $tolerance = FinanceConsistencyChecker::tolerance($this->minor());

        foreach (array_chunk($this->fakturCandidates($filter, $morph, $table, $start, $end, $ppnSources), $this->chunk) as $ids) {
            $documents = DB::table("{$table} as d")
                ->whereNull('d.deleted_at')
                ->whereIn('d.id', $ids)
                ->orderBy('d.id')
                ->get(['d.id', 'd.date', 'd.status', 'd.tax_invoice_serial_number', 'd.tax_invoice_ppn_amount', 'd.exchange_rate', 'd.currency_code', 'd.return_against_id']);
            if ($documents->isEmpty()) {
                continue;
            }

            $ledger = DB::table('general_ledgers as gl')
                ->join('journals as j', 'j.id', '=', 'gl.journal_id')
                ->leftJoin('journals as rj', 'rj.id', '=', 'j.reversed_by_journal_id')
                ->join('tax_rule_versions as v', 'v.id', '=', 'gl.tax_rule_version_id')
                ->join('taxes as t', 't.id', '=', 'v.tax_id')
                ->whereNull('gl.deleted_at')
                ->whereIn('j.status', ['posted', 'reversed'])
                ->where('j.source_type', $morph)
                ->whereIn('j.source_id', $documents->pluck('id')->all())
                ->whereIn('t.category', Tax::PPN_CATEGORIES)
                ->where('t.behavior', Tax::BEHAVIOR_ADDITIVE)
                ->selectRaw(
                    'j.source_id AS source_id, COUNT(*) AS ppn_lines, '
                    . "SUM(CASE WHEN gl.transaction_date >= ? AND gl.transaction_date < ? THEN {$net} ELSE 0 END) AS net_in, "
                    // Pasangan pembalikan pada masa ini: jurnal pembalik, dan jurnal asal yang pembaliknya juga jatuh pada masa ini.
                    . "SUM(CASE WHEN gl.transaction_date >= ? AND gl.transaction_date < ? AND (j.reverses_journal_id IS NOT NULL OR (j.status = 'reversed' AND rj.transaction_date >= ? AND rj.transaction_date < ?)) THEN {$net} ELSE 0 END) AS reversal_net, "
                    . 'SUM(CASE WHEN gl.transaction_date >= ? AND gl.transaction_date < ? AND j.reverses_journal_id IS NOT NULL THEN 1 ELSE 0 END) AS reversing_lines, '
                    // Jurnal aktif pada masa ini: termasuk jurnal asal yang pembaliknya jatuh di bulan lain (bagi masa asal, pembalikan itu belum terjadi).
                    . 'SUM(CASE WHEN gl.transaction_date >= ? AND gl.transaction_date < ? AND j.reverses_journal_id IS NULL AND NOT (j.status = \'reversed\' AND COALESCE(rj.transaction_date >= ? AND rj.transaction_date < ?, 0)) THEN 1 ELSE 0 END) AS active_lines',
                    [$start, $end, $start, $end, $start, $end, $start, $end, $start, $end, $start, $end],
                )
                ->groupBy('j.source_id')
                ->get()
                ->keyBy('source_id');

            // Jurnal faktur dari jenis apa pun (bukan hanya yang memuat baris PPN): dasar sebab "belum diposting".
            $journals = DB::table('journals')
                ->where('source_type', $morph)
                ->whereIn('source_id', $documents->pluck('id')->all())
                ->whereIn('status', ['posted', 'reversed'])
                ->selectRaw('source_id, COUNT(*) AS total')
                ->groupBy('source_id')
                ->get()
                ->keyBy('source_id');

            foreach ($documents as $document) {
                $row        = $ledger->get($document->id);
                $journal    = $journals->get($document->id);
                $inMonth    = $document->date >= $start && $document->date < $end;
                $issued     = $inMonth && $this->isIssued($document);
                $inLedger   = $row === null ? $zero : AccountBalanceBucket::amount($row->net_in);
                $everBooked = $row !== null && (int) $row->ppn_lines > 0;
                $faktur     = $issued ? $this->toBase($document, AccountBalanceBucket::amount($document->tax_invoice_ppn_amount), $this->sign($document)) : $zero;

                $result['faktur'] = $result['faktur']->plus($faktur);
                $result['ledger'] = $result['ledger']->plus($inLedger);
                $result['documents'] += $issued ? 1 : 0;

                if ($faktur->isZero() && $inLedger->isZero()) {
                    continue;
                }

                $contribution                 = $faktur->minus($inLedger);
                $cause                        = $this->fakturCause($document, $issued, $inMonth, $inLedger, $everBooked, $journal, $row);
                $result['components'][$cause] = $result['components'][$cause]->plus($contribution);

                if ($cause === self::FAKTUR_AMOUNT && $contribution->abs()->isGreaterThanOrEqualTo($tolerance)) {
                    $result['amountDocuments']++;
                    $result['amountAbsolute'] = $result['amountAbsolute']->plus($contribution->abs());
                }
            }
        }

        return $result;
    }

    /**
     * Id faktur (tabel `$table`: penjualan atau pembelian) yang menjadi populasi rekonsiliasi (belum dihapus, sesuai cabang): faktur bernomor seri Faktur
     * Pajak yang bertanggal pada masa pajak, ditambah faktur yang jurnalnya memuat PPN pada masa pajak. Himpunan kedua
     * dibaca dari sisi jurnal (satu query atas baris pajak masa itu), bukan dengan `EXISTS` per faktur yang membuat waktu
     * naik sebanding seluruh faktur penjualan (kinerja, Task 9.1). Himpunannya sama dengan syarat `EXISTS` sebelumnya.
     * Id itu biasanya sudah dibaca `documentPass` dari baris pajak yang sama (`$ppnSources`), sehingga baris pajak masa itu
     * tidak dibaca ulang lewat `ppnLedgerLines` (Task 9.2; query itu memakai rencana yang memindai seluruh jurnal penjualan).
     *
     * @param  list<string>|null  $ppnSources  lihat `faktur()`
     * @return list<string> terurut
     */
    private function fakturCandidates(TaxSummaryFilter $filter, string $morph, string $table, string $start, string $end, ?array $ppnSources = null): array {
        $documents = fn (): Builder => DB::table("{$table} as si")
            ->whereNull('si.deleted_at')
            ->when($filter->branchId() !== null, fn (Builder $q) => $q->where('si.branch_id', $filter->branchId()));

        $ids = [];
        foreach ($documents()
            ->whereNotNull('si.tax_invoice_serial_number')->where('si.tax_invoice_serial_number', '!=', '')
            ->where('si.date', '>=', $start)->where('si.date', '<', $end)
            ->pluck('si.id') as $id) {
            $ids[(string) $id] = true;
        }

        $booked = $ppnSources ?? $this->ppnLedgerLines($morph, $start, $end)->distinct()->pluck('j.source_id')->all();
        // Pembacaan menurut kunci utama dibatasi (alasannya pada `InListLimit`).
        foreach (array_chunk($booked, InListLimit::PRIMARY_KEY) as $batch) {
            foreach ($documents()->whereIn('si.id', $batch)->pluck('si.id') as $id) {
                $ids[(string) $id] = true;
            }
        }

        $ids = array_keys($ids);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * Satu sebab untuk selisih sebuah faktur (himpunan tetap). Urutan: Nota Retur, pembalikan jurnal yang benar-benar
     * mengubah PPN masa ini, faktur yang belum punya jurnal sama sekali (disetujui tetapi belum diposting), lalu empat
     * sebab menurut Faktur Pajak dan jurnal masa ini.
     */
    private function fakturCause(object $document, bool $issued, bool $inMonth, BigDecimal $inLedger, bool $everBooked, ?object $journal, ?object $ledger): string {
        if (($document->return_against_id ?? null) !== null) {
            return self::FAKTUR_RETURN;
        }
        if ($this->reversalChangesPpn($ledger)) {
            return self::FAKTUR_REVERSAL;
        }
        if ($journal === null) {
            return self::FAKTUR_NOT_POSTED;
        }
        if ($issued) {
            return $inLedger->isZero() ? ($everBooked ? self::FAKTUR_TIMING : self::FAKTUR_NOT_SPLIT) : self::FAKTUR_AMOUNT;
        }

        return $inMonth && empty($document->tax_invoice_serial_number) ? self::FAKTUR_NOT_ISSUED : self::FAKTUR_TIMING;
    }

    /**
     * Pembalikan benar-benar mengubah PPN masa ini (U-5-44 butir 2, diputuskan pemilik produk 6 Desember 2026): hanya bila
     * masa ini punya baris PPN dari jurnal PEMBALIK (hanya jurnal yang memuat baris PPN yang dihitung), dan (a) bersih
     * pembalik dan pasangannya pada masa ini tidak nol, karena jurnal asalnya jatuh di bulan lain, atau (b) bersihnya nol
     * karena faktur diposting lalu dibalik dalam masa yang sama dan tidak ada jurnal aktif lain yang memuat PPN pada masa
     * ini. Pada masa asal, jurnal berstatus `reversed` yang pembaliknya jatuh di bulan lain adalah jurnal aktif: pembalikan
     * itu belum mengubah PPN masa asal. Faktur yang dibalik lalu dijurnal ulang dalam masa yang sama (jurnal aktif ada)
     * tidak termasuk: selisihnya sebab biasa, termasuk "jumlah berbeda".
     */
    private function reversalChangesPpn(?object $ledger): bool {
        if ($ledger === null || (int) $ledger->reversing_lines === 0) {
            return false;
        }

        return ! AccountBalanceBucket::amount($ledger->reversal_net)->isZero() || (int) $ledger->active_lines === 0;
    }

    /**
     * Faktur sisi itu yang bertanggal pada masa pajak, punya jurnal aktif, tetapi tidak punya baris pajak penambah di
     * jurnal mana pun (Requirement 8.3), dengan pajak dari `tax_amount` item tersimpan. Retur bernilai negatif.
     *
     * @return array{count: int, returns: int, amount: BigDecimal}
     */
    public function unsplit(TaxSummaryFilter $filter, string $side): array {
        $purchase      = $side === self::SIDE_PURCHASE;
        $morph         = $purchase ? (new PurchaseInvoice)->getMorphClass() : (new SalesInvoice)->getMorphClass();
        $table         = $purchase ? 'purchase_invoices' : 'sales_invoices';
        $items         = $purchase ? ['purchase_invoice_items', 'purchase_invoice_id'] : ['sales_invoice_items', 'sales_invoice_id'];
        [$start, $end] = $this->bounds($filter);
        $taxOf         = "(SELECT COALESCE(SUM(i.tax_amount), 0) FROM {$items[0]} i WHERE i.{$items[1]} = d.id AND i.deleted_at IS NULL)";
        $result        = ['count' => 0, 'returns' => 0, 'amount' => AccountBalanceBucket::amount(null)];

        $last = '';
        while (true) {
            $documents = DB::table("{$table} as d")
                ->whereNull('d.deleted_at')
                ->where('d.date', '>=', $start)->where('d.date', '<', $end)
                ->when($filter->branchId() !== null, fn (Builder $q) => $q->where('d.branch_id', $filter->branchId()))
                // Jurnal aktif yang bukan pembalikan (jurnal yang sudah dibalik atau dibatalkan tidak dihitung).
                ->whereExists(fn (Builder $e) => $e->selectRaw('1')->from('journals as j')
                    ->whereColumn('j.source_id', 'd.id')->where('j.source_type', $morph)
                    ->where('j.status', 'posted')->whereNull('j.reverses_journal_id'))
                ->whereNotExists(fn (Builder $e) => $e->selectRaw('1')->from('general_ledgers as gl')
                    ->join('journals as j2', 'j2.id', '=', 'gl.journal_id')
                    ->join('tax_rule_versions as v', 'v.id', '=', 'gl.tax_rule_version_id')
                    ->join('taxes as t', 't.id', '=', 'v.tax_id')
                    ->whereColumn('j2.source_id', 'd.id')->where('j2.source_type', $morph)
                    ->whereNull('gl.deleted_at')->whereIn('j2.status', ['posted', 'reversed'])
                    ->where('t.behavior', Tax::BEHAVIOR_ADDITIVE))
                ->whereRaw("{$taxOf} > 0")
                ->where('d.id', '>', $last)
                ->orderBy('d.id')
                ->limit($this->chunk)
                ->selectRaw("d.id AS id, d.exchange_rate AS exchange_rate, d.currency_code AS currency_code, d.return_against_id AS return_against_id, {$taxOf} AS tax_amount")
                ->get();
            if ($documents->isEmpty()) {
                break;
            }
            $last = (string) $documents->last()->id;

            foreach ($documents as $document) {
                $result['count']++;
                $result['returns'] += $document->return_against_id !== null ? 1 : 0;
                $result['amount'] = $result['amount']->plus($this->toBase($document, AccountBalanceBucket::amount($document->tax_amount), $this->sign($document)));
            }
        }

        return $result;
    }

    /**
     * Baris jurnal pajak pada masa pajak; cabang menurut cabang baris jurnal (U-G1b-14).
     *
     * @param  bool  $ignoreBranch  abaikan filter cabang: bahan populasi faktur, yang menurut cabang FAKTUR, bukan cabang baris
     */
    private function lineQuery(TaxSummaryFilter $filter, bool $ignoreBranch = false): Builder {
        [$start, $end] = $this->bounds($filter);
        $sales         = (new SalesInvoice)->getMorphClass();
        $purchase      = (new PurchaseInvoice)->getMorphClass();

        return DB::table('report_ledger_line_view as l')
            ->join('tax_rule_versions as v', 'v.id', '=', 'l.tax_rule_version_id')
            ->join('taxes as t', 't.id', '=', 'v.tax_id')
            ->leftJoin('sales_invoices as si', fn (JoinClause $join) => $join->on('si.id', '=', 'l.source_id')->where('l.source_type', '=', $sales))
            ->leftJoin('purchase_invoices as pi', fn (JoinClause $join) => $join->on('pi.id', '=', 'l.source_id')->where('l.source_type', '=', $purchase))
            ->where('l.transaction_date', '>=', $start)
            ->where('l.transaction_date', '<', $end)
            ->when(! $ignoreBranch && $filter->branchId() !== null, fn (Builder $q) => $q->where('l.branch_id', $filter->branchId()));
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @param  array<string, mixed>  $stats
     * @param  array{sales: bool, purchase: bool}  $sides
     * @return array{0: array<string, mixed>, 1: list<string>|null, 2: list<string>|null} statistik yang diperbarui, lalu id faktur penjualan dan id faktur pembelian bermuatan PPN penambah (null bila sisinya tidak dibaca); `$groups` diperbarui lewat referensi
     */
    private function documentPass(TaxSummaryFilter $filter, array $sides, array &$groups, array $stats): array {
        $tolerance = FinanceConsistencyChecker::tolerance($this->minor());

        // Id jurnal bermuatan pajak pada masa itu dibaca sekali (bukan satu query berkunci per potongan yang membaca ulang
        // seluruh baris pajak masa itu setiap kali); baris dan dokumennya tetap dibaca per potongan. Query yang sama juga
        // memberi id faktur penjualan yang jurnalnya memuat PPN penambah (bahan rekonsiliasi Faktur Pajak), jadi baris pajak
        // masa itu tidak dibaca sekali lagi untuk keperluan itu.
        $journals = $this->lineQuery($filter)
            ->whereNotNull('l.journal_id')
            ->where(function (Builder $q) use ($sides): void {
                if ($sides['sales']) {
                    $q->orWhereNotNull('si.id');
                }
                if ($sides['purchase']) {
                    $q->orWhereNotNull('pi.id');
                }
            })
            ->selectRaw(
                self::SIDE_SQL . ' AS side, l.journal_id AS journal_id, l.source_id AS source_id, MAX(CASE WHEN t.behavior = ? AND t.category IN (' . implode(', ', array_fill(0, \count(Tax::PPN_CATEGORIES), '?')) . ') THEN 1 ELSE 0 END) AS ppn_additive',
                [Tax::BEHAVIOR_ADDITIVE, ...Tax::PPN_CATEGORIES],
            )
            ->groupByRaw(self::SIDE_SQL . ', l.journal_id, l.source_id')
            ->orderBy('l.journal_id')
            ->get();
        $journalIds = $journals->pluck('journal_id')->map(fn ($id): string => (string) $id)->unique()->values()->all();
        // Hanya sisi penjualan yang menjadi bahan rekonsiliasi Faktur Pajak. Bila sisi itu tidak dibaca, daftarnya null (bukan
        // `[]`): `faktur()` memperlakukan `[]` sebagai "tidak ada faktur ber-PPN" dan akan membuang semuanya.
        // Dengan filter cabang, bagian jurnal menurut cabang BARIS jurnal tetapi populasi faktur menurut cabang FAKTUR
        // (U-G1b-14; `fakturCandidates` menyaring `si.branch_id`): id faktur dibaca dari baris pajak TANPA filter cabang
        // (jurnal faktur dapat tanpa cabang atau berbeda cabang dari fakturnya). Itu rencana cepat yang sama dengan laporan
        // semua cabang (review putaran 3, I-2), bukan `ppnLedgerLines` yang memindai seluruh jurnal penjualan.
        // Sisi pembelian (Faktur Pajak Masukan, Task 15) memakai cara yang sama dengan alias `pi`.
        $fakturSources      = $sides['sales'] ? $this->ppnSources($filter, $journals, self::SIDE_SALES) : null;
        $inputFakturSources = $sides['purchase'] ? $this->ppnSources($filter, $journals, self::SIDE_PURCHASE) : null;

        foreach (array_chunk($journalIds, $this->chunk) as $ids) {
            $lines = $this->lineQuery($filter)
                ->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->whereIn('l.journal_id', $ids)
                ->selectRaw(self::SIDE_SQL . ' AS side, l.journal_id AS journal_id, l.source_id AS source_id, j.reverses_journal_id AS reverses, t.id AS tax_id, t.name AS tax_name, t.category AS category, t.behavior AS behavior, v.id AS version_id, v.version AS version, v.rate AS rate, SUM(l.debit) AS debit, SUM(l.credit) AS credit')
                ->groupByRaw(self::SIDE_SQL . ', l.journal_id, l.source_id, j.reverses_journal_id, t.id, t.name, t.category, t.behavior, v.id, v.version, v.rate')
                ->get()
                ->groupBy('journal_id');

            $documents = [
                self::SIDE_SALES    => $this->documents('sales_invoices', $lines, self::SIDE_SALES, $sides['sales']),
                self::SIDE_PURCHASE => $this->documents('purchase_invoices', $lines, self::SIDE_PURCHASE, $sides['purchase']),
            ];

            foreach ($lines as $journalLines) {
                $first    = $journalLines->first();
                $side     = (string) $first->side;
                $document = $documents[$side][(string) $first->source_id] ?? null;
                $parsed   = $this->components($document);
                $stats['journals']++;
                if ($parsed === null) {
                    $stats['withoutBreakdown']++;
                }
                $sign  = ($first->reverses !== null ? -1 : 1) * $this->sign($document);
                $seen  = [];
                $pairs = [];

                foreach ($journalLines as $line) {
                    $key    = $this->key($side, (string) $line->tax_id, (string) $line->version_id);
                    $actual = $this->natural($side, (string) $line->behavior, AccountBalanceBucket::amount($line->debit), AccountBalanceBucket::amount($line->credit));
                    $part   = $parsed[$line->tax_id . '|' . $line->version_id] ?? null;
                    if ($part === null) {
                        $groups[$key]['noBreakdown'] = $groups[$key]['noBreakdown']->plus($actual);

                        continue;
                    }
                    $seen[$line->tax_id . '|' . $line->version_id] = true;

                    $expected                 = $this->toBase($document, $part['tax'], $sign);
                    $groups[$key]['document'] = $groups[$key]['document']->plus($expected);
                    $groups[$key]['dpp']      = $groups[$key]['dpp']->plus($this->toBase($document, $part['dpp'], $sign));
                    $stats['matchedLedger']   = $stats['matchedLedger']->plus($actual);
                    $stats['matchedDocument'] = $stats['matchedDocument']->plus($expected);
                    $pairs[]                  = ['key' => $key, 'gap' => $actual->minus($expected), 'withholding' => (string) $line->behavior === Tax::BEHAVIOR_WITHHOLDING];
                }

                // Selisih per pasangan (jurnal, kelompok): pembulatan valas pada pajak potong dijelaskan, selainnya gagal (U-5-43).
                $allowance   = $this->roundingAllowance($document, $parsed);
                $withholding = AccountBalanceBucket::amount(null);
                foreach ($pairs as $pair) {
                    if ($pair['withholding'] && $pair['gap']->abs()->isGreaterThanOrEqualTo($tolerance)) {
                        $withholding = $withholding->plus($pair['gap']->abs());
                    }
                }
                $rounded = $withholding->isGreaterThan(AccountBalanceBucket::amount(null)) && $withholding->isLessThanOrEqualTo($allowance);
                foreach ($pairs as $pair) {
                    $gap = $pair['gap']->abs();
                    if ($gap->isLessThan($tolerance)) {
                        continue;
                    }
                    if ($rounded && $pair['withholding']) {
                        $groups[$pair['key']]['rounding'] = $groups[$pair['key']]['rounding']->plus($pair['gap']);

                        continue;
                    }
                    $stats['mismatched']++;
                    $stats['mismatchedAbsolute'] = $stats['mismatchedAbsolute']->plus($gap);
                }

                // Komponen dokumen yang tidak punya baris di jurnal ini: tidak dipisah di ledger.
                foreach ($parsed ?? [] as $compKey => $part) {
                    if (isset($seen[$compKey])) {
                        continue;
                    }
                    $key = $this->key($side, $part['tax_id'], (string) $part['version_id']);
                    $groups[$key] ??= [
                        'side'        => $side,
                        'taxId'       => $part['tax_id'],
                        'taxName'     => $part['name'],
                        'category'    => $part['category'],
                        'behavior'    => $part['behavior'],
                        'versionId'   => $part['version_id'],
                        'version'     => null,
                        'rate'        => null,
                        'ledger'      => AccountBalanceBucket::amount(null),
                        'dpp'         => AccountBalanceBucket::amount(null),
                        'document'    => AccountBalanceBucket::amount(null),
                        'unsplit'     => AccountBalanceBucket::amount(null),
                        'noBreakdown' => AccountBalanceBucket::amount(null),
                        'rounding'    => AccountBalanceBucket::amount(null),
                    ];
                    $expected                 = $this->toBase($document, $part['tax'], $sign);
                    $groups[$key]['document'] = $groups[$key]['document']->plus($expected);
                    $groups[$key]['dpp']      = $groups[$key]['dpp']->plus($this->toBase($document, $part['dpp'], $sign));
                    $groups[$key]['unsplit']  = $groups[$key]['unsplit']->plus($expected);
                }
            }
        }

        $this->fillVersions($groups);

        return [$stats, $fakturSources, $inputFakturSources];
    }

    /**
     * Id faktur sisi itu yang jurnalnya memuat PPN penambah pada masa pajak (bahan `faktur()`). Tanpa filter cabang diambil
     * dari baris yang sudah dibaca `documentPass`; dengan filter cabang dibaca tanpa filter cabang baris (rencana yang sama,
     * lihat catatan di `documentPass`).
     *
     * @param  Collection<int, object>  $journals  baris `documentPass` (sisi, jurnal, sumber, penanda PPN penambah)
     * @return list<string>
     */
    private function ppnSources(TaxSummaryFilter $filter, Collection $journals, string $side): array {
        if ($filter->branchId() === null) {
            return $journals->filter(fn (object $row): bool => $row->side === $side && (int) $row->ppn_additive === 1)
                ->pluck('source_id')->map(fn ($id): string => (string) $id)->unique()->values()->all();
        }

        return $this->lineQuery($filter, ignoreBranch: true)
            ->whereNotNull('l.journal_id')
            ->whereNotNull($side === self::SIDE_PURCHASE ? 'pi.id' : 'si.id')
            ->where('t.behavior', Tax::BEHAVIOR_ADDITIVE)
            ->whereIn('t.category', Tax::PPN_CATEGORIES)
            ->distinct()
            ->pluck('l.source_id')->map(fn ($id): string => (string) $id)->values()->all();
    }

    /**
     * Dokumen sumber potongan ini untuk satu sisi; kosong bila sisi itu tidak boleh dibaca.
     *
     * @param  Collection<string, Collection<int, object>>  $lines
     * @return array<string, object>
     */
    private function documents(string $table, Collection $lines, string $side, bool $allowed): array {
        if (! $allowed) {
            return [];
        }
        $ids = [];
        foreach ($lines as $journalLines) {
            if ($journalLines->first()->side === $side) {
                $ids[(string) $journalLines->first()->source_id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        return DB::table($table)->whereIn('id', array_keys($ids))
            ->get(['id', 'tax_breakdown', 'exchange_rate', 'currency_code', 'return_against_id'])
            ->keyBy('id')->all();
    }

    /**
     * Toleransi pembulatan satu jurnal (U-5-43, diputuskan pemilik produk 6 Desember 2026): hanya untuk dokumen valas dengan
     * W >= 2 pajak potong, sebesar (W - 1) satuan terkecil mata uang dasar. Sebabnya `DocumentFxScaler::components`:
     * potongan asing dijumlahkan lalu dibulatkan sekali, tiap komponen dibulatkan sendiri, dan sisanya ditaruh pada
     * komponen potong terakhir, sehingga jurnal dapat berbeda dari pembulatan per komponen pada rincian dokumen. Selisih itu
     * hasil W + 1 pembulatan (masing-masing paling banyak setengah satuan), jadi paling banyak floor((W + 1) / 2) satuan;
     * (W - 1) selalu sama atau lebih besar untuk W >= 2 dan tetap sederhana. Dokumen rupiah (mata uang dasar) tidak
     * mendapat toleransi (nol).
     *
     * @param  array<string, array<string, mixed>>|null  $parsed
     */
    private function roundingAllowance(?object $document, ?array $parsed): BigDecimal {
        $zero = AccountBalanceBucket::amount(null);
        if ($parsed === null || ! $this->isForeign($document)) {
            return $zero;
        }
        $withholding = 0;
        foreach ($parsed as $part) {
            // Hanya komponen potong bernilai positif: `InvoiceTaxComponentsBuilder::withholdingComponents` melewati jumlah nol atau kurang.
            $withholding += $part['behavior'] === Tax::BEHAVIOR_WITHHOLDING && $part['tax']->isPositive() ? 1 : 0;
        }

        return $withholding < 2 ? $zero : FinanceConsistencyChecker::tolerance($this->minor())->multipliedBy($withholding - 1)->toScale(AccountBalanceBucket::SCALE);
    }

    /** Dokumen bermata uang asing dengan kurs tersimpan (sama dengan syarat konversi di `toBase`). */
    private function isForeign(?object $document): bool {
        $code = $document->currency_code ?? null;
        $fx   = $document->exchange_rate ?? null;

        return $code !== null && $code !== '' && $fx !== null && (float) $fx > 0 && (string) $code !== (string) $this->base()[0];
    }

    /**
     * Komponen `tax_breakdown` per (pajak, versi) dalam mata uang dokumen; null bila dokumen tidak punya rincian yang
     * dapat dibaca (belum ada rincian, gagal dibangun, atau bukan JSON yang sah).
     *
     * @return array<string, array{tax_id: string, version_id: ?string, name: string, category: string, behavior: string, tax: BigDecimal, dpp: BigDecimal}>|null
     */
    private function components(?object $document): ?array {
        $raw = $document->tax_breakdown ?? null;
        if (! \is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $components = \is_array($data) ? ($data['components'] ?? null) : null;
        if (! \is_array($components)) {
            return null;
        }

        $result = [];
        foreach ($components as $component) {
            if (! \is_array($component) || ! isset($component['tax_id'])) {
                continue;
            }
            try {
                $tax = BigDecimal::of(Decimal::normalize((string) ($component['tax_amount'] ?? 0)));
                $dpp = BigDecimal::of(Decimal::normalize((string) ($component['dpp_amount'] ?? 0)));
            } catch (Throwable) {
                continue;
            }
            $version = isset($component['rule_version_id']) && $component['rule_version_id'] !== '' ? (string) $component['rule_version_id'] : null;
            $key     = $component['tax_id'] . '|' . ($version ?? '');

            $result[$key] ??= [
                'tax_id'     => (string) $component['tax_id'],
                'version_id' => $version,
                'name'       => (string) ($component['tax_name'] ?? ''),
                'category'   => (string) ($component['category'] ?? Tax::CATEGORY_UNCLASSIFIED),
                'behavior'   => (string) ($component['behavior'] ?? Tax::BEHAVIOR_ADDITIVE),
                'tax'        => AccountBalanceBucket::amount(null),
                'dpp'        => AccountBalanceBucket::amount(null),
            ];
            $result[$key]['tax'] = $result[$key]['tax']->plus($tax);
            $result[$key]['dpp'] = $result[$key]['dpp']->plus($dpp);
        }

        return $result === [] ? null : $result;
    }

    /**
     * Nomor versi dan tarif untuk kelompok yang hanya dikenal dari rincian dokumen.
     *
     * @param  array<string, array<string, mixed>>  $groups
     */
    private function fillVersions(array &$groups): void {
        $missing = [];
        foreach ($groups as $group) {
            if ($group['version'] === null && $group['versionId'] !== null && $group['versionId'] !== '') {
                $missing[$group['versionId']] = true;
            }
        }
        if ($missing === []) {
            return;
        }

        $versions = DB::table('tax_rule_versions')->whereIn('id', array_keys($missing))->get(['id', 'version', 'rate'])->keyBy('id');
        foreach ($groups as $key => $group) {
            $version = $versions->get($group['versionId'] ?? '');
            if ($group['version'] === null && $version !== null) {
                $groups[$key]['version'] = (int) $version->version;
                $groups[$key]['rate']    = (string) $version->rate;
            }
        }
    }

    /** Jumlah dokumen dalam mata uang dasar, dibulatkan HALF_UP ke satuan terkecil per (dokumen, kelompok). */
    private function toBase(?object $document, BigDecimal $amount, int $sign): BigDecimal {
        $rate = $this->isForeign($document) ? BigDecimal::of(Decimal::normalize($document->exchange_rate)) : BigDecimal::one();
        $base = $amount->multipliedBy($rate)->toScale($this->minor(), RoundingMode::HalfUp)->toScale(AccountBalanceBucket::SCALE);

        return $sign < 0 ? $base->negated() : $base;
    }

    /** Retur bernilai negatif. */
    private function sign(?object $document): int {
        return ($document->return_against_id ?? null) !== null ? -1 : 1;
    }

    private function minor(): int {
        return $this->base()[1];
    }

    /**
     * @return array{0: ?string, 1: int} kode dan satuan terkecil mata uang dasar
     */
    private function base(): array {
        return $this->base ??= $this->journals->baseCurrency();
    }

    /**
     * Jumlah menurut sisi alaminya: PPN Keluaran dan pajak potong atas pembelian di kredit; PPN Masukan dan pajak potong
     * atas penjualan di debit; sumber lain menurut debit.
     */
    private function natural(string $side, string $behavior, BigDecimal $debit, BigDecimal $credit): BigDecimal {
        $creditSide = match ($side) {
            self::SIDE_SALES    => $behavior === Tax::BEHAVIOR_ADDITIVE,
            self::SIDE_PURCHASE => $behavior === Tax::BEHAVIOR_WITHHOLDING,
            default             => false,
        };

        return $creditSide ? $credit->minus($debit) : $debit->minus($credit);
    }

    private function key(string $side, string $taxId, string $versionId): string {
        return "{$side}|{$taxId}|{$versionId}";
    }

    private function readsDocuments(array $sides, string $side): bool {
        return ($sides[$side] ?? false) === true;
    }

    /**
     * Awal masa pajak dan batas atas eksklusifnya (zona penyimpanan).
     *
     * @return array{0: string, 1: string}
     */
    private function bounds(TaxSummaryFilter $filter): array {
        return [$this->periods->storageDayStart($filter->firstDay()), $this->periods->storageDayStart($filter->lastDay(), 1)];
    }

    /** Faktur belum dibatalkan dan sudah lewat persetujuan, dengan nomor seri Faktur Pajak. */
    private function isIssued(object $document): bool {
        if (empty($document->tax_invoice_serial_number)) {
            return false;
        }
        $statuses = json_decode((string) $document->status, true);
        if (! \is_array($statuses) || \in_array(FormStatus::CANCELED->value, $statuses, true)) {
            return false;
        }

        foreach (self::POST_APPROVAL as $status) {
            if (\in_array($status->value, $statuses, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Baris PPN penambah pada jurnal aktif (`posted`/`reversed`) bersumber faktur jenis `$morph` dan bertanggal pada masa
     * pajak.
     */
    private function ppnLedgerLines(string $morph, string $start, string $end): Builder {
        return DB::table('general_ledgers as gl')
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->join('tax_rule_versions as v', 'v.id', '=', 'gl.tax_rule_version_id')
            ->join('taxes as t', 't.id', '=', 'v.tax_id')
            ->where('j.source_type', $morph)
            ->whereNull('gl.deleted_at')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereIn('t.category', Tax::PPN_CATEGORIES)
            ->where('t.behavior', Tax::BEHAVIOR_ADDITIVE)
            ->where('gl.transaction_date', '>=', $start)
            ->where('gl.transaction_date', '<', $end);
    }
}
