<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Events\Asset\AssetDepreciationDue;
use App\Events\Asset\AssetScrapped;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Inventory\DeliveryNote;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\User\User;
use App\Services\Core\SchemaColumnCache;
use BeyondCode\QueryDetector\QueryDetectorMiddleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Batas cabang ulang posting dan daftar status posting untuk Purchase Receipt, Delivery Note, dan aset (butir E(7),
 * dikoreksi dan diputuskan pemilik produk 11 Desember 2026).
 *
 * Di produksi kolom `branch_id` pada `purchase_receipts`, `delivery_notes`, dan `assets` SUDAH ada (dibuat
 * `DataTable::initPermissions()` untuk model `Submitable`, dijalankan seeder tiap deploy), jadi skema uji harus meniru itu
 * dengan memanggil `initPermissions()`. Keputusan pemilik produk: cabang aset diturunkan dari LOKASI aset (aset,
 * jadwal penyusutan, dan penyesuaian nilai), sama dengan penentu cabang jurnal (`AssetBranchSource`); aset tanpa lokasi
 * gagal-tertutup bagi pengguna berbatas.
 */
class GlPostingStatusSourceBranchTest extends TestCase {
    use RefreshDatabase;

    private User $main;
    private Branch $mainBranch;
    private Branch $own;
    private Branch $other;
    private User $limited;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([QueryDetectorMiddleware::class]);
        $this->withoutVite();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        foreach ([User::class, FormatingSeries::class, GlPostingStatus::class, PurchaseReceipt::class, DeliveryNote::class, Asset::class] as $model) {
            $model::initPermissions();
        }
        SchemaColumnCache::forget();

        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->main       = User::factory()->create();
        $this->mainBranch = Branch::create(['name' => 'Main Branch', 'code' => 'MB', 'is_main_branch' => true]);
        $this->main->branches()->attach($this->mainBranch->id);

        $this->own   = Branch::create(['name' => 'Own', 'code' => 'OWN']);
        $this->other = Branch::create(['name' => 'Other', 'code' => 'OTH']);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach($this->own->id);
        $this->limited->forceFill(['default_branch_id' => $this->own->id])->save();

        Auth::login($this->main);
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionFor(?string $currentBranch): array {
        return [
            'permissions'         => [GlPostingStatus::class => [0 => [['model' => GlPostingStatus::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $currentBranch,
        ];
    }

    private function retryAs(User $user, GlPostingStatus $status, ?string $currentBranch) {
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        Auth::login($user);

        return $this->withSession($this->sessionFor($currentBranch))->withCookie('lang', 'en')->actingAs($user)
            ->post(route('gl-posting-statuses.retry', $status));
    }

    /**
     * @return list<string> pesan galat baris yang tampil pada daftar
     */
    private function listedErrors(User $user, ?string $currentBranch): array {
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        Auth::login($user);
        $response = $this->withSession($this->sessionFor($currentBranch))->withCookie('lang', 'en')->actingAs($user)->get(route('gl-posting-statuses.index'))->assertOk();

        return array_column($response->viewData('page')['props']['data']['data'] ?? [], 'last_error');
    }

    private function statusFor(string $type, string $id, string $error = 'ERR'): GlPostingStatus {
        return GlPostingStatus::create(['referenceable_type' => $type, 'referenceable_id' => $id, 'status' => FormStatus::FAILED, 'retry_count' => 2, 'last_error' => $error]);
    }

    private function receiptIn(?Branch $branch): string {
        $id = (string) Str::ulid();
        DB::table('purchase_receipts')->insert(['id' => $id, 'code' => $id, 'date' => now(), 'branch_id' => $branch?->id, 'created_by_id' => $this->main->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function deliveryNoteIn(?Branch $branch): string {
        $note = DeliveryNote::factory()->create(['branch_id' => $branch?->id]);

        return $note->id;
    }

    /** Aset dengan lokasi di `$branch` (null = tanpa lokasi). */
    private function assetIn(?Branch $branch): Asset {
        $asset = Asset::factory()->create();
        if ($branch === null) {
            DB::table('assets')->where('id', $asset->id)->update(['asset_location_id' => null]);
        } else {
            DB::table('asset_locations')->where('id', $asset->asset_location_id)->update(['branch_id' => $branch->id]);
        }

        return $asset->fresh();
    }

    /**
     * @param  class-string  $type
     */
    private function sourceIn(string $type, ?Branch $branch): string {
        return match ($type) {
            PurchaseReceipt::class           => $this->receiptIn($branch),
            DeliveryNote::class              => $this->deliveryNoteIn($branch),
            Asset::class                     => $this->assetIn($branch)->id,
            AssetDepreciationSchedule::class => AssetDepreciationSchedule::factory()->create(['asset_id' => $this->assetIn($branch)->id])->id,
            AssetValueAdjustment::class      => AssetValueAdjustment::factory()->create(['asset_id' => $this->assetIn($branch)->id])->id,
        };
    }

    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function sources(): array {
        return [
            'purchase receipt'       => [PurchaseReceipt::class, PurchaseReceiptGeneralLedgerPostingRequested::class],
            'delivery note'          => [DeliveryNote::class, DeliveryNoteGeneralLedgerPostingRequested::class],
            'asset'                  => [Asset::class, AssetScrapped::class],
            'asset depreciation'     => [AssetDepreciationSchedule::class, AssetDepreciationDue::class],
            'asset value adjustment' => [AssetValueAdjustment::class, AssetValueAdjustmentApproved::class],
        ];
    }

    /**
     * @param  class-string  $type
     * @param  class-string  $event
     */
    #[DataProvider('sources')]
    public function test_retry_by_a_limited_user_works_in_own_branch(string $type, string $event): void {
        Event::fake([$event]);
        $status = $this->statusFor($type, $this->sourceIn($type, $this->own));

        $response = $this->retryAs($this->limited, $status, $this->own->id);

        $this->assertNotSame(500, $response->getStatusCode(), (string) $response->exception?->getMessage());
        $response->assertSessionDoesntHaveErrors();
        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
        Event::assertDispatched($event);
    }

    /**
     * @param  class-string  $type
     * @param  class-string  $event
     */
    #[DataProvider('sources')]
    public function test_retry_by_a_limited_user_is_rejected_across_branches_without_changes(string $type, string $event): void {
        Event::fake([$event]);
        $status = $this->statusFor($type, $this->sourceIn($type, $this->other));

        $this->retryAs($this->limited, $status, $this->own->id)->assertNotFound();

        $fresh = $status->fresh();
        $this->assertEquals(FormStatus::FAILED, $fresh->status);
        $this->assertSame(2, $fresh->retry_count);
        Event::assertNotDispatched($event);
    }

    /**
     * @param  class-string  $type
     * @param  class-string  $event
     */
    #[DataProvider('sources')]
    public function test_retry_by_a_main_branch_user_works_in_any_branch(string $type, string $event): void {
        Event::fake([$event]);
        $status = $this->statusFor($type, $this->sourceIn($type, $this->other));

        // Cabang aktifnya bukan cabang dokumen: tetap boleh (Aturan Cabang butir 3).
        $this->retryAs($this->main, $status, $this->own->id)->assertSessionDoesntHaveErrors();

        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
        Event::assertDispatched($event);
    }

    /**
     * Dokumen tanpa cabang (penerimaan dan nota pengiriman) serta aset tanpa lokasi gagal-tertutup bagi pengguna berbatas.
     *
     * @param  class-string  $type
     * @param  class-string  $event
     */
    #[DataProvider('sources')]
    public function test_retry_by_a_limited_user_is_rejected_when_the_branch_is_unknown(string $type, string $event): void {
        Event::fake([$event]);
        $status = $this->statusFor($type, $this->sourceIn($type, null));

        $this->retryAs($this->limited, $status, $this->own->id)->assertNotFound();

        $this->assertEquals(FormStatus::FAILED, $status->fresh()->status);
        Event::assertNotDispatched($event);
    }

    /**
     * Daftar status posting dan ulang posting memakai definisi cabang yang sama: baris yang tampil bagi pengguna
     * berbatas persis yang boleh di-retry.
     *
     * @param  class-string  $type
     * @param  class-string  $event
     */
    #[DataProvider('sources')]
    public function test_listing_follows_the_same_rule_as_retry(string $type, string $event): void {
        Event::fake([$event]);
        $this->statusFor($type, $this->sourceIn($type, $this->own), 'ERR-OWN');
        $this->statusFor($type, $this->sourceIn($type, $this->other), 'ERR-OTHER');
        $this->statusFor($type, $this->sourceIn($type, null), 'ERR-UNKNOWN');

        $this->assertSame(['ERR-OWN'], $this->listedErrors($this->limited, $this->own->id));
        $this->assertEqualsCanonicalizing(['ERR-OWN', 'ERR-OTHER', 'ERR-UNKNOWN'], $this->listedErrors($this->main, $this->mainBranch->id));
    }

    /**
     * Lokasi aset berpindah: ulang posting dan daftar mengikuti lokasi sekarang (penentu yang sama dengan jurnal).
     */
    public function test_asset_branch_follows_the_current_location_of_the_asset(): void {
        Event::fake([AssetScrapped::class]);
        $asset  = $this->assetIn($this->other);
        $status = $this->statusFor(Asset::class, $asset->id, 'ERR-MOVED');

        $this->retryAs($this->limited, $status, $this->own->id)->assertNotFound();

        DB::table('asset_locations')->where('id', $asset->asset_location_id)->update(['branch_id' => $this->own->id]);

        $this->assertSame(['ERR-MOVED'], $this->listedErrors($this->limited, $this->own->id));
        $this->retryAs($this->limited, $status, $this->own->id)->assertSessionDoesntHaveErrors();
        $this->assertEquals(FormStatus::PENDING, $status->fresh()->status);
    }
}
