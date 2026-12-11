<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Report\Export\ExportAmount;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pemeriksaan konsistensi laporan keuangan menurut bentuknya (Finance Fase 5, Task 4.3, Requirement 9.2). Berbeda
 * dengan `ReportConsistencyChecker` (jumlah baris KPI vs tabel, hanya non-production), pemeriksaan ini membandingkan
 * uang secara eksak dan selalu berjalan; hasilnya tampil di halaman dan PDF.
 */
final class FinanceConsistencyChecker {
    public const TB_MOVEMENT   = 'tb_movement';
    public const TB_CLOSING    = 'tb_closing';
    public const GL_CLOSING    = 'gl_closing';
    public const BS_BALANCED   = 'bs_balanced';
    public const BS_EARNINGS   = 'bs_current_earnings';
    public const PL_EARNINGS   = 'pl_earnings';
    public const CF_CHANGE     = 'cf_cash_change';
    public const CF_DETAIL     = 'cf_unclassified_detail';
    public const CF_EARNINGS   = 'cf_net_profit';
    public const AGING_CONTROL = 'aging_control';
    public const TAX_BREAKDOWN = 'tax_breakdown';
    public const TAX_FAKTUR    = 'tax_faktur';

    /** Faktur Pajak Masukan (faktur pembelian) pada Rekap Pajak, Fase 5 Task 15. */
    public const TAX_FAKTUR_INPUT = 'tax_faktur_input';

    /** @var list<string> */
    public const KEYS = [self::TB_MOVEMENT, self::TB_CLOSING, self::GL_CLOSING, self::BS_BALANCED, self::BS_EARNINGS, self::PL_EARNINGS, self::CF_CHANGE, self::CF_DETAIL, self::CF_EARNINGS, self::AGING_CONTROL, self::TAX_BREAKDOWN, self::TAX_FAKTUR, self::TAX_FAKTUR_INPUT];

    public const OK      = 'ok';
    public const FAILED  = 'failed';
    public const SKIPPED = 'skipped';

    /** Penanda bahwa selisih Arus Kas akibat akun belum berkategori sudah dicatat hari ini. */
    private const UNCATEGORIZED_LOGGED = 'finance-report:cf-uncategorized-logged';

    /**
     * Neraca Saldo: total debit = total kredit, untuk mutasi dan saldo akhir (P-1).
     *
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function trialBalance(TrialBalanceStatement $statement): array {
        $totals = $statement->totals;

        return [
            $this->compare(self::TB_MOVEMENT, $totals['debit'], $totals['credit']),
            $this->compare(self::TB_CLOSING, $totals['closing_debit'], $totals['closing_credit']),
        ];
    }

    /**
     * Buku Besar: saldo akhir tiap akun = saldo akhir Neraca Saldo (P-4).
     *
     * @param  array<string, string>|null  $ledgerClosing  saldo mentah akhir per akun menurut Buku Besar; null bila filter
     *                                                     pihak/sumber membuat keduanya tidak sebanding
     * @param  array<string, array<string, string>>  $trialBalance  keluaran `BalanceReader::trialBalance`
     * @param  array<string, string>  $accountCodes
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function ledger(?array $ledgerClosing, array $trialBalance, array $accountCodes): array {
        if ($ledgerClosing === null) {
            return [$this->result(self::GL_CLOSING, self::SKIPPED, null, null, __('report.finance.check.gl_closing.skipped'))];
        }

        $mismatches = [];
        foreach (array_unique([...array_keys($ledgerClosing), ...array_keys($trialBalance)]) as $accountId) {
            $expected = AccountBalanceBucket::amount($trialBalance[$accountId]['closing_balance'] ?? null);
            $actual   = AccountBalanceBucket::amount($ledgerClosing[$accountId] ?? null);
            if (! $expected->isEqualTo($actual)) {
                $mismatches[$accountId] = [$expected, $actual];
            }
        }

        if ($mismatches === []) {
            return [$this->result(self::GL_CLOSING, self::OK, null, null, null)];
        }

        Log::warning('Laporan keuangan: saldo akhir Buku Besar berbeda dari Neraca Saldo', ['accounts' => array_keys($mismatches)]);

        /** @var BigDecimal $expected */
        [$expected, $actual] = reset($mismatches);
        $accountId           = (string) array_key_first($mismatches);

        return [$this->result(self::GL_CLOSING, self::FAILED, (string) $expected, (string) $actual, __('report.finance.check.gl_closing.failed', [
            'count'   => \count($mismatches),
            'account' => $accountCodes[$accountId] ?? $accountId,
        ]))];
    }

    /**
     * Umur piutang/utang: total umur = saldo akun kontrol buku besar pada tanggal yang sama (P-6, Requirement 7.4).
     * Dianggap berbeda bila selisih mutlaknya satu satuan terkecil mata uang dasar atau lebih, sama dengan rekonsiliasi
     * sub-ledger Fase 4. Selisih dilaporkan beserta rinciannya, tidak pernah disembunyikan.
     *
     * @param  array{gl: BigDecimal, aging: BigDecimal, components: array<string, BigDecimal>}|null  $reconciliation
     *                                                                                                                null untuk laporan per cabang: tidak diperiksa
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function aging(?array $reconciliation, int $minorUnit, bool $ledgerDetail = true): array {
        if ($reconciliation === null) {
            $reason = $ledgerDetail ? 'skipped' : 'no_permission';

            return [$this->result(self::AGING_CONTROL, self::SKIPPED, null, null, __("report.finance.check.aging_control.{$reason}"))];
        }

        $expected   = $reconciliation['gl'];
        $actual     = $reconciliation['aging'];
        $difference = $expected->minus($actual);
        $tolerance  = self::tolerance(min(4, $minorUnit));
        if ($difference->abs()->isLessThan($tolerance)) {
            return [$this->result(self::AGING_CONTROL, self::OK, (string) $expected, (string) $actual, null)];
        }

        $amount = fn (BigDecimal $value): string => (new ExportAmount((string) $value))->forExport(false);
        $parts  = [];
        foreach ($reconciliation['components'] as $key => $value) {
            if (! $value->isZero()) {
                $parts[] = __("report.finance.aging.component.{$key}") . ': ' . $amount($value);
            }
        }
        $unexplained = $reconciliation['components']['unexplained'] ?? BigDecimal::zero();
        if (! $unexplained->abs()->isLessThan($tolerance)) {
            Log::warning('Laporan keuangan: umur piutang/utang berbeda dari akun kontrol tanpa penjelasan', ['expected' => (string) $expected, 'actual' => (string) $actual, 'unexplained' => (string) $unexplained]);
        }

        return [$this->result(self::AGING_CONTROL, self::FAILED, (string) $expected, (string) $actual, __('report.finance.check.aging_control.failed', [
            'difference' => $amount($difference),
            'components' => implode('; ', $parts),
        ]))];
    }

    /**
     * Rekap Pajak: jumlah pajak pada baris jurnal sama dengan jumlah pajak pada `tax_breakdown` dokumen sumbernya, dibandingkan
     * per (jurnal, kelompok pajak) agar pembulatan tidak menumpuk (U-5-43). Gagal bila ada pasangan yang berbeda satu
     * satuan terkecil atau lebih. Selisih karena dokumen tanpa rincian atau komponen yang tidak dipisah bukan kegagalan:
     * keduanya ditampilkan terpisah pada baris laporan. Pembulatan valas pada pajak potong dalam jatah `(jumlah pajak
     * potong - 1)` satuan terkecil per faktur valas juga bukan kegagalan dan tampil sebagai "pembulatan" (U-5-43; dinilai
     * oleh `TaxSummaryBuilder`, sehingga `mismatched` sudah tidak memuatnya). `expected` = jumlah menurut dokumen, `actual` = jumlah di jurnal;
     * pada kegagalan angka itu tidak dikirim, karena selisih antarpasangan dapat saling meniadakan, jadi yang dilaporkan
     * jumlah pasangan dan jumlah selisih mutlaknya.
     *
     * @param  array{mismatched: int, mismatchedAbsolute: BigDecimal, matchedLedger: BigDecimal, matchedDocument: BigDecimal}|null  $stats  null bila pengguna tidak boleh
     *                                                                                                                                      membaca dokumen sumber: tidak diperiksa, tanpa angka
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function taxBreakdown(?array $stats, int $minorUnit): array {
        if ($stats === null) {
            return [$this->result(self::TAX_BREAKDOWN, self::SKIPPED, null, null, __('report.finance.check.tax_breakdown.no_permission'))];
        }
        if ($stats['mismatched'] === 0) {
            return [$this->result(self::TAX_BREAKDOWN, self::OK, (string) $stats['matchedDocument'], (string) $stats['matchedLedger'], null)];
        }

        Log::warning('Laporan keuangan: Rekap Pajak berbeda dari rincian pajak dokumen', ['pairs' => $stats['mismatched'], 'absolute' => (string) $stats['mismatchedAbsolute'], 'minor' => $minorUnit]);

        return [$this->result(self::TAX_BREAKDOWN, self::FAILED, null, null, __('report.finance.check.tax_breakdown.failed', [
            'count'      => $stats['mismatched'],
            'difference' => (new ExportAmount((string) $stats['mismatchedAbsolute']))->forExport(false),
        ]))];
    }

    /**
     * Rekap Pajak: faktur penjualan yang punya Faktur Pajak dan PPN pada jurnal masa yang sama harus bernilai sama.
     * Faktur Pajak yang belum diterbitkan, berbeda masa, atau tidak dipisah di ledger bukan kegagalan: sebabnya dijelaskan
     * pada blok rekonsiliasi. Pada kegagalan yang dilaporkan jumlah faktur dan jumlah selisih mutlaknya (selisih antarfaktur
     * dapat saling meniadakan).
     *
     * @param  array{amountDocuments: int, amountAbsolute: BigDecimal}|null  $faktur  null bila pengguna tidak boleh membaca faktur penjualan
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function taxFaktur(?array $faktur, int $minorUnit): array {
        return $this->fakturCheck(self::TAX_FAKTUR, $faktur, $minorUnit);
    }

    /**
     * Rekap Pajak: faktur pembelian yang punya Faktur Pajak Masukan dan PPN Masukan pada jurnal masa yang sama harus
     * bernilai sama (Fase 5 Task 15). Aturannya sama dengan `taxFaktur()`.
     *
     * @param  array{amountDocuments: int, amountAbsolute: BigDecimal}|null  $faktur  null bila pengguna tidak boleh membaca faktur pembelian
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function taxFakturInput(?array $faktur, int $minorUnit): array {
        return $this->fakturCheck(self::TAX_FAKTUR_INPUT, $faktur, $minorUnit);
    }

    /**
     * @param  array{amountDocuments: int, amountAbsolute: BigDecimal}|null  $faktur
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    private function fakturCheck(string $key, ?array $faktur, int $minorUnit): array {
        if ($faktur === null) {
            return [$this->result($key, self::SKIPPED, null, null, __("report.finance.check.{$key}.no_permission"))];
        }
        if ($faktur['amountDocuments'] === 0) {
            return [$this->result($key, self::OK, null, null, null)];
        }

        Log::warning('Laporan keuangan: Faktur Pajak berbeda dari PPN pada jurnal faktur yang sama', ['check' => $key, 'documents' => $faktur['amountDocuments'], 'absolute' => (string) $faktur['amountAbsolute'], 'minor' => $minorUnit]);

        return [$this->result($key, self::FAILED, null, null, __("report.finance.check.{$key}.failed", [
            'count'      => $faktur['amountDocuments'],
            'difference' => (new ExportAmount((string) $faktur['amountAbsolute']))->forExport(false),
        ]))];
    }

    /** Batas "seimbang": selisih mutlak harus lebih kecil dari satu satuan terkecil mata uang dasar (U-5-16). */
    public static function tolerance(int $minorUnit): BigDecimal {
        return BigDecimal::ofUnscaledValue(1, $minorUnit);
    }

    /**
     * Neraca: Aset = Liabilitas + Ekuitas pada tiap tanggal (P-2, Requirement 5.3). Selisih yang lebih kecil dari satu
     * satuan terkecil mata uang dasar dianggap sama. Bila gagal dan ada akun belum terklasifikasi pada kolom itu,
     * pesannya menunjuk akun-akun tersebut, bukan audit buku besar (U-5-14).
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal, unclassified: list<string>}>  $columns
     *                                                                                                                     aset dan liabilitas + ekuitas
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function balanceSheet(array $columns, int $minorUnit): array {
        return [$this->columnCheck(self::BS_BALANCED, $columns, self::tolerance($minorUnit))];
    }

    /**
     * Neraca: Laba Berjalan = laba bersih menurut baris jurnal sejak awal tahun fiskal (P-5).
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal}>  $columns  hanya tanggal yang punya
     *                                                                                         tahun fiskal
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function currentEarnings(array $columns): array {
        return [$this->columnCheck(self::BS_EARNINGS, $columns)];
    }

    /**
     * Laba Rugi: laba bersih laporan = jumlah langsung baris jurnal akun laba rugi pada rentang itu (`LedgerEarnings`),
     * tanpa proyeksi dan tanpa pohon akun. Neraca tidak dibaca di sini.
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal}>  $columns
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function incomeStatement(array $columns): array {
        return [$this->columnCheck(self::PL_EARNINGS, $columns)];
    }

    /**
     * Arus Kas: jumlah ketiga aktivitas = perubahan saldo akun kas (Requirement 6.3 dan 9.2), harus persis sama. Bila
     * tidak ada selisih tetapi juga tidak ada akun berkategori kas, tidak ada yang dapat dibandingkan.
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal, accounts: list<string>, imbalance: BigDecimal, uncategorizedOnly: bool}>  $columns
     *                                                                                                                                                                 `expected` perubahan saldo kas, `actual` jumlah aktivitas, `accounts` akun belum terklasifikasi yang
     *                                                                                                                                                                 bermutasi, `imbalance` selisih debit-kredit rentang itu, `uncategorizedOnly` penyebabnya hanya akun belum
     *                                                                                                                                                                 berkategori
     * @param  bool  $singleBranch  laporan satu cabang: jurnal lintas cabang juga dapat menimbulkan selisih debit-kredit
     * @param  int|null  $accountLimit  batas nomor akun penyebab yang ditulis pada keterangan; null = semua
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function cashChange(array $columns, bool $hasCashAccount, bool $singleBranch = false, ?int $accountLimit = null): array {
        $key    = self::CF_CHANGE;
        $failed = $this->failedCashColumns($columns);

        if ($failed === []) {
            return $hasCashAccount
                ? [$this->result($key, self::OK, (string) $columns[0]['expected'], (string) $columns[0]['actual'], null)]
                : [$this->result($key, self::SKIPPED, null, null, __("report.finance.check.{$key}.no_cash_account"))];
        }

        $column                                                           = $failed[0];
        ['label' => $label, 'expected' => $expected, 'actual' => $actual] = $column;

        $detail = [__("report.finance.check.{$key}.failed", ['column' => $label, 'difference' => (new ExportAmount((string) $expected->minus($actual)))->forExport(false)])];
        if (! $hasCashAccount) {
            $detail[] = __("report.finance.check.{$key}.no_cash_account");
        }
        if ($column['accounts'] !== []) {
            $detail[] = __("report.finance.check.{$key}.accounts", ['accounts' => FinanceReportNotices::accountList($column['accounts'], $accountLimit)]);
        }
        if (! $column['imbalance']->isZero()) {
            $detail[] = __("report.finance.check.{$key}." . ($singleBranch ? 'imbalance_branch' : 'imbalance'), ['imbalance' => (new ExportAmount((string) $column['imbalance']))->forExport(false)]);
        }

        return [$this->result($key, self::FAILED, (string) $expected, (string) $actual, implode(' ', $detail))];
    }

    /**
     * Arus Kas: jumlah akun penyebab ditambah selisih jurnal tidak seimbang = total "belum terklasifikasi", sehingga
     * rincian yang ditampilkan memang menjelaskan seluruh selisih.
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal}>  $columns  `expected` total belum
     *                                                                                         terklasifikasi, `actual` jumlah rinciannya
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function unclassifiedDetail(array $columns): array {
        return [$this->columnCheck(self::CF_DETAIL, $columns)];
    }

    /**
     * Mencatat kegagalan `cashChange()`; dipanggil sesudah transaksi pembacaan laporan selesai, agar penanda di cache
     * tidak ikut di dalamnya. Sesudah deploy semua akun belum berkategori, sehingga pemeriksaan itu gagal pada tiap
     * pembukaan laporan: keadaan itu cukup dicatat sekali sehari sebagai informasi; penyebab lain tetap peringatan
     * setiap kali.
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal, uncategorizedOnly: bool}>  $columns
     *                                                                                                                  sama dengan masukan `cashChange()`
     */
    public function logCashChange(array $columns): void {
        $failed = $this->failedCashColumns($columns);
        if ($failed === []) {
            return;
        }

        $unexpected = array_values(array_filter($failed, fn (array $column) => ! $column['uncategorizedOnly']));
        $column     = $unexpected[0] ?? $failed[0];
        $context    = ['check' => self::CF_CHANGE, 'column' => $column['label'], 'expected' => (string) $column['expected'], 'actual' => (string) $column['actual']];

        if ($unexpected !== []) {
            Log::warning('Laporan keuangan: pemeriksaan konsistensi gagal', $context);
        } elseif (Cache::add(self::UNCATEGORIZED_LOGGED, true, now()->addDay())) {
            Log::info('Laporan keuangan: Arus Kas belum cocok karena masih ada akun tanpa kategori arus kas (dicatat sekali sehari)', $context);
        }
    }

    /**
     * Arus Kas: laba bersih yang dipakai = jumlah langsung baris jurnal akun laba rugi pada rentang itu
     * (`LedgerEarnings`), sama dengan pemeriksaan Laba Rugi.
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal}>  $columns
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function cashFlowEarnings(array $columns): array {
        return [$this->columnCheck(self::CF_EARNINGS, $columns)];
    }

    /**
     * Kolom yang jumlah aktivitasnya tidak sama dengan perubahan saldo kas.
     *
     * @template T of array{expected: BigDecimal, actual: BigDecimal}
     *
     * @param  list<T>  $columns
     * @return list<T>
     */
    private function failedCashColumns(array $columns): array {
        return array_values(array_filter($columns, fn (array $column) => ! $column['expected']->isEqualTo($column['actual'])));
    }

    /**
     * Satu pemeriksaan untuk seluruh kolom (laporan dan pembanding); yang dilaporkan kolom pertama yang gagal.
     *
     * @param  list<array{label: string, expected: BigDecimal, actual: BigDecimal, unclassified?: list<string>}>  $columns
     *                                                                                                                      kosong = tidak diperiksa
     * @param  BigDecimal|null  $tolerance  selisih mutlak harus lebih kecil dari ini; null = harus persis sama
     * @return array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}
     */
    private function columnCheck(string $key, array $columns, ?BigDecimal $tolerance = null): array {
        if ($columns === []) {
            return $this->result($key, self::SKIPPED, null, null, __("report.finance.check.{$key}.skipped"));
        }

        foreach ($columns as $column) {
            ['label' => $label, 'expected' => $expected, 'actual' => $actual] = $column;

            $difference = $expected->minus($actual);
            if ($tolerance === null ? $difference->isZero() : $difference->abs()->isLessThan($tolerance)) {
                continue;
            }

            Log::warning('Laporan keuangan: pemeriksaan konsistensi gagal', ['check' => $key, 'column' => $label, 'expected' => (string) $expected, 'actual' => (string) $actual]);

            $unclassified = $column['unclassified'] ?? [];
            $message      = $unclassified === [] ? 'failed' : 'failed_unclassified';

            return $this->result($key, self::FAILED, (string) $expected, (string) $actual, __("report.finance.check.{$key}.{$message}", [
                'column'     => $label,
                'difference' => (new ExportAmount((string) $difference))->forExport(false),
                'accounts'   => implode(', ', $unclassified),
            ]));
        }

        return $this->result($key, self::OK, (string) $columns[0]['expected'], (string) $columns[0]['actual'], null);
    }

    /**
     * @return array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}
     */
    private function compare(string $key, string $expected, string $actual): array {
        $equal = AccountBalanceBucket::amount($expected)->isEqualTo(AccountBalanceBucket::amount($actual));
        if (! $equal) {
            Log::warning('Laporan keuangan: pemeriksaan konsistensi gagal', ['check' => $key, 'expected' => $expected, 'actual' => $actual]);
        }

        return $this->result($key, $equal ? self::OK : self::FAILED, $expected, $actual, null);
    }

    /**
     * @return array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}
     */
    private function result(string $key, string $status, ?string $expected, ?string $actual, ?string $detail): array {
        return [
            'key'      => $key,
            'name'     => __("report.finance.check.{$key}.name"),
            'expected' => $expected,
            'actual'   => $actual,
            'status'   => $status,
            'detail'   => $detail,
        ];
    }
}
