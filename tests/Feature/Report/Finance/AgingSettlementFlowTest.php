<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 7.3: P-6 pada data yang dibentuk service sungguhan selagi sakelar jurnal pelunasan nyala
 * (invoice valas, pembayaran berkurs lain dengan selisih kurs, retur bernota kredit, uang muka yang dipakai sebagian).
 */
class AgingSettlementFlowTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class, GeneralLedger::class];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->withoutVite();
        $this->withCookie('lang', 'id');
        app()->setLocale('id');
    }

    public function test_receivable_aging_matches_the_control_accounts_after_real_settlements(): void {
        $foreign = $this->bookedSalesInvoice(1000, '15500');
        $this->makeSchedule($foreign, 1000);
        $this->approve($this->receipt($foreign, 400, '15600'));
        $this->bookedSalesReturn($foreign->fresh(), 100);

        $local = $this->bookedSalesInvoice(700, null, null);
        $this->makeSchedule($local, 700);
        $advance = $this->approveWithAllocations($this->unlinkedReceipt(1000), []);
        app(PaymentAllocationService::class)->applyAdvance($advance->fresh(), [AllocationInput::for($local, 600)]);

        $props = $this->aging('reports.receivableAging');

        $this->assertSame('ok', $props['checks'][0]['status'], (string) $props['checks'][0]['detail']);
        $this->assertSame($props['reconciliation']['gl'], $props['totals']['total']);
        // Sisa valas 500 x 15.500, ditambah sisa faktur rupiah 100, dikurangi sisa uang muka 400.
        $this->assertSame(['7750100.0000', '400.0000', '7749700.0000'], [$props['totals']['not_due'], $props['totals']['advance'], $props['totals']['total']]);
        $usd = $props['currencyTotals'][0];
        $this->assertSame(['USD', '500.0000', '7750000.0000'], [$usd['code'], $usd['original']['total'], $usd['base']['total']]);
        $this->assertSame([], array_intersect(['legacy_payments', 'returns_without_credit'], array_column($props['notices'], 'key')));
    }

    public function test_payable_aging_matches_the_control_accounts_after_real_settlements(): void {
        $bill = $this->bookedPurchaseInvoice(1000, '15500');
        $this->makeSchedule($bill, 1000);
        $this->approve($this->disbursement($bill, 250, '15400'));
        $return = $this->draftPurchaseReturn($bill->fresh(), 150);
        app(PurchaseInvoiceService::class)->onApproved($return);

        $props = $this->aging('reports.payableAging');

        $this->assertSame('ok', $props['checks'][0]['status'], (string) $props['checks'][0]['detail']);
        $this->assertSame('9300000.0000', $props['totals']['total']);
        $this->assertSame('600.0000', $props['currencyTotals'][0]['original']['total']);
    }

    /**
     * @return array<string, mixed>
     */
    private function aging(string $route): array {
        return $this->actingWithAccess(self::GRANTS)->reportProps($route, ['as_of' => '', 'fiscal_period_id' => '', 'branch_id' => '']);
    }
}
