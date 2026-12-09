<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 13 (U-5-29, disetujui pemilik produk 6 Desember 2026): termin otomatis yang dibuat saat pengajuan
 * faktur tanpa jadwal pembayaran jatuh tempo 30 hari sesudah TANGGAL FAKTUR (hari kalender zona waktu perusahaan,
 * aturan hari yang sama dengan jurnal, kurs, dan pajak), bukan 30 hari sesudah waktu pengajuan. Jadwal yang sudah diisi
 * pengguna tidak disentuh.
 */
class InvoiceAutoPaymentScheduleTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private PurchaseOrder $purchaseOrder;
    private Account $receivable;
    private Account $sales;
    private Account $expense;
    private Account $payable;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class]);
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->sales      = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->expense    = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->payable    = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'revenue' => $this->sales, 'expense' => $this->expense, 'payable' => $this->payable]);
        // Hari pengajuan tetap, jauh dari tanggal faktur yang diuji.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));

        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-TERM-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));
    }

    private function useTimezone(string $timezone): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => $timezone]);
    }

    private function draftSalesInvoice(string $date): SalesInvoice {
        return $this->makeSalesInvoice($this->receivable, $this->sales, ['date' => $date, 'status' => [FormStatus::DRAFT], 'amount' => 2200]);
    }

    private function draftPurchaseInvoice(string $date): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => $date,
            'expanse_head_account_id' => $this->expense->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::DRAFT],
            'amount'                  => 2200,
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

    private function submitSales(SalesInvoice $invoice): void {
        app(SalesInvoiceService::class)->submit($invoice);
    }

    private function submitPurchase(PurchaseInvoice $invoice): void {
        app(PurchaseInvoiceService::class)->submit($invoice);
    }

    /** Hari jatuh tempo jadwal dalam zona waktu perusahaan (cara umur membacanya). */
    private function dueDays(SalesInvoice|PurchaseInvoice $invoice): array {
        $timezone = app(FiscalPeriodService::class)->companyTimezone();

        return $invoice->paymentSchedules()->reorder()->orderBy('due_date')->get()
            ->map(fn (PaymentSchedule $schedule): string => CarbonImmutable::parse($schedule->getRawOriginal('due_date'), 'UTC')->setTimezone($timezone)->toDateString())
            ->all();
    }

    /**
     * @return array<string, array{0: string, 1: string}> tanggal faktur => hari jatuh tempo yang diharapkan
     */
    public static function invoiceDates(): array {
        return [
            'lampau'         => ['2026-10-01', '2026-10-31'],
            'hari pengajuan' => ['2026-12-10', '2027-01-09'],
            'mendatang'      => ['2026-12-25', '2027-01-24'],
            'lintas tahun'   => ['2026-12-20', '2027-01-19'],
        ];
    }

    #[DataProvider('invoiceDates')]
    public function test_sales_invoice_without_schedules_falls_due_thirty_days_after_its_date(string $date, string $expectedDue): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice($date);

        $this->submitSales($invoice);

        $schedules = $invoice->paymentSchedules()->get();
        $this->assertCount(1, $schedules);
        $this->assertSame([$expectedDue], $this->dueDays($invoice));
        $this->assertSame(100.0, $schedules->first()->invoice_portion);
        $this->assertEqualsWithDelta(2200.0, $schedules->first()->payment_amount, 0.0001);
    }

    #[DataProvider('invoiceDates')]
    public function test_purchase_invoice_without_schedules_falls_due_thirty_days_after_its_date(string $date, string $expectedDue): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftPurchaseInvoice($date);

        $this->submitPurchase($invoice);

        $this->assertCount(1, $invoice->paymentSchedules()->get());
        $this->assertSame([$expectedDue], $this->dueDays($invoice));
    }

    public function test_the_company_day_of_an_instant_decides_the_due_date_on_both_sides_of_midnight(): void {
        $this->useTimezone('Asia/Jakarta');
        // 17.30 UTC tanggal 30 November = 00.30 WIB tanggal 1 Desember; 16.30 UTC = 23.30 WIB tanggal 30 November.
        $after  = $this->draftSalesInvoice('2026-11-30 17:30:00');
        $before = $this->draftSalesInvoice('2026-11-30 16:30:00');

        $this->submitSales($after);
        $this->submitSales($before);

        $this->assertSame(['2026-12-31'], $this->dueDays($after), 'Hari faktur 1 Desember zona perusahaan.');
        $this->assertSame(['2026-12-30'], $this->dueDays($before), 'Hari faktur 30 November zona perusahaan.');
    }

    public function test_the_company_day_decides_for_a_timezone_behind_utc(): void {
        $this->useTimezone('America/Los_Angeles');
        // 03.00 UTC tanggal 12 Desember = 19.00 PST tanggal 11 Desember.
        $invoice = $this->draftPurchaseInvoice('2026-12-12 03:00:00');

        $this->submitPurchase($invoice);

        $this->assertSame(['2027-01-10'], $this->dueDays($invoice));
    }

    public function test_the_due_instant_stays_on_the_company_day_when_read_back_in_storage_time(): void {
        $this->useTimezone('Asia/Jakarta');
        $invoice = $this->draftSalesInvoice('2026-10-01 08:00:00');

        $this->submitSales($invoice);

        $due = $invoice->paymentSchedules()->first()->due_date;
        $this->assertSame('2026-10-31', $due->copy()->setTimezone('Asia/Jakarta')->toDateString());
        $this->assertSame('2026-10-31', $due->copy()->setTimezone('UTC')->toDateString(), 'Pembacaan zona penyimpanan juga hari yang sama.');
    }

    public function test_a_schedule_filled_in_by_the_user_is_never_replaced(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        foreach ([[60, '2026-10-15 00:00:00'], [40, '2026-11-14 00:00:00']] as [$portion, $due]) {
            PaymentSchedule::create([
                'payment_scheduleable_type' => SalesInvoice::class,
                'payment_scheduleable_id'   => $invoice->id,
                'invoice_portion'           => $portion,
                'payment_amount'            => 2200 * $portion / 100,
                'paid_amount'               => 0,
                'for_internal'              => false,
                'due_date'                  => $due,
            ]);
        }

        $this->submitSales($invoice);

        $this->assertSame(['2026-10-15', '2026-11-14'], $this->dueDays($invoice));
        $this->assertEqualsWithDelta([1320.0, 880.0], $invoice->paymentSchedules()->reorder()->orderBy('due_date')->pluck('payment_amount')->all(), 0.0001);
    }

    public function test_a_user_schedule_that_does_not_total_one_hundred_percent_is_still_refused(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftPurchaseInvoice('2026-10-01');
        PaymentSchedule::create([
            'payment_scheduleable_type' => PurchaseInvoice::class,
            'payment_scheduleable_id'   => $invoice->id,
            'invoice_portion'           => 60,
            'payment_amount'            => 1320,
            'paid_amount'               => 0,
            'for_internal'              => false,
            'due_date'                  => '2026-10-15 00:00:00',
        ]);

        try {
            $this->submitPurchase($invoice);
            $this->fail('Total porsi 60% harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice_portion', $exception->errors());
        }

        $this->assertSame(1, $invoice->paymentSchedules()->count(), 'Tidak ada termin otomatis tambahan.');
    }

    public function test_a_second_submission_does_not_add_another_automatic_schedule(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');

        $this->submitSales($invoice);
        $this->submitSales($invoice->fresh());

        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));
    }

    public function test_payments_settle_the_automatic_schedule_and_leave_its_due_date_alone(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        $this->submitSales($invoice);
        $invoice   = $invoice->fresh();
        $schedule  = $invoice->paymentSchedules()->sole();
        $amount    = (float) $schedule->payment_amount;
        $dueBefore = $this->dueDays($invoice);

        $payment = $this->makePaymentEntry($invoice, $amount / 2, $this->receivable, $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash'));
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $schedule = $invoice->paymentSchedules()->sole();
        $this->assertEqualsWithDelta($amount / 2, (float) $schedule->paid_amount, 0.01, 'Pembayaran mengisi termin otomatis.');
        $this->assertSame($dueBefore, $this->dueDays($invoice));
        $this->assertSame(['2026-10-31'], $dueBefore);
    }

    /**
     * Batas yang diketahui (menunggu keputusan pemilik produk): termin otomatis dari pengajuan pertama tidak dihapus saat
     * faktur ditolak, jadi sesudah tanggal faktur diubah dan diajukan ulang jumlah termin sudah lebih dari nol dan jatuh
     * temponya tetap menurut tanggal lama. Test ini mengunci perilaku itu agar perubahannya disengaja.
     */
    public function test_an_automatic_schedule_survives_rejection_and_keeps_its_old_due_date_on_resubmission(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        $this->submitSales($invoice);
        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));

        app(SalesInvoiceService::class)->onRejected($invoice->fresh());
        $invoice->fresh()->update(['date' => '2026-11-01', 'status' => [FormStatus::DRAFT]]);
        $this->submitSales($invoice->fresh());

        $this->assertSame(1, $invoice->paymentSchedules()->count());
        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));
    }

    public function test_an_invoice_submitted_before_the_fix_is_not_recalculated(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        // Jadwal lama: 30 hari sejak waktu pengajuan (10 Desember + 30 hari).
        PaymentSchedule::create([
            'payment_scheduleable_type' => SalesInvoice::class,
            'payment_scheduleable_id'   => $invoice->id,
            'invoice_portion'           => 100,
            'payment_amount'            => 2200,
            'paid_amount'               => 0,
            'for_internal'              => false,
            'due_date'                  => now()->addDays(30),
        ]);

        $this->submitSales($invoice);

        $this->assertSame(['2027-01-09'], $this->dueDays($invoice));
    }
}
