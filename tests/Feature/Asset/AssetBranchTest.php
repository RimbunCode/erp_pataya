<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetMovementPurpose;
use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Http\Requests\Asset\AssetMovementRequest;
use App\Http\Requests\Asset\AssetRequest;
use App\Http\Requests\Asset\CompleteAssetDataRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Asset\AssetService as AssetServiceDocument;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\Branch;
use App\Models\Core\PrintTemplate;
use App\Models\Model;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Asset\AssetMovementService;
use App\Services\Asset\AssetService;
use App\Services\Asset\AssetServiceService;
use App\Services\Asset\MovedAssetNames;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** Cabang aset = cabang lokasi asetnya (keputusan pemilik produk 29 Desember 2026). */
class AssetBranchTest extends TestCase {
    use RefreshDatabase;

    private Branch $own;
    private Branch $other;
    private AssetLocation $here;
    private AssetLocation $there;
    private User $user;

    protected function setUp(): void {
        parent::setUp();
        Asset::getColumns(1);
        Asset::initPermissions();
        SalesOrder::initPermissions();
        $this->own   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->other = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->here  = AssetLocation::factory()->create(['branch_id' => $this->own->id]);
        $this->there = AssetLocation::factory()->create(['branch_id' => $this->other->id]);
        $this->user  = User::factory()->create();
        $this->user->branches()->attach($this->own->id);
        $this->user->forceFill(['default_branch_id' => $this->own->id])->save();
        BranchScopeCache::forget();
    }

    private function asLimitedUser(): void {
        $this->actingAs($this->user);
        session(['currentBranch' => $this->own->id]);
    }

    private function asset(?AssetLocation $location): Asset {
        return Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => $location?->id]);
    }

    private function branchOf(Asset $asset): ?string {
        return DB::table('assets')->where('id', $asset->id)->value('branch_id');
    }

    public function test_branch_follows_the_location_on_create_move_split_and_location_change(): void {
        $asset = $this->asset($this->here);
        $this->assertSame($this->own->id, $this->branchOf($asset));
        $this->assertNull($this->branchOf($this->asset(null)));

        $asset->update(['asset_location_id' => $this->there->id]);
        $this->assertSame($this->other->id, $this->branchOf($asset));
        $asset->update(['asset_location_id' => null]);
        $this->assertNull($this->branchOf($asset));

        $asset->update(['asset_location_id' => $this->here->id, 'asset_quantity' => 2, 'allow_bulk_quantity' => true]);
        $parts = app(AssetService::class)->split($asset, [
            ['asset_category_id' => $asset->asset_category_id, 'asset_location_id' => $this->here->id, 'quantity' => 1],
            ['asset_category_id' => $asset->asset_category_id, 'asset_location_id' => $this->there->id, 'quantity' => 1],
        ]);
        $this->assertSame([$this->own->id, $this->other->id], $parts->map(fn (Asset $part) => $this->branchOf($part))->all());

        $this->there->update(['branch_id' => $this->own->id]);
        $this->assertSame($this->own->id, $this->branchOf($parts[1]));
    }

    public function test_migration_backfills_old_rows_and_is_idempotent(): void {
        $asset = $this->asset($this->here);
        $none  = $this->asset(null);
        DB::table('assets')->where('id', $asset->id)->update(['deleted_at' => now()]);
        DB::table('assets')->update(['branch_id' => null]);

        $migration = require database_path('migrations/2026_12_29_100003_fill_branch_on_assets.php');
        $migration->up();
        $migration->up();

        $this->assertSame($this->own->id, $this->branchOf($asset));
        $this->assertNull($this->branchOf($none));
    }

    public function test_a_branch_user_sees_only_assets_of_the_active_branch(): void {
        $mine    = $this->asset($this->here);
        $foreign = $this->asset($this->there);
        $this->asset(null);
        $this->asLimitedUser();

        $this->assertSame([$mine->id], Asset::pluck('id')->all());
        BranchAccess::assertDocumentsAccessible($this->user, Asset::class, [$mine->id]);
        $this->expectException(NotFoundHttpException::class);
        BranchAccess::assertDocumentsAccessible($this->user, Asset::class, [$foreign->id]);
    }

    public function test_movement_cannot_pick_a_foreign_asset_but_still_shows_one_that_moved_away(): void {
        $mine    = $this->asset($this->here);
        $foreign = $this->asset($this->there);
        $this->asLimitedUser();
        $rule = ['items.*.asset.id' => (new AssetMovementRequest)->rules()['items.*.asset.id']];
        $this->assertTrue(Validator::make(['items' => [['asset' => ['id' => $mine->id]]]], $rule)->passes());
        $this->assertTrue(Validator::make(['items' => [['asset' => ['id' => $foreign->id]]]], $rule)->fails());

        $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::TRANSFER, 'branch_id' => $this->own->id]);
        $item     = AssetMovementItem::create(['asset_movement_id' => $movement->id, 'asset_id' => $mine->id, 'source_location_id' => $this->here->id, 'target_location_id' => $this->there->id, 'quantity' => 1]);
        app(AssetMovementService::class)->onApproved($movement);

        $this->assertSame($this->other->id, $this->branchOf($mine));
        $this->assertNull(Asset::find($mine->id));
        $movement->loadRelations(['items.asset']);
        $this->assertSame($mine->code, $movement->items->firstWhere('id', $item->id)->asset?->code);

        app(AssetMovementService::class)->cancel($movement->fresh());
        $this->assertSame($this->own->id, $this->branchOf($mine));
    }

    public function test_a_category_used_by_another_branch_still_counts_as_used(): void {
        $foreign = $this->asset($this->there);
        $this->asLimitedUser();

        $this->assertFalse(AssetCategory::findOrFail($foreign->asset_category_id)->can_delete);
    }

    public function test_detail_of_another_branch_asset_asks_to_switch_or_is_404(): void {
        $this->withoutMiddleware([EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $second = Branch::create(['name' => 'Cabang C', 'code' => 'CC']);
        $this->user->branches()->attach($second->id);
        BranchScopeCache::forget();
        $reachable   = $this->asset(AssetLocation::factory()->create(['branch_id' => $second->id]));
        $permissions = [Asset::class => [0 => [['model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $open        = function (Asset $asset) use ($permissions) {
            foreach (Route::getRoutes() as $route) {
                $route->flushController();
            }

            return $this->actingAs($this->user)->withSession(['currentBranch' => $this->own->id, 'permissions' => $permissions])->json('GET', route('assets.show', $asset));
        };

        $open($reachable)->assertConflict()->assertJsonPath('documentBranch.id', $second->id);
        $open($this->asset($this->there))->assertNotFound();
        $open($this->asset(null))->assertNotFound();
    }

    public function test_an_asset_without_location_takes_the_branch_of_its_purchase_document(): void {
        $receipt = $this->purchaseReceipt($this->own);
        $asset   = Asset::factory()->create(['asset_location_id' => null, 'purchase_receipt_id' => $receipt]);
        $this->assertSame($this->own->id, $this->branchOf($asset));
        $this->assertSame($this->own->id, AssetMaintenance::factory()->create(['asset_id' => $asset->id])->branch_id);

        $asset->update(['asset_location_id' => $this->there->id]);
        $this->assertSame($this->other->id, $this->branchOf($asset));
        $this->assertSame($this->other->id, DB::table('asset_maintenances')->value('branch_id'));

        $asset->update(['asset_location_id' => null]);
        $this->assertSame($this->own->id, $this->branchOf($asset));

        DB::table('assets')->update(['branch_id' => null]);
        DB::table('asset_maintenances')->update(['branch_id' => null]);
        $migration = require database_path('migrations/2026_12_29_100004_fill_branch_on_assets_from_purchase_documents.php');
        $migration->up();
        $migration->up();
        $this->assertSame($this->own->id, $this->branchOf($asset));
        $this->assertSame($this->own->id, DB::table('asset_maintenances')->value('branch_id'));
    }

    public function test_a_branch_user_cannot_save_an_asset_to_a_location_of_another_branch(): void {
        $this->asLimitedUser();
        $fields = [
            [AssetRequest::class, 'asset_location.id', fn (string $id) => ['asset_location' => ['id' => $id]]],
            [CompleteAssetDataRequest::class, 'asset_location_id', fn (string $id) => ['asset_location_id' => $id]],
            [CompleteAssetDataRequest::class, 'rows.*.asset_location_id', fn (string $id) => ['rows' => [['asset_location_id' => $id]]]],
        ];

        foreach ($fields as [$request, $field, $payload]) {
            $rule = [$field => (new $request)->rules()[$field]];
            $this->assertTrue(Validator::make($payload($this->here->id), $rule)->passes(), $field);
            $this->assertSame(__('asset/asset.location_not_in_branch'), Validator::make($payload($this->there->id), $rule)->errors()->first(), $field);
        }
    }

    public function test_old_documents_show_only_code_and_name_of_a_moved_asset(): void {
        $mine  = $this->asset($this->here);
        $moved = $this->asset($this->here);
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->own->id]);
        foreach ([$mine, $moved] as $asset) {
            $order->items()->create(['asset_id' => $asset->id, 'quantity' => 1, 'price' => 1]);
        }
        $service = AssetServiceDocument::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $moved->id, 'branch_id' => $this->own->id]);
        $task    = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => AssetMaintenance::factory()->create(['asset_id' => $moved->id])->id]);
        $planned = AssetServiceDocument::factory()->create(['type' => AssetServiceType::MAINTENANCE_TASK, 'asset_id' => null, 'asset_maintenance_task_id' => $task->id]);
        $moved->update(['asset_location_id' => $this->there->id]);
        $this->asLimitedUser();

        $order->loadRelations(['items.asset']);
        $service->loadRelations(['asset']);
        $planned->loadRelations(['assetMaintenanceTask.assetMaintenance.asset']);
        $shown = [
            $order->items->firstWhere('asset_id', $moved->id)->asset,
            $service->asset,
            $planned->assetMaintenanceTask->assetMaintenance->asset,
        ];
        foreach ($shown as $asset) {
            $this->assertSame([$moved->code, $moved->asset_name], [$asset->code, $asset->asset_name]);
            $this->assertEqualsCanonicalizing(['id', 'code', 'asset_name', 'keyModel', 'templateLink', 'thisModel'], array_keys($asset->toArray()));
            $this->assertCount(0, $asset->activeRenters());
        }
        $this->assertArrayHasKey('asset_location_id', $order->items->firstWhere('asset_id', $mine->id)->asset->toArray());
        $this->expectException(NotFoundHttpException::class);
        BranchAccess::assertDocumentsAccessible($this->user, Asset::class, [$moved->id]);
    }

    public function test_server_pdf_shows_only_code_and_name_of_a_moved_asset(): void {
        $mine  = $this->asset($this->here);
        $moved = $this->asset($this->here);
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->own->id]);
        foreach ([$mine, $moved] as $asset) {
            $order->items()->create(['asset_id' => $asset->id, 'quantity' => 1, 'price' => 1]);
        }
        $moved->update(['asset_location_id' => $this->there->id]);
        $this->asLimitedUser();
        $template                 = new PrintTemplate(['model' => SalesOrder::class, 'html' => '{{#each doc.items}}[{{this.asset.asset_name}}|{{this.asset.asset_location_id}}]{{/each}}']);
        $template->used_relations = ['items', 'items.asset'];

        $html = app(PrintTemplateRenderService::class)->renderDocument($order->fresh(), $template);

        $this->assertStringContainsString("[{$mine->asset_name}|{$this->here->id}]", $html);
        $this->assertStringContainsString("[{$moved->asset_name}|]", $html);
    }

    /** Job antrean: tanpa pengguna login, patokannya cabang dokumen. */
    public function test_queued_pdf_shows_only_code_and_name_of_assets_outside_the_document_branch(): void {
        $mine  = $this->asset($this->here);
        $moved = $this->asset($this->here);
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->own->id]);
        foreach ([$mine, $moved] as $asset) {
            $order->items()->create(['asset_id' => $asset->id, 'quantity' => 1, 'price' => 1]);
        }
        $task    = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => AssetMaintenance::factory()->create(['asset_id' => $moved->id])->id]);
        $service = AssetServiceDocument::factory()->create(['type' => AssetServiceType::MAINTENANCE_TASK, 'asset_id' => null, 'asset_maintenance_task_id' => $task->id]);
        $moved->update(['asset_location_id' => $this->there->id]);
        DB::table('asset_services')->where('id', $service->id)->update(['branch_id' => $this->own->id]);
        $this->assertGuest();
        $template                 = new PrintTemplate(['model' => SalesOrder::class, 'html' => '{{#each doc.items}}[{{this.asset.asset_name}}|{{this.asset.asset_location_id}}]{{/each}}']);
        $template->used_relations = ['items', 'items.asset'];

        $html = app(PrintTemplateRenderService::class)->renderDocument($order->fresh(), $template);

        $this->assertStringContainsString("[{$mine->asset_name}|{$this->here->id}]", $html);
        $this->assertStringContainsString("[{$moved->asset_name}|]", $html);

        $planned = AssetServiceDocument::withoutGlobalScope('branch')->findOrFail($service->id);
        $planned->load('assetMaintenanceTask.assetMaintenance.asset');
        MovedAssetNames::apply($planned);
        $shown = $planned->assetMaintenanceTask->assetMaintenance->asset;
        $this->assertSame([$moved->code, $moved->asset_name, null], [$shown->code, $shown->asset_name, $shown->asset_location_id]);
    }

    /** Baris sewa/jual aset tidak punya barang: cetakan memakai kode dan nama aset untuk Item Code dan Description. */
    #[DataProvider('printUsers')]
    public function test_printed_asset_lines_use_the_asset_code_and_name_as_item(bool $queued): void {
        $mine  = $this->asset($this->here);
        $moved = $this->asset($this->here);
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->own->id]);
        foreach ([$mine, $moved] as $asset) {
            $order->items()->create(['asset_id' => $asset->id, 'quantity' => 1, 'price' => 1]);
        }
        $moved->update(['asset_location_id' => $this->there->id]);
        if (! $queued) {
            $this->asLimitedUser();
        }
        $template                 = new PrintTemplate(['model' => SalesOrder::class, 'html' => '{{#each doc.items}}[{{this.item.item_code}}|{{this.item.item_name}}|{{this.asset_id}}]{{/each}}']);
        $template->used_relations = ['items', 'items.item'];

        $html = app(PrintTemplateRenderService::class)->renderDocument($order->fresh(), $template);

        foreach ([$mine, $moved] as $asset) {
            $this->assertStringContainsString("[{$asset->code}|{$asset->asset_name}|{$asset->id}]", $html);
        }
        $this->assertStringNotContainsString($this->there->id, $html);
        $line = $order->fresh()->load('items.item');
        MovedAssetNames::fillAssetLineItems($line);
        $this->assertSame(['item_code', 'item_name'], array_keys($line->items->first()->item->toArray()));
    }

    public static function printUsers(): array {
        return ['pengguna cabang' => [false], 'job antrean' => [true]];
    }

    public function test_repair_uses_the_asset_branch_even_without_a_location(): void {
        $asset   = Asset::factory()->create(['asset_location_id' => null, 'purchase_receipt_id' => $this->purchaseReceipt($this->own)]);
        $service = AssetServiceDocument::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'branch_id' => $this->own->id]);
        $this->asLimitedUser();
        $check = new \ReflectionMethod(AssetServiceService::class, 'assertAssetInDocumentBranch');

        $check->invoke(app(AssetServiceService::class), $service, $asset->fresh());

        $service->branch_id = $this->other->id;
        $this->expectException(ValidationException::class);
        $check->invoke(app(AssetServiceService::class), $service, $asset->fresh());
    }

    private function purchaseReceipt(Branch $branch): string {
        PurchaseReceipt::initPermissions();

        return Model::withoutEvents(fn () => PurchaseReceipt::create(['code' => 'PR-1', 'date' => now(), 'created_by_id' => $this->user->id, 'branch_id' => $branch->id]))->id;
    }

    public function test_maintenance_service_follows_the_asset_branch_even_without_a_location(): void {
        $asset   = Asset::factory()->create(['asset_location_id' => null, 'purchase_receipt_id' => $this->purchaseReceipt($this->own)]);
        $task    = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => AssetMaintenance::factory()->create(['asset_id' => $asset->id])->id]);
        $service = AssetServiceDocument::factory()->create(['type' => AssetServiceType::MAINTENANCE_TASK, 'asset_id' => null, 'asset_maintenance_task_id' => $task->id, 'branch_id' => null]);
        $this->assertSame($this->own->id, $service->branch_id);

        DB::table('asset_services')->update(['branch_id' => null]);
        $migration = require database_path('migrations/2026_12_29_100005_fill_branch_on_maintenance_services_from_assets.php');
        $migration->up();
        $migration->up();
        $this->assertSame($this->own->id, DB::table('asset_services')->value('branch_id'));
    }

    public function test_movement_target_must_be_in_a_usable_branch(): void {
        $this->asLimitedUser();
        $rules  = (new AssetMovementRequest)->rules()['items.*.target_location.id'];
        $errors = fn (AssetLocation $location) => Validator::make(['items' => [['target_location' => ['id' => $location->id]]]], ['items.*.target_location.id' => $rules])->errors()->all();

        $this->assertSame([], $errors($this->here));
        $this->assertSame([__('asset/movement.target_not_in_branch')], $errors($this->there));

        $this->user->branches()->attach($this->other->id);
        BranchScopeCache::forget();
        $this->assertSame([], $errors($this->there));
    }
}
