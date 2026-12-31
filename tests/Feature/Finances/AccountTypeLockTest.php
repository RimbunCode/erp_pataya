<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5 (temuan review R-4; keputusan pemilik produk 3 Desember 2026): `account_type` akun yang sudah
 * punya baris `general_ledgers` atau tercatat pada dokumen tidak dapat diubah, karena keanggotaan akun kontrol dari
 * kolom dokumen bergantung pada jenis itu.
 */
class AccountTypeLockTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $root;
    private Account $account;
    private Account $other;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class]);

        $this->root = $this->makeAccount('1000', 'Aset', 'asset', 'debit');
        $this->root->update(['is_group' => true]);
        $this->account = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $this->other   = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
    }

    private function http(): static {
        return $this
            ->withSession([
                'permissions' => [
                    Account::class => [
                        0 => [
                            [
                                'model'        => Account::class,
                                'level'        => 0,
                                'only_creator' => false,
                                'permissions'  => ['select' => true, 'read' => true, 'create' => true, 'write' => true],
                            ],
                        ],
                    ],
                ],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function save(Account $account, array $overrides = []): TestResponse {
        return $this->http()->put('/accounts/' . $account->id, [
            'id'             => $account->id,
            'account_name'   => $account->account_name,
            'account_number' => $account->account_number,
            'account_type'   => $account->account_type,
            'balance_type'   => $account->balance_type,
            'parent_account' => ['id' => $this->root->id],
            'is_disabled'    => false,
            ...$overrides,
        ]);
    }

    private function lockedMessage(string $locale = 'en'): string {
        return trans('finances/account.errors.account_type_locked', [], $locale);
    }

    private function postJournal(Account $debit, Account $credit): void {
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::now(),
            [
                new JournalLineDraft($debit->id, debit: 100, credit: 0, againstAccountId: $credit->id),
                new JournalLineDraft($credit->id, debit: 0, credit: 100, againstAccountId: $debit->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    /** Mencatat akun target pada satu sumber pemakaian. */
    private function useAccount(string $usage): void {
        $id = $this->account->id;

        if (str_starts_with($usage, 'gl')) {
            $this->postJournal($this->account, $this->other);
            if ($usage === 'gl soft-deleted') {
                DB::table('general_ledgers')->where('account_id', $id)->update(['deleted_at' => now()]);
            }

            return;
        }

        [$table, $column] = explode('.', $usage);
        $document         = match ($table) {
            'sales_invoices'    => $this->makeUnpaidSalesInvoice(1000),
            'purchase_invoices' => $this->makeUnpaidPurchaseInvoice(1000),
            'payment_entries'   => $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1000), 10, $this->other, $this->other),
        };
        // Dokumen soft-deleted tetap dihitung: akunnya pernah dipakai.
        DB::table($table)->where('id', $document->id)->update([$column => $id, 'deleted_at' => now()]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function usages(): array {
        return [
            'baris GL'                  => ['gl'],
            'baris GL soft-deleted'     => ['gl soft-deleted'],
            'akun debit sales invoice'  => ['sales_invoices.debit_account_id'],
            'akun kredit purchase'      => ['purchase_invoices.credit_account_id'],
            'akun asal payment entry'   => ['payment_entries.account_paid_from_id'],
            'akun tujuan payment entry' => ['payment_entries.account_paid_to_id'],
        ];
    }

    #[DataProvider('usages')]
    public function test_the_account_type_of_a_used_account_cannot_be_changed(string $usage): void {
        $this->useAccount($usage);

        $this->save($this->account, ['account_type' => 'current_asset', 'account_name' => 'Nama Baru'])
            ->assertSessionHasErrors(['account_type' => $this->lockedMessage()]);

        $this->assertSame('receivable', $this->account->fresh()->account_type);
        $this->assertSame('Piutang Usaha', $this->account->fresh()->account_name, 'Seluruh penyimpanan ditolak.');
    }

    public function test_a_used_account_cannot_become_a_group(): void {
        $this->useAccount('gl');

        $this->save($this->account, ['is_group' => true])->assertSessionHasErrors('is_group');

        $this->assertFalse((bool) $this->account->fresh()->is_group);
    }

    public function test_moving_a_group_to_another_root_moves_its_descendants(): void {
        $income = $this->makeAccount('4000', 'Pendapatan', 'income', 'credit');
        $income->update(['is_group' => true]);
        $group = $this->makeAccount('5910', 'Beban', 'expense');
        $group->update(['is_group' => true, 'parent_id' => $this->root->id]);
        $child = $this->makeAccount('5911', 'Beban Anak', 'expense');
        $child->update(['parent_id' => $group->id]);

        $this->save($group, ['is_group' => true, 'parent_account' => ['id' => $income->id]])->assertSessionHasNoErrors();

        $this->assertSame('income', $child->fresh()->root_type);
        $this->assertSame('profit_and_loss', $child->fresh()->report_type);
    }

    public function test_an_account_with_journals_cannot_move_to_another_root(): void {
        $income = $this->makeAccount('4000', 'Pendapatan', 'income', 'credit');
        $income->update(['is_group' => true]);
        $group = $this->makeAccount('1300', 'Grup', 'asset');
        $group->update(['is_group' => true, 'parent_id' => $this->root->id]);
        $middle = $this->makeAccount('1310', 'Sub Grup', 'asset');
        $middle->update(['is_group' => true, 'parent_id' => $group->id]);
        $this->account->update(['parent_id' => $middle->id]);
        $this->postJournal($this->account, $this->other);
        $message = trans('finances/account.errors.root_type_locked', [], 'en');

        // Akun berjurnal, lalu grup yang cucunya berjurnal (tanpa mengirim `account_type`).
        $this->save($this->account, ['parent_account' => ['id' => $income->id]])
            ->assertSessionHasErrors(['parent_account.id' => $message]);
        $this->http()->put('/accounts/' . $group->id, [
            'account_name'   => $group->account_name, 'account_number' => $group->account_number, 'is_group' => true,
            'parent_account' => ['id' => $income->id], 'is_disabled' => false,
        ])->assertSessionHasErrors(['parent_account.id' => $message]);
        $this->assertSame('asset', $this->account->fresh()->root_type);

        // Induk lain dengan jenis akar yang sama tetap boleh.
        $this->save($this->account, ['parent_account' => ['id' => $group->id]])->assertSessionHasNoErrors();
    }

    public function test_clearing_the_type_of_a_used_account_is_also_a_change(): void {
        $this->useAccount('gl');

        $this->save($this->account, ['account_type' => null])->assertSessionHasErrors(['account_type' => $this->lockedMessage()]);
        $this->assertSame('receivable', $this->account->fresh()->account_type);
    }

    public function test_a_used_account_without_a_type_cannot_get_one(): void {
        DB::table('accounts')->where('id', $this->account->id)->update(['account_type' => null]);
        $this->account->refresh();
        $this->useAccount('gl');

        $this->save($this->account, ['account_type' => 'receivable'])->assertSessionHasErrors('account_type');
        $this->assertNull($this->account->fresh()->account_type);
    }

    public function test_a_used_account_can_be_saved_with_the_same_type_or_without_sending_it(): void {
        $this->useAccount('gl');

        $this->save($this->account, ['account_name' => 'Piutang Dagang'])->assertSessionHasNoErrors();
        $this->assertSame('Piutang Dagang', $this->account->fresh()->account_name);

        $payload = ['id' => $this->account->id, 'account_name' => 'Piutang', 'account_number' => '1200', 'parent_account' => ['id' => $this->root->id], 'is_disabled' => false];
        $this->http()->put('/accounts/' . $this->account->id, $payload)->assertSessionHasNoErrors();
        $this->assertSame('receivable', $this->account->fresh()->account_type);
        $this->assertSame('Piutang', $this->account->fresh()->account_name);
    }

    public function test_the_type_of_an_unused_account_can_be_changed(): void {
        // Akun lain yang sudah dipakai tidak memengaruhi akun ini.
        $this->postJournal($this->other, $this->makeAccount('4000', 'Penjualan', 'income', 'credit'));

        $this->save($this->account, ['account_type' => 'current_asset'])->assertSessionHasNoErrors();
        $this->assertSame('current_asset', $this->account->fresh()->account_type);
    }

    public function test_the_account_page_marks_the_type_as_locked_only_for_used_accounts(): void {
        $this->http()->get('/accounts/' . $this->account->id)->assertInertia(fn ($page) => $page->where('account.account_type_locked', false));

        $this->useAccount('gl');

        $this->http()->get('/accounts/' . $this->account->id)->assertInertia(fn ($page) => $page->where('account.account_type_locked', true));
    }

    /** Menjalankan `$callback` sekali, tepat saat transaksi baru berikutnya dimulai (yaitu transaksi penyimpanan akun). */
    private function onNextTransaction(Closure $callback): void {
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $callback): void {
            if (! $done) {
                $done = true;
                $callback();
            }
        });
    }

    /** Temuan review R2-2: pemakaian pertama dapat terjadi sesudah validasi lolos dan sebelum akun ditulis. */
    public function test_an_account_that_becomes_used_after_validation_cannot_change_type(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1000);
        $level   = DB::transactionLevel();
        $used    = false;
        $this->onNextTransaction(function () use ($invoice, &$used): void {
            $used = DB::table('sales_invoices')->where('id', $invoice->id)->update(['debit_account_id' => $this->account->id]) === 1;
        });

        $this->save($this->account, ['account_type' => 'current_asset', 'account_name' => 'Nama Baru'])
            ->assertSessionHasErrors(['account_type' => $this->lockedMessage()]);

        $this->assertTrue($used, 'Simulasi pemakaian di antara validasi dan penulisan harus berjalan.');
        $this->assertSame('receivable', $this->account->fresh()->account_type);
        $this->assertSame('Piutang Usaha', $this->account->fresh()->account_name);
        $this->assertSame($level, DB::transactionLevel(), 'Transaksi penyimpanan digulung.');
    }

    /**
     * Baris akun harus dibaca (dan dikunci) paling dulu: pada MySQL REPEATABLE READ, pembacaan biasa sebelum kunci
     * membekukan snapshot sehingga pemakaian yang baru disimpan tidak terlihat. SQLite tidak punya kunci baris.
     */
    public function test_the_save_transaction_reads_the_account_row_before_anything_else(): void {
        $inside  = false;
        $queries = [];
        $this->onNextTransaction(function () use (&$inside): void {
            $inside = true;
        });
        DB::listen(function (QueryExecuted $query) use (&$inside, &$queries): void {
            if ($inside) {
                $queries[] = $query;
            }
        });

        $this->save($this->account, ['account_type' => 'current_asset'])->assertSessionHasNoErrors();

        $this->assertNotEmpty($queries);
        $this->assertStringContainsString('from "accounts"', $queries[0]->sql);
        $this->assertSame([$this->account->id], $queries[0]->bindings);
    }

    public function test_the_lock_error_is_translated(): void {
        $this->assertNotSame('finances/account.errors.account_type_locked', $this->lockedMessage('en'));
        $this->assertNotSame('finances/account.errors.account_type_locked', $this->lockedMessage('id'));
        $this->assertNotSame($this->lockedMessage('en'), $this->lockedMessage('id'));
    }
}
