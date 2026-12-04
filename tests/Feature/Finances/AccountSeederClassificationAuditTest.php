<?php

namespace Tests\Feature\Finances;

use App\Models\Core\Currency;
use App\Models\Finances\Account;
use Database\Seeders\AccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 1.2: audit klasifikasi bagan akun bawaan (produksi belum punya data). Anomali yang ditemukan
 * dikunci di sini supaya builder laporan (Task 5+) tidak mengandaikan klasifikasi yang tidak ada; ubah test ini
 * bersama catatan audit di design.md bila akuntan mengubah seeder.
 */
class AccountSeederClassificationAuditTest extends TestCase {
    use RefreshDatabase;

    /** @var Collection<string, object> */
    private Collection $accounts;

    protected function setUp(): void {
        parent::setUp();

        Account::initPermissions();
        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
        $this->seed(AccountSeeder::class);
        $this->accounts = DB::table('accounts')->get()->keyBy('account_number');
    }

    public function test_every_account_is_classified_consistently_with_its_parent(): void {
        $byId   = $this->accounts->keyBy('id');
        $report = ['asset' => 'balance_sheet', 'liability' => 'balance_sheet', 'equity' => 'balance_sheet', 'income' => 'profit_and_loss', 'expense' => 'profit_and_loss'];

        $this->assertNotEmpty($this->accounts);
        foreach ($this->accounts as $number => $account) {
            $this->assertSame($report[$account->root_type] ?? null, $account->report_type, "report_type akun {$number}");
            $this->assertContains($account->balance_type, ['debit', 'credit'], "balance_type akun {$number}");
            if ($account->parent_id === null) {
                continue;
            }
            $parent = $byId->get($account->parent_id);
            $this->assertSame(
                [$parent->root_type, $parent->report_type, $parent->balance_type],
                [$account->root_type, $account->report_type, $account->balance_type],
                "Klasifikasi akun {$number} berbeda dari induknya.",
            );
        }
    }

    public function test_cost_of_goods_sold_sits_under_the_income_root(): void {
        $cogs = $this->accounts->where('account_type', 'cost_of_goods_sold');

        $this->assertSame(['4210'], $cogs->pluck('account_number')->values()->all());
        // Q-P5-3: HPP tampil sebagai beban tersendiri, jadi penyaringnya `account_type`, bukan `root_type`.
        $this->assertSame(['income', 'credit'], [$cogs->first()->root_type, $cogs->first()->balance_type]);
    }

    public function test_known_anomalies_reported_to_the_accountant(): void {
        $parents = $this->accounts->pluck('parent_id')->filter()->unique()->all();
        $empty   = $this->accounts->filter(fn (object $account) => (bool) $account->is_group && ! \in_array($account->id, $parents, true));

        $this->assertEqualsCanonicalizing(['2110', '3200'], $empty->keys()->map(fn ($number) => (string) $number)->all(), 'Grup tanpa akun daun.');
        $this->assertSame(['equity', 'stock'], [$this->accounts['3110']->root_type, $this->accounts['3110']->account_type]);
        $this->assertSame('payable', $this->accounts['2230']->account_type, 'Hutang Pajak bertipe utang usaha.');
        $this->assertSame(['asset', 'debit'], [$this->accounts['1120']->root_type, $this->accounts['1120']->balance_type]);
        $this->assertNull($this->accounts['1221']->currency_code);
    }
}
