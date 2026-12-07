<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\User\User;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * D-21 (Finance Fase 6, disetujui pemilik produk 4 Desember 2026): tanggal pembukuan Sales Invoice dan Purchase Invoice
 * adalah tanggal dokumen, bukan saat approve; dokumen bertanggal pada periode tertutup ditolak saat approve (hanya bila
 * `finance_enforce_fiscal_period` aktif), sebelum efek apa pun.
 */
class InvoiceBookingDateTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $receivable;
    private Account $sales;
    private Account $expenseHead;
    private Account $payable;
    private PurchaseOrder $purchaseOrder;
    private FiscalPeriodService $periods;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->receivable  = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->sales       = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->expenseHead = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->payable     = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->enableEnginePosting([
            'receivable' => $this->receivable,
            'revenue'    => $this->sales,
            'expense'    => $this->expenseHead,
            'payable'    => $this->payable,
        ]);

        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-BOOK-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));

        $this->periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subDays(40)->year, now()->year]) as $year) {
            $this->periods->generateYear($year);
        }
    }

    private function salesInvoice(string $date): SalesInvoice {
        return $this->makeSalesInvoice($this->receivable, $this->sales, ['date' => $date]);
    }

    private function purchaseInvoice(string $date): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => $date,
            'expanse_head_account_id' => $this->expenseHead->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id'             => ItemVariant::factory()->create()->id,
            'quantity'            => 2,
            'rate'                => 1000,
            'tax_rate'            => 10,
        ]);

        return $invoice->fresh();
    }

    private function approveSales(SalesInvoice $invoice): SalesInvoice {
        app(SalesInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    private function approvePurchase(PurchaseInvoice $invoice): PurchaseInvoice {
        app(PurchaseInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    private function periodOf(string $date): FiscalPeriod {
        return $this->periods->resolve($this->periods->bookingDate($date)) ?? $this->fail("Tidak ada periode untuk {$date}");
    }

    /** Hari pembukuan jurnal dokumen, dalam zona waktu perusahaan. */
    private function journalDay(SalesInvoice|PurchaseInvoice $invoice): string {
        $journal = Journal::query()->where('source_type', $invoice::class)->where('source_id', $invoice->id)->firstOrFail();

        return $this->periods->businessDay($journal->transaction_date);
    }

    private function assertNothingPostedFor(SalesInvoice|PurchaseInvoice $invoice): void {
        $this->assertSame(0, GeneralLedger::withTrashed()->where('referenceable_type', $invoice::class)->where('referenceable_id', $invoice->id)->count());
        $this->assertSame(0, GlPostingStatus::query()->where('referenceable_type', $invoice::class)->where('referenceable_id', $invoice->id)->count());
        $this->assertContains(FormStatus::SUBMITTED, $invoice->fresh()->status, 'Status dokumen tidak boleh berubah.');
    }

    /** Dua hari sebelum hari ini, selalu pada periode yang sudah dibuat di setUp. */
    private function pastDate(int $daysAgo = 35): string {
        return now()->subDays($daysAgo)->toDateString();
    }

    public function test_sales_invoice_is_booked_on_its_document_date_and_its_period(): void {
        $date    = $this->pastDate();
        $invoice = $this->approveSales($this->salesInvoice($date));

        $this->assertSame($this->periods->businessDay($invoice->date), $this->journalDay($invoice));
        $journal = Journal::query()->where('source_id', $invoice->id)->firstOrFail();
        $this->assertSame($this->periodOf($date)->id, $journal->fiscal_period_id, 'Jurnal masuk periode tanggal dokumen, bukan periode saat approve.');
        $this->assertNotSame($this->periods->businessDay(now()), $this->journalDay($invoice));
    }

    public function test_an_invoice_dated_just_after_midnight_in_the_company_timezone_is_booked_on_that_local_day(): void {
        // 00.30 WIB tanggal D = 17.30 UTC tanggal D-1: jurnal, periode, dan versi pajak membaca hari D (zona perusahaan).
        $day   = $this->periods->businessDay(now()->subDays(35));
        $local = CarbonImmutable::parse("{$day} 00:30:00", $this->periods->companyTimezone());
        $this->assertNotSame($day, $local->utc()->toDateString(), 'Skenario menuntut hari UTC berbeda.');

        $invoice = $this->approveSales($this->salesInvoice($local->utc()->toDateTimeString()));

        $this->assertSame($day, $this->journalDay($invoice));
        $this->assertSame($this->periodOf($day)->id, Journal::query()->where('source_id', $invoice->id)->firstOrFail()->fiscal_period_id);
    }

    public function test_purchase_invoice_is_booked_on_its_document_date_and_its_period(): void {
        $date    = $this->pastDate();
        $invoice = $this->approvePurchase($this->purchaseInvoice($date));

        $this->assertSame($this->periods->businessDay($invoice->date), $this->journalDay($invoice));
        $journal = Journal::query()->where('source_id', $invoice->id)->firstOrFail();
        $this->assertSame($this->periodOf($date)->id, $journal->fiscal_period_id);
    }

    public function test_return_invoices_follow_the_return_document_date_not_the_original(): void {
        $original     = $this->approveSales($this->salesInvoice($this->pastDate(35)));
        $originalItem = $original->items()->first();

        $return = $this->makeSalesInvoice($this->receivable, $this->sales, [
            'date'              => $this->pastDate(10),
            'return_against_id' => $original->id,
        ], ['quantity' => 1, 'return_against_item_id' => $originalItem->id]);
        $return = $this->approveSales($return);

        $this->assertSame($this->periods->businessDay($return->date), $this->journalDay($return));
        $this->assertNotSame($this->journalDay($original), $this->journalDay($return));
    }

    public function test_closed_periods_do_not_block_approval_when_enforcement_is_off(): void {
        $date = $this->pastDate();
        $this->grantFiscalPeriodPermissions($closer = User::factory()->create(), ['close_period']);
        $this->setCloseSequential(false);
        $this->softClosePeriodForTest($this->periodOf($date), $closer);

        $this->assertFalse((bool) FinanceSetting::current()->enforce_fiscal_period);
        $invoice = $this->approveSales($this->salesInvoice($date));

        $this->assertSame($this->periods->businessDay($invoice->date), $this->journalDay($invoice));
    }

    public function test_hard_closed_period_rejects_approval_before_any_effect(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();

        $sales    = $this->salesInvoice($date);
        $purchase = $this->purchaseInvoice($date);

        foreach ([[fn () => $this->approveSales($sales), $sales], [fn () => $this->approvePurchase($purchase), $purchase]] as [$attempt, $invoice]) {
            try {
                $attempt();
                $this->fail('Dokumen pada periode hard close harus ditolak saat approve.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('date', $e->errors());
                $this->assertStringContainsString($this->periodOf($date)->name, $e->errors()['date'][0]);
                $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
            }
            $this->assertNothingPostedFor($invoice);
        }
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_soft_closed_period_needs_the_post_in_soft_closed_permission_to_approve(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();

        $invoice = $this->salesInvoice($date);
        try {
            $this->approveSales($invoice);
            $this->fail('Pengguna tanpa izin tidak boleh menyetujui dokumen pada periode soft close.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('soft closed', $e->errors()['date'][0]);
        }
        $this->assertNothingPostedFor($invoice);

        $this->grantFiscalPeriodPermissions($this->user, ['post_in_soft_closed']);
        $approved = $this->approveSales($invoice);

        $journal = Journal::query()->where('source_id', $approved->id)->firstOrFail();
        $this->assertTrue($journal->posted_in_soft_closed);
    }

    public function test_a_document_dated_outside_every_period_is_rejected_when_enforcement_is_on(): void {
        $this->switchPeriodEnforcement();

        $invoice = $this->salesInvoice('2001-05-05');
        try {
            $this->approveSales($invoice);
            $this->fail('Tanggal dokumen tanpa periode harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2001-05-05', $e->errors()['date'][0]);
        }
        $this->assertNothingPostedFor($invoice);
    }

    public function test_an_open_period_is_approved_normally_with_enforcement_on(): void {
        $this->switchPeriodEnforcement();
        Auth::logout();

        $invoice = $this->approveSales($this->salesInvoice($this->pastDate()));

        $this->assertSame($this->periods->businessDay($invoice->date), $this->journalDay($invoice));
        $this->assertFalse(Journal::query()->where('source_id', $invoice->id)->firstOrFail()->posted_in_soft_closed);
    }
}
