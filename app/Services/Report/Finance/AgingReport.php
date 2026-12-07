<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\FinanceSetting;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Core\PermissionChecker;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\ControlAccountSet;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\ReturnCreditAudit;
use App\Services\Report\ReportAccess;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Isi laporan umur piutang/utang (Finance Fase 5, Task 7.2, Requirement 7 dan 9), dipakai halaman dan ekspor. Izin modul
 * faktur dan cabang sudah diperiksa pemanggil (controller/`ReportExportController` dan pembuatan filter). Pencocokan
 * dengan akun kontrol hanya dihitung bagi yang juga boleh melihat Buku Besar (U-5-30).
 *
 * Pihak dihitung per kelompok (`AgingBuilder::GROUP`); halaman hanya menyimpan barisnya sendiri, sedangkan total dan
 * pencocokan dengan akun kontrol mencakup seluruh pihak. Setiap permintaan menghitung seluruh pihak (lihat Task 9.1).
 */
final class AgingReport {
    public const PER_PAGE = 50;

    /** Jumlah pihak per pembacaan daftar pihak (hanya id yang ditahan, seluruh daftar tetap dimuat). */
    private const PARTY_CHUNK = 5000;

    public function __construct(
        private readonly AgingBuilder $builder,
        private readonly PartyDirectory $directory,
        private readonly BalanceReader $balances,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
        private readonly SettingsService $settings,
        private readonly PaymentAllocationService $allocations,
        private readonly ReturnCreditAudit $returns,
        private readonly PaymentSettlementSwitch $switch,
    ) {}

    /**
     * @param  int|null  $page  halaman; null = seluruh pihak (ekspor)
     * @return array<string, mixed>
     */
    public function build(AgingFilter $filter, PartySide $side, PermissionChecker $permissions, ?int $page = 1): array {
        // Satu transaksi agar umur, saldo akun kontrol, dan catatan berasal dari keadaan yang sama (MySQL REPEATABLE READ).
        return DB::transaction(fn (): array => $this->read($filter, $side, $permissions, $page === null ? null : max(1, $page)));
    }

    public function buckets(): AgingBuckets {
        $limits = $this->settings->getForRead(FinanceSetting::class)->aging_buckets;

        return new AgingBuckets(AgingBuckets::isValid($limits) ? $limits : AgingBuckets::DEFAULT);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(AgingFilter $filter, PartySide $side, PermissionChecker $permissions, ?int $page): array {
        // Instance baru per operasi: himpunan akun kontrol di-memo.
        $ledger                 = app(PartyLedgerService::class);
        $buckets                = $this->buckets();
        [$baseCurrency, $minor] = $this->journals->baseCurrency();
        [$partyIds, $names]     = $this->parties($ledger, $side, $filter->asOf(), $permissions);
        $offset                 = $page === null ? 0 : ($page - 1) * self::PER_PAGE;
        $totals                 = new AgingAmounts;
        $currencyTotals         = [];
        $rows                   = [];
        $count                  = 0;

        foreach ($this->builder->parties($ledger, $side, $partyIds, $filter->asOf(), $filter->branchId(), $buckets, $baseCurrency) as $party) {
            $totals->add($party['base']);
            foreach ($party['currencies'] as $code => $amounts) {
                $currencyTotals[$code] ??= ['original' => new AgingAmounts, 'base' => new AgingAmounts];
                $currencyTotals[$code]['original']->add($amounts['original']);
                $currencyTotals[$code]['base']->add($amounts['base']);
            }
            if ($page === null || ($count >= $offset && \count($rows) < self::PER_PAGE)) {
                $rows[] = [
                    'partyId'    => $party['partyId'],
                    'name'       => $names[$party['partyId']] ?? null,
                    'amounts'    => $party['base']->toArray(),
                    'currencies' => $this->currencies($party['currencies']),
                    'url'        => route($side->statementRoute(), [
                        'party_id'         => $party['partyId'],
                        'date_from'        => '',
                        'date_to'          => $filter->asOf(),
                        'fiscal_period_id' => '',
                        'branch_id'        => (string) $filter->branchId(),
                    ]),
                ];
            }
            $count++;
        }
        ksort($currencyTotals);

        $ledgerDetail   = ReportAccess::canReadLedger($permissions);
        $controlIds     = $ledgerDetail && $filter->branchId() === null ? app(ControlAccountSet::class)->idsForParty($side->partyClass()) : null;
        $reconciliation = $controlIds === null ? null : $this->reconcile($ledger, $side, $filter->asOf(), $controlIds, $totals->get(AgingAmounts::TOTAL));

        return [
            'side'           => $side->value,
            'asOf'           => $filter->asOf(),
            'baseCurrency'   => $baseCurrency,
            'bucketColumns'  => $this->columns($buckets),
            'rows'           => $rows,
            'totals'         => $totals->toArray(),
            'currencyTotals' => $this->currencies($currencyTotals),
            'page'           => $page ?? 1,
            'perPage'        => self::PER_PAGE,
            'total'          => $count,
            'kpi'            => $this->kpi($totals, $reconciliation),
            'reconciliation' => $reconciliation === null ? null : $this->presentReconciliation($reconciliation),
            'checks'         => $this->checker->aging($reconciliation, $minor, $ledgerDetail),
            'notices'        => $this->reportNotices($filter, $side, $permissions, $controlIds),
        ];
    }

    /**
     * Pihak yang punya baris akun kontrol sampai tanggal laporan, urut nama bila pengguna boleh membacanya, selain itu
     * urut id. Hanya id dan nama yang ditahan di memori.
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function parties(PartyLedgerService $ledger, PartySide $side, string $asOf, PermissionChecker $permissions): array {
        $ids = [];
        // Satu potongan besar: tiap potongan membaca ulang seluruh baris akun kontrol untuk mengambil 500 pihak berikutnya.
        foreach ($ledger->partiesWithEntries($asOf, self::PARTY_CHUNK, $side->morphClass()) as $party) {
            $ids[] = $party['id'];
        }
        $names = $this->directory->names($side, $ids, $permissions);
        if ($names !== []) {
            usort($ids, fn (string $a, string $b): int => [mb_strtolower($names[$a] ?? ''), $a] <=> [mb_strtolower($names[$b] ?? ''), $b]);
        }

        return [$ids, $names];
    }

    /**
     * Rantai dari saldo akun kontrol sisi ini (angka yang sama dengan Neraca) ke total umur. Seluruh angka bertanda
     * saldo (debit - kredit) sampai disajikan; `unexplained` adalah sisanya dan tidak pernah dipaksa nol.
     *
     * @param  list<string>  $accountIds  akun kontrol sisi ini
     * @return array{gl: BigDecimal, aging: BigDecimal, components: array<string, BigDecimal>} disajikan menurut sisi
     */
    private function reconcile(PartyLedgerService $ledger, PartySide $side, string $asOf, array $accountIds, BigDecimal $aging): array {
        $morph = $side->morphClass();
        $sum   = fn (array $amounts): BigDecimal => array_reduce($amounts, fn (BigDecimal $total, string $amount) => $total->plus($amount), AccountBalanceBucket::amount(null));

        $gl = AccountBalanceBucket::amount(null);
        if ($accountIds !== []) {
            $gl = $sum(array_column($this->balances->trialBalance(new DateRange(to: $asOf), null, true, $accountIds), 'closing_balance'));
        }
        $subledger   = $sum(array_values(array_intersect_key($ledger->subledgerTotalsByAccount($asOf), array_flip($accountIds))));
        $unassigned  = BigDecimal::of($ledger->balanceUnassigned($asOf, $accountIds));
        $own         = BigDecimal::of($ledger->balanceOfPartyType($morph, $asOf, $accountIds));
        $ownAll      = BigDecimal::of($ledger->balanceOfPartyType($morph, $asOf));
        $outside     = $sum(array_values($ledger->balancesOutsideSubledger($asOf, $accountIds)[$morph] ?? []));
        $outsideAll  = $sum(array_values($ledger->balancesOutsideSubledger($asOf)[$morph] ?? []));
        $agingSigned = $side->present($aging);

        $components = [
            'unassigned'       => $unassigned,
            'outside'          => $outside,
            'not_in_subledger' => $gl->minus($subledger),
            'other_party'      => $subledger->minus($unassigned)->minus($own),
            // Tagihan pihak ini pada akun kontrol sisi lain ikut pada umur tetapi tidak pada saldo sisi ini.
            'other_account' => $ownAll->minus($outsideAll)->minus($own->minus($outside))->negated(),
        ];
        $explained                 = array_reduce($components, fn (BigDecimal $total, BigDecimal $part) => $total->plus($part), AccountBalanceBucket::amount(null));
        $components['unexplained'] = $gl->minus($agingSigned)->minus($explained);

        $present = fn (BigDecimal $value): BigDecimal => $side->present($value)->toScale(4);

        return ['gl' => $present($gl), 'aging' => $aging->toScale(4), 'components' => array_map($present, $components)];
    }

    /**
     * @param  array{gl: BigDecimal, aging: BigDecimal, components: array<string, BigDecimal>}  $reconciliation
     * @return array{gl: string, aging: string, difference: string, components: list<array{key: string, label: string, amount: string}>}
     */
    private function presentReconciliation(array $reconciliation): array {
        $components = [];
        foreach ($reconciliation['components'] as $key => $amount) {
            if (! $amount->isZero()) {
                $components[] = ['key' => $key, 'label' => __("report.finance.aging.component.{$key}"), 'amount' => (string) $amount];
            }
        }

        return [
            'gl'         => (string) $reconciliation['gl'],
            'aging'      => (string) $reconciliation['aging'],
            'difference' => (string) $reconciliation['gl']->minus($reconciliation['aging']),
            'components' => $components,
        ];
    }

    /**
     * @param  array{gl: BigDecimal, aging: BigDecimal}|null  $reconciliation
     * @return list<array{key: string, label: string, value: string, type: string}>
     */
    private function kpi(AgingAmounts $totals, ?array $reconciliation): array {
        $overdue = AccountBalanceBucket::amount(null);
        foreach (\array_slice(AgingBuckets::COLUMNS, 1) as $column) {
            $overdue = $overdue->plus($totals->get($column));
        }
        $values = [
            'total'   => $totals->get(AgingAmounts::TOTAL),
            'not_due' => $totals->get('not_due'),
            'overdue' => $overdue,
            'advance' => $totals->get(AgingAmounts::ADVANCE),
            'credit'  => $totals->get(AgingAmounts::CREDIT),
        ];
        if ($reconciliation !== null) {
            $values['gl']         = $reconciliation['gl'];
            $values['difference'] = $reconciliation['gl']->minus($reconciliation['aging']);
        }

        $kpi = [];
        foreach ($values as $key => $value) {
            $kpi[] = ['key' => $key, 'label' => __("report.finance.aging.kpi.{$key}"), 'value' => (string) $value->toScale(4), 'type' => 'amount'];
        }

        return $kpi;
    }

    /**
     * @param  list<string>|null  $controlIds  akun kontrol sisi ini; null bila pencocokan tidak dihitung
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    private function reportNotices(AgingFilter $filter, PartySide $side, PermissionChecker $permissions, ?array $controlIds): array {
        $notices = [];
        if ($filter->branchId() !== null) {
            $notices[] = $this->notices->notice('aging_branch', __('report.finance.notice.aging_branch'));
        }
        if ($filter->asOf() < $this->periods->businessDay(now())) {
            $notices[] = $this->notices->notice('aging_terms_current', __('report.finance.notice.aging_terms_current'));
        }
        if ($controlIds === []) {
            $notices[] = $this->notices->notice('aging_no_control', __('report.finance.notice.aging_no_control'));
        }
        array_push($notices, ...$this->notices->postingLag($filter->asOf(), $filter->branchId(), $permissions));
        array_push($notices, ...$this->backfillNotices($filter, $side));

        return $notices;
    }

    /**
     * Data lama yang membuat pembagian umur bergantung pada pemindahan alokasi (Fase 4, Task 9): totalnya tetap sama,
     * tetapi tagihan tampil belum dikurangi dan pengurangnya tampil sebagai uang muka atau kredit terbuka.
     *
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    private function backfillNotices(AgingFilter $filter, PartySide $side): array {
        $invoice = $side === PartySide::Receivable ? new SalesInvoice : new PurchaseInvoice;
        $end     = $this->periods->storageDayStart($filter->asOf(), 1);
        $branch  = $filter->branchId();

        $payments = $this->allocations->legacyPaymentsQuery()
            ->where('p.paymentable_type', $invoice->getMorphClass())
            ->where('p.date', '<', $end)
            ->when($branch !== null, fn ($query) => $query->where('p.branch_id', $branch))
            ->count();
        $returns = $this->returns->query($invoice::class)
            ->where("{$invoice->getTable()}.date", '<', $end)
            ->when($branch !== null, fn ($query) => $query->where("{$invoice->getTable()}.branch_id", $branch))
            ->count();

        $notices = [];
        foreach (['legacy_payments' => $payments, 'returns_without_credit' => $returns] as $key => $count) {
            if ($count === 0) {
                continue;
            }
            $message = __("report.finance.notice.{$key}", ['count' => $count]);
            if (! $this->switch->isEnabled()) {
                $message .= ' ' . __('report.finance.notice.settlement_off');
            }
            $notices[] = $this->notices->notice($key, $message);
        }

        return $notices;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function columns(AgingBuckets $buckets): array {
        $labels = $buckets->labels() + [
            AgingAmounts::ADVANCE     => __('report.finance.columns.advance'),
            AgingAmounts::CREDIT      => __('report.finance.columns.credit_open'),
            AgingAmounts::REVALUATION => __('report.finance.columns.revaluation'),
            AgingAmounts::TOTAL       => __('report.finance.columns.net'),
        ];

        return array_map(fn (string $key) => ['key' => $key, 'label' => $labels[$key]], AgingAmounts::COLUMNS);
    }

    /**
     * @param  array<string, array{original: AgingAmounts, base: AgingAmounts}>  $currencies
     * @return list<array{code: string, original: array<string, string>, base: array<string, string>}>
     */
    private function currencies(array $currencies): array {
        $list = [];
        foreach ($currencies as $code => $amounts) {
            $list[] = ['code' => (string) $code, 'original' => $amounts['original']->toArray(), 'base' => $amounts['base']->toArray()];
        }

        return $list;
    }
}
