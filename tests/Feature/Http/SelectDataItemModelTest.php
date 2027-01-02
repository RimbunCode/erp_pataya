<?php

namespace Tests\Feature\Http;

use App\Models\Core\Branch;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\User\User;
use App\Services\Core\Lookup\LookupModels;
use App\Traits\DataTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `model.selectData` (SelectModel dan impor item) memakai model baris yang tidak memakai trait `DataTable`; macro
 * listing tidak boleh memanggil method milik trait itu pada model tersebut.
 */
class SelectDataItemModelTest extends TestCase {
    use RefreshDatabase;

    private User $user;
    private string $requestId;
    private string $itemRowId;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        User::initPermissions();
        PurchaseRequest::initPermissions();
        // Baris uji tanpa data induk lengkap; pemeriksaan FK ditunda sampai commit, padahal transaksi tes di-rollback.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }

        $this->user = User::factory()->create();
        $branch     = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $this->user->branches()->attach($branch->id);

        $this->requestId = $this->insertRow('purchase_requests', ['branch_id' => $branch->id, 'created_by_id' => $this->user->id, 'code' => 'PR-1', 'submitted_at' => now()]);
        $this->itemRowId = $this->insertRow('purchase_request_items', ['purchase_request_id' => $this->requestId, 'quantity' => 3]);

        $this->withSession(['currentBranch' => $branch->id, 'permissions' => [], 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function insertRow(string $table, array $values): string {
        $id = (string) Str::ulid();
        foreach (Schema::getColumns($table) as $column) {
            if ($column['name'] !== 'id' && ! $column['nullable'] && $column['default'] === null && ! \array_key_exists($column['name'], $values)) {
                $values[$column['name']] = \str_contains($column['type_name'], 'int') || \str_contains($column['type_name'], 'num') ? 0 : (\str_contains($column['type_name'], 'date') ? now() : 'x');
            }
        }
        DB::table($table)->insert(['id' => $id, ...$values]);

        return $id;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function itemSelections(): array {
        return [
            'dialog pilih item'    => [[]],
            'pohon grup'           => [['groupTree' => true]],
            'urut kolom eksplisit' => [['sort' => '-quantity']],
            'pencarian'            => [['search' => 'x', 'groupTree' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('itemSelections')]
    public function test_items_of_a_document_can_be_selected(array $extra): void {
        $response = $this->postJson(route('model.selectData'), ['model' => PurchaseRequest::class, 'select' => 'items', ...$extra])
            ->assertOk()->assertJsonPath('model', PurchaseRequestItem::class);

        if (! isset($extra['search'])) {
            $this->assertStringContainsString($this->itemRowId, (string) $response->getContent());
        }
    }

    /** Payload `loadFromModel` (impor item dari satu dokumen). */
    public function test_items_of_one_document_can_be_imported(): void {
        $this->postJson(route('model.selectData'), [
            'model' => PurchaseRequest::class, 'select' => 'items', 'baseFilters' => ['id' => $this->itemRowId], 'with' => ['items'], 'show' => 1, 'page' => 1,
        ])->assertOk()->assertJsonPath('data.data.0.id', $this->itemRowId);
    }

    /** Temuan QA W5B-15: `columns` harus tetap daftar JSON, bukan objek, supaya dialog SelectModel bisa merendernya. */
    public function test_columns_stay_a_json_list_when_the_parent_column_is_added(): void {
        $response = $this->postJson(route('model.selectData'), ['model' => PurchaseRequest::class, 'select' => 'items'])->assertOk();

        $columns = \json_decode((string) $response->getContent())->columns;
        $this->assertIsArray($columns);
        $this->assertSame(1, \collect($columns)->where('name', 'purchase_request')->count());
    }

    /** Temuan QA W5B-16: jumlah dan uraian baris ikut bila diminta lewat `fields`, dan tidak ikut bila tidak diminta. */
    public function test_requested_fields_reach_the_item_view(): void {
        $payload = ['model' => PurchaseRequest::class, 'select' => 'items'];

        $row = $this->postJson(route('model.selectData'), [...$payload, 'fields' => ['quantity', 'description']])->assertOk()->json('data.data.0');
        $this->assertEquals(3, $row['quantity']);
        $this->assertArrayHasKey('description', $row);

        $this->assertArrayNotHasKey('quantity', $this->postJson(route('model.selectData'), $payload)->json('data.data.0'));
    }

    public function test_requested_fields_reach_the_rows_of_the_parent_view(): void {
        $payload = ['model' => PurchaseRequest::class, 'with' => ['items']];

        $items = $this->postJson(route('model.selectData'), [...$payload, 'fields' => ['items.quantity', 'items.description']])->assertOk()->json('data.data.0.items');
        $this->assertSame($this->itemRowId, $items[0]['id']);
        $this->assertEquals(3, $items[0]['quantity']);

        $plain = $this->postJson(route('model.selectData'), $payload)->assertOk()->json('data.data.0.items.0');
        $this->assertSame($this->itemRowId, $plain['id']);
        $this->assertArrayNotHasKey('quantity', $plain);
    }

    /** `fields` tidak membuka kolom di luar aturan kolom aman, relasi yang tidak dideklarasikan, atau dokumen induk utuh. */
    public function test_requested_fields_do_not_bypass_the_column_rules(): void {
        $payload = ['model' => PurchaseRequest::class, 'select' => 'items'];
        $plain   = $this->postJson(route('model.selectData'), $payload)->assertOk()->json('data.data.0');
        $row     = $this->postJson(route('model.selectData'), [
            ...$payload,
            'fields' => ['status', 'referenceable_id', 'purchaseRequest.created_by_id', 'purchase_request.created_by_id', 'purchaseRequest.createdBy', 'delete', 'delete.x', ['x']],
        ])->assertOk()->json('data.data.0');

        $this->assertSame($plain, $row);
        // Dokumen induk pada tampilan per item juga dibatasi ke kolom aman.
        $this->assertSame('PR-1', $row['purchase_request']['code']);
        foreach (['created_by', 'created_by_id', 'items', 'branch_id'] as $column) {
            $this->assertArrayNotHasKey($column, $row['purchase_request']);
        }
        $this->assertDatabaseHas('purchase_request_items', ['id' => $this->itemRowId, 'deleted_at' => null]);
    }

    /** Accessor yang ada di templateLink (`title`) bukan kolom tabel dan tidak boleh ikut di-SELECT atau dicari. */
    public function test_requesting_an_accessor_column_does_not_fail(): void {
        Warehouse::initPermissions();

        foreach ([['columns' => ['title', 'name']], ['fields' => ['title']], ['includeAllLinkable' => true], ['search' => 'gudang']] as $extra) {
            $this->postJson(route('model.selectData'), ['model' => Warehouse::class, ...$extra])->assertOk();
        }
    }

    /** Barang yang sudah dihapus dari master tetap terbawa oleh baris dokumen lama, tetapi baris yang dihapus tidak. */
    public function test_deleted_master_stays_on_the_row_but_deleted_rows_do_not(): void {
        $unitId = $this->insertRow('item_units', ['unit_id' => $this->insertRow('units', []), 'deleted_at' => now()]);
        DB::table('purchase_request_items')->where('id', $this->itemRowId)->update(['item_unit_id' => $unitId]);
        $this->insertRow('purchase_request_items', ['purchase_request_id' => $this->requestId, 'quantity' => 9, 'deleted_at' => now()]);

        $items = $this->postJson(route('model.selectData'), ['model' => PurchaseRequest::class, 'with' => ['items'], 'fields' => ['items.unit', 'items.quantity']])
            ->assertOk()->json('data.data.0.items');

        $this->assertCount(1, $items);
        $this->assertSame($unitId, $items[0]['unit']['id']);
    }

    /** Ambil satu dokumen lewat `id` memakai penyaring kolom yang sama dengan daftar. */
    public function test_a_row_fetched_by_id_is_filtered_like_the_list(): void {
        $row = $this->postJson(route('model.selectData'), ['model' => PurchaseRequest::class, 'id' => $this->requestId, 'with' => ['items']])
            ->assertOk()->json('data');

        $this->assertSame($this->requestId, $row['id']);
        $this->assertArrayNotHasKey('quantity', $row['items'][0]);
        $this->assertArrayNotHasKey('created_by_id', $row['items'][0]);
    }

    /** `id` tidak membuka draft milik pengguna lain, dan hanya menerima satu id. */
    public function test_id_follows_the_draft_rule_and_must_be_a_single_value(): void {
        $draftId = $this->insertRow('purchase_requests', [
            'branch_id' => DB::table('purchase_requests')->where('id', $this->requestId)->value('branch_id'), 'created_by_id' => User::factory()->create()->id,
            'code'      => 'PR-2', 'submitted_at' => null,
        ]);

        $this->postJson(route('model.selectData'), ['model' => PurchaseRequest::class, 'id' => $draftId])
            ->assertOk()->assertJsonPath('data', null);
        $this->postJson(route('model.selectData'), ['model' => PurchaseRequest::class, 'id' => [$this->requestId]])->assertStatus(422);
    }

    public function test_every_listing_model_without_the_datatable_trait_can_be_selected(): void {
        $failures = [];
        foreach (LookupModels::all() as $model => $table) {
            if (\in_array(DataTable::class, class_uses_recursive($model), true) || ! \method_exists($model, 'getColumns') || ! Schema::hasColumn($table, (new $model)->getKeyName())) { // pivot tanpa kunci utama (Taggable) bukan sasaran pemilihan
                continue;
            }
            foreach ([[], ['groupTree' => true]] as $extra) {
                $response = $this->postJson(route('model.selectData'), ['model' => $model, ...$extra]);
                if ($response->status() === 500) {
                    $failures[$model] = \strtok((string) $response->exception?->getMessage(), "\n");
                }
            }
        }

        $this->assertSame([], $failures);
    }
}
