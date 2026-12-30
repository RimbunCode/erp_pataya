<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Core\GlPostingStatus;
use App\Models\User\User;
use App\Services\Asset\AssetValueAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** T-ASSET-7 jadwal penyusutan di rincian aset; T-ASSET-10 nilai aset saat ini sebelum disimpan. */
class AssetDetailPropsTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function visit(User $user, string $url, array $headers = []) {
        $all         = ['select' => true, 'read' => true, 'write' => true, 'create' => true];
        $permissions = [];
        foreach ([Asset::class, AssetValueAdjustment::class] as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $all]]];
        }

        return $this->actingAs($user)->withSession(['permissions' => $permissions])->get($url, ['X-Inertia' => 'true', ...$headers]);
    }

    private function mainUser(): User {
        $user = User::factory()->create();
        $user->branches()->attach(Branch::factory()->create(['is_main_branch' => true])->id);

        return $user;
    }

    public function test_asset_show_lists_depreciation_schedules(): void {
        $asset  = Asset::factory()->create(['opening_accumulated_depreciation' => 100, 'status' => [FormStatus::ACTIVE]]);
        $first  = AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => '2026-01-31', 'depreciation_amount' => 50, 'accumulated_depreciation_amount' => 150]);
        $second = AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => '2026-02-28', 'depreciation_amount' => 25, 'accumulated_depreciation_amount' => 175]);
        GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $first->id, 'status' => FormStatus::POSTED->value]);

        $rows = $this->visit($this->mainUser(), route('assets.show', $asset))->assertOk()->json('props.depreciationSchedules');

        $this->assertSame([$first->id, $second->id], array_column($rows, 'id'));
        $this->assertEquals([150, 175], array_column($rows, 'accumulated'));
        $this->assertSame(['posted', null], array_column($rows, 'status'));
    }

    public function test_book_value_prop_is_returned_only_for_accessible_assets(): void {
        $asset  = Asset::factory()->create(['gross_purchase_amount' => 5000, 'opening_accumulated_depreciation' => 1000]);
        $url    = route('assetValueAdjustments.create', ['book_value_asset' => $asset->id]);
        $header = ['X-Inertia-Partial-Component' => 'Asset/ValueAdjustments/Show', 'X-Inertia-Partial-Data' => 'assetBookValue'];

        $this->assertEquals(4000, $this->visit($this->mainUser(), $url, $header)->assertOk()->json('props.assetBookValue.value'));

        $outsider = User::factory()->create();
        $outsider->branches()->attach(Branch::factory()->create(['is_main_branch' => false])->id);
        $this->assertNull($this->visit($outsider, $url, $header)->assertOk()->json('props.assetBookValue'));
    }

    public function test_book_value_prop_follows_the_asset_branch_even_without_a_location(): void {
        $branch = Branch::factory()->create(['is_main_branch' => false]);
        $asset  = Asset::factory()->create(['asset_location_id' => null, 'gross_purchase_amount' => 5000]);
        DB::table('assets')->where('id', $asset->id)->update(['branch_id' => $branch->id]);
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);
        $url    = route('assetValueAdjustments.create', ['book_value_asset' => $asset->id]);
        $header = ['X-Inertia-Partial-Component' => 'Asset/ValueAdjustments/Show', 'X-Inertia-Partial-Data' => 'assetBookValue'];

        $this->assertEquals(5000, $this->visit($user, $url, $header)->assertOk()->json('props.assetBookValue.value'));
    }

    public function test_draft_adjustment_recomputes_current_value_when_asset_changes(): void {
        $old        = Asset::factory()->create(['gross_purchase_amount' => 5000]);
        $new        = Asset::factory()->create(['gross_purchase_amount' => 900]);
        $adjustment = AssetValueAdjustment::factory()->create(['asset_id' => $old->id, 'current_asset_value' => 5000]);
        $service    = app(AssetValueAdjustmentService::class);

        $service->update($adjustment, ['asset' => ['id' => $new->id], 'new_asset_value' => 1000]);

        $this->assertSame(900.0, (float) $adjustment->fresh()->current_asset_value);
    }
}
