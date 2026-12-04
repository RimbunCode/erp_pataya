<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\PaymentAllocation;
use App\Services\Finances\Settlement\SettlementReadiness;
use App\Services\Finances\Settlement\SubledgerReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9 (temuan review M-1, M-3, M-4, M-5, M-8): ketahanan backfill, rekonsiliasi, dan readiness.
 */
class SubledgerReconciliationRobustnessTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_an_unexpected_failure_names_the_return(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $return  = $this->bookedSalesReturn($invoice, 300);
        PaymentAllocation::creating(function (): void {
            throw new RuntimeException('putus di tengah');
        });

        [$exit, $output] = $this->runConsole('finance:backfill-allocations');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.return_failed', [
            'type'     => 'SalesInvoice',
            'return'   => $return->code,
            'original' => $invoice->code,
            'error'    => 'putus di tengah',
        ]), $output);
    }

    public function test_violations_beyond_the_limit_cost_no_extra_queries(): void {
        $invoices = [];
        foreach (range(1, 4) as $number) {
            $invoices[] = $this->bookedSalesInvoice(1000, null, null);
            $this->approve($this->receipt($invoices[$number - 1], 400));
        }
        $rows = DB::table('payment_allocations')->orderBy('id')->pluck('id');

        DB::table('payment_allocations')->where('id', $rows[0])->update(['journal_id' => null]);
        DB::table('sales_invoices')->where('id', $invoices[0]->id)->update(['paid_amount' => 900]);
        $one = $this->queries(fn () => $this->report(1));
        DB::table('payment_allocations')->update(['journal_id' => null]);
        DB::table('sales_invoices')->update(['paid_amount' => 900]);
        $four = $this->queries(fn () => $this->report(1));

        $report = $this->report(1);
        $this->assertSame([4, 4], [$report['checks']['journals']['count'], $report['checks']['totals']['count']]);
        $this->assertSame(\count($one), \count($four));
    }

    public function test_labels_of_parties_and_accounts_are_only_read_for_kept_samples(): void {
        $this->bookedSalesInvoice(100, null, null);
        $this->bookedPurchaseInvoice(200, null, null);
        $this->customerId = $this->makeCustomerId();
        $this->bookedSalesInvoice(300, null, null);
        DB::table('general_ledgers')->whereNotNull('partyable_id')->update(['referenceable_type' => 'App\\Models\\Finances\\JournalVoucher']);
        $this->assertSame(3, $this->report()['checks']['open_items']['count']);

        $parties = $this->queries(fn () => $this->report(1));

        $this->assertCount(1, array_filter($parties, fn (string $sql): bool => (bool) preg_match('/^select \* from "(customers|suppliers)" where "id" = \?/', $sql)));

        DB::table('journals')->update(['status' => 'voided']);
        $this->assertSame(2, $this->report()['checks']['ledger']['count']);

        $accounts = $this->queries(fn () => $this->report(1));

        $this->assertCount(1, array_filter($accounts, fn (string $sql): bool => str_starts_with($sql, 'select "account_number", "account_name" from "accounts" where "id" = ?')));
    }

    public function test_readiness_only_describes_the_returns_it_shows(): void {
        $return = $this->bookedSalesReturn($this->bookedSalesInvoice(1000, null, null), 100);
        DB::table('sales_invoices')->where('id', $return->id)->update(['customer_id' => $this->makeCustomerId()]);
        $this->copyPostedDocument((string) $return->id, 22);

        $queries = $this->queries(function (): void {
            $notices = implode("\n", app(SettlementReadiness::class)->notices());
            $this->assertStringContainsString(__('finances/paymentAllocation.activation.impossible_returns', ['count' => 23]), $notices);
            $this->assertStringContainsString(__('finances/paymentAllocation.activation.more', ['count' => 3]), $notices);
        });

        $this->assertCount(20, array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select "code" from "sales_invoices" where "id" = ?')));
    }

    public function test_an_unknown_party_type_does_not_break_the_reconciliation(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        DB::table('general_ledgers')->where('referenceable_id', $invoice->id)->where('account_id', $this->receivable->id)
            ->update(['partyable_type' => FormStatus::class, 'referenceable_type' => 'App\\Models\\Finances\\JournalVoucher']);

        $report = $this->report();

        $this->assertSame(1, $report['checks']['open_items']['count']);
        $this->assertStringContainsString('FormStatus ' . $this->customerId, $report['checks']['open_items']['samples'][0]);
    }

    public function test_no_control_account_while_invoices_are_posted_is_a_violation(): void {
        $this->bookedSalesInvoice(1000, null, null);
        $this->bookedPurchaseInvoice(500, null, null);
        $this->forgetControlAccounts();

        $report = $this->report();

        $this->assertTrue($report['failed']);
        $this->assertSame([__('finances/paymentAllocation.reconciliation.no_control_accounts', ['count' => 2])], $report['checks']['ledger']['samples']);
        $this->assertStringContainsString(__('finances/paymentAllocation.reconciliation.checks.ledger'), implode("\n", app(SettlementReadiness::class)->blockers()));
    }

    public function test_no_control_account_without_posted_invoices_is_green(): void {
        $this->forgetControlAccounts();

        $this->assertFalse($this->report()['failed']);
    }

    public function test_the_limit_has_an_upper_bound(): void {
        [$exit] = $this->runConsole('finance:reconcile-subledger', ['--limit' => '10001']);
        $this->assertSame(2, $exit);

        [$exit] = $this->runConsole('finance:reconcile-subledger', ['--limit' => '10000']);
        $this->assertSame(0, $exit);
    }

    private function forgetControlAccounts(): void {
        DB::table('posting_profile_rules')->delete();
        DB::table('posting_profile_accounts')->delete();
        DB::table('accounts')->update(['account_type' => null]);
    }

    /** Salinan dokumen terposting beserta jurnal dan baris buku besarnya, dengan id dan kode baru. */
    private function copyPostedDocument(string $id, int $copies): void {
        $generated = collect(Schema::getColumns('sales_invoices'))->whereNotNull('generation')->pluck('name')->flip()->all();
        $document  = array_diff_key((array) DB::table('sales_invoices')->where('id', $id)->first(), $generated);
        $journal   = (array) DB::table('journals')->where('source_id', $id)->first();
        $lines     = DB::table('general_ledgers')->where('journal_id', $journal['id'])->get()->map(fn (object $row): array => (array) $row)->all();
        foreach (range(1, $copies) as $number) {
            $documentId = (string) Str::ulid();
            $journalId  = (string) Str::ulid();
            DB::table('sales_invoices')->insert([...$document, 'id' => $documentId, 'code' => "SI-SALINAN-{$number}"]);
            DB::table('journals')->insert([...$journal, 'id' => $journalId, 'code' => "JRN-SALINAN-{$number}", 'source_id' => $documentId, 'posting_key' => $journal['posting_key'] . ":{$number}"]);
            foreach ($lines as $index => $line) {
                DB::table('general_ledgers')->insert([...$line, 'id' => (string) Str::ulid(), 'code' => "GL-SALINAN-{$number}-{$index}", 'journal_id' => $journalId, 'referenceable_id' => $documentId]);
            }
        }
    }

    /**
     * @return list<string> SQL yang dijalankan
     */
    private function queries(callable $run): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $log;
    }

    /**
     * @return array<string, mixed>
     */
    private function report(int $limit = 100): array {
        return app(SubledgerReconciliationService::class)->run(limit: $limit);
    }
}
