<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\Journal;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Report\ReportAccess;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Buku besar pihak (Finance Fase 5, Task 7.2, Requirement 7.5-7.6 dan 12.2): baris jurnal akun kontrol milik satu pihak
 * dengan saldo berjalan, dari `PartyLedgerService`. Halaman berukuran tetap dan ekspor berjalan per potongan.
 *
 * Saldo disajikan positif = masih terutang. Cabang menyaring cabang BARIS jurnal, seperti Buku Besar, sehingga laporan
 * per cabang tidak memuat jurnal otomatis (G1) dan memperingatkannya. Nomor dan nama akun, kode dan tautan jurnal, serta
 * deskripsi baris hanya dikirim bagi yang boleh melihat Buku Besar (U-5-30); tautan jurnal tetap mensyaratkan `read`
 * Journal. Nomor dan tautan dokumen sumber serta nama pihak mengikuti izin modul pemiliknya (U-5-7). Izin modul faktur
 * dan cabang sudah diperiksa pemanggil.
 */
final class PartyStatementReport {
    public const PER_PAGE = 50;
    public const CHUNK    = 1000;

    public function __construct(
        private readonly PartyDirectory $directory,
        private readonly LedgerReferenceResolver $references,
        private readonly FinanceReportNotices $notices,
        private readonly FiscalPeriodService $periods,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function page(PartyStatementFilter $filter, int $page, PermissionChecker $permissions): array {
        $page         = max(1, $page);
        $ledgerDetail = ReportAccess::canReadLedger($permissions);
        if ($filter->partyId() === null) {
            return [
                'ledgerDetail' => $ledgerDetail,
                'party'        => null,
                'rows'         => [],
                'opening'      => null,
                'carried'      => null,
                'closing'      => null,
                'debit'        => null,
                'credit'       => null,
                'page'         => 1,
                'perPage'      => self::PER_PAGE,
                'total'        => 0,
                'kpi'          => [],
                'checks'       => [],
                'notices'      => $this->reportNotices($filter, $permissions),
            ];
        }

        // Satu transaksi agar saldo awal, baris, dan total berasal dari keadaan yang sama.
        return DB::transaction(function () use ($filter, $page, $permissions, $ledgerDetail): array {
            $ledger  = app(PartyLedgerService::class);
            $totals  = $this->totals($ledger, $filter);
            $offset  = ($page - 1) * self::PER_PAGE;
            $range   = $filter->range();
            $current = $ledger->statementPage($this->party($filter), $range->from, $range->to, $filter->branchId(), min($offset, $totals['count']), self::PER_PAGE);

            return [
                'ledgerDetail' => $ledgerDetail,
                'party'        => $this->partyInfo($filter, $permissions),
                'rows'         => $this->lines($filter->side(), $current['rows'], $permissions),
                'opening'      => $totals['opening'],
                'carried'      => $this->present($filter->side(), $current['carried']),
                'closing'      => $totals['closing'],
                'debit'        => $totals['total_debit'],
                'credit'       => $totals['total_credit'],
                'page'         => $page,
                'perPage'      => self::PER_PAGE,
                'total'        => $totals['count'],
                'kpi'          => $this->kpi($totals),
                'checks'       => [],
                'notices'      => $this->reportNotices($filter, $permissions),
            ];
        });
    }

    /**
     * Ringkasan seluruh rentang, saldo disajikan menurut sisi.
     *
     * @return array{opening: string, closing: string, total_debit: string, total_credit: string, count: int}
     */
    public function totals(PartyLedgerService $ledger, PartyStatementFilter $filter): array {
        $range  = $filter->range();
        $totals = $ledger->statementTotals($this->party($filter), $range->from, $range->to, $filter->branchId());

        return [
            ...$totals,
            'opening' => $this->present($filter->side(), $totals['opening']),
            'closing' => $this->present($filter->side(), $totals['closing']),
        ];
    }

    /**
     * Seluruh baris untuk ekspor, per potongan `CHUNK`.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function export(PartyLedgerService $ledger, PartyStatementFilter $filter, PermissionChecker $permissions): Generator {
        $range = $filter->range();
        $batch = [];
        foreach ($ledger->statementCursor($this->party($filter), $range->from, $range->to, $filter->branchId(), self::CHUNK) as $row) {
            $batch[] = $row;
            if (\count($batch) === self::CHUNK) {
                yield from $this->lines($filter->side(), $batch, $permissions);
                $batch = [];
            }
        }
        yield from $this->lines($filter->side(), $batch, $permissions);
    }

    /**
     * @param  array{opening: string, closing: string, total_debit: string, total_credit: string, count: int}  $totals
     * @return list<array{key: string, label: string, value: int|string, type: string}>
     */
    public function kpi(array $totals): array {
        $item = fn (string $key, int|string $value, string $type = 'amount') => ['key' => $key, 'label' => __("report.finance.party_statement.kpi.{$key}"), 'value' => $value, 'type' => $type];

        return [
            $item('total_line', $totals['count'], 'number'),
            $item('opening', $totals['opening']),
            $item('debit', $totals['total_debit']),
            $item('credit', $totals['total_credit']),
            $item('closing', $totals['closing']),
        ];
    }

    /**
     * Pihak yang dipilih; nama hanya dengan izin modul pihaknya.
     *
     * @return array{id: string, name: ?string}|null
     */
    public function partyInfo(PartyStatementFilter $filter, PermissionChecker $permissions): ?array {
        $id = $filter->partyId();

        return $id === null ? null : ['id' => $id, 'name' => $this->directory->names($filter->side(), [$id], $permissions)[$id] ?? null];
    }

    /**
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function reportNotices(PartyStatementFilter $filter, PermissionChecker $permissions): array {
        // Cabang menurut baris jurnal (U-5-27). Sejak G1b (10 Desember 2026) peringatannya bersyarat (jurnal otomatis tanpa
        // cabang pada rentang) dan kalimat "saldo tidak sama dengan umur per cabang" diganti peringatan alokasi lintas cabang.
        // Alokasi lintas cabang dihitung hanya atas faktur sisi laporan dan pihak yang dipilih (review putaran 3, M-4); saldo awal
        // pihak ikut diperingatkan (I-3).
        $notices = $this->notices->branchNotices(
            $filter,
            $filter->range(),
            '',
            [FinanceReportNotices::BRANCH_INCOMPLETE, FinanceReportNotices::BRANCH_OPENING, FinanceReportNotices::BRANCH_CROSS_ALLOCATION],
            $filter->side(),
            $filter->partyId(),
        );
        array_push($notices, ...$this->notices->postingLag($filter->range()->to, $filter->branchId(), $permissions));

        return $notices;
    }

    /**
     * @return array{type: string, id: string}
     */
    private function party(PartyStatementFilter $filter): array {
        return ['type' => $filter->side()->morphClass(), 'id' => (string) $filter->partyId()];
    }

    private function present(PartySide $side, string $amount): string {
        return (string) $side->present(BigDecimal::of($amount));
    }

    /**
     * @param  list<array<string, mixed>>  $rows  baris statement `PartyLedgerService`
     * @return list<array<string, mixed>> tanpa izin Buku Besar: tanpa kunci akun, jurnal, dan deskripsi
     */
    private function lines(PartySide $side, array $rows, PermissionChecker $permissions): array {
        if ($rows === []) {
            return [];
        }

        $ledgerDetail = ReportAccess::canReadLedger($permissions);
        $accounts     = ! $ledgerDetail ? collect() : DB::table('accounts')
            ->whereIn('id', array_values(array_unique(array_column($rows, 'account_id'))))
            ->get(['id', 'account_number', 'account_name'])
            ->keyBy('id');
        $references = $this->references->resolve(array_map(fn (array $row): stdClass => (object) [
            'id'             => $row['id'],
            'journal_id'     => $row['journal_id'],
            'source_type'    => $row['referenceable_type'],
            'source_id'      => $row['referenceable_id'],
            'partyable_type' => null,
            'partyable_id'   => null,
        ], $rows), $permissions);
        $journal  = (new Journal)->getMorphClass();
        $timezone = $this->periods->companyTimezone();

        return array_map(function (array $row) use ($side, $accounts, $references, $timezone, $ledgerDetail, $journal): array {
            $source = $references[$row['id']]['source'];
            // Baris yang sumbernya jurnal itu sendiri: id, nomor, dan tautannya mengenali jurnal itu.
            if (! $ledgerDetail && $source !== null && $source['type'] === $journal) {
                $source = [...$source, 'id' => null, 'code' => null, 'url' => null];
            }

            $line = [
                'id'      => $row['id'],
                'date'    => CarbonImmutable::parse($row['transaction_date'], (string) config('app.timezone'))->setTimezone($timezone)->format('Y-m-d H:i'),
                'source'  => $source,
                'debit'   => $row['debit'],
                'credit'  => $row['credit'],
                'balance' => $this->present($side, $row['running_balance']),
            ];
            if (! $ledgerDetail) {
                return $line;
            }

            $account = $accounts->get($row['account_id']);

            return $line + [
                'journalCode'   => $row['journal_code'],
                'journalUrl'    => $references[$row['id']]['journalUrl'],
                'accountNumber' => (string) ($account->account_number ?? ''),
                'accountName'   => (string) ($account->account_name ?? ''),
                'description'   => $row['description'],
            ];
        }, $rows);
    }
}
