<?php

namespace Tests\Feature\Http;

use App\Models\Core\Branch;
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
