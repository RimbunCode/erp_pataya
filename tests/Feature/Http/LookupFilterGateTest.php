<?php

namespace Tests\Feature\Http;

use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Core\Currency;
use App\Models\Core\SavedFilter;
use App\Models\CRM\Lead;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Lookup umum terbuka tanpa izin `select` untuk pilihan form, jadi kolom yang tidak boleh dikirim juga tidak boleh
 * menyaring, mencari, atau mengurutkan: jumlah baris yang cocok mengungkap isinya. Stok dan kartu stok mengikuti cabang
 * gudangnya.
 */
class LookupFilterGateTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Stock $stock;

    protected function setUp(): void {
        parent::setUp();
        $this->setUpFinanceFixtures([Country::class, Currency::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class, StockEntry::class]);
        $this->withoutVite();
        $this->stock = $this->makeStock('OWN', $this->branch, 7149);
    }

    private function makeStock(string $code, Branch $branch, float $rate): Stock {
        $fixture = $this->makeInventoryFixture($code);
        $fixture['warehouse']->update(['branch_id' => $branch->id]);

        return Stock::create([
            'item_variant_id'   => $fixture['variant']->id, 'warehouse_id' => $fixture['warehouse']->id, 'item_unit_id' => $fixture['itemUnit']->id,
            'conversion_factor' => 1, 'quantity' => 1, 'stock_queue' => [['quantity' => 1, 'rate' => $rate]], 'valuation_rate' => $rate,
        ]);
    }

    /** @param  array<class-string, array<string, bool>>  $grants */
    private function lookup(string $route, array $body, array $grants = [], bool $onlyCreator = false): TestResponse {
        $permissions = [];
        foreach ($grants as $model => $flags) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => $flags]]];
        }

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user)
            ->postJson(route($route), $body);
    }

    private function makeLead(string $notes): void {
        DB::table('leads')->insert(['id' => (string) Str::ulid(), 'company_name' => 'PT ' . Str::random(4), 'notes' => $notes, 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function hiddenStockFilters(): array {
        return [
            'nilai persediaan'  => [['valuation_rate' => ['>' => 7000]]],
            'antrean stok'      => [['stock_queue' => ['like' => '7149']]],
            'jumlah'            => [['actual_quantity' => 1]],
            'di dalam or'       => [['or' => ['id' => 'x', 'valuation_rate' => ['>' => 7000]]]],
        ];
    }

    /** @param  array<string, mixed>  $filters */
    #[DataProvider('hiddenStockFilters')]
    public function test_form_filters_on_hidden_columns_are_rejected(array $filters): void {
        $this->lookup('model', ['model' => Stock::class, 'filters' => $filters])->assertUnprocessable();
        $this->lookup('model.selectData', ['model' => Stock::class, 'baseFilters' => $filters])->assertUnprocessable();
    }

    public function test_keywords_order_and_translate_cannot_probe_hidden_columns(): void {
        $total = fn (array $body) => $this->lookup('model', ['model' => Stock::class, ...$body])->assertOk()->json('total');

        foreach (['valuation_rate', 'stock_queue', 'stocks.valuation_rate'] as $column) {
            $this->assertSame($total(['keywords' => [$column], 'search' => '999999']), $total(['keywords' => [$column], 'search' => '7149']), $column);
            $this->assertSame(
                $total(['search' => 'abc', 'translate' => [$column => ['999999' => 'abc']]]),
                $total(['search' => 'abc', 'translate' => [$column => ['7149' => 'abc']]]),
                $column,
            );
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->lookup('model', ['model' => Stock::class, 'order' => 'valuation_rate:desc'])->assertOk();
        DB::disableQueryLog();
        $this->assertStringNotContainsString('valuation_rate', \implode("\n", \array_column(DB::getQueryLog(), 'query')));
    }

    /** `amount`, catatan, dan kolom bebas lain hanya menyaring bila pengguna boleh melihat seluruh datanya. */
    public function test_free_columns_filter_only_with_the_select_permission(): void {
        $this->makeLead('rahasia besar');
        $this->makeLead('biasa');
        $body = ['model' => Lead::class, 'filters' => ['notes' => ['like' => 'rahasia']]];

        $this->lookup('model', $body)->assertUnprocessable();
        $this->lookup('model', $body, [Lead::class => ['select' => true]], onlyCreator: true)->assertUnprocessable();
        $this->lookup('model', $body, [Lead::class => ['select' => true]])->assertOk()->assertJsonPath('total', 1);
    }

    /** Filter pilihan pengguna dan filter tersimpan diabaikan, dan kolomnya tidak ditawarkan. */
    public function test_select_data_ignores_user_filters_on_hidden_columns(): void {
        $this->makeLead('rahasia besar');
        $this->makeLead('biasa');
        $tree  = ['root' => ['k' => 'and', 'c' => ['a' => ['k' => 'notes', 'o' => 'matches', 'v' => 'rahasia']]]];
        $saved = SavedFilter::create(['user_id' => $this->user->id, 'model' => Lead::class, 'name' => 'uji', 'filter' => $tree]);

        foreach ([['filters' => $tree], ['fid' => $saved->id]] as $body) {
            $this->lookup('model.selectData', ['model' => Lead::class, ...$body])->assertOk()->assertJsonPath('data.total', 2);
            $this->lookup('model.selectData', ['model' => Lead::class, ...$body], [Lead::class => ['select' => true]])->assertOk()->assertJsonPath('data.total', 1);
        }
    }

    public function test_form_filters_by_relation_status_type_and_flag_still_work(): void {
        $variant = $this->stock->itemVariant;

        $this->lookup('model', ['model' => ItemVariant::class, 'filters' => ['is_stock_item' => true]])->assertOk();
        $this->lookup('model', ['model' => ItemVariant::class, 'filters' => ['item_id' => $variant->item_id, 'type' => 'inventory']])
            ->assertOk()->assertJsonPath('total', 1);
        $this->lookup('model', ['model' => Stock::class, 'filters' => ['warehouse_id' => $this->stock->warehouse_id]])
            ->assertOk()->assertJsonPath('total', 1);
        $this->lookup('model', ['model' => Warehouse::class, 'filters' => ['branch_id' => $this->branch->id, 'id' => ['not' => 'x']]])
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_stock_and_ledger_rows_follow_the_warehouse_branch(): void {
        $other = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
        $far   = $this->makeStock('FAR', $other, 5000);
        foreach ([$this->stock, $far] as $stock) {
            DB::table('stock_ledger_entries')->insert([
                'id'           => (string) Str::ulid(), 'referenceable_type' => StockEntry::class, 'referenceable_id' => (string) Str::ulid(),
                'item_id'      => $stock->item_variant_id, 'warehouse_id' => $stock->warehouse_id,
                'item_unit_id' => DB::table('item_units')->where('item_id', $stock->itemVariant->item_id)->value('id'),
                'code'         => 'SLE-' . $stock->id, 'transaction_date' => now(), 'is_example' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $rows = fn (string $route, string $model, array $body = []) => \array_column($this->lookup($route, ['model' => $model, ...$body])->assertOk()->json($route === 'model' ? 'data' : 'data.data') ?? [], 'id');

        // Cabang utama melihat semuanya.
        $this->assertCount(2, $rows('model', Stock::class));

        $this->useUnaffiliatedUser();
        $this->user->branches()->attach($this->branch->id);
        BranchScopeCache::forget();

        foreach ([Stock::class, StockLedgerEntry::class] as $model) {
            $this->assertCount(1, $rows('model', $model), $model);
            $this->assertCount(1, $rows('model.selectData', $model), $model);
        }
        $this->assertSame([$this->stock->id], $rows('model', Stock::class));
        $this->assertStringNotContainsString($far->id, (string) $this->lookup('model', ['model' => Stock::class, 'id' => $far->id])->getContent());
    }

    /** Di luar endpoint lookup, proses stok tetap melihat semua baris. */
    public function test_branch_limit_only_applies_to_lookup_requests(): void {
        $this->makeStock('FAR', Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']), 5000);
        $this->useUnaffiliatedUser();
        $this->user->branches()->attach($this->branch->id);
        BranchScopeCache::forget();

        $this->assertSame(2, Stock::count());
    }
}
