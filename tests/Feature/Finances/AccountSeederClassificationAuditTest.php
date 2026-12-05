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
            // Satu-satunya pengecualian: grup HPP bersaldo normal debit di bawah akar Pendapatan yang kredit.
            $balanceType = (string) $number === '4200' ? 'debit' : $parent->balance_type;
            $this->assertSame(
                [$parent->root_type, $parent->report_type, $balanceType],
                [$account->root_type, $account->report_type, $account->balance_type],
                "Klasifikasi akun {$number} berbeda dari induknya.",
            );
        }
    }

    public function test_cost_of_goods_sold_sits_under_the_income_root(): void {
        $cogs = $this->accounts->where('account_type', 'cost_of_goods_sold');

        $this->assertSame(['4210'], $cogs->pluck('account_number')->values()->all());
        // Q-P5-3: HPP tampil sebagai beban tersendiri, jadi penyaringnya `account_type`, bukan `root_type`.
        // Saldo normal debit pada pemasangan baru (keputusan pemilik produk 5 Desember 2026).
        $this->assertSame(['income', 'debit'], [$cogs->first()->root_type, $cogs->first()->balance_type]);
        $this->assertSame('debit', $this->accounts['4200']->balance_type);
    }

    /** Skrip deploy menjalankan `db:seed` lagi: saldo normal akun HPP yang sudah ada tidak boleh berubah. */
    public function test_seeding_again_keeps_the_normal_balance_of_existing_cost_of_goods_sold_accounts(): void {
        DB::table('accounts')->whereIn('account_number', ['4200', '4210'])->update(['balance_type' => 'credit']);
        $before = $this->balanceTypes();

        $this->seed(AccountSeeder::class);

        $this->assertSame($before, $this->balanceTypes());
        $this->assertSame(['credit', 'credit'], [$before['4200'], $before['4210']]);
    }

    public function test_seeding_a_new_installation_twice_changes_no_normal_balance(): void {
        $before = $this->balanceTypes();

        $this->seed(AccountSeeder::class);

        $this->assertSame($before, $this->balanceTypes());
    }

    /** Akun HPP yang belum ada pada pemasangan lama mengikuti saldo normal induknya yang sudah ada. */
    public function test_a_missing_cost_of_goods_sold_account_follows_its_existing_parent(): void {
        DB::table('accounts')->where('account_number', '4200')->update(['balance_type' => 'credit']);
        DB::table('accounts')->where('account_number', '4210')->delete();

        $this->seed(AccountSeeder::class);

        $this->assertSame('credit', $this->balanceTypes()['4210']);
    }

    /** @return array<int|string, string> nomor akun => saldo normal */
    private function balanceTypes(): array {
        return DB::table('accounts')->orderBy('account_number')->pluck('balance_type', 'account_number')->all();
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
