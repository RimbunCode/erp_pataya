<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Accounting\PaymentEntryPanelSource;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\AccountPanel\PanelPreviewUnavailableException;
use App\Services\Finances\Settlement\MixedSettlementHistory;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Requirement 7.10 (keputusan pemilik produk 4 Desember 2026): pelunasan invoice mata uang asing yang
 * riwayatnya campuran (alokasi aktif tanpa jurnal pelunasan) ditolak saat sakelar nyala.
 */
class PaymentSettlementMixedHistoryTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const LOCK_MARKER = '/* for update */';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
    }

    public function test_partial_and_final_settlements_of_a_mixed_invoice_are_rejected_and_fully_rolled_back(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $old     = $this->payWithTheSwitchOff($invoice, 400);

        foreach ([100.0, 600.0] as $amount) {
            $payment = $this->receipt($invoice->fresh(), $amount, '15800');

            $this->assertMixed(fn () => $this->approve($payment), 'paymentable', $old);

            $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
            $this->assertSame(0, DB::table('journals')->where('source_id', $payment->id)->count());
            $this->assertSame(0, DB::table('general_ledgers')->where('referenceable_id', $payment->id)->count());
        }

        $this->assertSame(1, PaymentAllocation::query()->count());
        $this->assertSame(400.0, (float) $invoice->fresh()->paid_amount);
    }

    public function test_the_explicit_allocation_path_rejects_a_mixed_invoice_and_writes_nothing_for_the_other_rows(): void {
        $clean   = $this->bookedSalesInvoice(500, '15500');
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $old     = $this->payWithTheSwitchOff($invoice, 400);
        $payment = $this->unlinkedReceipt(1100, '15800');

        $this->assertMixed(fn () => $this->approveWithAllocations($payment, [[$clean, '500'], [$invoice->fresh(), '600']]), 'allocations.1.document', $old);

        $this->assertSame(1, PaymentAllocation::query()->count());
        $this->assertSame(0.0, (float) $clean->fresh()->paid_amount);
        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
    }

    public function test_an_allocation_without_a_journal_or_linked_to_another_payments_journal_makes_the_invoice_mixed(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $other   = $this->bookedSalesInvoice(1000, '15500');
        $first   = $this->approve($this->receipt($invoice, 400, '15800'));
        $foreign = $this->approve($this->receipt($other, 400, '15800'));
        $link    = fn (?string $journalId) => DB::table('payment_allocations')->where('payment_entry_id', $first->id)->update(['journal_id' => $journalId]);

        foreach ([null, $this->journalOf($foreign)->id] as $journalId) {
            $link($journalId);

            $this->assertMixed(fn () => $this->approve($this->receipt($invoice->fresh(), 100, '15800')), 'paymentable', $first);
        }

        $link($this->journalOf($first)->id);
        $this->approve($this->receipt($invoice->fresh(), 100, '15800'));
        $this->assertSame(500.0, (float) $invoice->fresh()->paid_amount);
    }

    public function test_cancelling_the_old_payment_and_recording_it_again_is_a_working_way_out(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $old     = $this->payWithTheSwitchOff($invoice, 400);
        $this->assertMixed(fn () => $this->approve($this->receipt($invoice->fresh(), 600, '15200')), 'paymentable', $old);

        app(PaymentEntryService::class)->cancel($old->fresh());

        $again = $this->approve($this->receipt($invoice->fresh(), 400, '15800'));
        $last  = $this->approve($this->receipt($invoice->fresh(), 600, '15200'));

        $this->assertJournalLines([
            [$this->cash, 6_320_000, 0],
            [$this->receivable, 0, 6_200_000, 400],
            [$this->fxGain, 0, 120_000],
        ], $this->journalOf($again));
        $this->assertJournalLines([
            [$this->cash, 9_120_000, 0],
            [$this->fxLoss, 180_000, 0],
            [$this->receivable, 0, 9_300_000, 600],
        ], $this->journalOf($last));
        $this->assertSame(JournalStatus::Voided->value, DB::table('journals')->where('id', $this->journalOf($old, 'default')->id)->value('status'));
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems());
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertTrue($this->mixed()->invoices()->isEmpty());
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 1: menggantikan pembayaran dengan jurnal Fase 2. */
    public function test_with_the_switch_off_a_mixed_invoice_cannot_be_paid(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->payWithTheSwitchOff($invoice, 400);
        app(PaymentSettlementSwitch::class)->disable();
        $draft = $this->receipt($invoice->fresh(), 600, '15800');

        try {
            $this->approve($draft);
            $this->fail('Pembayaran valas selagi sakelar mati harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/paymentEntry.errors.foreign_currency_switch_off')], $e->errors()['currency']);
        }

        $this->assertContains(FormStatus::DRAFT, $draft->fresh()->status);
    }

    public function test_a_base_currency_invoice_with_an_old_payment_can_still_be_settled(): void {
        $invoice = $this->bookedSalesInvoice(500_000, null, null);
        $this->payWithTheSwitchOff($invoice, 200_000);

        $this->approve($this->receipt($invoice->fresh(), 300_000));

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_the_shared_check_lists_exactly_the_foreign_invoices_with_a_mixed_history(): void {
        $sales    = $this->bookedSalesInvoice(1000, '15500');
        $purchase = $this->bookedPurchaseInvoice(1000, '15500');
        $base     = $this->bookedSalesInvoice(500_000, null, null);
        $canceled = $this->bookedSalesInvoice(1000, '15500');
        $clean    = $this->bookedSalesInvoice(1000, '15500');

        app(PaymentSettlementSwitch::class)->disable();
        $first  = $this->approveLegacy($this->receipt($sales, 100, '15800'));
        $second = $this->approveLegacy($this->receipt($sales->fresh(), 100, '15800'));
        $paid   = $this->approveLegacy($this->disbursement($purchase, 1000, '15800'));
        $this->approve($this->receipt($base, 1000));
        app(PaymentEntryService::class)->cancel($this->approveLegacy($this->receipt($canceled, 100, '15800')));
        $this->enableSettlement();
        $this->approve($this->receipt($clean, 100, '15800'));

        $listed = $this->mixed()->invoices()->keyBy('id');

        $this->assertEqualsCanonicalizing([$sales->id, $purchase->id], $listed->keys()->all(), 'Termasuk invoice yang sudah lunas.');
        $this->assertSame([SalesInvoice::class, $sales->code], [$listed[$sales->id]['type'], $listed[$sales->id]['code']]);
        $this->assertEqualsCanonicalizing([$first->code, $second->code], $listed[$sales->id]['payments']);
        $this->assertSame([PurchaseInvoice::class, [$paid->code]], [$listed[$purchase->id]['type'], $listed[$purchase->id]['payments']]);
        $this->assertSame([$second->code], $this->mixed()->invoices($sales, exceptPaymentId: (string) $first->id)->sole()['payments'], 'Alokasi pembayaran yang sedang diposting tidak dihitung.');
        $this->assertTrue($this->mixed()->invoices($clean)->isEmpty());
        $this->assertTrue($this->mixed()->invoices($base)->isEmpty());
    }

    /**
     * Di MySQL pembacaan berkunci atas query join ikut mengunci invoice, Payment Entry, dan jurnal pembayaran lain.
     * SQLite tidak punya kunci baris, jadi yang dibuktikan bentuk query-nya (penanda menggantikan `for update`).
     */
    public function test_the_locked_check_locks_only_allocation_rows_and_gives_the_same_result(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->approve($this->receipt($invoice, 100, '15800'));
        $old      = $this->payWithTheSwitchOff($invoice->fresh(), 400);
        $unlocked = $this->mixed()->invoices($invoice);
        $locked   = null;

        $queries = $this->executedSql(function () use ($invoice, &$locked): void {
            $locked = $this->mixed()->invoices($invoice, locked: true);
        });

        $this->assertSame($unlocked->all(), $locked->all());
        $this->assertSame([$old->code], $locked->sole()['payments']);
        $withLock = array_values(array_filter($queries, fn (string $sql) => str_contains($sql, self::LOCK_MARKER)));
        $this->assertCount(1, $withLock);
        $this->assertStringContainsString('from "payment_allocations"', $withLock[0]);
        $this->assertStringNotContainsString('join', $withLock[0]);
        // `ORDER BY id` dapat membuat MySQL mengunci lewat primary key.
        $this->assertStringNotContainsString('order by', $withLock[0]);
    }

    /**
     * Alokasi yang terbaca berkunci dapat lebih baru daripada snapshot, sehingga jurnalnya belum terlihat oleh
     * pembacaan tanpa kunci. Disimulasikan dengan mengosongkan pembacaan jurnal tanpa kunci; snapshot MySQL sendiri
     * tidak dapat dibuktikan di SQLite.
     */
    public function test_the_locked_check_reads_a_journal_it_cannot_see_yet_instead_of_calling_the_history_mixed(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->approve($this->receipt($invoice, 100, '15800'));
        $locked = null;

        $queries = $this->executedSql(function () use ($invoice, &$locked): void {
            $locked = $this->mixed()->invoices($invoice, locked: true);
        }, hideJournalsFromPlainReads: true);

        $this->assertTrue($locked->isEmpty(), json_encode($locked->all()));
        $this->assertCount(1, array_filter($queries, fn (string $sql) => str_contains($sql, 'from "journals"') && str_contains($sql, self::LOCK_MARKER)));
    }

    public function test_a_locked_check_needs_one_document(): void {
        $this->expectException(InvalidArgumentException::class);

        $this->mixed()->invoices(locked: true);
    }

    public function test_the_list_over_all_invoices_is_read_in_bounded_batches_without_changing_the_result(): void {
        $first    = $this->bookedSalesInvoice(1000, '15500');
        $second   = $this->bookedSalesInvoice(1000, '15500');
        $purchase = $this->bookedPurchaseInvoice(1000, '15500');
        $clean    = $this->bookedSalesInvoice(1000, '15500');
        $this->approve($this->receipt($clean, 100, '15800'));
        app(PaymentSettlementSwitch::class)->disable();
        // Pembayaran satu invoice sengaja diselingi invoice lain agar melintasi batas kelompok.
        $a = $this->approveLegacy($this->receipt($first, 100, '15800'));
        $b = $this->approveLegacy($this->receipt($second, 100, '15800'));
        $c = $this->approveLegacy($this->receipt($first->fresh(), 100, '15800'));
        $d = $this->approveLegacy($this->disbursement($purchase, 100, '15800'));
        $this->approve($this->receipt($this->bookedSalesInvoice(500_000, null, null), 100));
        $this->enableSettlement();
        $whole  = $this->mixed()->invoices();
        $small  = app()->make(MixedSettlementHistory::class, ['batch' => 1]);
        $result = null;

        $queries = $this->executedSql(function () use ($small, &$result): void {
            $result = $small->invoices();
        });

        $this->assertSame($whole->all(), $result->all());
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $purchase->id], $result->pluck('id')->all());
        $this->assertSame([$a->code, $c->code], $result->firstWhere('id', $first->id)['payments']);
        $this->assertSame([[$b->code], [$d->code]], [$result->firstWhere('id', $second->id)['payments'], $result->firstWhere('id', $purchase->id)['payments']]);
        $reads = array_filter($queries, fn (string $sql) => str_contains($sql, 'from "payment_allocations"'));
        // 5 alokasi atas invoice valas, satu per kelompok.
        $this->assertGreaterThanOrEqual(5, \count($reads));
        $this->assertSame([], array_values(array_filter($reads, fn (string $sql) => ! str_ends_with($sql, 'limit 1'))), 'Setiap pembacaan alokasi dibatasi.');
    }

    public function test_the_account_panel_explains_why_a_draft_on_a_mixed_invoice_would_be_rejected(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $old     = $this->payWithTheSwitchOff($invoice, 400);
        $draft   = $this->receipt($invoice->fresh(), 600, '15800');

        $this->expectException(PanelPreviewUnavailableException::class);
        $this->expectExceptionMessage($this->mixedMessage($old));

        app(PaymentEntryPanelSource::class)->previewContext($draft->fresh());
    }

    /**
     * SQL yang dijalankan `$action`. SQLite membuang klausa kunci, jadi grammar diganti agar kunci tampak sebagai penanda.
     *
     * @return list<string>
     */
    private function executedSql(Closure $action, bool $hideJournalsFromPlainReads = false): array {
        $connection = DB::connection();
        $original   = $connection->getQueryGrammar();
        $grammar    = new class($connection) extends SQLiteGrammar
        {
            public bool $hideJournals = false;

            public function compileSelect(Builder $query) {
                $sql = parent::compileSelect($query);

                return $this->hideJournals && $query->from === 'journals' && $query->lock === null ? str_replace(' where ', ' where 0 = 1 and ', $sql) : $sql;
            }

            protected function compileLock(Builder $query, $value) {
                return '/* for update */';
            }
        };
        $grammar->hideJournals = $hideJournalsFromPlainReads;
        $connection->setQueryGrammar($grammar);
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $action();

            return array_column($connection->getQueryLog(), 'query');
        } finally {
            $connection->disableQueryLog();
            $connection->setQueryGrammar($original);
        }
    }

    /** Pembayaran yang disetujui selagi sakelar mati (jurnal Fase 2), lalu sakelar dinyalakan lagi. */
    private function payWithTheSwitchOff(SalesInvoice $invoice, float $amount): PaymentEntry {
        app(PaymentSettlementSwitch::class)->disable();
        $payment = $this->approveLegacy($this->receipt($invoice, $amount, $invoice->currency_code === null ? null : '15800'));
        $this->assertNotNull(Journal::query()->withoutGlobalScopes()->where('posting_key', PaymentEntry::class . ":{$payment->id}:default")->first());
        $this->enableSettlement();

        return $payment;
    }

    private function mixed(): MixedSettlementHistory {
        return app(MixedSettlementHistory::class);
    }

    private function mixedMessage(PaymentEntry ...$payments): string {
        return __('finances/paymentAllocation.errors.settlement_history_mixed', ['payments' => implode(', ', array_map(fn (PaymentEntry $payment) => $payment->code, $payments))]);
    }

    private function assertMixed(callable $action, string $field, PaymentEntry $old): void {
        try {
            $action();
        } catch (InvalidAllocationException $exception) {
            $this->assertSame([$this->mixedMessage($old)], $exception->errors()[$field] ?? null, 'Galat: ' . json_encode($exception->errors()));
            $this->assertStringContainsString($old->code, $this->mixedMessage($old));

            return;
        }

        $this->fail("Seharusnya ditolak pada {$field}.");
    }
}
