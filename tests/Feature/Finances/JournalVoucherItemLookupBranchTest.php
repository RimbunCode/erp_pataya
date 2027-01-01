<?php

namespace Tests\Feature\Finances;

use App\Models\Core\Branch;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\JournalVoucherItem;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

class JournalVoucherItemLookupBranchTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private function voucherLine(string $branchId, string $accountId): string {
        $voucher = (string) Str::ulid();
        DB::table('journal_vouchers')->insert([
            'id'            => $voucher,
            'code'          => 'JV-' . Str::random(8),
            'date'          => now(),
            'branch_id'     => $branchId,
            'created_by_id' => $this->user->id,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
        $line = (string) Str::ulid();
        DB::table('journal_voucher_items')->insert([
            'id'                 => $line,
            'journal_voucher_id' => $voucher,
            'account_id'         => $accountId,
            'debit'              => 100,
            'credit'             => 0,
            'line_no'            => 1,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        return $line;
    }

    public function test_lookup_lines_follow_the_voucher_branch(): void {
        $this->setUpFinanceFixtures([JournalVoucher::class]);
        $account = $this->makeAccount('1101', 'Kas');
        $this->useUnaffiliatedUser();
        $other = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $this->user->branches()->attach($this->branch->id);
        BranchScopeCache::forget();

        $own = $this->voucherLine($this->branch->id, $account->id);
        $this->voucherLine($other->id, $account->id);

        $this->actingAs($this->user)->withSession([
            'permissions'         => [JournalVoucher::class => [0 => [['model' => JournalVoucher::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $this->branch->id,
        ])->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        foreach (['model.datatable' => 'data.data', 'model' => 'data'] as $route => $path) {
            $response = $this->postJson(route($route), ['model' => JournalVoucherItem::class])->assertOk();
            $this->assertSame([$own], array_column($response->json($path), 'id'), $route);
        }
    }
}
