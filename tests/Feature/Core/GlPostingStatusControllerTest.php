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
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class GlPostingStatusControllerTest extends TestCase {
    use RefreshDatabase;

    private User $user;
    private Branch $mainBranch;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            QueryDetectorMiddleware::class,
        ]);

        // Jawaban 404/403 di sini dirender lewat halaman galat Inertia: tes tidak boleh bergantung pada hasil `npm run build`.
        $this->withoutVite();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        foreach ([User::class, FormatingSeries::class, GlPostingStatus::class, PurchaseInvoice::class] as $model) {
            $model::initPermissions();
        }

        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Pengguna cabang utama (tanpa batas cabang, M-7); pengguna berbatas dibuat per tes.
        $this->user       = User::factory()->create();
        $this->mainBranch = Branch::create(['name' => 'Main Branch', 'code' => 'MB', 'is_main_branch' => true]);
        $this->user->branches()->attach($this->mainBranch->id);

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
            'created_by_id'           => $this->user->id,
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
        // Total kotor sama dengan `onApproved`: Σ(dasar - diskon) + Σ pajak baris = 2 x 1000 + pajak 10% atas DPP 11/12
        // (aturan legacy) = 2183,3333 (nilai literal, bukan dihitung dari kolom yang dibaca kode). Tanggal pembukuan =
        // tanggal faktur (D-21).
        $expectedTotal = 2183.3333;
        $expectedDate  = app(FiscalPeriodService::class)->bookingDate($invoice->date);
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

    private function limitedUser(Branch $branch): User {
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);
        $user->forceFill(['default_branch_id' => $branch->id])->save();

        return $user;
    }

    private function failedStatusFor(?Branch $branch): GlPostingStatus {
        $id = (string) Str::ulid();
        DB::table('purchase_invoices')->insert([
            'id'            => $id,
            'date'          => now(),
            'branch_id'     => $branch?->id,
            'created_by_id' => $this->user->id,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        return GlPostingStatus::create([
            'referenceable_type' => PurchaseInvoice::class,
            'referenceable_id'   => $id,
            'status'             => FormStatus::FAILED,
            'retry_count'        => 2,
            'last_error'         => 'Account not found',
        ]);
    }

    private function retryAs(User $user, GlPostingStatus $status, ?string $currentBranch) {
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        Auth::login($user);

        return $this
            ->withSession([...$this->sessionWithPermission(['select' => true, 'read' => true, 'write' => true]), 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->actingAs($user)
            ->post(route('gl-posting-statuses.retry', $status));
    }

    public function test_retry_for_limited_user_works_on_own_branch_document(): void {
        Event::fake([PurchaseInvoiceGeneralLedgerPostingRequested::class]);
        $own    = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $status = $this->failedStatusFor($own);

        $this->retryAs($this->limitedUser($own), $status, $own->id)->assertRedirect();

        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
        Event::assertDispatched(PurchaseInvoiceGeneralLedgerPostingRequested::class);
    }

    public function test_retry_for_limited_user_is_rejected_for_other_branch_document_without_changes(): void {
        Event::fake([PurchaseInvoiceGeneralLedgerPostingRequested::class]);
        $own    = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other  = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $status = $this->failedStatusFor($other);

        $this->retryAs($this->limitedUser($own), $status, $own->id)->assertNotFound();

        $fresh = $status->fresh();
        $this->assertEquals(FormStatus::FAILED, $fresh->status);
        $this->assertSame(2, $fresh->retry_count);
        Event::assertNotDispatched(PurchaseInvoiceGeneralLedgerPostingRequested::class);
    }

    public function test_retry_answers_alike_for_other_branch_document_and_missing_document(): void {
        $own     = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other   = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $foreign = $this->failedStatusFor($other);
        $missing = GlPostingStatus::create([
            'referenceable_type' => PurchaseInvoice::class,
            'referenceable_id'   => (string) Str::ulid(),
            'status'             => FormStatus::FAILED,
        ]);
        $user = $this->limitedUser($own);

        $first  = $this->retryAs($user, $foreign, $own->id);
        $second = $this->retryAs($user, $missing, $own->id);

        $first->assertNotFound();
        $second->assertNotFound();
        $this->assertSame($first->getStatusCode(), $second->getStatusCode());
    }

    public function test_retry_for_limited_user_is_rejected_for_document_without_branch(): void {
        $own    = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $status = $this->failedStatusFor(null);

        $this->retryAs($this->limitedUser($own), $status, $own->id)->assertNotFound();

        $this->assertEquals(FormStatus::FAILED, $status->fresh()->status);
    }

    public function test_retry_for_main_branch_user_works_on_any_branch_document(): void {
        Event::fake([PurchaseInvoiceGeneralLedgerPostingRequested::class]);
        $other  = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $status = $this->failedStatusFor($other);

        $this->retryAs($this->user, $status, $this->mainBranch->id)->assertRedirect();

        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
    }
}
