<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\CoreSetting;
use App\Models\Core\Country;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use Database\Factories\Purchase\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Izin paling longgar menang (keputusan pemilik produk 11 Desember 2026, follow-up M-2): pengguna dengan dua peran,
 * satu memberi aksi penuh dan satu "hanya milik sendiri", tidak dibatasi, apa pun urutan baris izinnya. Hasil helper
 * bersama `_checkPermission` sama dengan `PermissionChecker::isOnlyCreator`.
 */
class PermissionLeastRestrictiveTest extends TestCase {
    use RefreshDatabase;

    private const ACTIONS = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true];

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            HandleInertiaRequests::class,
            LanguageMiddleware::class,
        ]);

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'is_example')) {
            Schema::table('users', fn ($t) => $t->boolean('is_example')->default(false));
        }
        if (! Schema::hasColumn('suppliers', 'created_by_id')) {
            Schema::table('suppliers', fn ($t) => $t->string('created_by_id')->nullable());
        }
        foreach (['parent_id' => 'string', 'lft' => 'unsignedInteger', 'rgt' => 'unsignedInteger', 'depth' => 'unsignedInteger'] as $column => $type) {
            if (! Schema::hasColumn('suppliers', $column)) {
                Schema::table('suppliers', fn ($t) => $t->{$type}($column)->nullable());
            }
        }

        Country::factory()->create(['code' => 'IDN']);
    }

    /**
     * @param  list<bool>  $onlyCreatorFlags  satu entri izin (satu peran) per nilai, sesuai urutan baris
     * @return array<string, mixed>
     */
    private function permissions(array $onlyCreatorFlags, array $actions = self::ACTIONS): array {
        $entries = array_map(
            fn (bool $onlyCreator) => ['model' => Supplier::class, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => $actions],
            $onlyCreatorFlags,
        );

        return ['permissions' => [Supplier::class => [0 => $entries]]];
    }

    /**
     * @return array<string, array{0: list<bool>, 1: bool}>
     */
    public static function permissionRowsProvider(): array {
        return [
            'satu peran penuh'                 => [[false], false],
            'satu peran hanya milik sendiri'   => [[true], true],
            'penuh lalu hanya milik sendiri'   => [[false, true], false],
            'hanya milik sendiri lalu penuh'   => [[true, false], false],
            'dua peran hanya milik sendiri'    => [[true, true], true],
            'dua peran penuh'                  => [[false, false], false],
            'tiga entri, satu penuh di tengah' => [[true, false, true], false],
        ];
    }

    /**
     * @param  list<bool>  $flags
     *
     * @dataProvider permissionRowsProvider
     */
    public function test_the_shared_helper_lets_the_loosest_entry_win_in_any_row_order(array $flags, bool $expectedOnlyCreator): void {
        Session::put($this->permissions($flags));

        $this->assertSame($expectedOnlyCreator, Supplier::_checkPermission('select'));
        $this->assertSame($expectedOnlyCreator, Supplier::_checkPermission(['select', 'read']));
        $this->assertSame($expectedOnlyCreator, (new Supplier)->checkPermission('write'));
    }

    public function test_only_entries_that_grant_the_action_count_toward_the_result(): void {
        // Peran penuh hanya memberi `read`; peran hanya-milik-sendiri memberi `write`: write tetap dibatasi.
        Session::put(['permissions' => [Supplier::class => [0 => [
            ['model' => Supplier::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true, 'write' => false]],
            ['model' => Supplier::class, 'level' => 0, 'only_creator' => true, 'permissions' => ['read' => true, 'write' => true]],
        ]]]]);

        $this->assertTrue(Supplier::_checkPermission('write'));
        $this->assertFalse(Supplier::_checkPermission('read'));
    }

    public function test_an_array_of_actions_means_any_so_one_unrestricted_grant_lifts_the_limit_for_that_check(): void {
        // Peran penuh hanya memberi `create`; peran hanya-milik-sendiri memberi `write`. Untuk daftar aksi (any) ada
        // pemberi aksi tanpa batas, jadi tidak dibatasi; untuk `write` tunggal tetap dibatasi.
        Session::put(['permissions' => [Supplier::class => [0 => [
            ['model' => Supplier::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['create' => true, 'write' => false]],
            ['model' => Supplier::class, 'level' => 0, 'only_creator' => true, 'permissions' => ['write' => true]],
        ]]]]);

        $this->assertFalse(Supplier::_checkPermission(['write', 'create']));
        $this->assertTrue(Supplier::_checkPermission('write'));
    }

    public function test_the_helper_still_aborts_with_403_when_no_entry_grants_the_action(): void {
        foreach ([[false], [true], [false, true], [true, false]] as $flags) {
            Session::put($this->permissions($flags, ['select' => true, 'delete' => false]));

            try {
                Supplier::_checkPermission('delete');
                $this->fail('Seharusnya 403.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        Session::put(['permissions' => []]);
        $this->expectException(HttpException::class);
        Supplier::_checkPermission('select');
    }

    /**
     * @param  list<bool>  $flags
     *
     * @dataProvider permissionRowsProvider
     */
    public function test_bulk_delete_of_other_users_records_follows_the_loosest_entry(array $flags, bool $expectedOnlyCreator): void {
        $user   = User::factory()->create();
        $other  = User::factory()->create();
        $theirs = SupplierFactory::new()->create(['created_by_id' => $other->id]);

        $this->actingAs($user)->withSession($this->permissions($flags));

        $response = $this->deleteJson(route('suppliers.destroyMany'), ['ids' => [$theirs->id]]);

        if ($expectedOnlyCreator) {
            $response->assertForbidden();
            $this->assertNotSoftDeleted($theirs);
        } else {
            $response->assertRedirect(route('suppliers.index'));
            $this->assertSoftDeleted($theirs);
        }
    }

    public function test_the_module_setting_helper_follows_the_same_rule(): void {
        $model = CoreSetting::class;

        foreach ([[[false], false], [[true], true], [[false, true], false], [[true, false], false], [[true, true], true]] as [$flags, $expected]) {
            $entries = array_map(fn (bool $f) => ['model' => $model, 'level' => 0, 'only_creator' => $f, 'permissions' => ['write' => true]], $flags);
            Session::put(['permissions' => [$model => [0 => $entries]]]);

            $this->assertSame($expected, $model::_checkPermission('write'));
        }
    }
}
