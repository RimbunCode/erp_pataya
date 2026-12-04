<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 6.5 (Requirement 5.9; keputusan pemilik produk 2 Desember 2026, K2): `PartyLedgerService::openItems`.
 * Jurnal invoice dibuat lewat `JournalService` dengan dokumen sebagai sumber (tanggal terkendali); pembayaran memakai
 * persetujuan sungguhan. Selama mata uang dasar dan data lengkap, jumlah `outstanding_base` harus sama dengan saldo pihak.
 */
class PartyOpenItemsTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, EnablesPaymentSettlement, RefreshDatabase;

    private Account $cash;
    private Account $receivable;
    private Account $payable;
    private Account $sales;
    private string $customerId;
    private string $supplierId;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'));

        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $this->payable    = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'payable');
        $this->sales      = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'payable' => $this->payable, 'revenue' => $this->sales]);

        $this->customerId = $this->makeCustomerId();
        $this->supplierId = $this->makeSupplierId();
    }

    public function test_open_invoices_are_listed_with_their_remaining_amount_and_add_up_to_the_balance(): void {
        $first  = $this->salesInvoice(1000, '2026-11-01');
        $second = $this->salesInvoice(500, '2026-11-02');
        $this->receive($first, 400, '2026-11-10');

        $items = $this->openItems('2026-11-30');

        $this->assertSame(['invoice', 'invoice'], array_column($items, 'kind'));
        $this->assertSame([$first->id, $second->id], array_column($items, 'document_id'));
        $this->assertSame(
            ['document_type' => SalesInvoice::class, 'code' => $first->code, 'date' => '2026-11-01', 'amount' => '1000.0000', 'allocated' => '400.0000', 'outstanding' => '600.0000', 'outstanding_base' => '600.0000'],
            array_intersect_key($items[0], array_flip(['document_type', 'code', 'date', 'amount', 'allocated', 'outstanding', 'outstanding_base'])),
        );
        $this->assertMatchesBalance('2026-11-30');

        $this->receive($first, 600, '2026-11-12');

        $this->assertSame([$second->id], array_column($this->openItems('2026-11-30'), 'document_id'), 'Invoice lunas tidak terbuka.');
        $this->assertMatchesBalance('2026-11-30');
    }

    public function test_a_past_date_reconstructs_the_state_of_that_day(): void {
        $invoice = $this->salesInvoice(1000, '2026-11-01');
        $this->receive($invoice, 400, '2026-11-10');
        $this->receive($invoice, 600, '2026-11-20');

        $this->assertSame([], $this->openItems('2026-10-31'));
        $this->assertSame(['1000.0000'], array_column($this->openItems('2026-11-09'), 'outstanding'));
        $this->assertSame(['600.0000'], array_column($this->openItems('2026-11-10'), 'outstanding'));
        $this->assertSame(['600.0000'], array_column($this->openItems('2026-11-19'), 'outstanding'));
        $this->assertSame([], $this->openItems('2026-11-20'));
        foreach (['2026-11-09', '2026-11-10', '2026-11-20'] as $day) {
            $this->assertMatchesBalance($day);
        }
    }

    public function test_an_allocation_reversed_later_still_counts_before_its_reversal_day(): void {
        $invoice = $this->salesInvoice(1000, '2026-11-01');
        $payment = $this->receive($invoice, 400, '2026-11-10');

        app(PaymentAllocationService::class)->reverse($payment->fresh(), CarbonImmutable::parse('2026-11-20', 'UTC'));

        $this->assertSame('600.0000', $this->itemOf($invoice, '2026-11-19')['outstanding']);
        $this->assertSame('1000.0000', $this->itemOf($invoice, '2026-11-20')['outstanding']);
    }

    /**
     * K-3 (keputusan pemilik produk 4 Desember 2026): alokasi hanya dihitung bila Payment Entry-nya tercatat di sub-ledger
     * pada `asOf`. Pembatalan lama men-soft-delete baris GL pembayaran (D-13), jadi untuk tanggal sebelum pembatalan open
     * item mengikuti saldo ledger walau `reversed_at` alokasinya masih hari pembatalan.
     */
    public function test_after_a_cancel_the_past_open_item_still_matches_the_past_balance(): void {
        $invoice = $this->salesInvoice(1000, '2026-11-01');
        $payment = $this->receive($invoice, 400, '2026-11-10');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame('2026-11-20', substr((string) DB::table('payment_allocations')->value('reversed_at'), 0, 10));
        foreach (['2026-11-15', '2026-11-30'] as $day) {
            $this->assertSame([['invoice', $invoice->id, '1000.0000', '1000.0000']], $this->summary($this->openItems($day)), $day);
            $this->assertMatchesBalance($day);
        }
    }

    /** K-3: pembayaran tanpa jurnal tidak mengurangi open item, karena saldo ledger juga tidak memuatnya. */
    public function test_an_allocation_of_a_payment_without_a_journal_is_not_counted(): void {
        $this->enableSettlement();
        $invoice = $this->salesInvoice(1000, '2026-11-01');
        $payment = $this->unlinkedPayment('receive', 600, '2026-11-10');

        app(PaymentAllocationService::class)->allocate($payment, [AllocationInput::for($invoice, 600)], fn (PaymentEntry $locked) => $locked->update(['status' => [FormStatus::PAID]]));

        $this->assertSame([['invoice', $invoice->id, '1000.0000', '1000.0000']], $this->summary($this->openItems('2026-11-30')));
        $this->assertSame('0.0000', $this->itemOf($invoice, '2026-11-30')['allocated']);
        $this->assertMatchesBalance('2026-11-30');
    }

    public function test_a_payment_dated_before_the_invoice_journal_is_an_advance_until_the_invoice_is_booked(): void {
        $invoice = $this->salesInvoice(1000, '2026-11-08');
        $payment = $this->receive($invoice, 400, '2026-11-05');

        $early = $this->openItems('2026-11-06');

        $this->assertSame([['advance', $payment->id, '400.0000', '-400.0000']], $this->summary($early));
        $this->assertMatchesBalance('2026-11-06');
        $this->assertSame([['invoice', $invoice->id, '600.0000', '600.0000']], $this->summary($this->openItems('2026-11-08')));
        $this->assertMatchesBalance('2026-11-08');
    }

    public function test_the_unallocated_part_of_a_payment_is_an_open_advance(): void {
        $this->enableSettlement();
        $invoice = $this->salesInvoice(1000, '2026-11-01');
        $payment = $this->unlinkedPayment('receive', 1500, '2026-11-10');
        $this->book($payment, $this->receivable, -1500, $this->customer(), '2026-11-10');

        app(PaymentAllocationService::class)->allocate($payment, [AllocationInput::for($invoice, 600)], fn (PaymentEntry $locked) => $locked->update(['status' => [FormStatus::PAID]]));

        $this->assertSame(
            [['invoice', $invoice->id, '400.0000', '400.0000'], ['advance', $payment->id, '900.0000', '-900.0000']],
            $this->summary($this->openItems('2026-11-30')),
        );
        $this->assertSame('1500.0000', $this->openItems('2026-11-30')[1]['amount']);
        $this->assertSame('600.0000', $this->openItems('2026-11-30')[1]['allocated']);
        $this->assertMatchesBalance('2026-11-30');
    }

    public function test_supplier_items_carry_the_opposite_sign(): void {
        $invoice = $this->purchaseInvoice(800, '2026-11-01');
        $this->disburse($invoice, 300, '2026-11-10');
        $advance = $this->unlinkedPayment('pay', 200, '2026-11-11');
        $this->book($advance, $this->payable, 200, $this->supplier(), '2026-11-11');

        $items = app(PartyLedgerService::class)->openItems($this->supplier(), '2026-11-30');

        $this->assertSame([['invoice', $invoice->id, '500.0000', '-500.0000'], ['advance', $advance->id, '200.0000', '200.0000']], $this->summary($items));
        $this->assertSame('-300.0000', app(PartyLedgerService::class)->balance($this->supplier(), '2026-11-30'));
        $this->assertSame([], $this->openItems('2026-11-30'), 'Item pemasok tidak bocor ke pelanggan.');
    }

    public function test_a_return_is_an_open_credit_until_it_is_refunded(): void {
        $original = $this->salesInvoice(1000, '2026-11-01');
        $return   = $this->salesInvoice(300, '2026-11-02', returnAgainst: $original);

        $this->assertSame(
            [['invoice', $original->id, '1000.0000', '1000.0000'], ['credit', $return->id, '300.0000', '-300.0000']],
            $this->summary($this->openItems('2026-11-05')),
        );
        $this->assertMatchesBalance('2026-11-05');

        $this->receive($return, 100, '2026-11-10', ['payment_type' => 'pay']);

        $this->assertSame('-200.0000', $this->itemOf($return, '2026-11-30')['outstanding_base']);
        $this->assertSame(['invoice', 'credit'], array_column($this->openItems('2026-11-30'), 'kind'), 'Pengembalian dana teralokasi penuh, bukan uang muka.');
        $this->assertMatchesBalance('2026-11-30');
    }

    /** Sebelum backfill alokasi (Task 9) pembayaran lama tidak punya baris alokasi: saldo bersihnya tetap sama. */
    public function test_a_legacy_payment_without_allocations_shows_both_sides_open(): void {
        $invoice = $this->salesInvoice(1000, '2026-11-01');
        $payment = $this->unlinkedPayment('receive', 400, '2026-11-10');
        $this->book($payment, $this->receivable, -400, $this->customer(), '2026-11-10');
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 400]);

        $this->assertSame(
            [['invoice', $invoice->id, '1000.0000', '1000.0000'], ['advance', $payment->id, '400.0000', '-400.0000']],
            $this->summary($this->openItems('2026-11-30')),
        );
        $this->assertMatchesBalance('2026-11-30');
    }

    public function test_unbooked_voided_foreign_party_and_manual_journal_rows_are_not_open_items(): void {
        $this->salesInvoice(100, '2026-11-01', booked: false);
        $voided = $this->salesInvoice(200, '2026-11-01');
        DB::table('journals')->where('source_id', $voided->id)->update(['status' => 'voided']);
        $other = $this->salesInvoice(300, '2026-11-01', booked: false);
        $this->book($other, $this->receivable, 300, ['type' => Customer::class, 'id' => $this->makeCustomerId()], '2026-11-01');
        $ownerless = $this->salesInvoice(400, '2026-11-01', booked: false);
        $this->book($ownerless, $this->receivable, 400, null, '2026-11-01');
        // Jurnal manual berpihak: masuk saldo, tetapi bukan open item (bukan invoice maupun pembayaran).
        $this->book(null, $this->receivable, 50, $this->customer(), '2026-11-01');

        $this->assertSame([], $this->openItems('2026-11-30'));
        $this->assertSame('50.0000', $this->balance('2026-11-30'));
    }

    public function test_open_items_work_on_an_invoice_and_a_receipt_posted_by_the_real_services(): void {
        $invoice = $this->makeSalesInvoice($this->receivable, $this->sales, ['customer_id' => $this->customerId]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        $booked = $this->balance('2026-12-31');
        $this->assertSame('invoice', $this->itemOf($invoice, '2026-12-31')['kind']);
        $this->assertSame($booked, $this->itemOf($invoice, '2026-12-31')['outstanding_base']);

        $this->receive($invoice->fresh(), 1, '2026-12-01');

        $this->assertMatchesBalance('2026-12-31');
    }

    public function test_an_invalid_date_or_party_is_rejected(): void {
        $this->expectException(InvalidArgumentException::class);

        $this->openItems('31-11-2026');
    }

    // ------------------------------------------------------------------ pembantu

    /**
     * @return array{type: string, id: string}
     */
    private function customer(): array {
        return ['type' => Customer::class, 'id' => $this->customerId];
    }

    /**
     * @return array{type: string, id: string}
     */
    private function supplier(): array {
        return ['type' => Supplier::class, 'id' => $this->supplierId];
    }

    private function salesInvoice(float $amount, string $date, ?SalesInvoice $returnAgainst = null, bool $booked = true): SalesInvoice {
        $invoice = $this->makeUnpaidSalesInvoice($amount);
        DB::table('sales_invoices')->where('id', $invoice->id)->update([
            'customer_id' => $this->customerId, 'date' => "{$date} 08:00:00", 'return_against_id' => $returnAgainst?->id,
        ]);
        if ($booked) {
            $this->book($invoice, $this->receivable, $returnAgainst === null ? $amount : -$amount, $this->customer(), $date);
        }

        return $invoice->fresh();
    }

    private function purchaseInvoice(float $amount, string $date): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice($amount);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['supplier_id' => $this->supplierId, 'date' => "{$date} 08:00:00"]);
        $this->book($invoice, $this->payable, -$amount, $this->supplier(), $date);

        return $invoice->fresh();
    }

    /**
     * Jurnal dua baris dengan dokumen sebagai sumber: akun kontrol (debit bila `$amount` positif) lawan penjualan.
     *
     * @param  array{type: string, id: string}|null  $party
     */
    private function book(?Model $source, Account $control, float $amount, ?array $party, string $date): Journal {
        $line = fn (Account $account, float $signed, Account $against, ?array $owner) => new JournalLineDraft(
            $account->id,
            debit: $signed > 0 ? $signed : 0,
            credit: $signed < 0 ? -$signed : 0,
            againstAccountId: $against->id,
            partyType: $owner['type'] ?? null,
            partyId: $owner['id'] ?? null,
        );

        return app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse("{$date} 08:00:00", 'UTC'),
            [$line($control, $amount, $this->sales, $party), $line($this->sales, -$amount, $control, null)],
            source: $source,
            branchId: $this->branch->id,
        ));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function receive(SalesInvoice $invoice, float $amount, string $date, array $extra = []): PaymentEntry {
        $payment = $this->makePaymentEntry($invoice, $amount, $this->receivable, $this->cash, [
            'partyable_id' => $this->customerId, 'date' => CarbonImmutable::parse("{$date} 08:00:00", 'UTC'), ...$extra,
        ]);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    private function disburse(PurchaseInvoice $invoice, float $amount, string $date): PaymentEntry {
        $payment = $this->makePaymentEntry($invoice, $amount, $this->cash, $this->payable, [
            'partyable_id' => $this->supplierId, 'date' => CarbonImmutable::parse("{$date} 08:00:00", 'UTC'),
        ]);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    /** Payment Entry tanpa `paymentable` (belum disetujui); jurnalnya dibuat terpisah oleh tes. */
    private function unlinkedPayment(string $type, float $amount, string $date): PaymentEntry {
        $template = $type === 'receive' ? $this->makeUnpaidSalesInvoice(1) : $this->makeUnpaidPurchaseInvoice(1);
        $accounts = $type === 'receive' ? [$this->receivable, $this->cash] : [$this->cash, $this->payable];

        return $this->makePaymentEntry($template, $amount, $accounts[0], $accounts[1], [
            'partyable_id'     => $type === 'receive' ? $this->customerId : $this->supplierId,
            'paymentable_type' => null,
            'paymentable_id'   => null,
            'date'             => CarbonImmutable::parse("{$date} 08:00:00", 'UTC'),
        ])->fresh();
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function openItems(string $asOf): array {
        return app(PartyLedgerService::class)->openItems($this->customer(), $asOf);
    }

    /**
     * @return array<string, string|null>
     */
    private function itemOf(Model $document, string $asOf): array {
        $item = collect($this->openItems($asOf))->firstWhere('document_id', $document->getKey());
        $this->assertNotNull($item, 'Dokumen tidak ada pada open item.');

        return $item;
    }

    /**
     * @param  list<array<string, string|null>>  $items
     * @return list<list<string|null>> jenis, dokumen, sisa, sisa dasar
     */
    private function summary(array $items): array {
        return array_map(fn (array $item): array => [$item['kind'], $item['document_id'], $item['outstanding'], $item['outstanding_base']], $items);
    }

    private function balance(string $asOf): string {
        return app(PartyLedgerService::class)->balance($this->customer(), $asOf);
    }

    private function assertMatchesBalance(string $asOf): void {
        $total = array_sum(array_map('floatval', array_column($this->openItems($asOf), 'outstanding_base')));

        $this->assertEqualsWithDelta((float) $this->balance($asOf), $total, 0.00001, "Open item tidak sama dengan saldo per {$asOf}.");
    }
}
