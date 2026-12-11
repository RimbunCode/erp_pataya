<?php

namespace App\Services\Report\Finance;

use App\Enums\PostingDocumentType;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Accounting\TaxSplitResolver;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\ReportAccess;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Isi Rekap Pajak (Finance Fase 5, Task 8.1, Requirement 8, 9, dan 11), dipakai halaman dan ekspor. Izin `select`
 * `GeneralLedger` dan cabang sudah diperiksa pemanggil (controller/`ReportExportController` dan pembuatan filter).
 *
 * Bagian yang bersumber dari dokumen (DPP, jumlah pajak dokumen, Faktur Pajak, faktur tidak terpisah) hanya dibaca bagi
 * yang juga boleh melihat modul fakturnya (`select` Sales Invoice atau Purchase Invoice, hanya-pembuat ditolak); tanpa
 * izin itu datanya tidak dihitung dan tidak dikirim (U-5-38). Laporan ini tidak menampilkan nomor akun, kode jurnal, atau
 * kode dokumen, sehingga tidak ada rincian buku besar yang perlu digerbangi (U-5-30).
 *
 * Satu transaksi agar semua bagian berasal dari keadaan yang sama (MySQL REPEATABLE READ).
 */
final class TaxSummaryReport {
    public const KEY = 'tax_summary';

    /** Urutan bagian pada halaman dan ekspor. */
    private const SIDES = [TaxSummaryBuilder::SIDE_SALES, TaxSummaryBuilder::SIDE_PURCHASE, TaxSummaryBuilder::SIDE_OTHER];

    public function __construct(
        private readonly TaxSummaryBuilder $builder,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
        private readonly TaxSplitResolver $splits,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(TaxSummaryFilter $filter, PermissionChecker $permissions): array {
        return DB::transaction(fn (): array => $this->read($filter, $permissions));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(TaxSummaryFilter $filter, PermissionChecker $permissions): array {
        [$baseCurrency, $minor] = $this->journals->baseCurrency();
        $sides                  = [
            TaxSummaryBuilder::SIDE_SALES    => ReportAccess::allows($permissions, SalesInvoice::class),
            TaxSummaryBuilder::SIDE_PURCHASE => ReportAccess::allows($permissions, PurchaseInvoice::class),
        ];
        $anyDocuments = $sides[TaxSummaryBuilder::SIDE_SALES] || $sides[TaxSummaryBuilder::SIDE_PURCHASE];

        ['groups' => $groups, 'stats' => $stats, 'fakturSources' => $fakturSources, 'inputFakturSources' => $inputFakturSources] = $this->builder->groups($filter, $sides);
        $faktur                                                                                                                  = $sides[TaxSummaryBuilder::SIDE_SALES] ? $this->builder->faktur($filter, $fakturSources) : null;
        // Faktur Pajak Masukan (faktur pembelian; Task 15): hanya bagi yang boleh membaca faktur pembelian.
        $fakturInput = $sides[TaxSummaryBuilder::SIDE_PURCHASE] ? $this->builder->faktur($filter, $inputFakturSources, TaxSummaryBuilder::SIDE_PURCHASE) : null;
        $unsplit     = [];
        foreach ([TaxSummaryBuilder::SIDE_SALES, TaxSummaryBuilder::SIDE_PURCHASE] as $side) {
            $unsplit[$side] = $sides[$side] ? $this->presentUnsplit($this->builder->unsplit($filter, $side), $side) : null;
        }

        $rows = $this->rows($groups);

        return [
            'month'          => $filter->month(),
            'baseCurrency'   => $baseCurrency,
            'documentAccess' => $sides,
            'sections'       => $this->sections($rows),
            'faktur'         => $faktur === null ? null : $this->presentFaktur($faktur, $this->ppnTotal($groups, TaxSummaryBuilder::SIDE_SALES), 'faktur'),
            'fakturInput'    => $fakturInput === null ? null : $this->presentFaktur($fakturInput, $this->ppnTotal($groups, TaxSummaryBuilder::SIDE_PURCHASE), 'faktur_input'),
            'unsplit'        => $unsplit,
            'total'          => \count($rows),
            'kpi'            => $this->kpi($groups),
            'checks'         => [
                ...$this->checker->taxBreakdown($anyDocuments ? $stats : null, $minor),
                ...$this->checker->taxFaktur($faktur, $minor),
                // Pemeriksaan Faktur Pajak Masukan hanya ada bagi yang boleh membaca faktur pembelian: tanpa izin itu tidak ada
                // data yang diperiksa, dan keterangannya sudah ada pada peringatan `tax_summary_documents_purchase`.
                ...($fakturInput === null ? [] : $this->checker->taxFakturInput($fakturInput, $minor)),
            ],
            'notices' => $this->reportNotices($filter, $sides, $stats, $permissions),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    private function rows(array $groups): array {
        $order = array_flip(self::SIDES);
        usort($groups, fn (array $a, array $b): int => [$order[$a['side']] ?? 9, \in_array($a['category'], Tax::PPN_CATEGORIES, true) ? 0 : 1, mb_strtolower($a['taxName']), $a['version'] ?? 0, (string) $a['versionId']]
            <=> [$order[$b['side']] ?? 9, \in_array($b['category'], Tax::PPN_CATEGORIES, true) ? 0 : 1, mb_strtolower($b['taxName']), $b['version'] ?? 0, (string) $b['versionId']]);

        return array_map(function (array $group): array {
            $document   = $group['document'];
            $difference = $document === null ? null : $group['ledger']->minus($document);
            $explained  = [];
            if ($document !== null) {
                // Bertanda menurut pengaruhnya pada selisih (jurnal - dokumen), sehingga jumlah rincian = selisih: pajak dokumen yang
                // tidak dipisah di jurnal mengurangi selisih, jadi tampil negatif.
                foreach (['no_breakdown' => $group['noBreakdown'], 'unsplit' => $group['unsplit']->negated(), 'rounding' => $group['rounding']] as $key => $amount) {
                    if (! $amount->isZero()) {
                        $explained[] = ['key' => $key, 'label' => __("report.finance.tax_summary.explained.{$key}"), 'amount' => $this->amount($amount)];
                    }
                }
            }
            $unexplained = $difference?->minus($group['noBreakdown'])->plus($group['unsplit'])->minus($group['rounding']);
            if ($unexplained !== null && ! $unexplained->isZero()) {
                $explained[] = ['key' => 'unexplained', 'label' => __('report.finance.tax_summary.explained.unexplained'), 'amount' => $this->amount($unexplained)];
            }

            return [
                'key'           => "{$group['side']}|{$group['taxId']}|{$group['versionId']}",
                'side'          => $group['side'],
                'tax'           => $group['taxName'],
                'category'      => $group['category'],
                'categoryLabel' => __("report.finance.tax_summary.category.{$group['category']}"),
                'behavior'      => $group['behavior'],
                'version'       => $group['version'],
                'rate'          => $group['rate'] === null ? null : Decimal::normalize($group['rate']),
                'isPpn'         => \in_array($group['category'], Tax::PPN_CATEGORIES, true),
                'ledger'        => $this->amount($group['ledger']),
                'dpp'           => $group['dpp'] === null ? null : $this->amount($group['dpp']),
                'document'      => $document === null ? null : $this->amount($document),
                'difference'    => $difference === null ? null : $this->amount($difference),
                'explained'     => $explained,
            ];
        }, $groups);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{side: string, label: string, ppn: string, rows: list<array<string, mixed>>}>
     */
    private function sections(array $rows): array {
        $sections = [];
        foreach (self::SIDES as $side) {
            $ofSide = array_values(array_filter($rows, fn (array $row): bool => $row['side'] === $side));
            if ($ofSide === []) {
                continue;
            }
            $ppn = AccountBalanceBucket::amount(null);
            foreach ($ofSide as $row) {
                if ($row['isPpn'] && $row['behavior'] === Tax::BEHAVIOR_ADDITIVE) {
                    $ppn = $ppn->plus($row['ledger']);
                }
            }
            $sections[] = ['side' => $side, 'label' => __("report.finance.tax_summary.side.{$side}"), 'ppn' => $this->amount($ppn), 'rows' => $ofSide];
        }

        return $sections;
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return list<array{key: string, label: string, value: string, type: string}>
     */
    private function kpi(array $groups): array {
        $output = $this->ppnTotal($groups, TaxSummaryBuilder::SIDE_SALES);
        $input  = $this->ppnTotal($groups, TaxSummaryBuilder::SIDE_PURCHASE);

        $kpi = [];
        foreach (['ppn_output' => $output, 'ppn_input' => $input, 'ppn_balance' => $output->minus($input)] as $key => $value) {
            $kpi[] = ['key' => $key, 'label' => __("report.finance.tax_summary.kpi.{$key}"), 'value' => $this->amount($value), 'type' => 'amount'];
        }

        return $kpi;
    }

    /**
     * PPN keluaran ringkasan (jumlah PPN penambah bagian jurnal) pada sisi itu.
     *
     * @param  list<array<string, mixed>>  $groups
     */
    private function ppnTotal(array $groups, string $side): BigDecimal {
        $total = AccountBalanceBucket::amount(null);
        foreach ($groups as $group) {
            if ($group['side'] === $side && $group['behavior'] === Tax::BEHAVIOR_ADDITIVE && \in_array($group['category'], Tax::PPN_CATEGORIES, true)) {
                $total = $total->plus($group['ledger']);
            }
        }

        return $total;
    }

    /**
     * `$ledger` adalah PPN keluaran bagian jurnal (angka KPI yang sama). Selisihnya terhadap jumlah PPN faktur yang terbaca
     * (baris tanpa jurnal, faktur yang tidak lagi ada) tampil sebagai sebab `other`, sehingga jumlah sebab selalu sama
     * dengan selisih dan kedua blok tidak pernah berbeda diam-diam.
     *
     * @param  array{faktur: BigDecimal, ledger: BigDecimal, components: array<string, BigDecimal>, documents: int}  $faktur
     * @param  string  $lang  kelompok teks: `faktur` (penjualan) atau `faktur_input` (pembelian, Task 15)
     * @return array{faktur: string, ledger: string, difference: string, documents: int, components: list<array{key: string, label: string, amount: string}>}
     */
    private function presentFaktur(array $faktur, BigDecimal $ledger, string $lang): array {
        $causes          = $faktur['components'];
        $causes['other'] = $faktur['ledger']->minus($ledger);

        $components = [];
        foreach ($causes as $key => $amount) {
            if (! $amount->isZero()) {
                $components[] = ['key' => $key, 'label' => __("report.finance.tax_summary.{$lang}.cause.{$key}"), 'amount' => $this->amount($amount)];
            }
        }

        return [
            'faktur'     => $this->amount($faktur['faktur']),
            'ledger'     => $this->amount($ledger),
            'difference' => $this->amount($faktur['faktur']->minus($ledger)),
            'documents'  => $faktur['documents'],
            'components' => $components,
        ];
    }

    /**
     * @param  array{count: int, returns: int, amount: BigDecimal}  $unsplit
     * @return array{count: int, returns: int, amount: string, cutover: ?string}
     */
    private function presentUnsplit(array $unsplit, string $side): array {
        $type = $side === TaxSummaryBuilder::SIDE_PURCHASE ? PostingDocumentType::PurchaseInvoice : PostingDocumentType::SalesInvoice;

        return [
            'count'   => $unsplit['count'],
            'returns' => $unsplit['returns'],
            'amount'  => $this->amount($unsplit['amount']),
            'cutover' => $this->splits->cutoverDate($type),
        ];
    }

    /**
     * @param  array<string, bool>  $sides
     * @param  array<string, mixed>  $stats
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    private function reportNotices(TaxSummaryFilter $filter, array $sides, array $stats, PermissionChecker $permissions): array {
        $notices = [$this->notices->notice('tax_summary_scope', __('report.finance.notice.tax_summary_scope'))];
        if ($filter->branchId() !== null) {
            $notices[] = $this->notices->notice('tax_summary_branch', __('report.finance.notice.tax_summary_branch'));
        }
        if ($filter->month() < substr($this->periods->businessDay(now()), 0, 7)) {
            $notices[] = $this->notices->notice('tax_summary_current_state', __('report.finance.notice.tax_summary_current_state'));
        }
        foreach ($sides as $side => $allowed) {
            if (! $allowed) {
                $notices[] = $this->notices->notice("tax_summary_documents_{$side}", __("report.finance.notice.tax_summary_documents_{$side}"));
            }
        }
        if (($stats['withoutBreakdown'] ?? 0) > 0) {
            $notices[] = $this->notices->notice('tax_summary_no_breakdown', __('report.finance.notice.tax_summary_no_breakdown', ['count' => $stats['withoutBreakdown']]));
        }
        array_push($notices, ...$this->notices->postingLag($filter->lastDay(), $filter->branchId(), $permissions));

        return $notices;
    }

    private function amount(BigDecimal $value): string {
        return (string) $value->toScale(AccountBalanceBucket::SCALE);
    }
}
