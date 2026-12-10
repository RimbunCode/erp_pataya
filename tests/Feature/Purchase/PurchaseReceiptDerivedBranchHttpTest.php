<?php

namespace Tests\Feature\Purchase;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Purchase\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Jalur POST langsung Purchase Receipt (keputusan pemilik produk 11 Desember 2026): cabang dokumen disalin dari PO
 * (dan dokumen referensi lain), bukan dari cabang sesi pengguna; rujukan lintas cabang atau di luar akses ditolak 422
 * sebelum apa pun ditulis.
 */
class PurchaseReceiptDerivedBranchHttpTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private Supplier $supplier;
    private Warehouse $warehouse;
    private ItemVariant $variant;
    private ItemUnit $itemUnit;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, Supplier::class, PurchaseOrder::class, PurchaseReceipt::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        CountryFactory::new()->create(['code' => 'IDN']);

        $this->branchA   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB   = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->supplier  = SupplierFactory::new()->create();
        $this->warehouse = WarehouseFactory::new()->create();

        $item           = ItemFactory::new()->create();
        $this->variant  = ItemVariantFactory::new()->create(['item_id' => $item->id]);
        $unit           = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $this->itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
    }

    /** @return array{0: PurchaseOrder, 1: PurchaseOrderItem} */
    private function orderIn(?Branch $branch): array {
        $po = BaseModel::withoutEvents(fn () => PurchaseOrderFactory::new()->create([
            'supplier_id' => $this->supplier->id,
            'status'      => [FormStatus::SUBMITTED],
            'branch_id'   => $branch?->id,
        ]));
        $line = PurchaseOrderItem::create([
            'purchase_order_id'   => $po->id,
            'item_id'             => $this->variant->id,
            'quantity'            => 10,
            'received_quantity'   => 0,
            'rate'                => 1000,
            'target_warehouse_id' => $this->warehouse->id,
        ]);

        return [$po, $line];
    }

    private function mainUser(): User {
        $main = Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true]);
        $user = User::factory()->create();
        $user->branches()->attach($main->id);

        return $user;
    }

    private function limitedUser(Branch $branch): User {
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);
        $user->forceFill(['default_branch_id' => $branch->id])->save();

        return $user;
    }

    /**
     * @param  list<PurchaseOrderItem>  $lines
     * @return array<string, mixed>
     */
    private function payload(PurchaseOrder $po, array $lines): array {
        return [
            'date'           => now()->toDateString(),
            'purchase_order' => ['id' => $po->id],
            'supplier'       => ['id' => $this->supplier->id],
            'items'          => array_map(fn (PurchaseOrderItem $line): array => [
                'id'                     => (string) Str::ulid(),
                'purchase_order_item_id' => $line->id,
                'quantity'               => 2,
                'unit'                   => ['id' => $this->itemUnit->id],
                'target_warehouse'       => ['id' => $this->warehouse->id],
            ], $lines),
        ];
    }

    private function store(User $user, ?string $currentBranch, array $payload) {
        $permissions = [PurchaseReceipt::class => [0 => [['model' => PurchaseReceipt::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true]]]]];
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this->withCredentials()
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user)
            ->postJson(route('purchaseReceipts.store'), $payload);
    }

    public function test_the_receipt_takes_the_branch_of_its_purchase_order(): void {
        [$po, $line] = $this->orderIn($this->branchA);

        $this->store($this->mainUser(), null, $this->payload($po, [$line]))->assertRedirect();

        $this->assertSame($this->branchA->id, PurchaseReceipt::withoutGlobalScopes()->sole()->branch_id);
    }

    public function test_a_limited_user_gets_the_branch_of_the_purchase_order_even_when_the_session_says_otherwise(): void {
        // Pengguna memiliki dua cabang dan sesinya di B, tetapi PO-nya di A: dokumen mengikuti PO.
        $user = $this->limitedUser($this->branchA);
        $user->branches()->attach($this->branchB->id);
        [$po, $line] = $this->orderIn($this->branchA);

        $this->store($user, $this->branchB->id, $this->payload($po, [$line]))->assertStatus(422)->assertJsonValidationErrors('purchase_order.id');
        $this->assertSame(0, PurchaseReceipt::withoutGlobalScopes()->count());

        $this->store($user, $this->branchA->id, $this->payload($po, [$line]))->assertRedirect();
        $this->assertSame($this->branchA->id, PurchaseReceipt::withoutGlobalScopes()->sole()->branch_id);
    }

    public function test_a_limited_user_cannot_create_from_a_purchase_order_of_another_branch(): void {
        [$po, $line] = $this->orderIn($this->branchB);

        $response = $this->store($this->limitedUser($this->branchA), $this->branchA->id, $this->payload($po, [$line]));

        $response->assertStatus(422)->assertJsonValidationErrors('purchase_order.id');
        $this->assertSame(0, PurchaseReceipt::withoutGlobalScopes()->count());
    }

    public function test_lines_from_purchase_orders_of_different_branches_are_rejected(): void {
        [$poA, $lineA] = $this->orderIn($this->branchA);
        [, $lineB]     = $this->orderIn($this->branchB);

        $response = $this->store($this->mainUser(), null, $this->payload($poA, [$lineA, $lineB]));

        $response->assertStatus(422);
        $this->assertSame(__('core/form.branchConflict'), collect($response->json('errors'))->flatten()->first());
        $this->assertSame(0, PurchaseReceipt::withoutGlobalScopes()->count());
    }

    public function test_a_purchase_order_without_a_branch_keeps_the_session_branch_for_an_unrestricted_user(): void {
        [$po, $line] = $this->orderIn(null);

        $this->store($this->mainUser(), null, $this->payload($po, [$line]))->assertRedirect();

        // Tanpa cabang referensi: perilaku lama (cabang sesi), bukan cabang PO.
        $this->assertNotContains(PurchaseReceipt::withoutGlobalScopes()->sole()->branch_id, [$this->branchA->id, $this->branchB->id]);
    }

    public function test_a_limited_user_cannot_create_from_a_purchase_order_without_a_branch(): void {
        [$po, $line] = $this->orderIn(null);

        $this->store($this->limitedUser($this->branchA), $this->branchA->id, $this->payload($po, [$line]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('purchase_order.id');
        $this->assertSame(0, PurchaseReceipt::withoutGlobalScopes()->count());
    }
}
