<?php

namespace Tests\Feature\Http;

use App\Models\Asset\AssetService;
use App\Models\Core\Country;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026: jalan memutar ke data keuangan lewat endpoint lookup umum, yaitu
 * `model.datatable` (tidak dipakai frontend, mengirim baris utuh) dan parameter `joins` pada `model`.
 */
class LookupFinanceBypassTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $account;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Country::class]);
        DB::table('countries')->insert(['code' => 'ID', 'name' => 'Indonesia', 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->account = $this->makeAccount('1101', 'Kas', balanceAmount: 987654);
    }

    /**
     * @param  array<class-string, list<bool>>  $grants  model => satu entry izin per nilai flag only_creator
     */
    private function actingWith(array $grants): static {
        $permissions = [];
        foreach ($grants as $model => $flags) {
            foreach ($flags as $onlyCreator) {
                $permissions[$model][0][] = ['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => ['select' => true, 'read' => true]];
            }
        }

        return $this->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function financialModels(): array {
        return [
            'account'          => [Account::class],
            'tax'              => [Tax::class],
            'sales invoice'    => [SalesInvoice::class],
            'purchase invoice' => [PurchaseInvoice::class],
            'payment entry'    => [PaymentEntry::class],
            'sales order'      => [SalesOrder::class],
            'purchase order'   => [PurchaseOrder::class],
            'stock ledger'     => [StockLedgerEntry::class],
            'asset service'    => [AssetService::class],
        ];
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('financialModels')]
    public function test_datatable_endpoint_requires_full_select_on_financial_data(string $model): void {
        $this->actingWith([])->postJson(route('model.datatable'), ['model' => $model])->assertForbidden();
        $this->actingWith([$model => [true]])->postJson(route('model.datatable'), ['model' => $model])->assertForbidden();
        $this->actingWith([Country::class => [false]])->postJson(route('model.datatable'), ['model' => $model])->assertForbidden();
    }

    public function test_datatable_endpoint_serves_a_permitted_user(): void {
        $this->actingWith([Account::class => [false]])
            ->postJson(route('model.datatable'), ['model' => Account::class])
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $this->account->id);
    }

    /**
     * 11 Desember 2026 (disetujui pemilik produk, butir E(2)): `model.datatable` juga wajib izin `select` penuh untuk
     * model non-keuangan. Endpoint lain (`model`, `model.selectData`) tidak berubah dan tetap opt-in (Q-P2-17).
     */
    public function test_datatable_endpoint_requires_full_select_on_non_financial_model(): void {
        $this->actingWith([])->postJson(route('model.datatable'), ['model' => Country::class])->assertForbidden();
        $this->actingWith([Country::class => [true]])->postJson(route('model.datatable'), ['model' => Country::class])->assertForbidden();
        $this->actingWith([Account::class => [false]])->postJson(route('model.datatable'), ['model' => Country::class])->assertForbidden();

        $this->actingWith([Country::class => [false]])
            ->postJson(route('model.datatable'), ['model' => Country::class])
            ->assertOk()
            ->assertJsonPath('data.total', 1);
    }

    public function test_dropdown_endpoints_of_non_financial_model_stay_available_without_select(): void {
        $this->actingWith([])->postJson(route('model'), ['model' => Country::class])->assertOk()->assertJsonPath('total', 1);
        $this->actingWith([])->postJson(route('model.selectData'), ['model' => Country::class])->assertOk();
    }

    public function test_datatable_endpoint_ignores_requested_relations(): void {
        $response = $this->actingWith([Country::class => [false]])
            ->postJson(route('model.datatable'), ['model' => Country::class, 'with' => ['truncate']])
            ->assertOk();

        $this->assertSame(1, $response->json('data.total'));
        $this->assertSame(1, DB::table('countries')->count());
    }

    public function test_datatable_endpoint_rejects_a_class_that_is_not_a_model(): void {
        $this->actingWith([])->postJson(route('model.datatable'), ['model' => DB::class])->assertStatus(422);
        $this->actingWith([])->postJson(route('model.datatable'), [])->assertStatus(422);
    }

    /**
     * Dropdown antar-modul tidak berubah: LinkModel akun dan pajak dipakai form modul lain.
     */
    public function test_finance_master_dropdowns_stay_available_without_select(): void {
        $this->actingWith([])->postJson(route('model'), ['model' => Account::class])->assertOk()->assertJsonPath('total', 1);
        $this->actingWith([])->postJson(route('model.selectData'), ['model' => Account::class])->assertOk();
        $this->actingWith([])->postJson(route('model'), ['model' => Tax::class])->assertOk();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function financialTables(): array {
        return [
            'general ledger'    => ['general_ledgers'],
            'general ledger as' => ['general_ledgers as g'],
            'upper case'        => ['General_Ledgers'],
            'account'           => ['accounts'],
            'sales invoice'     => ['sales_invoices'],
            'payment entry'     => ['payment_entries'],
            'report view'       => ['report_sales'],
            'report source'     => ['stock_ledger_entries'],
        ];
    }

    #[DataProvider('financialTables')]
    public function test_lookup_cannot_join_a_financial_table(string $table): void {
        $this->actingWith([])->postJson(route('model'), [
            'model' => Country::class,
            'joins' => [$table => ['type' => 'left', 'on' => ['countries.code', '!=', 'countries.name']]],
        ])->assertForbidden();
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function injectedJoins(): array {
        $on = ['item_alternatives.item_id', '=', 'item_variants.id'];

        return [
            'raw sql in join type'     => [['item_alternatives' => ['type' => 'inner join accounts on accounts.balance_amount > 900000 inner', 'on' => $on]]],
            'raw sql in condition key' => [['item_alternatives' => ['on' => ['1) or exists(select 1 from accounts) or (1' => ['jsonContains' => ['a']]]]]],
            'nested condition key'     => [['item_alternatives' => ['on' => ['or' => ['(select 1)' => 'a']]]]],
            'sub query as table'       => [['(select * from accounts) as c2' => ['on' => $on]]],
            'schema qualified table'   => [['main.accounts' => ['on' => $on]]],
            'raw sql in column'        => [['item_alternatives' => ['on' => $on, 'columns' => ['two_way->a\') from accounts --']]]],
            'raw sql in list column'   => [['item_alternatives' => ['on' => ['(select 1)', '=', 'item_variants.id']]]],
            'unknown join option'      => [['item_alternatives' => ['on' => $on, 'raw' => 'x']]],
            'missing condition'        => [['item_alternatives' => []]],
        ];
    }

    /**
     * @param  array<string, mixed>  $joins
     */
    #[DataProvider('injectedJoins')]
    public function test_lookup_rejects_join_input_that_is_not_a_plain_identifier(array $joins): void {
        $this->actingWith([])->postJson(route('model'), ['model' => ItemVariant::class, 'joins' => $joins])->assertStatus(422);
    }

    public function test_join_on_a_declared_relation_still_works(): void {
        $this->actingWith([])->postJson(route('model'), [
            'model' => ItemVariant::class,
            'joins' => ['item_alternatives' => ['type' => 'left', 'on' => ['item_alternatives.item_id', '=', 'item_variants.id']]],
        ])->assertOk();
    }
}
