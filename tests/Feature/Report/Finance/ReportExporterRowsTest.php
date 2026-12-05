<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Report\LedgerLineRow;
use App\Services\Report\ReportDefinition;
use App\Services\Report\ReportExporter;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 1.1: `ReportExporter` membaca baris lewat properti objek, sehingga statement yang bukan hasil
 * query model (mis. `StatementNode`) dapat diekspor tanpa adaptor koleksi (Requirement 1.4, 11.1).
 */
class ReportExporterRowsTest extends TestCase {
    private function definition(): ReportDefinition {
        return new ReportDefinition(
            key: 'statement-check',
            title: 'Uji Statement',
            permissionModel: LedgerLineRow::class,
            rowModel: LedgerLineRow::class,
            filterKeys: [],
            makeFilter: fn () => null,
            kpi: fn () => [],
            recount: fn () => [],
            kpiLabels: [],
            columns: ['number' => 'Nomor', 'name' => 'Nama', 'amount' => 'Jumlah'],
        );
    }

    public function test_plain_object_rows_can_be_exported_to_csv_and_pdf(): void {
        $rows = collect([(object) ['number' => '1100', 'name' => 'Kas', 'amount' => '1500.5000']]);

        $csv = app(ReportExporter::class)->csv($this->definition(), [], ['Total' => 1500.5], $rows);
        $pdf = app(ReportExporter::class)->pdf($this->definition(), [], [], $rows);

        $this->assertStringContainsString('1100,Kas,1500.50', $csv);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    /**
     * Perilaku exporter saat ini yang harus ditangani Task 4/5: teks bertitik yang tampak seperti angka (nomor akun
     * "1251.1") diformat sebagai angka.
     */
    public function test_dotted_account_numbers_are_currently_formatted_as_numbers(): void {
        $rows = collect([(object) ['number' => '1251.1', 'name' => 'WIP Service', 'amount' => null]]);

        $this->assertStringContainsString('1251.10', app(ReportExporter::class)->csv($this->definition(), [], [], $rows));
    }
}
