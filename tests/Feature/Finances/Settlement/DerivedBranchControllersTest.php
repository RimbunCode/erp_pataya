<?php

namespace Tests\Feature\Finances\Settlement;

use App\Http\Requests\Finances\PaymentEntryRequest;
use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Models\Core\Branch;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Inventory\DeliveryNoteService;
use App\Services\Purchase\PurchaseOrderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Kabel controller cabang dokumen turunan (keputusan pemilik produk 11 Desember 2026) untuk Sales Invoice, Purchase
 * Invoice, Delivery Note, dan Payment Entry: yang diuji adalah apa yang diteruskan controller ke service (cabang
 * mengikuti dokumen referensi, bukan cabang sesi; tidak pernah dari input) dan penolakan 422 sebelum service dipanggil.
 * Validasi isian dokumen dilonggarkan (request pengganti) dan service diganti stub karena yang diuji hanya penentuan
 * cabang; jalur Purchase Receipt memakai service sungguhan di `PurchaseReceiptDerivedBranchHttpTest`.
 */
class DerivedBranchControllersTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private string $variantId;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();

        $this->setUpFinanceFixtures([PurchaseOrder::class, SalesOrder::class, InternalOrder::class, PurchaseRequest::class, PurchaseReceipt::class, DeliveryNote::class, SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
        $this->variantId = $this->makeInventoryFixture()['variant']->id;
        $this->branchA   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB   = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);

        $this->app->bind(SalesInvoiceRequest::class, PermissiveSalesInvoiceRequest::class);
        $this->app->bind(PurchaseInvoiceRequest::class, PermissivePurchaseInvoiceRequest::class);
        $this->app->bind(DeliveryNoteRequest::class, PermissiveDeliveryNoteRequest::class);
        $this->app->bind(PaymentEntryRequest::class, PermissivePaymentEntryRequest::class);
    }

    private function mainUser(): User {
        $user = User::factory()->create();
        $user->branches()->attach(Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true])->id);

        return $user;
    }

    private function limitedUser(Branch $branch): User {
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);
        $user->forceFill(['default_branch_id' => $branch->id])->save();

        return $user;
    }

    private function document(string $table, ?Branch $branch, array $extra = []): string {
        $id = (string) Str::ulid();
        DB::table($table)->insert(['id' => $id, 'code' => $id, 'date' => now(), 'branch_id' => $branch?->id, 'created_by_id' => $this->user->id, 'created_at' => now(), 'updated_at' => now(), ...$extra]);

        return $id;
    }

    private function deliveryNote(Branch $branch): string {
        return DeliveryNote::factory()->create(['branch_id' => $branch->id])->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(string $method, string $route, mixed $param, User $user, ?string $currentBranch, array $payload): TestResponse {
        $models      = [SalesInvoice::class, PurchaseInvoice::class, DeliveryNote::class, PaymentEntry::class, PurchaseOrder::class];
        $permissions = [];
        foreach ($models as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'submit' => true]]]];
        }
        foreach (Route::getRoutes() as $r) {
            $r->flushController();
        }
        BranchScopeCache::forget();

        return $this->withCredentials()
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user)
            ->json($method, $param === null ? route($route) : route($route, $param), $payload);
    }

    /**
     * Stub service: mencatat data yang diterima `create`/`update`.
     *
     * @param  class-string  $service
     * @param  class-string<Model>  $model
     * @return object{calls: list<array<string, mixed>>}
     */
    private function stub(string $service, string $model): object {
        $recorder        = new \stdClass;
        $recorder->calls = [];
        $this->mock($service, function ($mock) use ($model, $recorder): void {
            $mock->shouldReceive('create')->andReturnUsing(function (array $data) use ($recorder, $model): Model {
                $recorder->calls[] = $data;

                return (new $model)->forceFill(['id' => (string) Str::ulid(), 'branch_id' => $data['branch_id'] ?? null]);
            });
            $mock->shouldReceive('update')->andReturnUsing(function (Model $document, array $data, mixed ...$rest) use ($recorder): Model {
                $recorder->calls[] = [...$data, '_extra' => $rest];

                return $document;
            });
        });

        return $recorder;
    }

    private function ownerOfBoth(): User {
        $user = $this->limitedUser($this->branchA);
        $user->branches()->attach($this->branchB->id);

        return $user;
    }

    // ---- Pindah cabang aktif otomatis setelah simpan (I-2, keputusan 11 Desember 2026) ----------------------------------

    /**
     * Satu permintaan per kasus: `DeliveryNoteController::store` memanggil `DB::rollBack()` pada galat.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>}>
     */
    public static function storesOfDerivedDocuments(): array {
        return [
            'sales invoice'    => ['salesInvoices.store', SalesInvoiceService::class, 'sales_orders', ['sales_order' => ['id' => '@ref']]],
            'purchase invoice' => ['purchaseInvoices.store', PurchaseInvoiceService::class, 'purchase_orders', ['purchase_order' => ['id' => '@ref']]],
            'delivery note'    => ['deliveryNotes.store', DeliveryNoteService::class, 'sales_orders', ['referenceable_type' => SalesOrder::class, 'referenceable_id' => '@ref']],
            'payment entry'    => ['paymentEntries.store', PaymentEntryService::class, 'sales_invoices', ['payment_type' => 'receive', 'party_type' => 'customer', 'paymentable' => ['id' => '@ref']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withReference(array $payload, string $id): array {
        array_walk_recursive($payload, function (mixed &$value) use ($id): void {
            if ($value === '@ref') {
                $value = $id;
            }
        });

        return $payload;
    }

    // Diubah 12 Desember 2026 (pemilik produk, menggantikan perpindahan otomatis 11 Desember 2026): dokumen turunan yang disimpan
    // di cabang lain TIDAK memindahkan cabang aktif; pengguna diberi pemberitahuan dan membuka dokumen lewat konfirmasi pindah cabang.
    #[DataProvider('storesOfDerivedDocuments')]
    public function test_a_restricted_user_is_notified_without_switching_when_the_derived_document_is_saved_in_another_branch(string $route, string $service, string $table, array $payload): void {
        $this->stub($service, str_contains($route, 'purchaseInvoices') ? PurchaseInvoice::class : (str_contains($route, 'salesInvoices') ? SalesInvoice::class : (str_contains($route, 'deliveryNotes') ? DeliveryNote::class : PaymentEntry::class)));

        $response = $this->send('POST', $route, null, $this->ownerOfBoth(), $this->branchB->id, $this->withReference($payload, $this->document($table, $this->branchA)));

        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchB->id)->assertSessionHas('branchSwitched');
    }

    #[DataProvider('storesOfDerivedDocuments')]
    public function test_the_main_branch_user_on_a_normal_branch_is_notified_without_switching_when_the_derived_document_is_saved_in_another_branch(string $route, string $service, string $table, array $payload): void {
        $this->stub($service, str_contains($route, 'purchaseInvoices') ? PurchaseInvoice::class : (str_contains($route, 'salesInvoices') ? SalesInvoice::class : (str_contains($route, 'deliveryNotes') ? DeliveryNote::class : PaymentEntry::class)));

        $response = $this->send('POST', $route, null, $this->mainUser(), $this->branchB->id, $this->withReference($payload, $this->document($table, $this->branchA)));

        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchB->id)->assertSessionHas('branchSwitched');
    }

    /** Keputusan 17: PO tetap di cabang aktif; pemberitahuan hanya bila PR asal ada di cabang lain. */
    public function test_a_purchase_order_from_another_branch_request_is_noticed(): void {
        $this->app->bind(PurchaseOrderRequest::class, PermissivePurchaseOrderRequest::class);
        $recorder = $this->stub(PurchaseOrderService::class, PurchaseOrder::class);
        $user     = $this->ownerOfBoth();
        $item     = function (Branch $branch): array {
            $id = (string) Str::ulid();
            DB::table('purchase_request_items')->insert(['id' => $id, 'purchase_request_id' => $this->document('purchase_requests', $branch), 'item_variant_id' => $this->variantId, 'quantity' => 1]);

            return ['referenceable_type' => PurchaseRequestItem::class, 'referenceable_id' => $id];
        };

        $this->send('POST', 'purchaseOrders.store', null, $user, $this->branchB->id, ['items' => [$item($this->branchB)]])
            ->assertRedirect()->assertSessionMissing('branchSwitched');
        $this->send('POST', 'purchaseOrders.store', null, $user, $this->branchB->id, ['items' => [$item($this->branchA)]])
            ->assertRedirect()->assertSessionHas('branchSwitched', __('purchase/purchaseOrder.saved_from_other_branch_request', ['branch' => 'Cabang B']));
        $this->assertSame($this->branchB->id, $recorder->calls[1]['branch_id']);
    }

    public function test_nothing_is_noticed_when_the_document_is_saved_in_the_active_branch(): void {
        $this->stub(SalesInvoiceService::class, SalesInvoice::class);

        $response = $this->send('POST', 'salesInvoices.store', null, $this->ownerOfBoth(), $this->branchA->id, ['sales_order' => ['id' => $this->document('sales_orders', $this->branchA)]]);

        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchA->id)->assertSessionMissing('branchSwitched');
    }

    public function test_the_switch_notice_names_the_branch_in_the_user_language(): void {
        $this->stub(SalesInvoiceService::class, SalesInvoice::class);

        $response = $this->send('POST', 'salesInvoices.store', null, $this->ownerOfBoth(), $this->branchB->id, ['sales_order' => ['id' => $this->document('sales_orders', $this->branchA)]]);

        $response->assertSessionHas('branchSwitched', __('core/form.branchSwitched', ['branch' => 'Cabang A']));
    }

    // ---- Sales Invoice ------------------------------------------------------------------------------------------------

    public function test_sales_invoice_takes_the_branch_of_its_sales_order_not_the_session(): void {
        $recorder = $this->stub(SalesInvoiceService::class, SalesInvoice::class);
        $so       = $this->document('sales_orders', $this->branchA);

        $this->send('POST', 'salesInvoices.store', null, $this->mainUser(), $this->branchB->id, ['sales_order' => ['id' => $so]])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    public function test_sales_invoice_from_orders_of_different_branches_is_rejected_before_the_service_runs(): void {
        $recorder = $this->stub(SalesInvoiceService::class, SalesInvoice::class);
        $soA      = $this->document('sales_orders', $this->branchA);
        $soB      = $this->document('sales_orders', $this->branchB);
        $line     = (string) Str::ulid();
        DB::table('sales_order_items')->insert(['id' => $line, 'sales_order_id' => $soB, 'quantity' => 1]);

        $response = $this->send('POST', 'salesInvoices.store', null, $this->mainUser(), null, ['sales_order' => ['id' => $soA], 'items' => [['sales_order_item' => ['id' => $line]]]]);

        $response->assertStatus(422);
        $this->assertSame(__('core/form.branchConflict'), collect($response->json('errors'))->flatten()->first());
        $this->assertSame([], $recorder->calls);
    }

    public function test_a_limited_user_gets_the_same_error_for_an_unreachable_sales_order_and_a_missing_one(): void {
        $recorder = $this->stub(SalesInvoiceService::class, SalesInvoice::class);
        $user     = $this->limitedUser($this->branchA);
        $other    = $this->send('POST', 'salesInvoices.store', null, $user, $this->branchA->id, ['sales_order' => ['id' => $this->document('sales_orders', $this->branchB)]]);
        $missing  = $this->send('POST', 'salesInvoices.store', null, $user, $this->branchA->id, ['sales_order' => ['id' => (string) Str::ulid()]]);

        $other->assertStatus(422);
        $this->assertSame($missing->json('errors'), $other->json('errors'));
        $this->assertSame([], $recorder->calls);
    }

    public function test_a_limited_user_creates_a_sales_invoice_in_a_reachable_branch_other_than_the_active_one(): void {
        $recorder = $this->stub(SalesInvoiceService::class, SalesInvoice::class);
        $user     = $this->limitedUser($this->branchA);
        $user->branches()->attach($this->branchB->id);

        $this->send('POST', 'salesInvoices.store', null, $user, $this->branchB->id, ['sales_order' => ['id' => $this->document('sales_orders', $this->branchA)]])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    /**
     * Service sungguhan menurunkan cabang saat update (lihat `DerivedBranchRealServicesTest`); controller hanya membuang
     * cabang sesi dan tidak pernah meneruskan cabang atau penanda cabang di `$data`.
     */
    public function test_updating_a_sales_invoice_drops_the_session_branch_and_passes_no_branch_to_the_service(): void {
        $recorder = $this->stub(SalesInvoiceService::class, SalesInvoice::class);
        $invoice  = $this->document('sales_invoices', $this->branchA);
        $soB      = $this->document('sales_orders', $this->branchB);

        $this->send('PUT', 'salesInvoices.update', $invoice, $this->mainUser(), $this->branchA->id, ['date' => now()->toDateString(), 'sales_order' => ['id' => $soB]])->assertRedirect();

        $this->assertArrayNotHasKey('branch_id', $recorder->calls[0]);
        $this->assertArrayNotHasKey('branch', $recorder->calls[0]);
        $this->assertArrayNotHasKey('derived_branch_id', $recorder->calls[0]);
    }

    // ---- Purchase Invoice ---------------------------------------------------------------------------------------------

    public function test_purchase_invoice_takes_the_branch_of_its_purchase_order_not_the_session(): void {
        $recorder = $this->stub(PurchaseInvoiceService::class, PurchaseInvoice::class);

        $this->send('POST', 'purchaseInvoices.store', null, $this->mainUser(), $this->branchB->id, ['purchase_order' => ['id' => $this->document('purchase_orders', $this->branchA)]])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    public function test_purchase_invoice_from_a_purchase_order_and_a_receipt_of_different_branches_is_rejected(): void {
        $recorder = $this->stub(PurchaseInvoiceService::class, PurchaseInvoice::class);
        $po       = $this->document('purchase_orders', $this->branchA);
        $receipt  = $this->document('purchase_receipts', $this->branchB);
        $line     = (string) Str::ulid();
        DB::table('purchase_receipt_items')->insert(['id' => $line, 'purchase_receipt_id' => $receipt, 'item_id' => $this->variantId, 'quantity' => 1]);

        $response = $this->send('POST', 'purchaseInvoices.store', null, $this->mainUser(), null, ['purchase_order' => ['id' => $po], 'items' => [['purchase_receipt_item' => ['id' => $line]]]]);

        $response->assertStatus(422);
        $this->assertSame([], $recorder->calls);
    }

    public function test_updating_a_purchase_invoice_drops_the_session_branch_and_passes_no_branch_to_the_service(): void {
        $recorder = $this->stub(PurchaseInvoiceService::class, PurchaseInvoice::class);
        $invoice  = $this->document('purchase_invoices', $this->branchA);

        $this->send('PUT', 'purchaseInvoices.update', $invoice, $this->mainUser(), $this->branchA->id, ['date' => now()->toDateString(), 'purchase_order' => ['id' => $this->document('purchase_orders', $this->branchB)]])->assertRedirect();

        $this->assertArrayNotHasKey('branch_id', $recorder->calls[0]);
        $this->assertArrayNotHasKey('branch', $recorder->calls[0]);
        $this->assertArrayNotHasKey('derived_branch_id', $recorder->calls[0]);
    }

    // ---- Delivery Note ------------------------------------------------------------------------------------------------

    public function test_delivery_note_takes_the_branch_of_its_sales_order_not_the_session(): void {
        $recorder = $this->stub(DeliveryNoteService::class, DeliveryNote::class);
        $so       = $this->document('sales_orders', $this->branchA);

        $this->send('POST', 'deliveryNotes.store', null, $this->mainUser(), $this->branchB->id, ['referenceable_type' => SalesOrder::class, 'referenceable_id' => $so])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    public function test_delivery_note_with_a_row_of_another_branch_is_rejected_on_its_row_index(): void {
        $recorder = $this->stub(DeliveryNoteService::class, DeliveryNote::class);
        $soA      = $this->document('sales_orders', $this->branchA);
        $soB      = $this->document('sales_orders', $this->branchB);
        $line     = (string) Str::ulid();
        DB::table('sales_order_items')->insert(['id' => $line, 'sales_order_id' => $soB, 'quantity' => 1]);

        $response = $this->send('POST', 'deliveryNotes.store', null, $this->mainUser(), null, [
            'referenceable_type' => SalesOrder::class,
            'referenceable_id'   => $soA,
            'items'              => [['referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $line]],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['items.0.referenceable_id']);
        $this->assertSame([], $recorder->calls);
    }

    /**
     * Dua permintaan dalam satu tes tidak dipakai di sini: `DeliveryNoteController::store` memanggil `DB::rollBack()`
     * pada galat, yang di dalam transaksi tes membatalkan seluruh data tes.
     *
     * @return array<string, array{0: bool}>
     */
    public static function unreachableOrMissing(): array {
        return ['cabang lain' => [true], 'tidak ada' => [false]];
    }

    #[DataProvider('unreachableOrMissing')]
    public function test_a_limited_user_gets_the_same_error_for_an_unreachable_delivery_note_order_and_a_missing_one(bool $inOtherBranch): void {
        $recorder = $this->stub(DeliveryNoteService::class, DeliveryNote::class);
        $id       = $inOtherBranch ? $this->document('sales_orders', $this->branchB) : (string) Str::ulid();

        $response = $this->send('POST', 'deliveryNotes.store', null, $this->limitedUser($this->branchA), $this->branchA->id, ['referenceable_type' => SalesOrder::class, 'referenceable_id' => $id]);

        $response->assertStatus(422);
        $this->assertSame(['referenceable_id' => [__('validation.exists', ['attribute' => 'referenceable id'])]], $response->json('errors'));
        $this->assertSame([], $recorder->calls);
    }

    public function test_a_delivered_delivery_note_is_neither_updated_nor_submitted_again(): void {
        $recorder = $this->stub(DeliveryNoteService::class, DeliveryNote::class);
        $note     = $this->deliveryNote($this->branchA);
        $so       = $this->document('sales_orders', $this->branchA);
        DB::table('delivery_notes')->where('id', $note)->update(['status' => json_encode(['delivered'])]);

        foreach (['deliveryNotes.update', 'deliveryNotes.submit'] as $route) {
            $response = $this->send('PUT', $route, $note, $this->mainUser(), $this->branchA->id, ['referenceable_type' => SalesOrder::class, 'referenceable_id' => $so]);
            $response->assertStatus(422)->assertJsonValidationErrors('status');
        }
        $this->assertSame([], $recorder->calls);
    }

    public function test_updating_a_delivery_note_never_takes_the_branch_from_the_session(): void {
        $recorder = $this->stub(DeliveryNoteService::class, DeliveryNote::class);
        $note     = $this->deliveryNote($this->branchA);
        $so       = $this->document('sales_orders', $this->branchA);

        $this->send('PUT', 'deliveryNotes.update', $note, $this->mainUser(), $this->branchB->id, ['referenceable_type' => SalesOrder::class, 'referenceable_id' => $so])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    public function test_updating_a_delivery_note_whose_reference_has_no_branch_passes_no_branch_to_the_service(): void {
        $recorder = $this->stub(DeliveryNoteService::class, DeliveryNote::class);
        $note     = $this->deliveryNote($this->branchA);
        $so       = $this->document('sales_orders', null);

        $this->send('PUT', 'deliveryNotes.update', $note, $this->mainUser(), $this->branchB->id, ['referenceable_type' => SalesOrder::class, 'referenceable_id' => $so])->assertRedirect();

        // Cabang sesi (B) yang disisipkan request tidak boleh lolos: cabang tersimpan (A) dipertahankan oleh service.
        $this->assertArrayNotHasKey('branch_id', $recorder->calls[0]);
        $this->assertArrayNotHasKey('branch', $recorder->calls[0]);
    }

    // ---- Payment Entry ------------------------------------------------------------------------------------------------

    public function test_payment_entry_takes_the_branch_of_the_invoice_it_pays(): void {
        $recorder = $this->stub(PaymentEntryService::class, PaymentEntry::class);
        $invoice  = $this->document('sales_invoices', $this->branchA);

        $this->send('POST', 'paymentEntries.store', null, $this->mainUser(), null, ['payment_type' => 'receive', 'party_type' => 'customer', 'paymentable' => ['id' => $invoice]])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    public function test_payment_entry_for_invoices_of_different_branches_is_rejected_with_a_clear_message(): void {
        $recorder = $this->stub(PaymentEntryService::class, PaymentEntry::class);
        $a        = $this->document('sales_invoices', $this->branchA);
        $b        = $this->document('sales_invoices', $this->branchB);

        $response = $this->send('POST', 'paymentEntries.store', null, $this->mainUser(), null, ['payment_type' => 'receive', 'party_type' => 'customer', 'allocations' => [['id' => $a], ['id' => $b]]]);

        $response->assertStatus(422);
        $this->assertSame(__('core/form.branchConflict'), collect($response->json('errors'))->flatten()->first());
        $this->assertSame([], $recorder->calls);
    }

    public function test_a_pure_advance_payment_keeps_the_active_branch(): void {
        $recorder = $this->stub(PaymentEntryService::class, PaymentEntry::class);

        $this->send('POST', 'paymentEntries.store', null, $this->limitedUser($this->branchA), $this->branchA->id, ['payment_type' => 'receive', 'party_type' => 'customer'])->assertRedirect();

        $this->assertSame($this->branchA->id, $recorder->calls[0]['branch_id']);
    }

    public function test_updating_a_payment_entry_drops_the_session_branch_and_passes_no_branch_to_the_service(): void {
        $recorder = $this->stub(PaymentEntryService::class, PaymentEntry::class);
        $entry    = $this->document('payment_entries', $this->branchA, ['payment_type' => 'receive']);

        $this->send('PUT', 'paymentEntries.update', $entry, $this->mainUser(), $this->branchA->id, ['payment_type' => 'receive', 'party_type' => 'customer', 'paymentable' => ['id' => $this->document('sales_invoices', $this->branchB)]])->assertRedirect();

        $this->assertArrayNotHasKey('branch_id', $recorder->calls[0]);
        $this->assertArrayNotHasKey('branch', $recorder->calls[0]);
        $this->assertSame([], $recorder->calls[0]['_extra']);
    }
}

/** Isian dokumen tidak divalidasi; cabang sesi disisipkan seperti `BaseFormRequest::validated()`. */
trait PermissiveRequest {
    public function authorize(): bool {
        return true;
    }

    public function rules(): array {
        return [];
    }

    public function after(): array {
        return [];
    }

    public function withValidator($validator): void {}

    public function validated($key = null, $default = null): mixed {
        $data   = $this->all();
        $branch = session('currentBranch');
        if (\is_string($branch) && $branch !== '') {
            $data['branch']    = ['id' => $branch];
            $data['branch_id'] = $branch;
        }

        return $data;
    }
}

class PermissivePurchaseOrderRequest extends PurchaseOrderRequest {
    use PermissiveRequest;
}

class PermissiveSalesInvoiceRequest extends SalesInvoiceRequest {
    use PermissiveRequest;
}

class PermissivePurchaseInvoiceRequest extends PurchaseInvoiceRequest {
    use PermissiveRequest;
}

class PermissiveDeliveryNoteRequest extends DeliveryNoteRequest {
    use PermissiveRequest;
}

class PermissivePaymentEntryRequest extends PaymentEntryRequest {
    use PermissiveRequest;
}
