<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use App\Services\Report\Export\ExportAmount;
use App\Services\Report\Export\ExportFileResponse;
use App\Services\Report\Export\ExportText;
use App\Services\Report\ReportDefinition;
use App\Services\Report\ReportExporter;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ekspor CSV/PDF Neraca Saldo, Buku Besar, Laba Rugi, Neraca, dan Arus Kas lewat `ReportExporter` (Finance Fase 5,
 * Task 4.2-4.3, 5.3, dan 6.2; Requirement 2.7, 4.5, 5.5, 6.5, 9.4, 11.3, dan 12.2). Izin dan cabang sudah diperiksa pemanggil (`ReportExportController` dan pembuatan filter).
 *
 * CSV Buku Besar dibaca per potongan dan ditulis ke berkas sementara. PDF disusun seluruhnya di memori oleh dompdf,
 * sehingga Buku Besar dibatasi `MAX_PDF_ROWS` baris.
 */
final class FinanceReportExport {
    public const MAX_PDF_ROWS = 2000;

    public function __construct(
        private readonly TrialBalanceReport $trialBalance,
        private readonly GeneralLedgerReport $generalLedger,
        private readonly IncomeStatementReport $incomeStatement,
        private readonly BalanceSheetReport $balanceSheet,
        private readonly CashFlowReport $cashFlow,
        private readonly ReportExporter $exporter,
    ) {}

    public function trialBalance(TrialBalanceFilter $filter, string $format, ReportDefinition $definition, PermissionChecker $permissions): Response {
        $report    = $this->trialBalance->build($filter, $permissions);
        $statement = $report['statement'];

        $kpi = [];
        foreach ($statement->totals as $key => $value) {
            $kpi[__("report.finance.trial_balance.kpi.{$key}")] = new ExportAmount($value);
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
            'account_number' => null,
            'account_name'   => __('report.finance.total'),
            'level'          => null,
            'balance_type'   => null,
            'opening'        => null,
            'debit'          => new ExportAmount($statement->totals['debit']),
            'credit'         => new ExportAmount($statement->totals['credit']),
            'closing'        => null,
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
        $kpi = ['operating', 'investing', 'financing', 'unclassified', 'cash_change', 'cash_opening', 'cash_closing'];

        return $this->statement($this->cashFlow->build($filter, $permissions), $filter, $format, $definition, 'cash_flow', $kpi, 'report.finance.cash_flow.basic_version', basicVersionInCsv: true);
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
                ? [__($basicVersion), ...array_column(array_filter($report['notices'], fn (array $notice) => $notice['key'] === FinanceReportNotices::BRANCH_INCOMPLETE), 'message')]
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
            'account_number' => new ExportText($node->code),
            'account_name'   => new ExportText($name, $level),
            'level'          => $level,
            'balance_type'   => __("report.finance.balance_type.{$node->balanceType}"),
            'opening'        => new ExportAmount($amounts['opening']),
            'debit'          => new ExportAmount($amounts['debit']),
            'credit'         => new ExportAmount($amounts['credit']),
            'closing'        => new ExportAmount($amounts['closing']),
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
