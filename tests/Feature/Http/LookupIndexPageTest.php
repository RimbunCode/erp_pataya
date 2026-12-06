<?php

namespace Tests\Feature\Http;

use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Core\SavedFilter;
use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\StockEntry;
use App\Models\Model as AppModel;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\FilterColumnResolver;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026 (K1), jalur halaman daftar: macro `dataTable()` membaca parameter URL pada semua
 * halaman index. `GET /generalLedgers?with[]=truncate` (cukup izin select) dulu mengosongkan tabel.
 */
class NotAModelWithColumns {
    public static bool $called = false;

    public static function getColumns(int $maxDepth = 0, bool $includeIgnore = false): array {
        self::$called = true;

        return [['name' => 'name']];
    }
}

class LookupIndexPageTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private const HOSTILE_NAMES = ['truncate', 'delete', 'forceDelete', 'save', 'restore', 'initPermissions'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Country::class, StockEntry::class]);
        $this->allowLegacyLedgerRows();
        $this->withoutVite();
        // SEC-5: tanpa cabang yang sah listing kosong dan relasi tak pernah dimuat, sehingga tes ini lolos kosong.
        $this->user->branches()->attach(Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true])->id);
        BranchScopeCache::forget();

        $account = $this->makeAccount('1101', 'Kas');
        GeneralLedger::create([
            'referenceable_type' => StockEntry::class, 'referenceable_id' => (string) Str::ulid(),
            'account_id'         => $account->id, 'against_account_id' => $account->id, 'debit' => 5, 'credit' => 0, 'transaction_date' => now(),
        ]);
        DB::table('countries')->insert(['code' => 'ID', 'name' => 'Indonesia', 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  class-string  $model
     */
    private function actingWithSelect(string $model): static {
        return $this->withSession([
            'permissions'         => [$model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->withCookie('lang', 'en')->actingAs($this->user);
    }

    private function assertRowsIntact(): void {
        $this->assertSame(1, DB::table('general_ledgers')->count(), 'general_ledgers berubah');
        $this->assertSame(1, DB::table('countries')->count(), 'countries berubah');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostileQueries(): array {
        return [
            'with list'            => ['with[]=truncate'],
            'with scalar'          => ['with=truncate'],
            'with many'            => ['with[]=truncate&with[]=delete&with[]=forceDelete&with[]=initPermissions'],
            'with as key'          => ['with[truncate]=x'],
            'with callable value'  => ['with[account]=App%5CModels%5CCore%5CCurrency%3A%3AinitPermissions'],
            'with dotted'          => ['with[]=account.truncate'],
            'with column suffix'   => ['with[]=truncate:id,name'],
            'sort method name'     => ['sort=truncate'],
            'sort unknown column'  => ['sort=-account.truncate'],
            'sort raw sql'         => ['sort=debit)%3B+delete+from+general_ledgers%3B--'],
            'group method name'    => ['group=truncate'],
            'group granularity'    => ['group=transaction_date&groupGranularity=truncate&groupRange=1)%3Bdelete'],
            'group sort'           => ['group=account&groupSort=truncate'],
            'appends'              => ['appends[]=truncate&append=delete&load=truncate&scope=truncate'],
            'filters and order'    => ['filters[truncate]=1&order=truncate&keywords[]=truncate&select=truncate&columns[]=truncate'],
            'only creator and fid' => ['onlyCreator=truncate&fid=truncate'],
        ];
    }

    #[DataProvider('hostileQueries')]
    public function test_ledger_index_page_runs_nothing_from_the_query_string(string $query): void {
        $response = $this->actingWithSelect(GeneralLedger::class)->get(route('generalLedgers.index') . '?' . $query);

        $this->assertRowsIntact();
        $response->assertOk();
    }

    #[DataProvider('hostileQueries')]
    public function test_ledger_index_xhr_runs_nothing_from_the_query_string(string $query): void {
        $this->actingWithSelect(GeneralLedger::class)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('generalLedgers.index') . '?' . $query);

        $this->assertRowsIntact();
    }

    public function test_saved_filter_content_runs_nothing(): void {
        $saved = SavedFilter::factory()->create([
            'model'  => GeneralLedger::class,
            'filter' => ['root' => ['k' => 'and', 'c' => [
                'i1' => ['k' => 'truncate', 'o' => '=', 'v' => 'x'],
                'i2' => ['k' => 'account.truncate', 'o' => '=', 'v' => 'x'],
                'i3' => ['k' => 'referenceable.name', 'o' => 'matches', 'v' => ['type' => DB::class, 'id' => 'x']],
            ]]],
            'sort' => 'truncate',
        ]);

        $this->actingWithSelect(GeneralLedger::class)->get(route('generalLedgers.index', ['fid' => $saved->id]))->assertOk();

        $this->assertRowsIntact();
    }

    /**
     * Daftar developer (`loadRelationsOnShow()`, `$with`, dst.) ikut masuk daftar-izin `with`, jadi isinya wajib relasi.
     */
    public function test_developer_declared_names_in_the_allow_list_are_relations(): void {
        $invalid = [];
        foreach (File::allFiles(app_path('Models')) as $file) {
            $model = 'App\\Models\\' . \str_replace(['/', '\\'], '\\', \substr($file->getRelativePathname(), 0, -4));
            if (! \is_subclass_of($model, AppModel::class) || (new \ReflectionClass($model))->isAbstract()) {
                continue;
            }
            foreach ($model::developerRelationPaths() as $path) {
                $head = \explode('.', $path)[0];
                if (! \method_exists($model, $head) || ! (new $model)->{$head}() instanceof Relation) {
                    $invalid[] = $model . '::' . $head;
                }
            }
        }

        $this->assertSame([], $invalid);
    }

    /**
     * Kelas morph pada filter relasi datang dari nilai filter: hanya model Eloquent yang boleh dibaca kolomnya.
     */
    public function test_morph_class_from_a_filter_value_must_be_a_model(): void {
        $resolver = new FilterColumnResolver([['name' => 'reference', 'type' => 'relation', 'typeRelation' => 'morph', 'nameOfFunction' => 'reference']]);

        $this->assertNull($resolver->resolve('reference.name', ['type' => NotAModelWithColumns::class]));
        $this->assertFalse(NotAModelWithColumns::$called);
    }

    /**
     * Macro yang sama dipakai semua halaman daftar: jalankan pada setiap model `DataTable` dengan `with` berbahaya dan
     * pastikan tidak ada satu pun perintah tulis yang dijalankan.
     */
    public function test_data_table_macro_never_writes_for_any_model(): void {
        $request = Request::create('/probe', 'GET', ['with' => [...self::HOSTILE_NAMES, 'truncate.x', 'createdBy.truncate'], 'sort' => 'truncate', 'group' => 'truncate']);
        $request->setUserResolver(fn (): User => $this->user);

        $writes    = [];
        $completed = 0;
        foreach (File::allFiles(app_path('Models')) as $file) {
            $model = 'App\\Models\\' . \str_replace(['/', '\\'], '\\', \substr($file->getRelativePathname(), 0, -4));
            if (! \class_exists($model) || ! \in_array(DataTable::class, class_uses_recursive($model), true)) {
                continue;
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $model::query()->dataTable($request);
                $completed++;
            } catch (\Throwable) {
                // Sebagian model butuh kolom runtime yang tidak ada di SQLite; perintah tulis tetap diperiksa.
            }
            DB::disableQueryLog();

            foreach (DB::getQueryLog() as $entry) {
                if (\preg_match('/^\s*(delete|update|insert into(?! "(cache|preferences)")|drop|alter|truncate)\b/i', $entry['query']) === 1) {
                    $writes[] = $model . ': ' . $entry['query'];
                }
            }
        }

        $this->assertSame([], $writes);
        $this->assertGreaterThan(20, $completed);
        $this->assertRowsIntact();
    }
}
