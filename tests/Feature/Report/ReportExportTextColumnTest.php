<?php

namespace Tests\Feature\Report;

use App\Models\Report\StockBalanceRow;
use App\Services\Report\ReportCatalog;
use App\Services\Report\ReportExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportExportTextColumnTest extends TestCase {
    use RefreshDatabase;

    public function test_numeric_looking_text_keeps_its_original_characters(): void {
        $row = (new StockBalanceRow)->forceFill(['item_code' => '001.125', 'quantity' => '2.500000']);

        $csv = app(ReportExporter::class)->csv(app(ReportCatalog::class)->find('stock_balance'), [], [], collect([$row]));

        $this->assertStringContainsString('001.125', $csv);
        $this->assertStringContainsString('2.50', $csv);
        $this->assertStringNotContainsString('2.500000', $csv);
    }

    public function test_quotes_and_backslashes_stay_inside_one_cell(): void {
        $name = 'Barang \\",=1+1,"';
        $row  = (new StockBalanceRow)->forceFill(['item_code' => 'A-1', 'item_name' => $name, 'quantity' => '1']);

        $csv = app(ReportExporter::class)->csv(app(ReportCatalog::class)->find('stock_balance'), [], [], collect([$row]));

        $lines = explode("\n", trim($csv));
        $cells = str_getcsv(end($lines), escape: '');
        $this->assertContains($name, $cells);
        $this->assertNotContains('=1+1', $cells);
    }

    public function test_formula_like_text_stays_neutralized(): void {
        $row = (new StockBalanceRow)->forceFill(['item_code' => 'A-1', 'item_name' => '=1+1', 'quantity' => '1']);

        $csv = app(ReportExporter::class)->csv(app(ReportCatalog::class)->find('stock_balance'), [], [], collect([$row]));

        $lines = explode("\n", trim($csv));
        $this->assertNotContains('=1+1', str_getcsv(end($lines), escape: ''));
    }
}
