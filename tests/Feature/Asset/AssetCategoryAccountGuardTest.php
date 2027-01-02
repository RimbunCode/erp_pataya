<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\AssetScrapped;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategoryAccount;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\User\User;
use App\Services\Asset\AssetValueAdjustmentService;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** V-08: akun kategori yang belum diatur ditolak sebelum status berubah, bukan 500. */
class AssetCategoryAccountGuardTest extends TestCase {
    use RefreshDatabase;

    private function account(): string {
        $id = (string) Str::ulid();
        DB::table('accounts')->insert([
            'id'             => $id,
            'account_name'   => 'Akun ' . $id,
            'account_number' => substr($id, -8),
            'root_type'      => 'asset',
            'account_type'   => 'fixed_asset',
            'report_type'    => 'balance_sheet',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return $id;
    }

    private function assertRejectedNamingCategory(Asset $asset, callable $action): void {
        try {
            $action();
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            $this->assertStringContainsString($asset->assetCategory->category_name, $message);
            $this->assertStringContainsString($asset->branch()->name, $message);
        }
    }

    public function test_value_adjustment_submit_and_approve_are_rejected_without_accounts(): void {
        Event::fake([AssetValueAdjustmentApproved::class]);
        $asset      = Asset::factory()->create(['gross_purchase_amount' => 5000, 'status' => [FormStatus::ACTIVE]]);
        $adjustment = AssetValueAdjustment::factory()->create([
            'asset_id'            => $asset->id,
            'current_asset_value' => 5000,
            'new_asset_value'     => 6000,
        ]);
        $code = $adjustment->code;

        $this->assertRejectedNamingCategory($asset, fn () => app(AssetValueAdjustmentService::class)->submit($adjustment));
        $this->assertRejectedNamingCategory($asset, fn () => app(AssetValueAdjustmentService::class)->onApproved($adjustment));

        $this->assertSame($code, $adjustment->fresh()->code);
        $this->assertDatabaseCount('gl_posting_statuses', 0);
        Event::assertNotDispatched(AssetValueAdjustmentApproved::class);
    }

    public function test_scrap_is_rejected_until_accounts_are_complete(): void {
        Event::fake([AssetScrapped::class]);
        $asset = Asset::factory()->create([
            'status'                => [FormStatus::ACTIVE],
            'is_depreciable'        => true,
            'gross_purchase_amount' => 5000,
        ]);
        $row = AssetCategoryAccount::factory()->create([
            'asset_category_id'      => $asset->asset_category_id,
            'branch_id'              => $asset->branch()->id,
            'fixed_asset_account_id' => $this->account(),
        ]);

        // Akun akumulasi belum diisi.
        $this->assertRejectedNamingCategory($asset, fn () => $asset->scrap());
        $this->assertSame([FormStatus::ACTIVE], $asset->fresh()->status);

        // Akun laba rugi pelepasan belum diisi: nilai buku yang dihapus dibebankan ke sana.
        $row->update(['accumulated_depreciation_account_id' => $this->account()]);
        $this->assertRejectedNamingCategory($asset, fn () => $asset->fresh()->scrap());

        $row->update(['gain_loss_disposal_account_id' => $this->account()]);
        $asset->fresh()->scrap();

        $this->assertContains(FormStatus::SCRAPPED, $asset->fresh()->status);
        Event::assertDispatched(AssetScrapped::class);
    }

    /** Akun kategori mengikuti cabang lokasi aset, juga bila lokasinya di luar cabang aktif pengguna. */
    public function test_the_account_branch_does_not_depend_on_the_active_branch(): void {
        $own   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $other = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $user  = User::factory()->create();
        $user->branches()->attach($own->id);
        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => $own->id]);
        Auth::login($user);
        $asset = Asset::withoutEvents(fn () => Asset::factory()->create());
        DB::table('asset_locations')->where('id', $asset->asset_location_id)->update(['branch_id' => $other->id]);

        $this->assertNull($asset->fresh()?->assetLocation);
        $this->assertSame($other->id, Asset::withoutGlobalScope('branch')->findOrFail($asset->id)->branch()?->id);
    }
}
