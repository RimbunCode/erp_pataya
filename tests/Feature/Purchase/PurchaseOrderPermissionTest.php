<?php

namespace Tests\Feature\Purchase;

use App\Enums\FormStatus;
use App\Models\Core\FormatingSeries;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use App\Services\Purchase\PurchaseOrderService;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Purchase\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\AffiliatesWithMainBranch;
use Tests\TestCase;

class PurchaseOrderPermissionTest extends TestCase {
    use AffiliatesWithMainBranch, RefreshDatabase;

    private User $user;

    /** @var array<string, mixed> */
    private array $sessionData;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // initPermissions() menambah kolom runtime (status, code, dst) yang di
        // produksi dibuat oleh PermissionSeeder, bukan migration.
        foreach ([User::class, FormatingSeries::class, Supplier::class, PurchaseOrder::class] as $model) {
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
        $this->affiliateWithMainBranch($this->user);

        $this->sessionData = [
            'permissions' => [
                PurchaseOrder::class => [
                    0 => [
                        [
                            'model'        => PurchaseOrder::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => [
                                'select' => true,
                                'read'   => true,
                                'write'  => true,
                                'create' => true,
                                'delete' => true,
                                'submit' => true,
                                'cancel' => true,
                                'amend'  => true,
                                'print'  => true,
                                'import' => true,
                                'export' => true,
                                'share'  => true,
                            ],
                        ],
                    ],
                ],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    private function mockService(): Mockery\MockInterface {
        $mock = Mockery::mock(PurchaseOrderService::class);
        $this->app->instance(PurchaseOrderService::class, $mock);

        return $mock;
    }

    private function authenticatedRequest(): static {
        return $this
            ->withSession($this->sessionData)
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    public function test_mark_done_is_not_blocked_by_permission_gate(): void {
        $purchaseOrder = PurchaseOrderFactory::new()->create();

        $mock = $this->mockService();
        $mock->shouldReceive('markDone')
            ->once()
            ->withArgs(fn ($arg) => $arg->id === $purchaseOrder->id)
            ->andReturn([]);

        $response = $this->authenticatedRequest()
            ->post(route('purchaseOrders.markDone', $purchaseOrder));

        $response->assertStatus(302);
    }

    public function test_sync_items_is_not_blocked_by_permission_gate(): void {
        $purchaseOrder = PurchaseOrderFactory::new()->create(['status' => [FormStatus::TO_BILL]]);

        $mock = $this->mockService();
        $mock->shouldReceive('syncItems')
            ->once()
            ->withArgs(fn ($arg) => $arg->id === $purchaseOrder->id)
            ->andReturn([]);

        $response = $this->authenticatedRequest()
            ->post(route('purchaseOrders.syncItems', $purchaseOrder));

        $response->assertStatus(302);
    }

    public function test_a_final_purchase_order_is_not_submitted_again(): void {
        $purchaseOrder = PurchaseOrderFactory::new()->create(['status' => [FormStatus::TO_RECEIVE]]);
        $this->mockService()->shouldNotReceive('submit');

        $this->authenticatedRequest()
            ->put(route('purchaseOrders.submit', $purchaseOrder))
            ->assertSessionHasErrors('status');
    }

    public function test_a_purchase_order_with_over_receipt_or_over_billing_cannot_be_canceled(): void {
        foreach ([FormStatus::OVER_RECEIVED, FormStatus::OVER_BILLED] as $status) {
            $this->assertFalse((new PurchaseOrder)->forceFill(['status' => [$status]])->canCancel(), $status->value);
        }
    }

    public function test_submit_after_amend_preserves_revision_code(): void {
        $country       = CountryFactory::new()->create();
        $supplier      = SupplierFactory::new()->create(['country_id' => $country->code]);
        $purchaseOrder = PurchaseOrderFactory::new()->create(['status' => [FormStatus::CANCELED], 'supplier_id' => $supplier->id]);

        $this->authenticatedRequest()
            ->put(route('purchaseOrders.amend', $purchaseOrder));

        $amended          = PurchaseOrder::where('amended_from_id', $purchaseOrder->id)->firstOrFail();
        $codeBeforeSubmit = $amended->code;
        $this->assertStringEndsWith('-1', $codeBeforeSubmit);

        $response = $this->authenticatedRequest()
            ->put(route('purchaseOrders.submit', $amended));

        $amended->refresh();

        $response->assertStatus(302);
        $this->assertSame($codeBeforeSubmit, $amended->code);
        $this->assertNotContains(FormStatus::DRAFT, $amended->status);
    }

    /**
     * Regresi: amend() memanggil push() pada replika yang relasinya ikut tersalin, sehingga
     * seluruh graf relasi dokumen asli (user, item, approval instance, role, permission, ...)
     * ikut di-save ulang dan memicu hook reindex command-search berantai (menggantung berjam-jam
     * pada dokumen yang sudah punya approval). Hanya dokumen baru dan item barunya yang boleh di-save.
     */
    public function test_amend_only_saves_new_document_and_its_items(): void {
        $this->actingAs($this->user);
        $country       = CountryFactory::new()->create();
        $supplier      = SupplierFactory::new()->create(['country_id' => $country->code]);
        $purchaseOrder = PurchaseOrderFactory::new()->create(['status' => [FormStatus::CANCELED], 'supplier_id' => $supplier->id]);

        $saved = [];
        Event::listen('eloquent.saved: *', function ($name, $data) use (&$saved) {
            $saved[] = class_basename($data[0]);
        });

        $purchaseOrder->amend();

        $unexpected = array_diff(array_unique($saved), ['PurchaseOrder', 'PurchaseOrderItem', 'Command', 'Log']);
        $this->assertSame([], array_values($unexpected), 'Model relasi yang ikut di-save ulang: ' . implode(', ', $unexpected));
    }

    public function test_mark_done_still_blocked_when_permission_missing(): void {
        $purchaseOrder = PurchaseOrderFactory::new()->create();

        $sessionWithoutWrite                                                                    = $this->sessionData;
        $sessionWithoutWrite['permissions'][PurchaseOrder::class][0][0]['permissions']['write'] = false;

        $response = $this
            ->withSession($sessionWithoutWrite)
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('purchaseOrders.markDone', $purchaseOrder));

        $response->assertForbidden();
    }

    public function test_reopen_is_blocked_when_permission_missing(): void {
        $purchaseOrder = PurchaseOrderFactory::new()->create();

        $sessionWithoutWrite                                                                    = $this->sessionData;
        $sessionWithoutWrite['permissions'][PurchaseOrder::class][0][0]['permissions']['write'] = false;

        $response = $this
            ->withSession($sessionWithoutWrite)
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('purchaseOrders.reopen', $purchaseOrder));

        $response->assertForbidden();
    }

    public function test_amend_remaps_split_item_parent_reference(): void {
        $this->actingAs($this->user);

        $country       = CountryFactory::new()->create();
        $supplier      = SupplierFactory::new()->create(['country_id' => $country->code]);
        $purchaseOrder = PurchaseOrderFactory::new()->create(['status' => [FormStatus::CANCELED], 'supplier_id' => $supplier->id]);
        $itemVariant   = ItemVariantFactory::new()->create();

        $parentItem = $purchaseOrder->items()->create([
            'item_id'  => $itemVariant->id,
            'quantity' => 10,
            'rate'     => 1000,
        ]);
        $childItem = $purchaseOrder->items()->create([
            'item_id'        => $itemVariant->id,
            'quantity'       => 5,
            'rate'           => 1000,
            'parent_item_id' => $parentItem->id,
        ]);
        $plainItem = $purchaseOrder->items()->create([
            'item_id'  => $itemVariant->id,
            'quantity' => 3,
            'rate'     => 1000,
        ]);

        $amended = $purchaseOrder->amend();

        $newParentItem = $amended->items()->where('quantity', 10)->firstOrFail();
        $newChildItem  = $amended->items()->where('quantity', 5)->firstOrFail();
        $newPlainItem  = $amended->items()->where('quantity', 3)->firstOrFail();

        $this->assertSame($newParentItem->id, $newChildItem->parent_item_id);
        $this->assertNotSame($parentItem->id, $newChildItem->parent_item_id);
        $this->assertNull($newPlainItem->parent_item_id);
    }

    public function test_reopen_of_a_not_completed_order_is_rejected(): void {
        $order = PurchaseOrderFactory::new()->create();

        $this->authenticatedRequest()
            ->postJson(route('purchaseOrders.reopen', $order))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_sync_items_of_a_canceled_order_is_rejected(): void {
        $order = PurchaseOrderFactory::new()->create(['status' => [FormStatus::CANCELED]]);

        $this->authenticatedRequest()
            ->postJson(route('purchaseOrders.syncItems', $order))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }
}
