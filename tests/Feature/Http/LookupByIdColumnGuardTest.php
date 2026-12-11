<?php

namespace Tests\Feature\Http;

use App\Enums\Permission;
use App\Models\Asset\AssetLocation;
use App\Models\Core\Branch;
use App\Models\Model as AppModel;
use App\Services\Core\PermissionChecker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Stub model untuk menguji lookup by-id secara terisolasi (kolom linkable, non-linkable, dan `visibleFor`).
 */
class ByIdLookupRecord extends AppModel {
    use HasUlids, SoftDeletes;

    protected $table               = 'by_id_lookup_records';
    protected $guarded             = ['id'];
    protected array $configColumns = [
        'extra'  => ['linkable' => true],
        'secret' => [],
        'priced' => ['linkable' => true, 'visibleFor' => [
            ['App\\Models\\Core\\Currency', Permission::Write],
        ]],
    ];

    public static function templateLink() {
        return ':name{:title}';
    }
}

/**
 * Lookup satu record dengan `id` (`POST /model`) menyaring kolom seperti jalur daftar (butir E(1), disetujui pemilik
 * produk 11 Desember 2026): hanya templateLink, kolom linkable yang diminta lewat `fields`, relasi yang diminta lewat
 * `with`, dan penanda soft-delete. Kolom non-linkable atau yang gagal `visibleFor` tidak keluar. Model terjaga tetap
 * ditolak lebih dulu (lihat `LookupFinanceGuardTest`, `LookupLedgerAccessTest`).
 */
class LookupByIdColumnGuardTest extends TestCase {
    use RefreshDatabase;

    private ByIdLookupRecord $record;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware();

        Schema::create('by_id_lookup_records', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('name')->nullable();
            $t->string('title')->nullable();
            $t->string('extra')->nullable();
            $t->string('secret')->nullable();
            $t->string('priced')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $this->record = ByIdLookupRecord::create(['name' => 'Apple', 'title' => 'AppleTitle', 'extra' => 'EX', 'secret' => 'SS', 'priced' => 'PP']);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $permissions
     */
    private function byId(array $body, array $permissions = [], string $model = ByIdLookupRecord::class, ?string $id = null) {
        $this->app->instance(PermissionChecker::class, new PermissionChecker($permissions));

        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('model'), [...$body, 'model' => $model, 'id' => $id ?? $this->record->id]);
    }

    public function test_by_id_returns_only_template_link_columns_by_default(): void {
        $row = $this->byId([])->assertOk()->json();

        $this->assertSame($this->record->id, $row['id']);
        $this->assertSame('Apple', $row['name']);
        $this->assertSame('AppleTitle', $row['title']);
        $this->assertArrayNotHasKey('extra', $row);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertArrayNotHasKey('priced', $row);
    }

    public function test_by_id_returns_a_linkable_column_the_form_requests(): void {
        $row = $this->byId(['fields' => ['extra']])->assertOk()->json();

        $this->assertSame('EX', $row['extra']);
    }

    public function test_by_id_drops_a_non_linkable_column_even_when_requested(): void {
        $row = $this->byId(['fields' => ['secret', 'extra']])->assertOk()->json();

        $this->assertArrayNotHasKey('secret', $row);
        $this->assertSame('EX', $row['extra']);
    }

    public function test_by_id_drops_a_column_the_user_may_not_see(): void {
        $this->assertArrayNotHasKey('priced', $this->byId(['fields' => ['priced']])->assertOk()->json());

    }

    public function test_by_id_returns_a_gated_column_to_a_user_who_may_see_it(): void {
        $allowed = ['App\\Models\\Core\\Currency' => [0 => [['permissions' => ['write' => true]]]]];

        $this->assertSame('PP', $this->byId(['fields' => ['priced']], $allowed)->assertOk()->json('priced'));
    }

    /**
     * Mode cache (dropdown yang memuat seluruh daftar) memberi semua kolom linkable; by-id mengikuti, sama dengan daftar.
     */
    public function test_by_id_in_cache_mode_returns_all_linkable_columns_but_never_the_others(): void {
        $row = $this->byId(['cacheMode' => true])->assertOk()->json();

        $this->assertSame('EX', $row['extra']);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertArrayNotHasKey('priced', $row);
    }

    public function test_by_id_still_marks_a_soft_deleted_record_as_deleted(): void {
        $this->record->delete();

        $row = $this->byId([])->assertOk()->json();

        $this->assertNotNull($row['deleted_at']);
        $this->assertSame('Apple', $row['name']);
    }

    public function test_by_id_of_a_missing_record_stays_empty(): void {
        $this->byId([], id: 'tidak-ada')->assertOk()->assertJson([]);
    }

    /**
     * Relasi yang diminta lewat `with` tetap keluar, dengan kolom anak yang disaring seperti jalur daftar.
     */
    public function test_by_id_keeps_the_relation_the_form_asks_for_with_pruned_children(): void {
        $branch   = Branch::create(['name' => 'Cabang Lokasi', 'code' => 'CL']);
        $location = AssetLocation::query()->create(['location_name' => 'Gudang', 'branch_id' => $branch->id, 'is_group' => false]);

        $row = $this->byId(['with' => ['branch']], model: AssetLocation::class, id: $location->id)->assertOk()->json();

        $this->assertSame('Gudang', $row['location_name']);
        $this->assertSame('Cabang Lokasi', $row['branch']['name']);
        $this->assertArrayNotHasKey('parent_id', $row);
        $this->assertArrayNotHasKey('lft', $row);
        $this->assertArrayNotHasKey('code', $row['branch']);
    }

    public function test_by_id_without_with_does_not_include_relations(): void {
        $branch   = Branch::create(['name' => 'Cabang Lokasi', 'code' => 'CL']);
        $location = AssetLocation::query()->create(['location_name' => 'Gudang', 'branch_id' => $branch->id, 'is_group' => false]);

        $row = $this->byId([], model: AssetLocation::class, id: $location->id)->assertOk()->json();

        $this->assertArrayNotHasKey('branch', $row);
    }
}
