<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Report\Export\ExportAmount;
use App\Services\Report\Export\ExportFileResponse;
use App\Services\Report\Export\ExportText;
use App\Services\Report\ReportAccess;
use App\Services\Report\ReportDefinition;
use App\Services\Report\ReportExporter;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ekspor CSV/PDF Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, umur piutang/utang, dan buku besar pihak lewat
 * `ReportExporter` (Finance Fase 5, Task 4.2-4.3, 5.3, 6.2, dan 7.2; Requirement 2.7, 4.5, 5.5, 6.5, 7.5, 9.4, 11.3, dan
 * 12.2). Izin dan cabang sudah diperiksa pemanggil (`ReportExportController` dan pembuatan filter).
 *
 * CSV Buku Besar dan buku besar pihak dibaca per potongan dan ditulis ke berkas sementara. PDF disusun seluruhnya di
 * memori oleh dompdf, sehingga Buku Besar, buku besar pihak, dan umur piutang/utang dibatasi `MAX_PDF_ROWS` baris.
 */
final class FinanceReportExport {
    public const MAX_PDF_ROWS = 2000;

    /** Kolom buku besar pihak yang hanya ada dengan izin lihat Buku Besar (U-5-30). */
    private const LEDGER_COLUMNS = ['journal_code', 'account_number', 'description'];

    public function __construct(
        private readonly TrialBalanceReport $trialBalance,
        private readonly GeneralLedgerReport $generalLedger,
        private readonly IncomeStatementReport $incomeStatement,
        private readonly BalanceSheetReport $balanceSheet,
        private readonly CashFlowReport $cashFlow,
        private readonly AgingReport $aging,
        private readonly PartyStatementReport $partyStatement,
        private readonly TaxSummaryReport $taxSummary,
        private readonly ReportExporter $exporter,
    ) {}

    public function trialBalance(TrialBalanceFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $report    = $this->trialBalance->build($filter, $permissions);
        $statement = $report['statement'];

        $kpi = [];
        foreach ($statement->totals as $key => $value) {
            $kpi[__("report.finance.trial_balance.kpi.{$key}")] = new ExportAmount($value);
        }

        // Kolom jurnal penutup tahun buku (D-4) hanya ada bila rentang memuat jurnal penutup yang dipisah dari mutasi.
        if (! $statement->hasClosingEntries()) {
            $definition = $definition->withColumns(array_diff_key($definition->columns, ['closing_entry_debit' => true, 'closing_entry_credit' => true]));
        }

        $rows = collect($statement->nodes())->flatMap(function (StatementNode $node): array {
            $rows = [$this->trialBalanceRow($node, $node->label, $node->level, $node->amounts)];
            if ($node->ownAmounts !== null) {
                // Bagian akun induk itu sendiri, setingkat anaknya, agar cocok dengan Buku Besarnya. Sudah termasuk pada
                // baris induk dan tidak ikut dijumlahkan lagi: baris total berasal dari saldo per akun.
                $rows[] = $this->trialBalanceRow($node, __('report.finance.trial_balance.own_row', ['name' => $node->label]), $node->level + 1, $node->ownAmounts);
            }

            return $rows;
        })->push((object) [
            'account_number'       => null,
            'account_name'         => __('report.finance.total'),
            'level'                => null,
            'balance_type'         => null,
            'opening'              => null,
            'debit'                => new ExportAmount($statement->totals['debit']),
            'credit'               => new ExportAmount($statement->totals['credit']),
            'closing_entry_debit'  => new ExportAmount($statement->totals['closing_entry_debit'] ?? '0'),
            'closing_entry_credit' => new ExportAmount($statement->totals['closing_entry_credit'] ?? '0'),
            'closing'              => null,
        ]);

        if ($format === 'csv') {
            return $this->download($this->exporter->csvFile($definition, $filter->toSummary(), $kpi, $rows), $definition, 'csv');
        }

        return $this->pdf($this->exporter->pdf($definition, $filter->toSummary(), $kpi, $rows, $this->notes($report['notices'], $report['checks'])), $definition);
    }

    public function incomeStatement(IncomeStatementFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $kpi = ['revenue', 'cogs', 'gross_profit', 'expense', 'unclassified', 'net_profit'];

        return $this->statement($this->incomeStatement->build($filter, $permissions), $filter, $format, $definition, 'income_statement', $kpi);
    }

    public function balanceSheet(BalanceSheetFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $kpi = ['assets', 'liabilities', 'equity', 'difference'];

        return $this->statement($this->balanceSheet->build($filter, $permissions), $filter, $format, $definition, 'balance_sheet', $kpi);
    }

    public function cashFlow(CashFlowFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $kpi = ['operating', 'investing', 'financing', 'fx_effect', 'unclassified', 'cash_change', 'cash_opening', 'cash_closing'];

        return $this->statement($this->cashFlow->build($filter, $permissions), $filter, $format, $definition, 'cash_flow', $kpi, 'report.finance.cash_flow.basic_version', basicVersionInCsv: true);
    }

    /**
     * Umur piutang/utang (Requirement 7.3-7.4 dan 9.4): per pihak baris nilai dasar, lalu per mata uang asing baris
     * jumlah asli dan nilai dasarnya; sesudahnya total. Peringatan dan pencocokan akun kontrol ikut pada PDF dan CSV.
     *
     * @throws ValidationException bila PDF diminta untuk lebih dari `MAX_PDF_ROWS` baris
     */
    public function aging(AgingFilter $filter, PartySide $side, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $report     = $this->aging->build($filter, $side, $permissions, null);
        $definition = $this->withColumnLabels($definition, array_column($report['bucketColumns'], 'label', 'key'));

        $rows = [];
        $add  = function (?string $party, ?string $currency, string $basis, array $amounts) use (&$rows): void {
            $row = [
                'party'    => $party === null ? null : new ExportText($party),
                'currency' => $currency === null ? null : new ExportText($currency),
                'basis'    => __("report.finance.aging.basis.{$basis}"),
            ];
            foreach ($amounts as $column => $amount) {
                $row[$column] = new ExportAmount($amount);
            }
            $rows[] = (object) $row;
        };
        $withCurrencies = function (string $party, array $amounts, array $currencies) use ($add, $report): void {
            $add($party, $report['baseCurrency'], 'base', $amounts);
            foreach ($currencies as $currency) {
                $add($party, $currency['code'], 'original', $currency['original']);
                $add($party, $currency['code'], 'base', $currency['base']);
            }
        };
        foreach ($report['rows'] as $row) {
            $withCurrencies($row['name'] ?? __("report.finance.aging.unnamed.{$side->value}", ['id' => $row['partyId']]), $row['amounts'], $row['currencies']);
        }
        $withCurrencies(__('report.finance.total'), $report['totals'], $report['currencyTotals']);

        $kpi = [];
        foreach ($report['kpi'] as $item) {
            $kpi[$item['label']] = new ExportAmount($item['value']);
        }
        $notes = $this->notes($report['notices'], $report['checks']);

        if ($format === 'csv') {
            return $this->download($this->exporter->csvFile($definition, $filter->toSummary(), $kpi, $rows, $notes), $definition, 'csv');
        }
        $this->assertPdfSize(\count($rows));

        return $this->pdf($this->exporter->pdf($definition, $filter->toSummary(), $kpi, collect($rows), $notes), $definition);
    }

    /**
     * Rekap Pajak (Requirement 8.4, 9.4): baris per sisi, pajak, dan versi aturan beserta subtotal PPN, lalu blok
     * rekonsiliasi Faktur Pajak dan faktur tidak terpisah. Kolom DPP dan jumlah pajak dokumen hanya ada bagi yang boleh
     * membaca dokumen sumbernya (U-5-38); tanpa izin itu datanya tidak dihitung. Jumlah baris kecil (per pajak dan versi),
     * jadi PDF tidak dibatasi.
     */
    public function taxSummary(TaxSummaryFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $report = $this->taxSummary->build($filter, $permissions);
        if (! $report['documentAccess']['sales'] && ! $report['documentAccess']['purchase']) {
            $definition = $definition->withColumns(array_diff_key($definition->columns, array_flip(['dpp', 'document'])));
        }

        $amount = fn (?string $value): ?ExportAmount => $value === null ? null : new ExportAmount($value);
        $row    = fn (string $section, string $label, array $values = []): object => (object) [
            'section'    => new ExportText($section),
            'tax'        => new ExportText($label),
            'version'    => $values['version'] ?? null,
            'dpp'        => $amount($values['dpp'] ?? null),
            'ledger'     => $amount($values['ledger'] ?? null),
            'document'   => $amount($values['document'] ?? null),
            'difference' => $amount($values['difference'] ?? null),
            'note'       => isset($values['note']) ? new ExportText($values['note']) : null,
        ];

        $rows = [];
        foreach ($report['sections'] as $section) {
            foreach ($section['rows'] as $line) {
                $rows[] = $row($section['label'], $line['tax'], [
                    'version'    => new ExportText($line['version'] === null ? '-' : __('report.finance.tax_summary.version', ['version' => $line['version'], 'rate' => $line['rate']])),
                    'dpp'        => $line['dpp'],
                    'ledger'     => $line['ledger'],
                    'document'   => $line['document'],
                    'difference' => $line['difference'],
                    'note'       => implode('; ', array_map(fn (array $part): string => $part['label'] . ': ' . (new ExportAmount($part['amount']))->forExport($format === 'csv'), $line['explained'])) ?: null,
                ]);
            }
            $rows[] = $row($section['label'], __('report.finance.tax_summary.ppn_total'), ['ledger' => $section['ppn']]);
        }

        if ($report['faktur'] !== null) {
            $faktur = $report['faktur'];
            $title  = __('report.finance.tax_summary.faktur.title');
            $rows[] = $row($title, __('report.finance.tax_summary.faktur.faktur'), ['document' => $faktur['faktur']]);
            $rows[] = $row($title, __('report.finance.tax_summary.faktur.ledger'), ['ledger' => $faktur['ledger']]);
            $rows[] = $row($title, __('report.finance.tax_summary.faktur.difference'), ['difference' => $faktur['difference']]);
            foreach ($faktur['components'] as $part) {
                $rows[] = $row($title, $part['label'], ['difference' => $part['amount']]);
            }
        }
        // Faktur Pajak Masukan (Task 15): blok yang sama dengan halaman, hanya bagi yang boleh membaca faktur pembelian.
        if ($report['fakturInput'] !== null) {
            $faktur = $report['fakturInput'];
            $title  = __('report.finance.tax_summary.faktur_input.title');
            $rows[] = $row($title, __('report.finance.tax_summary.faktur_input.faktur'), ['document' => $faktur['faktur']]);
            $rows[] = $row($title, __('report.finance.tax_summary.faktur_input.ledger'), ['ledger' => $faktur['ledger']]);
            $rows[] = $row($title, __('report.finance.tax_summary.faktur_input.difference'), ['difference' => $faktur['difference']]);
            foreach ($faktur['components'] as $part) {
                $rows[] = $row($title, $part['label'], ['difference' => $part['amount']]);
            }
        }
        foreach ($report['unsplit'] as $side => $unsplit) {
            if ($unsplit !== null) {
                $rows[] = $row(__('report.finance.tax_summary.unsplit.title'), __("report.finance.tax_summary.unsplit.{$side}", ['count' => $unsplit['count'], 'returns' => $unsplit['returns']]), ['document' => $unsplit['amount']]);
            }
        }

        $kpi = [];
        foreach ($report['kpi'] as $item) {
            $kpi[$item['label']] = new ExportAmount($item['value']);
        }
        $notes = $this->notes($report['notices'], $report['checks']);

        if ($format === 'csv') {
            return $this->download($this->exporter->csvFile($definition, $filter->toSummary(), $kpi, collect($rows), $notes), $definition, 'csv');
        }

        return $this->pdf($this->exporter->pdf($definition, $filter->toSummary(), $kpi, collect($rows), $notes), $definition);
    }

    /**
     * Buku besar pihak (Requirement 7.5): saldo awal, baris dengan saldo berjalan, total. CSV dibaca per potongan. Tanpa
     * izin lihat Buku Besar, kolom kode jurnal, nomor akun, dan deskripsi tidak ikut (U-5-30).
     *
     * @throws ValidationException bila pihak belum dipilih, atau PDF diminta untuk lebih dari `MAX_PDF_ROWS` baris
     */
    public function partyStatement(PartyStatementFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        if ($filter->partyId() === null) {
            throw ValidationException::withMessages(['export' => __('report.finance.party_statement.choose_party')]);
        }

        $ledgerDetail = ReportAccess::canReadLedger($permissions);
        if (! $ledgerDetail) {
            $definition = $definition->withColumns(array_diff_key($definition->columns, array_flip(self::LEDGER_COLUMNS)));
        }

        // Satu transaksi agar ringkasan dan baris yang dibaca per potongan berasal dari keadaan yang sama.
        return DB::transaction(function () use ($filter, $format, $definition, $permissions, $ledgerDetail): Response {
            $ledger = app(PartyLedgerService::class);
            $totals = $this->partyStatement->totals($ledger, $filter);
            if ($format === 'pdf') {
                // Dua baris tambahan: saldo awal dan total.
                $this->assertPdfSize($totals['count'] + 2);
            }

            $party   = $this->partyStatement->partyInfo($filter, $permissions);
            $summary = [__("report.filter.{$filter->side()->value}_party") => $party['name'] ?? $party['id']] + $filter->toSummary();
            $kpi     = [];
            foreach ($this->partyStatement->kpi($totals) as $item) {
                $kpi[$item['label']] = $item['type'] === 'amount' ? new ExportAmount((string) $item['value']) : $item['value'];
            }
            $rows  = $this->statementRows($totals, $this->partyStatement->export($ledger, $filter, $permissions), $ledgerDetail);
            $notes = $this->notes($this->partyStatement->reportNotices($filter, $permissions), []);

            if ($format === 'csv') {
                return $this->download($this->exporter->csvFile($definition, $summary, $kpi, $rows, $notes), $definition, 'csv');
            }

            return $this->pdf($this->exporter->pdf($definition, $summary, $kpi, collect(iterator_to_array($rows, false)), $notes), $definition);
        });
    }

    /**
     * @param  array{opening: string, closing: string, total_debit: string, total_credit: string}  $totals
     * @param  Generator<int, array<string, mixed>>  $lines
     * @param  bool  $ledgerDetail  false: kolom buku besar tidak ada, label saldo awal dan total pindah ke kolom sumber
     * @return Generator<int, object>
     */
    private function statementRows(array $totals, Generator $lines, bool $ledgerDetail): Generator {
        $empty = ['date' => null, 'source' => null, 'debit' => null, 'credit' => null, 'balance' => null];
        if ($ledgerDetail) {
            $empty += ['journal_code' => null, 'account_number' => null, 'description' => null];
        }
        $label = $ledgerDetail ? 'description' : 'source';

        yield (object) [...$empty, $label => __('report.finance.general_ledger.opening_row'), 'balance' => new ExportAmount($totals['opening'])];
        foreach ($lines as $line) {
            $source = $line['source'];
            $row    = [
                'date'    => $line['date'],
                'source'  => $source === null ? null : new ExportText(trim($source['typeLabel'] . ' ' . $source['code'])),
                'debit'   => new ExportAmount($line['debit']),
                'credit'  => new ExportAmount($line['credit']),
                'balance' => new ExportAmount($line['balance']),
            ];
            if ($ledgerDetail) {
                $row += [
                    'journal_code'   => new ExportText($line['journalCode']),
                    'account_number' => new ExportText($line['accountNumber']),
                    'description'    => new ExportText((string) $line['description']),
                ];
            }

            yield (object) $row;
        }
        yield (object) [
            ...$empty,
            $label    => __('report.finance.total'),
            'debit'   => new ExportAmount($totals['total_debit']),
            'credit'  => new ExportAmount($totals['total_credit']),
            'balance' => new ExportAmount($totals['closing']),
        ];
    }

    /**
     * Judul kolom yang bergantung pada setting (batas umur).
     *
     * @param  array<string, string>  $labels
     */
    private function withColumnLabels(ReportDefinition $definition, array $labels): ReportDefinition {
        return $definition->withColumns(array_replace($definition->columns, array_intersect_key($labels, $definition->columns)));
    }

    /**
     * @throws ValidationException bila lebih dari `MAX_PDF_ROWS` baris
     */
    private function assertPdfSize(int $rows): void {
        if ($rows > self::MAX_PDF_ROWS) {
            throw ValidationException::withMessages(['export' => __('report.finance.export.pdf_too_large', ['limit' => self::MAX_PDF_ROWS])]);
        }
    }

    /**
     * Ekspor datar laporan hierarkis: baris yang sama dan urut sama dengan di halaman (seluruhnya terbuka).
     *
     * @param  array<string, mixed>  $report  keluaran `build()` Laba Rugi, Neraca, atau Arus Kas
     * @param  list<string>  $kpiKeys
     * @param  string  $basicVersion  kunci keterangan "versi dasar" pada PDF
     * @param  bool  $basicVersionInCsv  keterangan itu juga ditulis pada CSV, beserta peringatan laporan per cabang
     */
    private function statement(array $report, FinanceReportFilter $filter, string $format, ReportDefinition $definition, string $name, array $kpiKeys, string $basicVersion = 'report.finance.statement.basic_version', bool $basicVersionInCsv = false): Response {
        $kpi = [];
        foreach ($kpiKeys as $key) {
            $value = $report['statement']->total($key);
            // Sama dengan halaman: "belum terklasifikasi" hanya ditampilkan bila ada nilainya.
            if ($value !== null && ! ($key === 'unclassified' && $value->isZero())) {
                $kpi[__("report.finance.{$name}.kpi.{$key}")] = new ExportAmount((string) $value);
            }
        }

        $summary = $filter->toSummary();
        $amount  = fn (?string $value): ?ExportAmount => $value === null ? null : new ExportAmount($value);
        $rows    = collect($report['statement']->lines)->map(fn (StatementLine $line): object => (object) [
            'account_number' => $line->code === null ? null : new ExportText($line->code),
            'account_name'   => new ExportText($line->label, $line->level),
            'level'          => $line->level,
            'amount'         => $amount($line->amount),
            'comparative'    => $amount($line->comparative),
            'difference'     => $amount($line->difference),
            'percent'        => $amount($line->percent),
        ]);

        if ($format === 'csv') {
            // Hanya CSV yang sudah punya baris keterangan; susunan CSV lain tidak berubah.
            $csvNotes = $basicVersionInCsv
                ? [__($basicVersion), ...array_column(array_filter($report['notices'], fn (array $notice) => \in_array(preg_replace('/^compare_/', '', $notice['key']), FinanceReportNotices::BRANCH_NOTICE_KEYS, true)), 'message')]
                : [];

            return $this->download($this->exporter->csvFile($definition, $summary, $kpi, $rows, $csvNotes), $definition, 'csv');
        }

        $notes = [__($basicVersion), ...$this->notes($report['notices'], $report['checks'])];

        return $this->pdf($this->exporter->pdf($definition, $summary, $kpi, $rows, $notes), $definition);
    }

    /**
     * @param  array<string, string>  $amounts
     */
    private function trialBalanceRow(StatementNode $node, string $name, int $level, array $amounts): object {
        return (object) [
            'account_number'       => new ExportText($node->code),
            'account_name'         => new ExportText($name, $level),
            'level'                => $level,
            'balance_type'         => __("report.finance.balance_type.{$node->balanceType}"),
            'opening'              => new ExportAmount($amounts['opening']),
            'debit'                => new ExportAmount($amounts['debit']),
            'credit'               => new ExportAmount($amounts['credit']),
            'closing_entry_debit'  => new ExportAmount($amounts['closing_entry_debit'] ?? '0'),
            'closing_entry_credit' => new ExportAmount($amounts['closing_entry_credit'] ?? '0'),
            'closing'              => new ExportAmount($amounts['closing']),
        ];
    }

    /**
     * @throws ValidationException bila PDF diminta untuk lebih dari `MAX_PDF_ROWS` baris
     */
    public function generalLedger(LedgerFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        // Satu transaksi agar ringkasan dan baris yang dibaca per potongan berasal dari keadaan yang sama.
        return DB::transaction(function () use ($filter, $format, $definition, $permissions): Response {
            $summary = $this->generalLedger->summary($filter);

            // Tiap akun menambah baris saldo awal dan baris total.
            if ($format === 'pdf' && $summary['total'] + 2 * \count($summary['openings'] + $summary['movements']) > self::MAX_PDF_ROWS) {
                throw ValidationException::withMessages(['export' => __('report.finance.export.pdf_too_large', ['limit' => self::MAX_PDF_ROWS])]);
            }

            $kpi = [];
            foreach ($this->generalLedger->kpi($filter, $summary) as $item) {
                $kpi[$item['label']] = $item['type'] === 'amount' ? new ExportAmount((string) $item['value']) : $item['value'];
            }
            $rows = $this->ledgerRows($this->generalLedger->export($filter, $summary, $permissions));

            if ($format === 'csv') {
                return $this->download($this->exporter->csvFile($definition, $filter->toSummary(), $kpi, $rows), $definition, 'csv');
            }

            $notes = $this->notes($this->generalLedger->reportNotices($filter, $permissions), $summary['checks']);

            return $this->pdf($this->exporter->pdf($definition, $filter->toSummary(), $kpi, collect(iterator_to_array($rows, false)), $notes), $definition);
        });
    }

    /**
     * @param  Generator<int, array<string, mixed>>  $entries
     * @return Generator<int, object>
     */
    private function ledgerRows(Generator $entries): Generator {
        foreach ($entries as $entry) {
            $account = $entry['account'];
            $row     = [
                'account_number' => new ExportText($account['number']),
                'account_name'   => new ExportText($account['name']),
                'date'           => null,
                'journal_code'   => null,
                'source'         => null,
                'party'          => null,
                'description'    => null,
                'debit'          => null,
                'credit'         => null,
                'balance'        => null,
            ];

            if ($entry['kind'] === 'opening') {
                $row['description'] = __('report.finance.general_ledger.opening_row');
                $row['balance']     = new ExportAmount($account['opening']);
            } elseif ($entry['kind'] === 'total') {
                $row['description'] = __('report.finance.general_ledger.total_row');
                $row['debit']       = new ExportAmount($account['debit']);
                $row['credit']      = new ExportAmount($account['credit']);
                $row['balance']     = new ExportAmount($account['closing']);
            } else {
                $line                = $entry['line'];
                $source              = $line['source'];
                $party               = $line['party'];
                $row['date']         = $line['date'];
                $row['journal_code'] = new ExportText((string) $line['journalCode']);
                $row['source']       = $source === null ? null : new ExportText(trim($source['typeLabel'] . ' ' . $source['code']));
                $row['party']        = $party === null ? null : new ExportText((string) ($party['name'] ?? $party['typeLabel']));
                $row['description']  = new ExportText((string) $line['description']);
                $row['debit']        = new ExportAmount($line['debit']);
                $row['credit']       = new ExportAmount($line['credit']);
                $row['balance']      = new ExportAmount($line['balance']);
            }

            yield (object) $row;
        }
    }

    /**
     * Banner dan hasil pemeriksaan untuk PDF (Requirement 9.4).
     *
     * @param  list<array<string, mixed>>  $notices
     * @param  list<array<string, mixed>>  $checks
     * @return list<string>
     */
    private function notes(array $notices, array $checks): array {
        $notes = array_column($notices, 'message');

        foreach ($checks as $check) {
            $text = $check['name'] . ': ' . __("report.finance.check.status.{$check['status']}");
            if ($check['status'] === FinanceConsistencyChecker::FAILED && $check['expected'] !== null) {
                $text .= ' (' . __('report.finance.check.difference', [
                    'expected' => (new ExportAmount($check['expected']))->forExport(false),
                    'actual'   => (new ExportAmount($check['actual']))->forExport(false),
                ]) . ')';
            }
            if ($check['detail'] !== null) {
                $text .= '. ' . $check['detail'];
            }
            $notes[] = $text;
        }

        return $notes;
    }

    private function download(string $path, ReportDefinition $definition, string $extension): Response {
        return (new ExportFileResponse($path, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $this->exporter->filename($definition, $extension) . '"',
        ]))->deleteFileAfterSend();
    }

    private function pdf(string $content, ReportDefinition $definition): Response {
        return response($content, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $this->exporter->filename($definition, 'pdf') . '"',
        ]);
    }
}
