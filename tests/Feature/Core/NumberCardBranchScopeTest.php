<?php

namespace Tests\Feature\Core;

use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetLocation;
use App\Models\Core\Branch;
use App\Models\Core\Chart;
use App\Models\Core\NumberCard;
use App\Models\Finances\Account;
use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Warehouse;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Angka kartu dan chart atas buku besar mengikuti cabang aktif pengguna (aturan lookup yang sama), dan hasil cache
 * tidak terbawa ke cabang lain (SEC-18).
 */
class NumberCardBranchScopeTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Branch $otherBranch;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([StockEntry::class, Asset::class]);
        $this->allowLegacyLedgerRows();
        $this->useUnaffiliatedUser();
        $this->withoutVite();

        $this->otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);

        $cash    = $this->makeAccount('1101', 'Kas');
        $against = $this->makeAccount('4101', 'Penjualan', 'income', 'credit');
        $this->makeRow($cash, $against, $this->branch->id, 111);
        $this->makeRow($cash, $against, $this->otherBranch->id, 222);

        $this->user->branches()->syncWithoutDetaching([$this->branch->id, $this->otherBranch->id]);
        BranchScopeCache::forget();
    }

    private function makeRow(Account $account, Account $against, ?string $branchId, float $debit): GeneralLedger {
        return GeneralLedger::create([
            'referenceable_type' => StockEntry::class,
            'referenceable_id'   => (string) Str::ulid(),
            'account_id'         => $account->id,
            'against_account_id' => $against->id,
            'branch_id'          => $branchId,
            'debit'              => $debit,
            'credit'             => 0,
            'transaction_date'   => now(),
        ]);
    }

    private function actingInBranch(string $branchId): static {
        $permissions = [];
        foreach ([NumberCard::class, Chart::class, GeneralLedger::class, AssetDepreciationSchedule::class, Warehouse::class] as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]];
        }

        return $this->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $branchId,
        ])->withCookie('lang', 'en')->withHeaders(['Accept' => 'application/json', 'X-Inertia' => 'true'])->actingAs($this->user);
    }

    public function test_ledger_card_is_limited_to_the_active_branch_and_cache_follows_branch_switch(): void {
        $card = NumberCard::create([
            'label'                       => 'Ledger', 'model_class' => GeneralLedger::class, 'function' => 'sum',
            'aggregate_function_based_on' => 'debit', 'is_shared_all' => true,
        ]);

        $own   = $this->actingInBranch($this->branch->id)->post(route('numberCards.getValue', $card));
        $other = $this->actingInBranch($this->otherBranch->id)->post(route('numberCards.getValue', $card));
        $own2  = $this->actingInBranch($this->branch->id)->post(route('numberCards.getValue', $card));

        $this->assertSame(111.0, (float) $own->json('value'));
        $this->assertSame(222.0, (float) $other->json('value'));
        $this->assertSame(111.0, (float) $own2->json('value'));
    }

    /** Jadwal penyusutan tidak punya kolom cabang: mengikuti cabang asetnya, termasuk hasil yang tersimpan di cache. */
    public function test_depreciation_card_follows_the_branch_of_its_asset(): void {
        foreach ([[$this->branch->id, 10], [$this->otherBranch->id, 30]] as [$branchId, $amount]) {
            AssetDepreciationSchedule::factory()->create([
                'asset_id'            => Asset::factory()->create(['asset_location_id' => AssetLocation::factory()->create(['branch_id' => $branchId])->id])->id,
                'depreciation_amount' => $amount,
            ]);
        }
        $card = NumberCard::create([
            'label'                       => 'Penyusutan', 'model_class' => AssetDepreciationSchedule::class, 'function' => 'sum',
            'aggregate_function_based_on' => 'depreciation_amount', 'is_shared_all' => true,
        ]);

        $own   = $this->actingInBranch($this->branch->id)->post(route('numberCards.getValue', $card));
        $other = $this->actingInBranch($this->otherBranch->id)->post(route('numberCards.getValue', $card));

        $this->assertSame(10.0, (float) $own->json('value'));
        $this->assertSame(30.0, (float) $other->json('value'));
    }

    /** Pengguna cabang utama yang sedang berada di cabang lain melihat angka cabang itu, sama dengan daftarnya. */
    public function test_main_branch_user_card_follows_the_active_branch(): void {
        $main = Branch::create(['name' => 'Pusat', 'code' => 'PST', 'is_main_branch' => true]);
        $this->user->branches()->syncWithoutDetaching([$main->id]);
        BranchScopeCache::forget();
        Warehouse::initPermissions();
        WarehouseFactory::new()->count(2)->create(['branch_id' => $this->otherBranch->id]);
        $card     = NumberCard::create(['label' => 'Gudang', 'model_class' => Warehouse::class, 'function' => 'count', 'is_shared_all' => true]);
        $inBranch = (float) Warehouse::query()->withoutGlobalScopes()->where('branch_id', $this->otherBranch->id)->whereNull('deleted_at')->count();
        $all      = (float) Warehouse::query()->withoutGlobalScopes()->whereNull('deleted_at')->count();

        $this->assertSame($inBranch, (float) $this->actingInBranch($this->otherBranch->id)->post(route('numberCards.getValue', $card))->json('value'));
        $this->assertSame($all, (float) $this->actingInBranch($main->id)->post(route('numberCards.getValue', $card))->json('value'));
    }

    public function test_ledger_chart_is_limited_to_the_active_branch_and_cache_follows_branch_switch(): void {
        $chart = Chart::create([
            'chart_name'        => 'Ledger', 'model_class' => GeneralLedger::class, 'chart_source_type' => 'group_by',
            'group_by_based_on' => 'account_id', 'group_by_type' => 'sum', 'aggregate_function_based_on' => 'debit', 'is_shared_all' => true,
        ]);

        $own   = $this->actingInBranch($this->branch->id)->post(route('charts.getData', $chart));
        $other = $this->actingInBranch($this->otherBranch->id)->post(route('charts.getData', $chart));

        $this->assertSame([111.0], array_map('floatval', $own->json('datasets.0.values')));
        $this->assertSame([222.0], array_map('floatval', $other->json('datasets.0.values')));
    }
}
