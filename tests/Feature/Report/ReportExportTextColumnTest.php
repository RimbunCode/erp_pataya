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
}
