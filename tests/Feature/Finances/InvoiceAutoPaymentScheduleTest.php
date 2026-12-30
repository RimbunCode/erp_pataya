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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /**
     * Pelanggan/pemasok minimal (faktur wajib punya pihak, keputusan 13 Desember 2026); tanpa factory karena tabel
     * `suppliers` bersarang dan `countries` tidak di-seed (negara dibuat seperlunya).
     *
     * @param  'customers'|'suppliers'  $table
     */
    private function makeParty(string $table): string {
        $id = (string) Str::ulid();
        DB::table('countries')->insertOrIgnore(['code' => 'ID', 'name' => 'Indonesia', 'created_at' => now(), 'updated_at' => now()]);
        DB::table($table)->insert(['id' => $id, 'name' => "Pihak {$id}", 'country_id' => 'ID', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function draftSalesInvoice(string $date): SalesInvoice {
        return $this->makeSalesInvoice($this->receivable, $this->sales, ['date' => $date, 'status' => [FormStatus::DRAFT], 'amount' => 2200, 'customer_id' => $this->makeParty('customers')]);
    }

    private function draftPurchaseInvoice(string $date): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => $date,
            'expanse_head_account_id' => $this->expense->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'supplier_id'             => $this->makeParty('suppliers'),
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

    /** Nilai mentah yang diharapkan: pukul 12.00 zona perusahaan pada `$day`, dalam zona penyimpanan (`app.timezone`). */
    private function storedNoon(string $day, string $companyTimezone): string {
        return CarbonImmutable::parse("{$day} 12:00:00", $companyTimezone)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /** Hari jatuh tempo jadwal dalam zona waktu perusahaan (cara umur membacanya). */
    private function dueDays(SalesInvoice|PurchaseInvoice $invoice): array {
        $timezone = app(FiscalPeriodService::class)->companyTimezone();

        return $invoice->paymentSchedules()->reorder()->orderBy('due_date')->get()
            ->map(fn (PaymentSchedule $schedule): string => CarbonImmutable::parse($schedule->getRawOriginal('due_date'), (string) config('app.timezone'))->setTimezone($timezone)->toDateString())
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
        // Nilai mentah (zona penyimpanan) mengunci aturan pukul 12.00 zona perusahaan (12.00 WIB = 05.00 UTC).
        $this->assertSame($this->storedNoon('2026-12-31', 'Asia/Jakarta'), $after->paymentSchedules()->first()->getRawOriginal('due_date'));
        $this->assertSame($this->storedNoon('2026-12-30', 'Asia/Jakarta'), $before->paymentSchedules()->first()->getRawOriginal('due_date'));
    }

    public function test_the_company_day_decides_for_a_timezone_behind_utc(): void {
        $this->useTimezone('America/Los_Angeles');
        // 03.00 UTC tanggal 12 Desember = 19.00 PST tanggal 11 Desember.
        $invoice = $this->draftPurchaseInvoice('2026-12-12 03:00:00');

        $this->submitPurchase($invoice);

        $this->assertSame(['2027-01-10'], $this->dueDays($invoice));
    }

    public function test_the_due_instant_reads_as_the_same_day_in_storage_time_for_offsets_within_twelve_hours(): void {
        $this->useTimezone('Asia/Jakarta');
        $invoice = $this->draftSalesInvoice('2026-10-01 08:00:00');

        $this->submitSales($invoice);

        $due = $invoice->paymentSchedules()->first()->due_date;
        $this->assertSame('2026-10-31', $due->copy()->setTimezone('Asia/Jakarta')->toDateString());
        $this->assertSame('2026-10-31', $due->copy()->setTimezone('UTC')->toDateString(), 'Pembacaan zona penyimpanan juga hari yang sama (selisih zona sampai 12 jam, seperti bookingDate).');
        $this->assertSame($this->storedNoon('2026-10-31', 'Asia/Jakarta'), $invoice->paymentSchedules()->first()->getRawOriginal('due_date'));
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

        // Pengajuan ulang faktur yang sudah diajukan ditolak (keputusan 13 Desember 2026); termin otomatis tetap satu.
        try {
            $this->submitSales($invoice->fresh());
            $this->fail('Pengajuan ulang harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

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

        $payment = $this->makePaymentEntry($invoice, $amount / 2, $this->receivable, $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash'), ['partyable_id' => $invoice->customer_id]);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $schedule = $invoice->paymentSchedules()->sole();
        $this->assertEqualsWithDelta($amount / 2, (float) $schedule->paid_amount, 0.01, 'Pembayaran mengisi termin otomatis.');
        $this->assertSame($dueBefore, $this->dueDays($invoice));
        $this->assertSame(['2026-10-31'], $dueBefore);
    }

    /**
     * Keputusan pemilik produk 10 Desember 2026: saat faktur ditolak, termin otomatis yang belum tersentuh dibuang
     * (tepat satu baris, deskripsi otomatis faktur itu, porsi 100, belum dibayar atau dikreditkan), sehingga pengajuan
     * ulang sesudah tanggal faktur diubah menghitung jatuh tempo dari tanggal baru.
     */
    public function test_rejecting_a_sales_invoice_discards_its_automatic_schedule_so_resubmission_uses_the_new_date(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        $this->submitSales($invoice);
        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));

        app(SalesInvoiceService::class)->onRejected($invoice->fresh());

        $this->assertSame(0, $invoice->paymentSchedules()->count(), 'Termin otomatis dibuang saat ditolak.');

        $invoice->fresh()->update(['date' => '2026-11-01', 'status' => [FormStatus::DRAFT]]);
        $this->submitSales($invoice->fresh());

        $this->assertSame(1, $invoice->paymentSchedules()->count());
        $this->assertSame(['2026-12-01'], $this->dueDays($invoice));
    }

    public function test_rejecting_a_purchase_invoice_discards_its_automatic_schedule_so_resubmission_uses_the_new_date(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftPurchaseInvoice('2026-10-01');
        $this->submitPurchase($invoice);
        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));

        app(PurchaseInvoiceService::class)->onRejected($invoice->fresh());

        $this->assertSame(0, $invoice->paymentSchedules()->count());

        $invoice->fresh()->update(['date' => '2026-11-01', 'status' => [FormStatus::DRAFT]]);
        $this->submitPurchase($invoice->fresh());

        $this->assertSame(['2026-12-01'], $this->dueDays($invoice));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invoiceSides(): array {
        return ['Sales Invoice' => [SalesInvoice::class], 'Purchase Invoice' => [PurchaseInvoice::class]];
    }

    private function draftOf(string $class, string $date): SalesInvoice|PurchaseInvoice {
        return $class === SalesInvoice::class ? $this->draftSalesInvoice($date) : $this->draftPurchaseInvoice($date);
    }

    private function rejectInvoice(SalesInvoice|PurchaseInvoice $invoice): void {
        $service = $invoice instanceof SalesInvoice ? app(SalesInvoiceService::class) : app(PurchaseInvoiceService::class);
        $service->onRejected($invoice->fresh());
    }

    private function addSchedule(SalesInvoice|PurchaseInvoice $invoice, float $portion, string $due, array $extra = []): PaymentSchedule {
        return PaymentSchedule::create([
            'payment_scheduleable_type' => $invoice::class,
            'payment_scheduleable_id'   => $invoice->id,
            'invoice_portion'           => $portion,
            'payment_amount'            => 2200 * $portion / 100,
            'paid_amount'               => 0,
            'for_internal'              => false,
            'due_date'                  => $due,
            ...$extra,
        ]);
    }

    #[DataProvider('invoiceSides')]
    public function test_rejection_keeps_a_user_schedule_with_another_description(string $class): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftOf($class, '2026-10-01');
        $this->addSchedule($invoice, 100, '2026-10-15 00:00:00', ['description' => 'Termin manual']);

        $this->rejectInvoice($invoice);

        $this->assertSame(['2026-10-15'], $this->dueDays($invoice));
    }

    #[DataProvider('invoiceSides')]
    public function test_rejection_keeps_a_user_schedule_without_a_description(string $class): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftOf($class, '2026-10-01');
        $this->addSchedule($invoice, 100, '2026-10-15 00:00:00');

        $this->rejectInvoice($invoice);

        $this->assertSame(1, $invoice->paymentSchedules()->count());
    }

    #[DataProvider('invoiceSides')]
    public function test_rejection_keeps_two_schedules_even_when_one_looks_automatic(string $class): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftOf($class, '2026-10-01');
        $label   = $class === SalesInvoice::class ? 'Sales Invoice' : 'Purchase Invoice';
        $invoice->update(['code' => 'INV-AUTO-1']);
        // Baris tampak-otomatis memenuhi semua syarat lain (porsi 100, belum dibayar); hanya syarat "tepat satu baris" yang
        // menahan penghapusan.
        $this->addSchedule($invoice, 100, '2026-10-31 12:00:00', ['description' => "Auto generated from {$label} INV-AUTO-1"]);
        $this->addSchedule($invoice, 0, '2026-11-30 12:00:00');

        $this->rejectInvoice($invoice);

        $this->assertSame(2, $invoice->paymentSchedules()->count());
    }

    #[DataProvider('invoiceSides')]
    public function test_rejection_keeps_an_automatic_looking_schedule_that_is_paid_or_credited(string $class): void {
        $this->useTimezone('UTC');
        $label = $class === SalesInvoice::class ? 'Sales Invoice' : 'Purchase Invoice';

        foreach ([['paid_amount' => 100], ['credited_amount' => 100]] as $extra) {
            $invoice = $this->draftOf($class, '2026-10-01');
            $invoice->update(['code' => 'INV-' . strtoupper(substr(md5(serialize($extra)), 0, 6))]);
            $this->addSchedule($invoice, 100, '2026-10-31 12:00:00', ['description' => "Auto generated from {$label} {$invoice->code}", ...$extra]);

            $this->rejectInvoice($invoice);

            $this->assertSame(1, $invoice->paymentSchedules()->count(), json_encode($extra));
        }
    }

    #[DataProvider('invoiceSides')]
    public function test_rejection_keeps_an_automatic_looking_schedule_of_another_document_or_a_partial_portion(string $class): void {
        $this->useTimezone('UTC');
        $label = $class === SalesInvoice::class ? 'Sales Invoice' : 'Purchase Invoice';

        $other = $this->draftOf($class, '2026-10-01');
        $this->addSchedule($other, 100, '2026-10-31 12:00:00', ['description' => "Auto generated from {$label} LAIN-1"]);
        $this->rejectInvoice($other);
        $this->assertSame(1, $other->paymentSchedules()->count(), 'Kode dokumen lain.');

        $partial = $this->draftOf($class, '2026-10-01');
        $partial->update(['code' => 'INV-PART-1']);
        $this->addSchedule($partial, 60, '2026-10-31 12:00:00', ['description' => "Auto generated from {$label} INV-PART-1"]);
        $this->rejectInvoice($partial);
        $this->assertSame(1, $partial->paymentSchedules()->count(), 'Porsi bukan 100.');
    }

    public function test_rejection_leaves_other_invoices_schedules_alone(): void {
        $this->useTimezone('UTC');
        $rejected = $this->draftSalesInvoice('2026-10-01');
        $other    = $this->draftSalesInvoice('2026-10-02');
        $this->submitSales($rejected);
        $this->submitSales($other);

        $this->rejectInvoice($rejected);

        $this->assertSame(0, $rejected->paymentSchedules()->count());
        $this->assertSame(['2026-11-01'], $this->dueDays($other));
    }

    /**
     * `Submitable::amend()` (dipanggil `Controller::amend`, bukan `SalesInvoiceService::amend`) menyalin semua baris termin
     * dokumen asal, termasuk termin otomatis. Revisi yang tanggalnya diubah tetap memakai jatuh tempo
     * lama (batas yang diketahui; amend sengaja tidak diubah, keputusan pemilik produk 10 Desember 2026).
     */
    public function test_amending_a_sales_invoice_copies_its_automatic_schedule_with_the_old_due_date(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        $this->submitSales($invoice);
        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));

        $invoice->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $invoice->fresh()->amend();
        $revision->update(['date' => '2026-11-01']);

        $this->assertNotSame($invoice->id, $revision->id);
        $this->assertSame(['2026-10-31'], $this->dueDays($revision), 'Termin otomatis disalin apa adanya.');
        $this->assertSame(1, $revision->paymentSchedules()->count());
        $this->assertSame(1, $invoice->paymentSchedules()->count(), 'Dokumen asal tidak berubah.');
    }

    /**
     * Karakterisasi: salinan termin otomatis pada revisi hasil amend bertuliskan kode dokumen asal, sedangkan revisi
     * berkode lain, jadi saat revisi ditolak salinan itu tidak dibuang dan pengajuan ulang memakai jatuh tempo lama.
     */
    public function test_rejecting_an_amended_revision_does_not_discard_the_copied_automatic_schedule(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        $this->submitSales($invoice);

        $invoice->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $invoice->fresh()->amend();
        $this->assertNotSame($invoice->fresh()->code, $revision->code);
        $this->submitSales($revision->fresh());
        app(SalesInvoiceService::class)->onRejected($revision->fresh());

        $this->assertSame(1, $revision->paymentSchedules()->count(), 'Salinan berkode dokumen asal tidak dibuang.');

        $revision->fresh()->update(['date' => '2026-11-01', 'status' => [FormStatus::DRAFT]]);
        $this->submitSales($revision->fresh());

        $this->assertSame(['2026-10-31'], $this->dueDays($revision));
    }

    public function test_amending_a_purchase_invoice_copies_its_automatic_schedule_with_the_old_due_date(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftPurchaseInvoice('2026-10-01');
        $this->submitPurchase($invoice);
        $this->assertSame(['2026-10-31'], $this->dueDays($invoice));

        $invoice->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $invoice->fresh()->amend();
        $revision->update(['date' => '2026-11-01']);

        $this->assertNotSame($invoice->id, $revision->id);
        $this->assertSame(['2026-10-31'], $this->dueDays($revision));
        $this->assertSame(1, $revision->paymentSchedules()->count());
        $this->assertSame(1, $invoice->paymentSchedules()->count());
    }

    public function test_a_stored_schedule_is_never_recalculated_on_submission_whatever_its_due_date(): void {
        $this->useTimezone('UTC');
        $invoice = $this->draftSalesInvoice('2026-10-01');
        // Mewakili dokumen yang diajukan sebelum perbaikan: jadwal tersimpan 30 hari sejak waktu pengajuan (10 Desember +
        // 30 hari). Jadwal tersimpan apa pun, otomatis lama atau isian pengguna, tidak dihitung ulang saat diajukan.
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

    public function test_submit_refuses_a_sales_invoice_without_a_customer(): void {
        $invoice = $this->draftSalesInvoice('2026-10-01');
        $invoice->forceFill(['customer_id' => null])->save();

        try {
            $this->submitSales($invoice->fresh());
            $this->fail('Faktur penjualan tanpa pelanggan harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('customer.id', $exception->errors());
        }
        $this->assertSame(0, $invoice->paymentSchedules()->count());
    }

    public function test_submit_refuses_a_purchase_invoice_without_a_supplier(): void {
        $invoice = $this->draftPurchaseInvoice('2026-10-01');
        $invoice->forceFill(['supplier_id' => null])->save();

        try {
            $this->submitPurchase($invoice->fresh());
            $this->fail('Faktur pembelian tanpa pemasok harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('supplier.id', $exception->errors());
        }
        $this->assertSame(0, $invoice->paymentSchedules()->count());
    }
}
