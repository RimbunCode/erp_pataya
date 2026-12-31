<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Events\Asset\AssetScrapped;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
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
use PHPUnit\Framework\Attributes\DataProvider;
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

        foreach ([User::class, FormatingSeries::class, GlPostingStatus::class, PurchaseInvoice::class, SalesInvoice::class] as $model) {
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

    /** QA RT35A-4: hanya `pending` dan `failed`, apa pun parameter permintaannya. */
    public function test_index_lists_only_pending_and_failed_rows(): void {
        foreach ([FormStatus::PENDING, FormStatus::FAILED, FormStatus::POSTED, FormStatus::SKIPPED] as $status) {
            GlPostingStatus::create(['referenceable_type' => PurchaseReceipt::class, 'referenceable_id' => $this->makePurchaseReceiptId(), 'status' => $status, 'last_error' => $status->value]);
        }

        $response = $this
            ->withSession($this->sessionWithPermission(['select' => true, 'read' => true]))
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->get(route('gl-posting-statuses.index', ['status' => [FormStatus::POSTED->value]]))
            ->assertOk();

        $listed = array_column($response->viewData('page')['props']['data']['data'] ?? [], 'last_error');
        sort($listed);
        $this->assertSame([FormStatus::FAILED->value, FormStatus::PENDING->value], $listed);
        // Retry Count tampil bilangan bulat: kunci ini diteruskan ke sel tabel.
        $this->assertSame('#,###', collect(GlPostingStatus::getColumns())->firstWhere('name', 'retry_count')['numberFormat'] ?? null);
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

    public function test_retry_accepts_a_pending_asset_disposal_line(): void {
        Event::fake([AssetSoldViaInvoice::class]);

        $invoice = SalesInvoice::factory()->create(['date' => now()->subDay()]);
        $line    = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id]);
        $status  = GlPostingStatus::create(['referenceable_type' => SalesInvoiceItem::class, 'referenceable_id' => $line->id, 'status' => FormStatus::PENDING]);

        $this->postRetry($status)->assertRedirect();

        Event::assertDispatched(AssetSoldViaInvoice::class, fn ($e) => $e->line->is($line));
    }

    /** Tombol ulang di halaman membaca `canRetry` dari baris DataTable, bukan dari model utuh. */
    public function test_index_offers_retry_for_a_pending_asset_disposal_line(): void {
        $line = SalesInvoiceItem::factory()->create(['sales_invoice_id' => SalesInvoice::factory()->create()->id]);
        GlPostingStatus::create(['referenceable_type' => SalesInvoiceItem::class, 'referenceable_id' => $line->id, 'status' => FormStatus::PENDING]);
        GlPostingStatus::create(['referenceable_type' => PurchaseReceipt::class, 'referenceable_id' => $this->makePurchaseReceiptId(), 'status' => FormStatus::PENDING]);

        $rows = $this->indexAs($this->user, $this->mainBranch->id)->viewData('page')['props']['data']['data'];

        $this->assertEqualsCanonicalizing(
            [[SalesInvoiceItem::class, true], [PurchaseReceipt::class, false]],
            array_map(fn (array $row): array => [$row['referenceable_type'], $row['canRetry']], $rows),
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

    // ---- Daftar status: batas cabang dokumen sumber (tugas lanjutan SEC-4, bagian C) ------------------------------

    private function failedStatusForInvoiceLine(?Branch $branch, string $error): GlPostingStatus {
        $invoice = SalesInvoice::factory()->create(['date' => now()->subDay(), 'branch_id' => $branch?->id]);
        $line    = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id]);

        return GlPostingStatus::create([
            'referenceable_type' => SalesInvoiceItem::class,
            'referenceable_id'   => $line->id,
            'status'             => FormStatus::FAILED,
            'last_error'         => $error,
        ]);
    }

    private function indexAs(User $user, ?string $currentBranch) {
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        Auth::login($user);

        return $this
            ->withSession([...$this->sessionWithPermission(['select' => true, 'read' => true]), 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->actingAs($user)
            ->get(route('gl-posting-statuses.index'))
            ->assertOk();
    }

    /**
     * @return list<string> pesan galat baris yang tampil pada daftar
     */
    private function listedErrors($response): array {
        $rows = $response->viewData('page')['props']['data']['data'] ?? [];

        return array_column($rows, 'last_error');
    }

    /**
     * Status dokumen sumber cabang lain, dokumen tanpa cabang, dan baris faktur milik faktur cabang lain tidak tampil bagi
     * pengguna berbatas; pengguna cabang utama melihat semuanya.
     */
    public function test_status_list_shows_only_statuses_of_documents_in_the_users_branches(): void {
        $own   = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        foreach ([[$own, 'ERR-OWN'], [$other, 'ERR-OTHER'], [null, 'ERR-NOBRANCH']] as [$branch, $error]) {
            $this->failedStatusFor($branch)->update(['last_error' => $error]);
        }
        $this->failedStatusForInvoiceLine($own, 'ERR-LINE-OWN');
        $this->failedStatusForInvoiceLine($other, 'ERR-LINE-OTHER');
        $missing = GlPostingStatus::create(['referenceable_type' => PurchaseInvoice::class, 'referenceable_id' => (string) Str::ulid(), 'status' => FormStatus::FAILED, 'last_error' => 'ERR-MISSING']);

        $limited = $this->indexAs($this->limitedUser($own), $own->id);
        $errors  = $this->listedErrors($limited);

        $this->assertEqualsCanonicalizing(['ERR-OWN', 'ERR-LINE-OWN'], $errors);

        $main = $this->listedErrors($this->indexAs($this->user, $this->mainBranch->id));
        $this->assertEqualsCanonicalizing(['ERR-OWN', 'ERR-OTHER', 'ERR-NOBRANCH', 'ERR-LINE-OWN', 'ERR-LINE-OTHER', 'ERR-MISSING'], $main);
        $this->assertNotNull($missing->fresh());
    }

    public function test_status_list_for_a_user_without_chosen_branch_stays_within_owned_branches(): void {
        $own   = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $this->failedStatusFor($own)->update(['last_error' => 'ERR-OWN']);
        $this->failedStatusFor($other)->update(['last_error' => 'ERR-OTHER']);

        $this->assertSame(['ERR-OWN'], $this->listedErrors($this->indexAs($this->limitedUser($own), null)));
    }

    public function test_retry_of_an_invoice_line_in_another_branch_is_rejected_without_changes(): void {
        Event::fake([AssetSoldViaInvoice::class]);
        $own    = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other  = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $status = $this->failedStatusForInvoiceLine($other, 'ERR-LINE-OTHER');

        $this->retryAs($this->limitedUser($own), $status, $own->id)->assertNotFound();

        $this->assertEquals(FormStatus::FAILED, $status->fresh()->status);
        Event::assertNotDispatched(AssetSoldViaInvoice::class);
    }

    /**
     * Skema uji ini TIDAK memanggil `initPermissions()` untuk penerimaan pembelian dan nota pengiriman, jadi tabelnya tanpa
     * kolom cabang dan jenis itu tetap tampil (di produksi kolomnya ada; lihat `GlPostingStatusSourceBranchTest`). Jenis sumber
     * aset dinilai dari lokasi aset (keputusan pemilik produk 11 Desember 2026): aset yang tidak ditemukan tidak tampil bagi
     * pengguna berbatas. Satu jenis per penulis status.
     *
     * @return array<string, array{0: class-string, 1: bool}> jenis sumber dan apakah barisnya tetap tampil
     */
    public static function sourceTypes(): array {
        return [
            'asset'                  => [Asset::class, false],
            'asset depreciation'     => [AssetDepreciationSchedule::class, false],
            'purchase receipt'       => [PurchaseReceipt::class, true],
            'asset value adjustment' => [AssetValueAdjustment::class, false],
            'delivery note'          => [DeliveryNote::class, true],
        ];
    }

    /**
     * @param  class-string  $type
     */
    #[DataProvider('sourceTypes')]
    public function test_status_list_handles_every_source_type_for_a_limited_user(string $type, bool $visible): void {
        $own = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        GlPostingStatus::create(['referenceable_type' => $type, 'referenceable_id' => (string) Str::ulid(), 'status' => FormStatus::FAILED, 'last_error' => 'ERR-TYPE']);
        $this->failedStatusFor($own)->update(['last_error' => 'ERR-OWN']);

        $errors = $this->listedErrors($this->indexAs($this->limitedUser($own), $own->id));

        $this->assertEqualsCanonicalizing($visible ? ['ERR-OWN', 'ERR-TYPE'] : ['ERR-OWN'], $errors);
    }

    public function test_status_list_ignores_source_types_of_statuses_that_are_not_listed(): void {
        $own = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        // Status sudah selesai tidak tampil di daftar dan jenis sumbernya tidak ikut dinilai.
        GlPostingStatus::create(['referenceable_type' => 'App\Models\Tidak\Ada', 'referenceable_id' => (string) Str::ulid(), 'status' => FormStatus::COMPLETED, 'last_error' => 'ERR-DONE']);
        $this->failedStatusFor($own)->update(['last_error' => 'ERR-OWN']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $errors      = $this->listedErrors($this->indexAs($this->limitedUser($own), $own->id));
        $typeQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'distinct') && str_contains($query['query'], 'referenceable_type'));
        DB::disableQueryLog();

        $this->assertSame(['ERR-OWN'], $errors);
        $this->assertCount(1, $typeQueries);
        foreach ($typeQueries as $query) {
            $this->assertStringContainsString('status', $query['query']);
        }
    }

    /**
     * Penerimaan pembelian di skema tanpa kolom cabang, dan aset di lokasi cabang pengguna: ulang posting oleh pengguna
     * berbatas tidak dijawab 404 (cabang) maupun 500, dan benar-benar memicu ulang posting dokumen nyata.
     *
     * @param  class-string  $event
     */
    #[DataProvider('retryableSourcesWithoutBranchColumn')]
    public function test_retry_of_a_source_without_a_branch_column_works_for_a_limited_user(string $type, string $event): void {
        Event::fake([$event]);
        $own    = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $id     = $type === Asset::class ? $this->assetInBranch($own)->id : $this->makePurchaseReceiptId();
        $status = GlPostingStatus::create(['referenceable_type' => $type, 'referenceable_id' => $id, 'status' => FormStatus::FAILED, 'last_error' => 'ERR-SOURCE']);

        $response = $this->retryAs($this->limitedUser($own), $status, $own->id);

        $this->assertNotSame(500, $response->getStatusCode(), (string) ($response->exception?->getMessage()));
        $response->assertSessionDoesntHaveErrors();
        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
        Event::assertDispatched($event);
    }

    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function retryableSourcesWithoutBranchColumn(): array {
        return [
            'asset'            => [Asset::class, AssetScrapped::class],
            'purchase receipt' => [PurchaseReceipt::class, PurchaseReceiptGeneralLedgerPostingRequested::class],
        ];
    }

    private function assetInBranch(Branch $branch): Asset {
        $asset = Asset::factory()->create();
        $asset->assetLocation->update(['branch_id' => $branch->id]);

        return $asset;
    }

    public function test_lookup_of_posting_statuses_does_not_scan_the_table_for_source_types(): void {
        $own = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $this->failedStatusFor($own);
        $user = $this->limitedUser($own);
        $this->lookupAs($user, $own->id, ['select' => true, 'read' => true], 'model')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response    = $this->lookupAs($user, $own->id, ['select' => true, 'read' => true], 'model');
        $typeQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'distinct') && str_contains($query['query'], 'referenceable_type'));
        DB::disableQueryLog();

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertCount(0, $typeQueries);
    }

    /**
     * Jenis sumber ber-cabang yang barisnya tidak ada tetap mengikuti aturan cabang (tidak tampil bagi pengguna berbatas),
     * walau jenisnya tidak ikut dipindai dari tabel.
     */
    public function test_lookup_of_posting_statuses_hides_unknown_source_types_for_a_limited_user(): void {
        $own = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        GlPostingStatus::create(['referenceable_type' => 'App\Models\Tidak\Ada', 'referenceable_id' => (string) Str::ulid(), 'status' => FormStatus::FAILED, 'last_error' => 'ERR-UNKNOWN']);
        $mine = $this->failedStatusFor($own);

        $ids = array_column($this->lookupAs($this->limitedUser($own), $own->id, ['select' => true, 'read' => true], 'model')->assertOk()->json('data'), 'id');

        $this->assertSame([$mine->id], $ids);
    }
    // ---- Endpoint lookup umum (I-4, 10 Desember 2026) -----------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupRoutes(): array {
        return ['model' => ['model', 'data'], 'model.selectData' => ['model.selectData', 'data.data'], 'model.datatable' => ['model.datatable', 'data.data']];
    }

    private function lookupAs(User $user, ?string $currentBranch, array $permissions, string $route) {
        foreach (Route::getRoutes() as $route2) {
            $route2->flushController();
        }
        Auth::login($user);

        return $this
            ->withCredentials()
            ->withSession([...$this->sessionWithPermission($permissions), 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user)
            ->postJson(route($route), ['model' => GlPostingStatus::class]);
    }

    #[DataProvider('lookupRoutes')]
    public function test_generic_lookup_of_posting_statuses_follows_the_branch_of_the_source_document(string $route, string $path): void {
        $own     = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other   = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $mine    = $this->failedStatusFor($own);
        $theirs  = $this->failedStatusFor($other);
        $asset   = GlPostingStatus::create(['referenceable_type' => Asset::class, 'referenceable_id' => (string) Str::ulid(), 'status' => FormStatus::FAILED, 'last_error' => 'ERR-ASSET']);
        $receipt = GlPostingStatus::create(['referenceable_type' => PurchaseReceipt::class, 'referenceable_id' => $this->makePurchaseReceiptId(), 'status' => FormStatus::FAILED, 'last_error' => 'ERR-RECEIPT']);

        $limited = array_column($this->lookupAs($this->limitedUser($own), $own->id, ['select' => true, 'read' => true], $route)->assertOk()->json($path), 'id');
        $main    = array_column($this->lookupAs($this->user, $this->mainBranch->id, ['select' => true, 'read' => true], $route)->assertOk()->json($path), 'id');

        $this->assertContains($mine->id, $limited);
        $this->assertNotContains($theirs->id, $limited);
        // Jenis sumber tanpa kolom cabang tetap tampil (aturan yang sama dengan daftar status posting); aset yang lokasinya
        // tidak dikenal tidak tampil bagi pengguna berbatas (cabang aset dari lokasi).
        $this->assertContains($receipt->id, $limited);
        $this->assertNotContains($asset->id, $limited);
        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id, $asset->id, $receipt->id], $main);
    }

    #[DataProvider('lookupRoutes')]
    public function test_generic_lookup_of_posting_statuses_needs_select_permission(string $route): void {
        $this->failedStatusFor(null);

        $this->lookupAs($this->user, $this->mainBranch->id, ['select' => false, 'read' => true], $route)->assertForbidden();
    }

    public function test_a_posting_status_of_another_branch_cannot_be_read_by_id_through_the_generic_lookup(): void {
        $own    = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $other  = Branch::create(['name' => 'Other', 'code' => 'OTH']);
        $theirs = $this->failedStatusFor($other);
        $this->failedStatusFor($own);

        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        $user = $this->limitedUser($own);
        Auth::login($user);
        $response = $this->withCredentials()
            ->withSession([...$this->sessionWithPermission(['select' => true, 'read' => true]), 'currentBranch' => $own->id])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($user)
            ->postJson(route('model'), ['model' => GlPostingStatus::class, 'id' => $theirs->id])->assertOk();

        $this->assertNull($response->json('id'));
    }

    /**
     * Jumlah seluruh query daftar (bukan hanya query penyaring): selisihnya terhadap pengguna cabang utama (tanpa
     * penyaring) tidak boleh bertambah ketika baris bertambah. Pemuatan label per baris yang sudah ada sebelum perubahan ini
     * sama untuk kedua pengguna, sehingga tidak ikut dihitung sebagai selisih.
     */
    public function test_status_list_does_not_add_a_query_per_row(): void {
        $own = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $this->failedStatusFor($own);
        $limited  = $this->limitedUser($own);
        $overhead = function () use ($limited, $own): int {
            $total = function (User $user, string $branchId): int {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->indexAs($user, $branchId);
                $queries = count(DB::getQueryLog());
                DB::disableQueryLog();

                return $queries;
            };

            return $total($limited, $own->id) - $total($this->user, $this->mainBranch->id);
        };

        // Pemanasan: query sekali per proses (skema, pengaturan awal) tidak boleh masuk hitungan.
        $overhead();
        $baseline = $overhead();
        $this->assertGreaterThan(0, $baseline);
        foreach (range(1, 4) as $unused) {
            $this->failedStatusFor($own);
        }

        $this->assertSame($baseline, $overhead());
    }
}
