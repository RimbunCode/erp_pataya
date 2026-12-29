<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetMovementPurpose;
use App\Enums\FormStatus;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\LanguageMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Requests\Asset\AssetMovementRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Core\Branch;
use App\Models\User\User;
use App\Services\Asset\AssetMovementService;
use App\Services\Asset\AssetService;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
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
        $this->assertSame($mine->id, $item->fresh()->asset?->id);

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
        $reachable = $this->asset(AssetLocation::factory()->create(['branch_id' => $second->id]));
        $permissions = [Asset::class => [0 => [['model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $open = function (Asset $asset) use ($permissions) {
            foreach (Route::getRoutes() as $route) {
                $route->flushController();
            }

            return $this->actingAs($this->user)->withSession(['currentBranch' => $this->own->id, 'permissions' => $permissions])->json('GET', route('assets.show', $asset));
        };

        $open($reachable)->assertConflict()->assertJsonPath('documentBranch.id', $second->id);
        $open($this->asset($this->there))->assertNotFound();
        $open($this->asset(null))->assertNotFound();
    }
}
