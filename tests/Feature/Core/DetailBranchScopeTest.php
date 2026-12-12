<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\DeliveryNote;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\DeliveryNoteFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pembatasan rincian dan aksi dokumen per cabang di luar finance (SEC-10, keputusan pemilik produk 12 Desember 2026).
 * Penjaga rincian di `Controller` (`BranchAccess::assertDocumentAccessible`) memakai aturan listing: pengguna bukan
 * cabang utama hanya membuka dokumen dari cabang aktifnya yang milik sendiri dan tidak nonaktif, selebihnya 404;
 * pengguna cabang utama tidak dibatasi; model tanpa `HasBranch` (data induk) tidak dibatasi.
 */
class DetailBranchScopeTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private Branch $mainBranch;
    private User $limited;

    /** @var array<string, mixed> */
    private array $permissions;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware(LanguageMiddleware::class);

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, Customer::class, Supplier::class, SalesOrder::class, PurchaseOrder::class, DeliveryNote::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach($this->branchA->id);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();

        $actions           = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true, 'submit' => true, 'cancel' => true, 'amend' => true, 'print' => true, 'export' => true, 'share' => true];
        $this->permissions = [];
        foreach ([SalesOrder::class, PurchaseOrder::class, DeliveryNote::class] as $model) {
            $this->permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }
        BranchScopeCache::forget();
    }

    /**
     * @return array<string, array{0: class-string<Model>, 1: string}>
     */
    public static function documentModels(): array {
        return [
            'sales order'    => [SalesOrder::class, 'salesOrders.email.preview'],
            'purchase order' => [PurchaseOrder::class, 'purchaseOrders.email.preview'],
            'delivery note'  => [DeliveryNote::class, 'deliveryNotes.email.preview'],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function makeIn(string $model, ?Branch $branch): Model {
        $attributes = ['branch_id' => $branch?->id];

        return match ($model) {
            SalesOrder::class    => SalesOrderFactory::new()->create($attributes),
            PurchaseOrder::class => PurchaseOrderFactory::new()->create($attributes),
            DeliveryNote::class  => DeliveryNoteFactory::new()->create($attributes),
        };
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_own_branch_document_opens_and_other_branch_is_not_found(string $model, string $route): void {
        $own   = $this->makeIn($model, $this->branchA);
        $other = $this->makeIn($model, $this->branchB);

        $this->httpAs()->getJson(route($route, $own))->assertOk();
        $this->httpAs()->getJson(route($route, $other))->assertNotFound();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_main_branch_user_opens_any_branch(string $model, string $route): void {
        $other = $this->makeIn($model, $this->branchB);
        $main  = User::factory()->create();
        $main->branches()->attach($this->mainBranch->id);

        $this->httpAs($this->mainBranch->id, $main)->getJson(route($route, $other))->assertOk();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_user_without_any_branch_is_not_found(string $model, string $route): void {
        $doc = $this->makeIn($model, $this->branchA);

        $this->httpAs($this->branchA->id, User::factory()->create())->getJson(route($route, $doc))->assertNotFound();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_disabled_own_branch_is_not_found(string $model, string $route): void {
        $doc = $this->makeIn($model, $this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();

        $this->httpAs()->getJson(route($route, $doc))->assertNotFound();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_document_without_branch_is_not_found_for_limited_user(string $model, string $route): void {
        $doc = $this->makeIn($model, null);

        $this->httpAs()->getJson(route($route, $doc))->assertNotFound();
    }

    public function test_master_data_without_branch_column_is_not_restricted(): void {
        $customer = Customer::query()->create(['name' => 'Pelanggan Bersama', 'is_disabled' => false]);
        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => null]);
        Auth::login(User::factory()->create());

        $this->assertNotNull(Customer::query()->find($customer->id));
    }

    public function test_actions_on_other_branch_document_answer_not_found_and_change_nothing(): void {
        $other = $this->makeIn(SalesOrder::class, $this->branchB);

        foreach ([
            ['get', 'salesOrders.show'],
            ['get', 'salesOrders.print'],
            ['put', 'salesOrders.submit'],
            ['put', 'salesOrders.cancel'],
            ['put', 'salesOrders.amend'],
            ['put', 'salesOrders.update'],
            ['delete', 'salesOrders.destroy'],
            ['post', 'salesOrders.addComment'],
            ['post', 'salesOrders.markDone'],
        ] as [$verb, $route]) {
            $this->httpAs()->{$verb . 'Json'}(route($route, $other))->assertNotFound();
        }

        $this->httpAs()->deleteJson(route('salesOrders.destroyMany'), ['ids' => [$other->id]])->assertNotFound();
        $this->assertDatabaseHas('sales_orders', ['id' => $other->id, 'deleted_at' => null]);
    }

    public function test_stale_session_branch_is_resolved_before_route_binding(): void {
        $own   = $this->makeIn(SalesOrder::class, $this->branchA);
        $other = $this->makeIn(SalesOrder::class, $this->branchB);

        // Sesi masih menyimpan cabang lama yang bukan milik pengguna: middleware memilih cabang sahnya sebelum binding.
        $this->httpAs($this->branchB->id)->getJson(route('salesOrders.email.preview', $own))->assertOk();
        $this->httpAs($this->branchB->id)->getJson(route('salesOrders.email.preview', $other))->assertNotFound();
    }

    private function httpAs(?string $currentBranch = null, ?User $user = null): static {
        BranchScopeCache::forget();

        return $this
            ->withSession(['permissions' => $this->permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch ?? $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($user ?? $this->limited);
    }
}
