<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Keputusan pemilik produk 5 Desember 2026 (SEC-8): pengguna lama diisi dari cabang bawaannya. */
class BackfillUserBranchesCommandTest extends TestCase {
    use RefreshDatabase;

    private Branch $mainBranch;
    private Branch $branch;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasColumn('users', 'is_example')) {
            Schema::table('users', fn ($t) => $t->boolean('is_example')->default(false));
        }

        Notification::fake();

        $this->mainBranch = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);
        $this->branch     = Branch::create(['name' => 'Cabang Satu', 'code' => 'C1']);
    }

    private function user(string $username, ?Branch $default, FormStatus $status = FormStatus::ACTIVE): User {
        return User::factory()->create(['username' => $username, 'status' => $status, 'default_branch_id' => $default?->id]);
    }

    private function run_(bool $dryRun = false): string {
        $this->assertSame(0, Artisan::call('users:backfill-branches', $dryRun ? ['--dry-run' => true] : []));

        return Artisan::output();
    }

    /** @return list<string> */
    private function branchesOf(User $user): array {
        return DB::table('user_branch')->where('user_id', $user->id)->pluck('branch_id')->all();
    }

    public function test_dry_run_lists_the_changes_without_writing(): void {
        $user = $this->user('budi', $this->branch);

        $output = $this->run_(dryRun: true);

        $this->assertStringContainsString('budi', $output);
        $this->assertStringContainsString('Cabang Satu', $output);
        $this->assertStringContainsString('Akan ditambahkan: 1', $output);
        $this->assertSame([], $this->branchesOf($user));
    }

    public function test_attaches_the_default_branch_once(): void {
        $user = $this->user('budi', $this->branch);

        $this->assertStringContainsString('Ditambahkan: 1', $this->run_());
        $this->assertSame([$this->branch->id], $this->branchesOf($user));

        $this->assertStringContainsString('Ditambahkan: 0', $this->run_());
        $this->assertSame([$this->branch->id], $this->branchesOf($user));
    }

    public function test_never_grants_main_customer_or_deleted_branches_and_reports_them(): void {
        $customer = Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $deleted  = Branch::create(['name' => 'Cabang Hapus', 'code' => 'CH']);
        $users    = [
            $this->user('user-utama', $this->mainBranch),
            $this->user('user-pelanggan', $customer),
            $this->user('user-terhapus', $deleted),
            $this->user('user-kosong', null),
        ];
        $deleted->delete();

        $output = $this->run_();

        foreach ($users as $user) {
            $this->assertSame([], $this->branchesOf($user));
            $this->assertStringContainsString($user->username, $output);
        }
        $this->assertStringContainsString('Ditambahkan: 0', $output);
        $this->assertStringContainsString('Perlu diisi manual: 4', $output);
        $this->assertStringContainsString('cabang utama', $output);
        $this->assertStringContainsString('pelanggan/pemasok', $output);
        $this->assertStringContainsString('terhapus', $output);
        $this->assertStringContainsString('kosong', $output);
    }

    public function test_disabled_default_branch_is_not_granted(): void {
        $disabled = Branch::create(['name' => 'Cabang Mati', 'code' => 'CM', 'is_disabled' => true]);
        $user     = $this->user('bawaan-mati', $disabled);

        $output = $this->run_();

        $this->assertSame([], $this->branchesOf($user));
        $this->assertStringContainsString('cabang bawaan nonaktif', $output);
        $this->assertStringContainsString('Perlu diisi manual: 1', $output);
    }

    public function test_users_with_a_valid_affiliation_are_left_alone(): void {
        $other = Branch::create(['name' => 'Cabang Dua', 'code' => 'C2']);
        $user  = $this->user('sudah-punya', $this->branch);
        $user->branches()->attach($other->id);

        $this->run_();

        $this->assertSame([$other->id], $this->branchesOf($user));
    }

    public function test_affiliations_to_deleted_or_customer_branches_do_not_count(): void {
        $customer = Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $deleted  = Branch::create(['name' => 'Cabang Hapus', 'code' => 'CH']);
        $user     = $this->user('afiliasi-semu', $this->branch);
        $user->branches()->attach([$customer->id, $deleted->id]);
        $deleted->delete();

        $this->run_();

        $this->assertEqualsCanonicalizing([$customer->id, $deleted->id, $this->branch->id], $this->branchesOf($user));
    }

    public function test_inactive_and_deleted_users_are_skipped(): void {
        $inactive = $this->user('nonaktif', $this->branch, FormStatus::INACTIVE);
        $deleted  = $this->user('dihapus', $this->branch);
        $deleted->delete();

        $output = $this->run_();

        $this->assertSame([], $this->branchesOf($inactive));
        $this->assertSame([], $this->branchesOf($deleted));
        $this->assertStringContainsString('Ditambahkan: 0', $output);
    }
}
