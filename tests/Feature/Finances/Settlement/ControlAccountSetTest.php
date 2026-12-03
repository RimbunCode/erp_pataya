<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Settlement\ControlAccountSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.2 (Requirement 4.5; keputusan pemilik produk 2 Desember 2026, K5): himpunan akun kontrol =
 * akun peran `receivable`/`payable` dari profil aktif dan pensiun (peta akun dan aturan bersyarat) ditambah akun yang
 * tercatat pada dokumen (Payment Entry hanya sisi pihak), tanpa fallback `account_type`.
 */
class ControlAccountSetTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private Account $sales;
    private Account $cash;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);

        $this->sales = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->cash  = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
    }

    /**
     * @return list<string>
     */
    private function ids(): array {
        return (new ControlAccountSet)->ids();
    }

    /**
     * @param  array<string, string>  $accounts  peran => id akun
     * @param  list<array<string, mixed>>  $rules
     */
    private function insertProfile(string $status, array $accounts, array $rules = []): void {
        $id = (string) Str::ulid();
        DB::table('posting_profiles')->insert([
            'id'     => $id, 'name' => 'Profil ' . $status, 'effective_from' => '2019-01-01', 'effective_to' => $status === 'retired' ? '2019-12-31' : null,
            'status' => $status, 'version' => 1, 'created_at' => now(), 'updated_at' => now(), 'is_example' => false, 'have_transactions' => false,
        ]);
        foreach ($accounts as $role => $accountId) {
            DB::table('posting_profile_accounts')->insert(['id' => (string) Str::ulid(), 'posting_profile_id' => $id, 'role' => $role, 'account_id' => $accountId, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($rules as $rule) {
            DB::table('posting_profile_rules')->insert(['id' => (string) Str::ulid(), 'posting_profile_id' => $id, 'priority' => 0, 'created_at' => now(), 'updated_at' => now(), ...$rule]);
        }
    }

    public function test_it_is_empty_without_profiles_and_documents(): void {
        $this->assertSame([], $this->ids());
    }

    public function test_it_takes_receivable_and_payable_accounts_of_active_and_retired_profiles_only(): void {
        $activeReceivable  = $this->makeAccount('1200', 'Piutang A', 'asset', 'debit');
        $activePayable     = $this->makeAccount('2000', 'Utang A', 'liability', 'credit');
        $retiredReceivable = $this->makeAccount('1210', 'Piutang lama', 'asset', 'debit');
        $draftReceivable   = $this->makeAccount('1220', 'Piutang draft', 'asset', 'debit');
        $this->insertProfile('active', ['receivable' => $activeReceivable->id, 'payable' => $activePayable->id, 'revenue' => $this->sales->id, 'cash_or_bank' => $this->cash->id]);
        $this->insertProfile('retired', ['receivable' => $retiredReceivable->id]);
        $this->insertProfile('draft', ['receivable' => $draftReceivable->id]);

        $expected = [$activeReceivable->id, $activePayable->id, $retiredReceivable->id];
        sort($expected);
        $this->assertSame($expected, $this->ids());
    }

    public function test_it_takes_conditional_rule_accounts_for_the_control_roles_only(): void {
        $ruleReceivable = $this->makeAccount('1230', 'Piutang valas', 'asset', 'debit');
        $rulePayable    = $this->makeAccount('2030', 'Utang valas', 'liability', 'credit');
        $this->insertProfile('retired', [], [
            ['role' => 'receivable', 'account_id' => $ruleReceivable->id, 'document_type' => 'sales_invoice'],
            ['role' => 'payable', 'account_id' => $rulePayable->id, 'document_type' => 'purchase_invoice'],
            ['role' => 'revenue', 'account_id' => $this->sales->id, 'document_type' => 'sales_invoice'],
        ]);

        $expected = [$ruleReceivable->id, $rulePayable->id];
        sort($expected);
        $this->assertSame($expected, $this->ids());
    }

    public function test_it_takes_the_accounts_recorded_on_invoices(): void {
        $salesAccount    = $this->makeAccount('1240', 'Piutang dokumen', 'asset', 'debit', 'receivable');
        $purchaseAccount = $this->makeAccount('2040', 'Utang dokumen', 'liability', 'credit', 'payable');

        $this->makeSalesInvoice($salesAccount, $this->sales);
        DB::table('purchase_invoices')->insert($this->purchaseInvoiceRow($purchaseAccount));

        $expected = [$salesAccount->id, $purchaseAccount->id];
        sort($expected);
        $this->assertSame($expected, $this->ids());
    }

    public function test_it_takes_only_the_party_side_account_of_payment_entries(): void {
        $invoice      = $this->makeSalesInvoice($this->makeAccount('1250', 'Piutang X', 'asset', 'debit', 'receivable'), $this->sales);
        $partySideIn  = $this->makeAccount('1260', 'Piutang sisi from', 'asset', 'debit', 'receivable');
        $partySideOut = $this->makeAccount('2060', 'Utang sisi to', 'liability', 'credit', 'payable');
        $cashIn       = $this->makeAccount('1110', 'Kas masuk', 'asset', 'debit', 'cash');
        $cashOut      = $this->makeAccount('1120', 'Kas keluar', 'asset', 'debit', 'cash');
        $bankA        = $this->makeAccount('1130', 'Bank A', 'asset', 'debit', 'bank');
        $bankB        = $this->makeAccount('1140', 'Bank B', 'asset', 'debit', 'bank');

        // Dokumen invoice ikut menambah akun miliknya; hapus pengaruhnya agar yang diuji hanya Payment Entry.
        DB::table('sales_invoices')->update(['debit_account_id' => null]);

        // receive: dari = pihak (piutang), ke = kas. pay: dari = kas, ke = pihak (utang). internal_transfer: dua akun kas/bank.
        $this->makePaymentEntry($invoice, 1, $partySideIn, $cashIn, ['payment_type' => 'receive']);
        $this->makePaymentEntry($invoice, 1, $cashOut, $partySideOut, ['payment_type' => 'pay']);
        $this->makePaymentEntry($invoice, 1, $bankA, $bankB, ['payment_type' => 'internal_transfer']);

        $expected = [$partySideIn->id, $partySideOut->id];
        sort($expected);
        $this->assertSame($expected, $this->ids());
    }

    public function test_accounts_typed_as_receivable_are_not_control_accounts_without_a_profile_or_document(): void {
        $this->makeAccount('1270', 'Piutang bertipe saja', 'asset', 'debit', 'receivable');
        $this->makeAccount('2070', 'Utang bertipe saja', 'liability', 'credit', 'payable');

        $this->assertSame([], $this->ids());
    }

    public function test_soft_deleted_inactive_accounts_and_soft_deleted_documents_still_count(): void {
        $deletedAccount = $this->makeAccount('1280', 'Piutang terhapus', 'asset', 'debit');
        $this->insertProfile('retired', ['receivable' => $deletedAccount->id]);
        DB::table('accounts')->where('id', $deletedAccount->id)->update(['deleted_at' => now()]);

        $documentAccount = $this->makeAccount('1290', 'Piutang dokumen terhapus', 'asset', 'debit', 'receivable');
        $invoice         = $this->makeSalesInvoice($documentAccount, $this->sales);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['deleted_at' => now()]);
        // Akun dokumen yang di-soft-delete atau dinonaktifkan tetap ikut selama jenisnya cocok.
        DB::table('accounts')->where('id', $documentAccount->id)->update(['deleted_at' => now(), 'is_disabled' => true]);

        $expected = [$deletedAccount->id, $documentAccount->id];
        sort($expected);
        $this->assertSame($expected, $this->ids());
        $this->assertSame([], (new ControlAccountSet)->excludedDocumentAccounts());
    }

    /**
     * Keputusan pemilik produk 3 Desember 2026: akun dari kolom akun dokumen hanya ikut bila `account_type`-nya
     * `receivable` atau `payable`; yang lain dikeluarkan dan dilaporkan beserta jenis dan asal kolomnya.
     */
    public function test_document_accounts_not_typed_as_receivable_or_payable_are_excluded_and_listed(): void {
        $untyped = $this->makeAccount('2080', 'Utang tanpa jenis', 'liability', 'credit');
        $bank    = $this->makeAccount('1150', 'Bank', 'asset', 'debit', 'bank');
        $good    = $this->makeAccount('1295', 'Piutang sah', 'asset', 'debit', 'receivable');

        // Penjualan tunai lama: akun debit dokumen = kas; Payment Entry lama menyalinnya ke sisi pihak (isian otomatis form).
        $cashSale = $this->makeSalesInvoice($this->cash, $this->sales);
        DB::table('purchase_invoices')->insert($this->purchaseInvoiceRow($untyped));
        $this->makePaymentEntry($cashSale, 1, $this->cash, $bank, ['payment_type' => 'receive']);
        $this->makePaymentEntry($cashSale, 1, $good, $bank, ['payment_type' => 'pay']);
        $this->makeSalesInvoice($good, $this->sales);

        $this->assertSame([$good->id], $this->ids());

        $excluded = collect((new ControlAccountSet)->excludedDocumentAccounts())->keyBy('account_id');
        $this->assertEqualsCanonicalizing([$this->cash->id, $untyped->id, $bank->id], $excluded->keys()->all());
        $this->assertSame('cash', $excluded[$this->cash->id]['account_type']);
        $this->assertSame(['sales_invoices.debit_account_id', 'payment_entries.account_paid_from_id (receive)'], $excluded[$this->cash->id]['sources']);
        $this->assertNull($excluded[$untyped->id]['account_type']);
        $this->assertSame(['purchase_invoices.credit_account_id'], $excluded[$untyped->id]['sources']);
        $this->assertSame('bank', $excluded[$bank->id]['account_type']);
        $this->assertSame(['payment_entries.account_paid_to_id (pay)'], $excluded[$bank->id]['sources']);
        $this->assertSame('1150', $excluded[$bank->id]['account_number']);
        $this->assertSame('Bank', $excluded[$bank->id]['account_name']);
    }

    public function test_profile_role_accounts_are_kept_whatever_their_type_and_are_not_listed_as_excluded(): void {
        $profileCash = $this->makeAccount('1160', 'Kas dipetakan sebagai piutang', 'asset', 'debit', 'cash');
        $this->insertProfile('active', ['receivable' => $profileCash->id]);
        $this->makeSalesInvoice($profileCash, $this->sales);

        $this->assertSame([$profileCash->id], $this->ids());
        $this->assertSame([], (new ControlAccountSet)->excludedDocumentAccounts());
    }

    public function test_result_is_unique_and_sorted_when_sources_overlap(): void {
        $account = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit');
        $this->insertProfile('active', ['receivable' => $account->id]);
        $this->insertProfile('retired', ['receivable' => $account->id], [['role' => 'receivable', 'account_id' => $account->id]]);
        $this->makeSalesInvoice($account, $this->sales);
        $this->makeSalesInvoice($account, $this->sales);

        $this->assertSame([$account->id], $this->ids());
    }

    /**
     * Baris `purchase_invoices` minimal; kolom wajib mengikuti skema.
     *
     * @return array<string, mixed>
     */
    private function purchaseInvoiceRow(Account $creditAccount): array {
        return [
            'id'                => (string) Str::ulid(),
            'date'              => now(),
            'created_by_id'     => $this->user->id,
            'credit_account_id' => $creditAccount->id,
            'created_at'        => now(),
            'updated_at'        => now(),
        ];
    }
}
