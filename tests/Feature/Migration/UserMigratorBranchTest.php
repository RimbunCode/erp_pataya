<?php

namespace Tests\Feature\Migration;

use App\Models\Core\Branch;
use App\Models\User\User;
use App\Services\Migration\Migrators\User\Authentication\UserMigrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 5 Desember 2026 (SEC-8): tanpa data cabang dari sumber, migrator tidak memberi afiliasi
 * (apalagi cabang utama) dan melaporkan penggunanya untuk diisi manual.
 */
class UserMigratorBranchTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy');

        Schema::connection('legacy')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('real_name');
            $table->string('email');
            $table->string('password');
            $table->string('phone');
            $table->boolean('inactive');
            $table->timestamps();
        });
        DB::connection('legacy')->table('users')->insert([
            'user_id' => 'budi', 'real_name' => 'Budi', 'email' => 'budi@example.com', 'password' => 'rahasia', 'phone' => '', 'inactive' => 0,
        ]);
    }

    public function test_migrator_grants_no_branch_and_reports_the_users(): void {
        Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);

        ob_start();
        app(UserMigrator::class)->migrate();
        $output = (string) ob_get_clean();

        $user = User::where('username', 'budi')->firstOrFail();
        $this->assertSame(0, DB::table('user_branch')->where('user_id', $user->id)->count());
        $this->assertStringContainsString('budi', $output);
        $this->assertStringContainsString('1 pengguna belum punya afiliasi cabang', $output);
    }
}
