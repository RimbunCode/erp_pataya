<?php

namespace Tests\Feature\Finances\Characterization;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\SalesInvoiceItem;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Characterization Fase 0 (titik posting #8, Lampiran B PRD): scrap aset.
 *
 * Jalur penuh `Asset::scrap()` → `AssetScrapped` → `PostScrapWriteOff`. Sejak 26 Desember 2026 (keputusan pemilik produk
 * no. 11): harga perolehan dan akumulasi penyusutan keluar dari neraca, dan sisa nilai buku menjadi rugi pelepasan.
 */
class AssetScrapPostingTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class]);

        // Task 14.1: closure legacy dihapus; jurnal ditulis engine dengan akun master dari AssetCategoryAccount.
        $this->enableEnginePosting();
    }

    public function test_scrap_charges_the_book_value_as_a_loss(): void {
        ['asset' => $asset, 'fixed' => $fixed, 'gainLoss' => $loss] = $this->makeAssetWithAccounts(['is_depreciable' => true]);

        $asset->scrap();

        $this->assertLedger($asset->fresh(), [
            ['account' => $loss, 'against' => $fixed, 'debit' => 1000, 'credit' => 0],
            ['account' => $fixed, 'against' => $loss, 'debit' => 0, 'credit' => 1000],
        ], app(FiscalPeriodService::class)->businessDay(now())); // hari zona waktu perusahaan (Task 11.2), bukan hari UTC

        $asset = $asset->fresh();
        $this->assertContains(FormStatus::SCRAPPED, $asset->status);
        $this->assertNotContains(FormStatus::ACTIVE, $asset->status);
        $this->assertPostingStatus($asset, 'posted');
        $this->assertSame(
            $this->ledgerOf($asset)->firstWhere('credit', 1000.0)->id,
            $asset->journal_entry_for_scrap_id,
            'journal_entry_for_scrap_id menunjuk baris kredit aset tetap.',
        );
    }

    public function test_scrap_after_depreciation_leaves_no_balance_for_the_asset(): void {
        ['asset' => $asset, 'fixed' => $fixed, 'accum' => $accum, 'gainLoss' => $loss] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->subDay(), 'depreciation_amount' => 400]);
        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $asset->fresh()->scrap();

        $rows   = $this->ledgerOf($asset->fresh());
        $amount = fn (Account $account, string $side) => (float) $rows->where('account_id', $account->id)->sum($side);
        $this->assertCount(3, $rows);
        $this->assertEqualsWithDelta(400, $amount($accum, 'debit'), 0.01, 'Akumulasi yang sudah dibukukan ikut keluar.');
        $this->assertEqualsWithDelta(600, $amount($loss, 'debit'), 0.01, 'Rugi = nilai buku.');
        $this->assertEqualsWithDelta(1000, $amount($fixed, 'credit'), 0.01, 'Harga perolehan penuh.');
    }

    /** Bagian yang sudah terjual dikeluarkan jurnal pelepasan Sales Invoice-nya, jadi scrap hanya atas sisanya. */
    public function test_scrap_of_a_partially_sold_asset_only_covers_the_remaining_quantity(): void {
        ['asset' => $asset, 'fixed' => $fixed, 'gainLoss' => $loss] = $this->makeAssetWithAccounts(['is_depreciable' => true, 'allow_bulk_quantity' => true, 'asset_quantity' => 4]);
        $asset->addSoldQuantity(1);

        $asset->fresh()->scrap();

        $rows = $this->ledgerOf($asset->fresh());
        $this->assertEqualsWithDelta(750, $rows->where('account_id', $fixed->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(750, $rows->where('account_id', $loss->id)->sum('debit'), 0.01);
    }

    /** Sales Invoice tanpa Delivery Note tidak menambah `sold_quantity`; jurnal pelepasannya tetap dihitung. */
    public function test_scrap_excludes_the_quantity_of_a_posted_disposal_without_a_delivery_note(): void {
        ['asset' => $asset, 'fixed' => $fixed] = $this->makeAssetWithAccounts(['is_depreciable' => true, 'allow_bulk_quantity' => true, 'asset_quantity' => 4]);
        $line                                  = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        GlPostingStatus::create(['referenceable_type' => SalesInvoiceItem::class, 'referenceable_id' => $line->id, 'status' => 'posted']);

        $asset->fresh()->scrap();

        $this->assertEqualsWithDelta(750, $this->ledgerOf($asset->fresh())->where('account_id', $fixed->id)->sum('credit'), 0.01);
    }

    public function test_non_depreciable_asset_scrap_posts_nothing(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => false]);

        $asset->scrap();

        $this->assertCount(0, $this->ledgerOf($asset->fresh()));
        $this->assertSame(0, GlPostingStatus::where('referenceable_type', Asset::class)->where('referenceable_id', $asset->id)->count());
        $this->assertContains(FormStatus::SCRAPPED, $asset->fresh()->status);
    }
}
