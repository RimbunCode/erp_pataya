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
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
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
        $this->warehouse = WarehouseFactory::new()->create(['branch_id' => $this->branchA->id]);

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

    private function update(User $user, ?string $currentBranch, PurchaseReceipt $receipt, array $payload) {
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
            ->putJson(route('purchaseReceipts.update', $receipt->id), $payload);
    }

    public function test_a_receipt_waiting_for_approval_is_not_updated_and_a_canceled_order_blocks_submit(): void {
        [$po, $line] = $this->orderIn($this->branchA);
        $user        = $this->mainUser();
        $this->store($user, $this->branchA->id, $this->payload($po, [$line]))->assertRedirect();
        $receipt = PurchaseReceipt::withoutGlobalScopes()->firstOrFail();

        DB::table('purchase_receipts')->where('id', $receipt->id)->update(['status' => json_encode([FormStatus::NEED_APPROVAL->value])]);
        $this->update($user, $this->branchA->id, $receipt, $this->payload($po, [$line]))
            ->assertStatus(422)->assertJsonValidationErrors('status');

        DB::table('purchase_receipts')->where('id', $receipt->id)->update(['status' => json_encode([FormStatus::DRAFT->value])]);
        DB::table('purchase_orders')->where('id', $po->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $permissions = [PurchaseReceipt::class => [0 => [['model' => PurchaseReceipt::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'submit' => true]]]]];
        $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->putJson(route('purchaseReceipts.submit', $receipt->id))
            ->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_the_receipt_takes_the_branch_of_its_purchase_order(): void {
        [$po, $line] = $this->orderIn($this->branchA);

        $this->store($this->mainUser(), null, $this->payload($po, [$line]))->assertRedirect();

        $this->assertSame($this->branchA->id, PurchaseReceipt::withoutGlobalScopes()->sole()->branch_id);
    }

    public function test_a_limited_user_gets_the_branch_of_the_purchase_order_even_when_the_session_says_otherwise(): void {
        // Pengguna memiliki dua cabang dan sesinya di B, PO-nya di A: boleh (cabang A dapat dijangkau), dokumen ikut A.
        $user = $this->limitedUser($this->branchA);
        $user->branches()->attach($this->branchB->id);
        [$po, $line] = $this->orderIn($this->branchA);

        $this->store($user, $this->branchB->id, $this->payload($po, [$line]))->assertRedirect();
        $this->assertSame($this->branchA->id, PurchaseReceipt::withoutGlobalScopes()->sole()->branch_id);
    }

    public function test_the_receipt_branch_is_the_journal_branch(): void {
        [$po, $line] = $this->orderIn($this->branchA);

        $this->store($this->mainUser(), $this->branchB->id, $this->payload($po, [$line]))->assertRedirect();

        $receipt = PurchaseReceipt::withoutGlobalScopes()->sole();
        $this->assertSame($this->branchA->id, app(SourceBranchRegistry::class)->branchIdFor($receipt, now()));
    }

    public function test_the_error_for_a_purchase_order_of_another_branch_equals_the_error_for_a_missing_one(): void {
        [$other, $otherLine] = $this->orderIn($this->branchB);
        [$own, $ownLine]     = $this->orderIn($this->branchA);
        $user                = $this->limitedUser($this->branchA);

        $inaccessible = $this->store($user, $this->branchA->id, $this->payload($other, [$ownLine]));
        $missing      = $this->store($user, $this->branchA->id, [...$this->payload($own, [$ownLine]), 'purchase_order' => ['id' => (string) Str::ulid()]]);

        $inaccessible->assertStatus(422);
        $missing->assertStatus(422);
        $this->assertSame($missing->json('errors'), $inaccessible->json('errors'));
    }

    public function test_a_row_of_another_branch_is_rejected_on_its_own_row_index(): void {
        [$own, $ownLine] = $this->orderIn($this->branchA);
        [, $otherLine]   = $this->orderIn($this->branchB);
        $user            = $this->limitedUser($this->branchA);

        $response = $this->store($user, $this->branchA->id, $this->payload($own, [$ownLine, $otherLine]));

        $response->assertStatus(422)->assertJsonValidationErrors(['items.1.purchase_order_item_id']);
    }

    public function test_saving_a_draft_again_keeps_the_branch_of_the_purchase_order(): void {
        [$po, $line] = $this->orderIn($this->branchA);
        $user        = $this->mainUser();
        $this->store($user, null, $this->payload($po, [$line]))->assertRedirect();
        $receipt = PurchaseReceipt::withoutGlobalScopes()->sole();

        // Sesi pengguna sekarang di cabang B: menyimpan ulang draft tidak boleh memindahkan dokumen ke cabang sesi.
        $this->update($user, $this->branchB->id, $receipt, $this->payload($po, [$line]))->assertRedirect();

        $this->assertSame($this->branchA->id, $receipt->fresh()->branch_id);
    }

    public function test_changing_the_reference_of_a_draft_derives_the_branch_again(): void {
        [$poA, $lineA] = $this->orderIn($this->branchA);
        [$poB, $lineB] = $this->orderIn($this->branchB);
        $user          = $this->mainUser();
        $this->store($user, null, $this->payload($poA, [$lineA]))->assertRedirect();
        $receipt = PurchaseReceipt::withoutGlobalScopes()->sole();

        $this->update($user, null, $receipt, $this->payload($poB, [$lineB]))->assertRedirect();

        $this->assertSame($this->branchB->id, $receipt->fresh()->branch_id);
    }

    public function test_a_limited_user_cannot_point_a_draft_at_a_purchase_order_of_another_branch(): void {
        [$poA, $lineA] = $this->orderIn($this->branchA);
        [$poB, $lineB] = $this->orderIn($this->branchB);
        $user          = $this->limitedUser($this->branchA);
        $this->store($user, $this->branchA->id, $this->payload($poA, [$lineA]))->assertRedirect();
        $receipt = PurchaseReceipt::withoutGlobalScopes()->sole();

        $this->update($user, $this->branchA->id, $receipt, $this->payload($poB, [$lineB]))->assertStatus(422)->assertJsonValidationErrors('purchase_order.id');

        $this->assertSame($this->branchA->id, $receipt->fresh()->branch_id);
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

    // ---- Pemberitahuan tanpa pindah cabang (diubah 12 Desember 2026, pemilik produk; sebelumnya pindah otomatis, I-2) dan cabang nonaktif (M-4) --------------------------------------------------

    public function test_a_restricted_user_is_notified_without_switching_when_the_receipt_is_saved_in_another_branch(): void {
        $user = $this->limitedUser($this->branchA);
        $user->branches()->attach($this->branchB->id);
        [$po, $line] = $this->orderIn($this->branchA);

        $response = $this->store($user, $this->branchB->id, $this->payload($po, [$line]));

        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchB->id);
        $response->assertSessionHas('branchSwitched', __('core/form.branchSwitched', ['branch' => 'Cabang A']));
    }

    public function test_the_main_branch_user_on_a_normal_branch_is_notified_without_switching_when_the_receipt_is_saved_in_another_branch(): void {
        [$po, $line] = $this->orderIn($this->branchA);

        $response = $this->store($this->mainUser(), $this->branchB->id, $this->payload($po, [$line]));

        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchB->id);
        $response->assertSessionHas('branchSwitched');
    }

    public function test_no_switch_and_no_notice_when_the_receipt_is_saved_in_the_active_branch(): void {
        [$po, $line] = $this->orderIn($this->branchA);

        $response = $this->store($this->limitedUser($this->branchA), $this->branchA->id, $this->payload($po, [$line]));

        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchA->id)->assertSessionMissing('branchSwitched');
    }

    public function test_updating_a_draft_into_another_reachable_branch_keeps_the_active_branch(): void {
        [$poA, $lineA] = $this->orderIn($this->branchA);
        [$poB, $lineB] = $this->orderIn($this->branchB);
        $user          = $this->limitedUser($this->branchA);
        $user->branches()->attach($this->branchB->id);
        $this->store($user, $this->branchA->id, $this->payload($poA, [$lineA]))->assertRedirect();
        $receipt = PurchaseReceipt::withoutGlobalScopes()->sole();

        $response = $this->update($user, $this->branchA->id, $receipt, $this->payload($poB, [$lineB]));

        // Aturan cabang 12 Desember 2026: disimpan di cabang lain tidak memindahkan cabang aktif; hanya pemberitahuan.
        $response->assertRedirect()->assertSessionHas('currentBranch', $this->branchA->id)->assertSessionHas('branchSwitched');
        $this->assertSame($this->branchB->id, $receipt->fresh()->branch_id);
    }

    public function test_a_disabled_reference_branch_is_rejected_for_every_user_with_a_clear_message(): void {
        $this->warehouse->forceFill(['branch_id' => $this->branchB->id])->save();
        [$po, $line] = $this->orderIn($this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();
        $owner = $this->limitedUser($this->branchB);
        $owner->branches()->attach($this->branchA->id);

        foreach ([$this->mainUser(), $owner] as $user) {
            $response = $this->store($user, null, $this->payload($po, [$line]));

            $response->assertStatus(422);
            $this->assertSame(__('core/form.branchDisabled'), collect($response->json('errors'))->flatten()->first());
        }
        $this->assertSame(0, PurchaseReceipt::withoutGlobalScopes()->count());
    }

    public function test_a_disabled_branch_the_user_does_not_own_gives_the_uniform_error(): void {
        $this->warehouse->forceFill(['branch_id' => $this->branchB->id])->save();
        [$po, $line] = $this->orderIn($this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();

        $response = $this->store($this->limitedUser($this->branchB), $this->branchB->id, $this->payload($po, [$line]));

        $response->assertStatus(422)->assertJsonValidationErrors('purchase_order.id');
        $this->assertNotSame(__('core/form.branchDisabled'), collect($response->json('errors'))->flatten()->first());
    }

    // ---- Update draft tanpa referensi bercabang (M-7) ------------------------------------------------------------------

    public function test_saving_a_draft_whose_purchase_order_has_no_branch_keeps_the_stored_branch_whatever_the_session_says(): void {
        [$poA, $lineA]       = $this->orderIn($this->branchA);
        [$poNone, $lineNone] = $this->orderIn(null);
        $user                = $this->mainUser();
        $this->store($user, null, $this->payload($poA, [$lineA]))->assertRedirect();
        $receipt = PurchaseReceipt::withoutGlobalScopes()->sole();

        $this->update($user, $this->branchB->id, $receipt, $this->payload($poNone, [$lineNone]))->assertRedirect();

        $this->assertSame($this->branchA->id, $receipt->fresh()->branch_id);
    }
}
