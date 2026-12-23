<?php

namespace Tests\Feature\Asset;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use App\Models\User\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssetCategoryDeletionGuardTest extends TestCase {
    use RefreshDatabase;

    #[Test]
    public function cannot_force_delete_category_still_referenced_by_asset(): void {
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();

        Asset::factory()->create([
            'asset_category_id' => $category->id,
            'asset_location_id' => $location->id,
        ]);

        // Guard model menolak lebih dulu (lihat tes hapus di bawah); ini memastikan FK restrictOnDelete tetap ada.
        $this->expectException(QueryException::class);

        DB::table('asset_categories')->where('id', $category->id)->delete();
    }

    #[Test]
    public function can_delete_category_with_no_assets(): void {
        $category = AssetCategory::factory()->create();

        $category->delete();

        $this->assertSoftDeleted($category);
    }

    #[Test]
    public function single_delete_is_rejected_while_an_asset_uses_the_category(): void {
        $category = AssetCategory::factory()->create();
        $asset    = Asset::factory()->create(['asset_category_id' => $category->id]);
        Asset::whereKey($asset->id)->update(['deleted_at' => now()]); // aset terhapus lunak tetap merujuk

        $this->asDeleter()
            ->deleteJson(route('assetCategories.destroy', $category))
            ->assertJsonValidationErrors(['delete']);

        $this->assertNotSoftDeleted($category);
    }

    #[Test]
    public function bulk_delete_rolls_back_when_one_category_is_in_use(): void {
        $free = AssetCategory::factory()->create();
        $used = AssetCategory::factory()->create();
        Asset::factory()->create(['asset_category_id' => $used->id]);

        $this->asDeleter()
            ->deleteJson(route('assetCategories.destroyMany'), ['ids' => [$free->id, $used->id]])
            ->assertJsonValidationErrors(['delete']);

        $this->assertNotSoftDeleted($free);
        $this->assertNotSoftDeleted($used);
    }

    #[Test]
    public function listing_checks_asset_usage_with_one_query(): void {
        $categories = AssetCategory::factory()->count(5)->create();
        Asset::factory()->create(['asset_category_id' => $categories[0]->id]);

        DB::enableQueryLog();
        $flags = AssetCategory::query()->orderBy('id')->get()->map->canDelete()->all();

        // Abaikan introspeksi skema (khusus SQLite).
        $queries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'from "asset'));
        $this->assertCount(2, $queries);
        $this->assertSame(4, \count(array_filter($flags)));
    }

    private function asDeleter(): static {
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);

        return $this->actingAs(User::factory()->create())->withSession(['permissions' => [AssetCategory::class => [0 => [[
            'model'       => AssetCategory::class, 'level' => 0, 'only_creator' => false,
            'permissions' => ['select' => true, 'read' => true, 'write' => true, 'delete' => true],
        ]]]]]);
    }
}
