<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Asset\Asset;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Halaman "buat dari dokumen sumber" (`create/{ref}`) hanya memuat dokumen sumber bila pengguna boleh membacanya,
 * termasuk aturan "hanya milik sendiri" (pengetatan akses, diputuskan 17 Desember 2026).
 */
class CreateFromSourceReadPermissionTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private SalesInvoice $srcSales;
    private PurchaseInvoice $srcPurchase;
    private User $otherUser;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        Asset::initPermissions();
        $this->withoutVite();

        $this->otherUser   = User::factory()->create();
        $this->srcSales    = $this->makeUnpaidSalesInvoice(100);
        $this->srcPurchase = $this->makeUnpaidPurchaseInvoice(100);
    }

    private function ownedBy(SalesInvoice|PurchaseInvoice $invoice, User $creator): void {
        DB::table($invoice->getTable())->where('id', $invoice->id)->update(['created_by_id' => $creator->id]);
    }

    /** @param  array<class-string, array<string, bool>>  $grants */
    private function http(array $grants): static {
        $rows = [];
        foreach ($grants as $model => $actions) {
            $onlyCreator = (bool) ($actions['_only_creator'] ?? false);
            unset($actions['_only_creator']);
            $rows[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => $actions]]];
        }

        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this
            ->withCredentials()
            ->withSession(['permissions' => $rows, 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($this->user);
    }

    public function test_user_with_only_create_cannot_load_a_source_invoice(): void {
        $grants = [
            SalesInvoice::class    => ['create' => true],
            PurchaseInvoice::class => ['create' => true],
            PaymentEntry::class    => ['create' => true],
            PaymentSchedule::class => ['create' => true],
        ];

        $this->http($grants)->get(route('salesInvoices.create', "salesInvoice/{$this->srcSales->id}"))->assertNotFound();
        $this->http($grants)->get(route('purchaseInvoices.create', "purchaseInvoice/{$this->srcPurchase->id}"))->assertNotFound();
        $this->http($grants)->get(route('paymentEntries.create', "salesInvoice/{$this->srcSales->id}"))->assertForbidden();
        $this->http($grants)->get(route('paymentEntries.create', "purchaseInvoice/{$this->srcPurchase->id}"))->assertForbidden();

        $schedule = PaymentSchedule::query()->where('payment_scheduleable_id', $this->srcSales->id)->firstOrFail();
        $this->http($grants)->get(route('paymentEntries.create', "paymentSchedule/{$schedule->id}"))->assertForbidden();
    }

    public function test_only_own_read_permission_blocks_invoices_created_by_someone_else(): void {
        $this->ownedBy($this->srcSales, $this->otherUser);
        $this->ownedBy($this->srcPurchase, $this->otherUser);
        $grants = [
            SalesInvoice::class    => ['create' => true, 'read' => true, 'select' => true, '_only_creator' => true],
            PurchaseInvoice::class => ['create' => true, 'read' => true, 'select' => true, '_only_creator' => true],
            PaymentEntry::class    => ['create' => true],
            PaymentSchedule::class => ['create' => true, 'read' => true, 'select' => true],
        ];

        $this->http($grants)->get(route('salesInvoices.create', "salesInvoice/{$this->srcSales->id}"))->assertNotFound();
        $this->http($grants)->get(route('purchaseInvoices.create', "purchaseInvoice/{$this->srcPurchase->id}"))->assertNotFound();
        $this->http($grants)->get(route('paymentEntries.create', "salesInvoice/{$this->srcSales->id}"))->assertForbidden();
        $this->http($grants)->get(route('paymentEntries.create', "purchaseInvoice/{$this->srcPurchase->id}"))->assertForbidden();
    }

    /** Jalur jadwal tidak memakai `json_overlaps` (tak tersedia di SQLite), jadi bisa diuji sampai 200. */
    public function test_only_own_read_permission_still_loads_own_invoice_schedule_but_not_others(): void {
        $schedule = PaymentSchedule::query()->where('payment_scheduleable_id', $this->srcSales->id)->firstOrFail();
        $grants   = [
            SalesInvoice::class    => ['create' => true, 'read' => true, 'select' => true, '_only_creator' => true],
            PaymentEntry::class    => ['create' => true],
            PaymentSchedule::class => ['create' => true, 'read' => true, 'select' => true],
        ];

        $this->ownedBy($this->srcSales, $this->user);
        $this->http($grants)->get(route('paymentEntries.create', "paymentSchedule/{$schedule->id}"))->assertOk();

        $this->ownedBy($this->srcSales, $this->otherUser);
        $this->http($grants)->get(route('paymentEntries.create', "paymentSchedule/{$schedule->id}"))->assertForbidden();
    }
}
