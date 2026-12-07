<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\User\User;
use App\Services\Finances\Ledger\FiscalPeriodService;
use BeyondCode\QueryDetector\QueryDetectorMiddleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class GlPostingStatusControllerTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            QueryDetectorMiddleware::class,
        ]);

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        foreach ([User::class, FormatingSeries::class, GlPostingStatus::class] as $model) {
            $model::initPermissions();
        }

        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->user = User::factory()->create();
        Branch::create(['name' => 'Main Branch', 'code' => 'MB']);

        Auth::login($this->user);
    }

    private function sessionWithPermission(array $permissions): array {
        return [
            'permissions' => [
                GlPostingStatus::class => [
                    0 => [
                        [
                            'model'        => GlPostingStatus::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => $permissions,
                        ],
                    ],
                ],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    private function makePurchaseReceiptId(): string {
        $id = (string) Str::ulid();
        DB::table('purchase_receipts')->insert([
            'id'         => $id,
            'date'       => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_index_returns_200_with_select_permission(): void {
        $response = $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->get(route('gl-posting-statuses.index'));

        $response->assertOk();
    }

    public function test_index_returns_403_without_select_permission(): void {
        $response = $this
            ->withSession($this->sessionWithPermission(['select' => false, 'read' => false]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->get(route('gl-posting-statuses.index'));

        $response->assertForbidden();
    }

    public function test_retry_resets_failed_status_and_redispatches_event(): void {
        Event::fake([PurchaseReceiptGeneralLedgerPostingRequested::class]);

        $purchaseReceiptId = $this->makePurchaseReceiptId();
        $glPostingStatus   = GlPostingStatus::create([
            'referenceable_type' => PurchaseReceipt::class,
            'referenceable_id'   => $purchaseReceiptId,
            'status'             => FormStatus::FAILED,
            'retry_count'        => 3,
            'last_error'         => 'Account not found',
        ]);

        $response = $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true, 'write' => true]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('gl-posting-statuses.retry', $glPostingStatus));

        $response->assertRedirect();

        $glPostingStatus->refresh();
        $this->assertEquals(FormStatus::PENDING, $glPostingStatus->status);
        $this->assertEquals(0, $glPostingStatus->retry_count);
        $this->assertNull($glPostingStatus->last_error);

        Event::assertDispatched(PurchaseReceiptGeneralLedgerPostingRequested::class);
    }

    public function test_retry_redispatches_purchase_invoice_event_when_account_columns_are_null(): void {
        Event::fake([PurchaseInvoiceGeneralLedgerPostingRequested::class]);

        // Q-P2-24: dokumen baru/diedit berkolom akun null (engine yang mencatat akun), retry tidak boleh 500.
        $purchaseInvoiceId = (string) Str::ulid();
        DB::table('purchase_invoices')->insert([
            'id'                      => $purchaseInvoiceId,
            'date'                    => now(),
            'credit_account_id'       => null,
            'expanse_head_account_id' => null,
            'created_at'              => now(),
            'updated_at'              => now(),
        ]);
        $glPostingStatus = GlPostingStatus::create([
            'referenceable_type' => PurchaseInvoice::class,
            'referenceable_id'   => $purchaseInvoiceId,
            'status'             => FormStatus::FAILED,
            'retry_count'        => 1,
            'last_error'         => 'Unmapped role',
        ]);

        $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true, 'write' => true]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('gl-posting-statuses.retry', $glPostingStatus))
            ->assertRedirect();

        $this->assertEquals(FormStatus::PENDING, $glPostingStatus->fresh()->status);
        Event::assertDispatched(
            PurchaseInvoiceGeneralLedgerPostingRequested::class,
            fn ($e) => $e->expenseHeadAccountId === null && $e->creditAccountId === null,
        );
    }

    private function postRetry(GlPostingStatus $status) {
        return $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true, 'write' => true]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('gl-posting-statuses.retry', $status));
    }

    public function test_retry_redispatches_sales_invoice_event(): void {
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class]);

        $invoice = SalesInvoice::factory()->create(['date' => now()->subDay()]);
        SalesInvoiceItem::factory()->create([
            'sales_invoice_id' => $invoice->id,
            'quantity'         => 2,
            'price'            => 1000,
            'tax_rate'         => 10,
        ]);
        $status = GlPostingStatus::create([
            'referenceable_type' => SalesInvoice::class,
            'referenceable_id'   => $invoice->id,
            'status'             => FormStatus::FAILED,
            'retry_count'        => 2,
            'last_error'         => 'Unmapped role',
        ]);

        $this->postRetry($status)->assertRedirect();

        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
        // Total kotor sama dengan `onApproved`: Σ(dasar - diskon) + Σ pajak baris. Tanggal pembukuan = tanggal faktur (D-21).
        $expectedTotal = (float) DB::table('sales_invoice_items')->where('sales_invoice_id', $invoice->id)->selectRaw('SUM(basic_amount - discount_amount + tax_amount) as total')->value('total');
        $this->assertGreaterThan(2000.0, $expectedTotal);
        $expectedDate = app(FiscalPeriodService::class)->bookingDate($invoice->date);
        Event::assertDispatched(
            SalesInvoiceGeneralLedgerPostingRequested::class,
            fn ($e) => $e->salesInvoice->is($invoice)
                && ! $e->isReturn
                && abs($e->totalAmount - $expectedTotal) < 0.0001
                && $e->transactionDate->format('Y-m-d H:i') === $expectedDate->format('Y-m-d H:i')
                && $e->approvedById === (string) $this->user->id,
        );
    }

    public function test_retry_redispatches_asset_disposal_line_event(): void {
        Event::fake([AssetSoldViaInvoice::class]);

        $invoice = SalesInvoice::factory()->create(['date' => now()->subDay()]);
        $line    = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id]);
        $status  = GlPostingStatus::create([
            'referenceable_type' => SalesInvoiceItem::class,
            'referenceable_id'   => $line->id,
            'status'             => FormStatus::FAILED,
            'retry_count'        => 1,
        ]);

        $this->postRetry($status)->assertRedirect();

        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
        Event::assertDispatched(
            AssetSoldViaInvoice::class,
            fn ($e) => $e->line->is($line)
                && $e->invoiceDate->format('Y-m-d H:i') === app(FiscalPeriodService::class)->bookingDate($invoice->date)->format('Y-m-d H:i')
                && $e->approvedById === (string) $this->user->id,
        );
    }

    public function test_retry_redispatches_a_sales_return_as_a_return_event(): void {
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class]);

        $original = SalesInvoice::factory()->create(['date' => now()->subDays(3)]);
        $return   = SalesInvoice::factory()->create(['date' => now()->subDay(), 'return_against_id' => $original->id]);
        SalesInvoiceItem::factory()->create(['sales_invoice_id' => $return->id, 'quantity' => 1, 'price' => 500, 'tax_rate' => 0]);
        $status = GlPostingStatus::create([
            'referenceable_type' => SalesInvoice::class,
            'referenceable_id'   => $return->id,
            'status'             => FormStatus::FAILED,
        ]);

        $this->postRetry($status)->assertRedirect();

        Event::assertDispatched(
            SalesInvoiceGeneralLedgerPostingRequested::class,
            fn ($e) => $e->salesInvoice->is($return) && $e->isReturn && abs($e->totalAmount - 500.0) < 0.0001,
        );
    }

    public function test_retry_of_an_asset_disposal_line_is_rejected_when_its_invoice_no_longer_exists(): void {
        Event::fake([AssetSoldViaInvoice::class]);

        $invoice = SalesInvoice::factory()->create(['date' => now()->subDay()]);
        $line    = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id]);
        $status  = GlPostingStatus::create([
            'referenceable_type' => SalesInvoiceItem::class,
            'referenceable_id'   => $line->id,
            'status'             => FormStatus::FAILED,
            'retry_count'        => 1,
        ]);
        $invoice->delete();

        $this->postRetry($status)->assertSessionHasErrors('retry');

        $this->assertEquals(FormStatus::FAILED, $status->fresh()->status);
        Event::assertNotDispatched(AssetSoldViaInvoice::class);
    }

    public function test_retry_is_rejected_clearly_when_source_document_no_longer_exists(): void {
        Event::fake([PurchaseReceiptGeneralLedgerPostingRequested::class]);

        $status = GlPostingStatus::create([
            'referenceable_type' => PurchaseReceipt::class,
            'referenceable_id'   => (string) Str::ulid(),
            'status'             => FormStatus::FAILED,
            'retry_count'        => 1,
            'last_error'         => 'x',
        ]);

        $this->postRetry($status)->assertSessionHasErrors('retry');

        $status->refresh();
        $this->assertEquals(FormStatus::FAILED, $status->status);
        $this->assertSame(1, $status->retry_count);
        Event::assertNotDispatched(PurchaseReceiptGeneralLedgerPostingRequested::class);
    }

    public function test_retry_is_rejected_clearly_for_unsupported_document_type(): void {
        $status = GlPostingStatus::create([
            'referenceable_type' => User::class,
            'referenceable_id'   => $this->user->id,
            'status'             => FormStatus::FAILED,
        ]);

        $this->postRetry($status)->assertSessionHasErrors('retry');

        $this->assertEquals(FormStatus::FAILED, $status->fresh()->status);
    }

    public function test_retry_rejects_pending_status(): void {
        $purchaseReceiptId = $this->makePurchaseReceiptId();
        $glPostingStatus   = GlPostingStatus::create([
            'referenceable_type' => PurchaseReceipt::class,
            'referenceable_id'   => $purchaseReceiptId,
            'status'             => FormStatus::PENDING,
        ]);

        $response = $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true, 'write' => true]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('gl-posting-statuses.retry', $glPostingStatus));

        $response->assertStatus(422);
    }

    public function test_retry_returns_403_without_write_permission(): void {
        $purchaseReceiptId = $this->makePurchaseReceiptId();
        $glPostingStatus   = GlPostingStatus::create([
            'referenceable_type' => PurchaseReceipt::class,
            'referenceable_id'   => $purchaseReceiptId,
            'status'             => FormStatus::FAILED,
        ]);

        $response = $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true, 'write' => false]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('gl-posting-statuses.retry', $glPostingStatus));

        $response->assertForbidden();
    }
}
