<?php

namespace Tests\Feature\Report;

use App\Models\User\User;
use App\Services\Report\ReportCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/**
 * Parameter filter berbentuk array (`warehouse_id[]=`) ditolak sebagai galat validasi pada semua laporan, bukan galat
 * 500, dan tidak tersimpan di sesi.
 */
class ReportArrayFilterTest extends TestCase {
    use InsertsReportData, RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create();
        // Middleware LanguageMiddleware mengalihkan ke /lang bila cookie bahasa belum ada.
        $this->withCookie('lang', 'id');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function reports(): array {
        $keys = [
            'stock_balance', 'stock_mutation', 'sales', 'purchase', 'sales_invoice', 'purchase_invoice',
            'work_order_monitoring', 'sparepart_usage', 'team_activity', 'trial_balance', 'general_ledger',
            'income_statement', 'balance_sheet', 'cash_flow', 'receivable_aging', 'customer_statement', 'payable_aging',
            'supplier_statement', 'tax_summary',
        ];

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    public function test_the_provider_covers_every_catalogued_report(): void {
        $this->assertSame(array_keys(self::reports()), array_keys(app(ReportCatalog::class)->all()));
    }

    #[DataProvider('reports')]
    public function test_an_array_filter_on_export_is_a_validation_error_and_is_not_remembered(string $report): void {
        $definition = app(ReportCatalog::class)->find($report);

        foreach ($definition->filterKeys as $key) {
            foreach (['csv', 'pdf'] as $format) {
                $response = $this->actingAs($this->user)->withModelAccess($definition->permissionModel)
                    ->get(route('reports.export', ['report' => $report, 'format' => $format]) . "?{$key}[]=x");

                $response->assertRedirect()->assertSessionHasErrors($key);
                $this->assertNull(session("report_filters.{$report}"), "{$report}.{$key}");
            }
        }
    }

    public function test_an_array_filter_keeps_the_previously_remembered_values(): void {
        $definition = app(ReportCatalog::class)->find('stock_balance');
        $stored     = ['item_variant_id' => null, 'warehouse_id' => 'gudang-a', 'category_id' => null];

        $this->actingAs($this->user)->withModelAccess($definition->permissionModel)
            ->withSession(['report_filters.stock_balance' => $stored])
            ->get(route('reports.stockBalance') . '?warehouse_id=gudang-b&category_id[]=x')
            ->assertRedirect()
            ->assertSessionHasErrors('category_id');

        $this->assertSame($stored, session('report_filters.stock_balance'));
    }
}
