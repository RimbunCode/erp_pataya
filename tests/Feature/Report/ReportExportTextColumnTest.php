<?php

namespace Tests\Feature\Report;

use App\Models\Report\StockBalanceRow;
use App\Services\Report\ReportCatalog;
use App\Services\Report\ReportExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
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

    public function test_pdf_columns_fit_their_longest_number(): void {
        $layouts = [];
        View::composer('reports.export', function ($view) use (&$layouts): void {
            $layouts[] = $view->getData()['layout'];
        });
        $definition = app(ReportCatalog::class)->find('stock_balance');
        $row        = (new StockBalanceRow)->forceFill(['item_code' => 'A-1', 'item_name' => str_repeat('panjang ', 20), 'quantity' => '123456789012.5']);

        $this->assertStringStartsWith('%PDF', app(ReportExporter::class)->pdf($definition, [], [], collect([$row])));
        $this->assertStringStartsWith('%PDF', app(ReportExporter::class)->pdf($definition, [], [], collect()));
        $this->assertSame('0', \ini_get('max_execution_time'), 'proses tanpa batas waktu tidak diberi batas');

        [$filled, $empty] = $layouts;
        $quantity         = array_search('quantity', array_keys($definition->columns), true);
        $this->assertGreaterThan($empty['widths'][$quantity], $filled['widths'][$quantity]);
        $this->assertEqualsWithDelta(100, array_sum($filled['widths']), 0.1);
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
