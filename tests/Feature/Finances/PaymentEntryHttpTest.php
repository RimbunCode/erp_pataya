<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Events\Core\DocumentSubmitted;
use App\Http\Requests\Finances\PaymentEntryRequest;
use App\Models\Core\CoreSetting;
use App\Models\Core\Currency;
use App\Models\Finances\Account;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Hotfix Payment Entry lewat lapisan HTTP: default akun dari Purchase Invoice (Q2 a/b), validasi `paid_amount`
 * (Q9 b), guard `update` non-draft (Q10 a), dan pembatalan yang ditolak (Q5) melalui controller.
 */
class PaymentEntryHttpTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $cash;
    private Account $receivable;
    private Account $payable;
    private Account $bankA;
    private Account $bankB;
    private Account $groupBank;
    private Account $disabledBank;
    private Account $usdBank;

    protected function setUp(): void {
        parent::setUp();

        // SQLite test tidak punya json_overlaps (fungsi MySQL), yang dipakai `PaymentEntryController::create`
        // untuk mencari draft milik user; shim ini meniru irisan dua array JSON (pola DeliveryNoteReturnConnectionTest).
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', function (?string $a, ?string $b): int {
            $left  = json_decode($a ?? '[]', true) ?? [];
            $right = json_decode($b ?? '[]', true) ?? [];

            return array_intersect($left, $right) !== [] ? 1 : 0;
        }, 2);

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PaymentMethod::class, PostingProfile::class]);
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->payable    = $this->makeAccount('2100', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->bankA      = $this->makeAccount('1110', 'Bank A', 'asset', 'debit', 'bank');
        $this->bankB      = $this->makeAccount('1120', 'Bank B', 'asset', 'debit', 'bank');

        // Task 14.1: closure legacy dihapus; profil memetakan piutang/utang, kas dari Metode Pembayaran
        // (otomatis di makePaymentEntry).
        $this->enableEnginePosting(['receivable' => $this->receivable, 'payable' => $this->payable]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionWithPermission(): array {
        return [
            'permissions' => [
                PaymentEntry::class => [
                    0 => [
                        [
                            'model'        => PaymentEntry::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'cancel' => true, 'submit' => true],
                        ],
                    ],
                ],
                // Halaman buat-dari-faktur hanya memuat faktur yang boleh dibaca pengguna (pengetatan akses, 17 Desember 2026).
                SalesInvoice::class    => [0 => [['model' => SalesInvoice::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]],
                PurchaseInvoice::class => [0 => [['model' => PurchaseInvoice::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    private function http(): static {
        return $this
            ->withSession($this->sessionWithPermission())
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function receivePayload(PaymentEntry $payment, float $amount): array {
        return [
            'date'              => now()->toDateString(),
            'payment_type'      => 'receive',
            'party_type'        => 'customer',
            'paid_amount'       => $amount,
            'partyable'         => ['id' => $payment->partyable_id],
            'paymentable'       => ['id' => $payment->paymentable_id],
            'account_paid_from' => ['id' => $payment->account_paid_from_id],
            'account_paid_to'   => ['id' => $payment->account_paid_to_id],
        ];
    }

    private function applied(SalesInvoice $invoice, float $amount): PaymentEntry {
        $payment = $this->makePaymentEntry($invoice, $amount, $this->receivable, $this->cash);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    public function test_zero_paid_amount_is_rejected(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash);

        $response = $this->http()->post('/paymentEntries', $this->receivePayload($payment, 0));

        $response->assertSessionHasErrors('paid_amount');
        $this->assertSame(1, PaymentEntry::count());
    }

    public function test_paid_amount_above_outstanding_is_rejected(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash);

        $response = $this->http()->post('/paymentEntries', $this->receivePayload($payment, 1_000_000.5));

        $response->assertSessionHasErrors('paid_amount');
        $this->assertSame(1, PaymentEntry::count());
    }

    public function test_paid_amount_equal_to_outstanding_is_accepted(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash);

        $response = $this->http()->post('/paymentEntries', $this->receivePayload($payment, 1_000_000));

        $response->assertSessionDoesntHaveErrors('paid_amount');
        $this->assertSame(2, PaymentEntry::count());
    }

    public function test_outstanding_limit_accounts_for_earlier_payments(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->applied($invoice, 400_000);

        $this->http()->post('/paymentEntries', $this->receivePayload($payment, 600_001))->assertSessionHasErrors('paid_amount');
        $this->http()->post('/paymentEntries', $this->receivePayload($payment, 600_000))->assertSessionDoesntHaveErrors('paid_amount');
    }

    /**
     * Aturan `paid_amount` dievaluasi pada request nyata (closure batas atas membaca input request).
     *
     * @param  array<string, mixed>  $input
     */
    private function paidAmountPasses(array $input): bool {
        $request = PaymentEntryRequest::create('/paymentEntries', 'POST', $input);
        $request->setContainer(app());

        return Validator::make($request->all(), ['paid_amount' => $request->rules()['paid_amount']])->passes();
    }

    public function test_upper_limit_does_not_apply_to_internal_transfer(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000);
        $input   = ['party_type' => 'customer', 'paid_amount' => 5_000, 'paymentable' => ['id' => $invoice->id]];

        $this->assertFalse($this->paidAmountPasses([...$input, 'payment_type' => 'receive']), 'Kontrol: jumlah di atas sisa ditolak untuk tipe receive.');
        $this->assertTrue($this->paidAmountPasses([...$input, 'payment_type' => 'internal_transfer']), 'internal_transfer tidak terkena batas atas.');
    }

    public function test_upper_limit_on_a_return_document_is_its_open_credit(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000);
        $return  = $this->makeUnpaidSalesInvoice(1_000);
        SalesInvoice::whereKey($return->id)->update(['return_against_id' => $invoice->id]);
        $input = ['payment_type' => 'pay', 'party_type' => 'customer', 'paymentable' => ['id' => $return->id]];

        $this->assertTrue($this->paidAmountPasses([...$input, 'paid_amount' => 1_000]), 'Pengembalian dana sebesar kredit terbuka diterima.');
        $this->assertFalse($this->paidAmountPasses([...$input, 'paid_amount' => 1_001]), 'Di atas kredit terbuka ditolak saat disimpan.');
    }

    public function test_update_of_a_draft_payment_entry_succeeds_over_http(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash);

        $response = $this->http()->put('/paymentEntries/' . $payment->id, $this->receivePayload($payment, 250_000));

        $response->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(250_000, $payment->fresh()->paid_amount, 0.01);
    }

    public function test_update_of_a_paid_payment_entry_is_rejected_over_http(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->applied($invoice, 400_000);

        $response = $this->http()->put('/paymentEntries/' . $payment->id, $this->receivePayload($payment, 100_000));

        $response->assertSessionHasErrors('status');
        $this->assertEqualsWithDelta(400_000, $payment->fresh()->paid_amount, 0.01);
        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
    }

    public function test_cancel_over_http_reverses_the_invoice(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->applied($invoice, 400_000);

        $response = $this->http()->put('/paymentEntries/' . $payment->id . '/cancel');

        $response->assertSessionHasNoErrors();
        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertEqualsWithDelta(0, $invoice->fresh()->paid_amount, 0.01);
        $this->assertContains(FormStatus::UNPAID, $invoice->fresh()->status);
    }

    public function test_cancel_that_would_go_negative_is_rejected_and_rolled_back_over_http(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->applied($invoice, 400_000);
        SalesInvoice::whereKey($invoice->id)->update(['paid_amount' => 100_000]);
        $scheduleBefore = PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->value('paid_amount');

        $response = $this->http()->put('/paymentEntries/' . $payment->id . '/cancel');

        $response->assertSessionHasErrors('status');
        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $this->assertEqualsWithDelta(100_000, $invoice->fresh()->paid_amount, 0.01);
        $this->assertEquals($scheduleBefore, PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->value('paid_amount'));
        $this->assertSame(0, $this->ledgerOf($payment)->filter(fn ($row) => $row->deleted_at !== null)->count());
    }

    public function test_failure_after_schedule_allocation_rolls_back_over_http(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000, [50, 50]);
        $this->applied($invoice, 300_000);
        $second          = $this->applied($invoice, 500_000);
        $schedulesBefore = PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->orderBy('due_date')->pluck('paid_amount')->all();

        // Paksa galat pada simpan paymentable, yang terjadi setelah `allocateToSchedules` di `cancel`.
        Event::listen('eloquent.saving: ' . SalesInvoice::class, function (): void {
            throw new \RuntimeException('gagal setelah alokasi jadwal');
        });

        $this->withoutExceptionHandling();
        try {
            $this->http()->put('/paymentEntries/' . $second->id . '/cancel');
            $this->fail('Galat harus merambat.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('gagal setelah alokasi jadwal', $exception->getMessage());
        }

        $this->assertEquals($schedulesBefore, PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->orderBy('due_date')->pluck('paid_amount')->all());
        $this->assertEqualsWithDelta(800_000, $invoice->fresh()->paid_amount, 0.01);
        $this->assertContains(FormStatus::PAID, $second->fresh()->status);
    }

    public function test_submit_over_http_applies_once_and_second_submit_is_rejected(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash);

        $this->http()->put('/paymentEntries/' . $payment->id . '/submit')->assertSessionHasNoErrors();
        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $code = $payment->fresh()->code;

        $this->http()->put('/paymentEntries/' . $payment->id . '/submit')->assertSessionHasErrors('status');

        $this->assertSame($code, $payment->fresh()->code);
        $this->assertEqualsWithDelta(400_000, $invoice->fresh()->paid_amount, 0.01);
        $this->assertCount(2, $this->ledgerOf($payment));
    }

    public function test_sales_invoice_default_amount_is_the_outstanding_balance_and_is_accepted_on_store(): void {
        $bank    = $this->makeAccount('1110', 'Bank', 'asset', 'debit', 'bank');
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $method  = PaymentMethod::create(['name' => 'Transfer', 'default_account_id' => $bank->id]);
        PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->update(['payment_method_id' => $method->id]);
        $payment = $this->applied($invoice, 400_000);

        $response = $this->http()->get('/paymentEntries/create/salesInvoice/' . $invoice->id);

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('defaultData.paid_amount', fn ($value) => abs((float) $value - 600_000) < 0.01));

        $this->http()->post('/paymentEntries', $this->receivePayload($payment, 600_000))->assertSessionDoesntHaveErrors('paid_amount');
    }

    public function test_sales_invoice_default_amount_is_capped_by_the_invoice_outstanding(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $this->applied($invoice, 400_000);
        // Data tidak konsisten: sisa jadwal (600.000) melebihi sisa faktur (200.000).
        SalesInvoice::whereKey($invoice->id)->update(['paid_amount' => 800_000]);

        $response = $this->http()->get('/paymentEntries/create/salesInvoice/' . $invoice->id);

        $response->assertInertia(fn ($page) => $page->where('defaultData.paid_amount', fn ($value) => abs((float) $value - 200_000) < 0.01));
    }

    public function test_default_amount_skips_fully_paid_schedules_and_future_installments(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000, [50, 50]);
        $this->applied($invoice, 500_000);

        $response = $this->http()->get('/paymentEntries/create/salesInvoice/' . $invoice->id);

        // Jadwal pertama lunas dilewati; jadwal kedua belum jatuh tempo (idx > 0) sehingga tidak ikut.
        $response->assertInertia(fn ($page) => $page->where('defaultData.paid_amount', fn ($value) => abs((float) $value) < 0.01));
    }

    public function test_purchase_invoice_default_amount_is_the_outstanding_balance(): void {
        $payable = $this->payable;
        $invoice = $this->makeUnpaidPurchaseInvoice(1_000_000);
        PurchaseInvoice::whereKey($invoice->id)->update(['credit_account_id' => $payable->id]);
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->cash, $payable);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $response = $this->http()->get('/paymentEntries/create/purchaseInvoice/' . $invoice->id);

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('defaultData.paid_amount', fn ($value) => abs((float) $value - 600_000) < 0.01));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Pihak harus pemilik invoice yang dibayar (Finance Fase 4, keputusan pemilik produk 3 Desember 2026)
    // ---------------------------------------------------------------------------------------------------------

    private function salesInvoiceOf(?string $customerId): SalesInvoice {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $customerId]);

        return $invoice->refresh();
    }

    private function purchaseInvoiceOf(?string $supplierId): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice(1_000_000);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['supplier_id' => $supplierId]);

        return $invoice->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPayload(string $paymentType, string $partyType, string $partyId, string $invoiceId, float $amount = 1000): array {
        return [
            'date'         => now()->toDateString(),
            'payment_type' => $paymentType,
            'party_type'   => $partyType,
            'paid_amount'  => $amount,
            'partyable'    => ['id' => $partyId],
            'paymentable'  => ['id' => $invoiceId],
        ];
    }

    private function ownerMessage(string $locale = 'en'): string {
        return trans('finances/paymentEntry.errors.party_not_invoice_owner', [], $locale);
    }

    public function test_store_rejects_a_customer_who_does_not_own_the_sales_invoice(): void {
        $invoice = $this->salesInvoiceOf($this->makeCustomerId());

        $response = $this->http()->post('/paymentEntries', $this->paymentPayload('receive', 'customer', $this->makeCustomerId(), $invoice->id));

        $response->assertSessionHasErrors(['partyable' => $this->ownerMessage()]);
        $this->assertSame(0, PaymentEntry::count());
    }

    public function test_store_rejects_a_supplier_who_does_not_own_the_purchase_invoice(): void {
        $invoice = $this->purchaseInvoiceOf($this->makeSupplierId());

        $response = $this->http()->post('/paymentEntries', $this->paymentPayload('pay', 'supplier', $this->makeSupplierId(), $invoice->id));

        $response->assertSessionHasErrors(['partyable' => $this->ownerMessage()]);
        $this->assertSame(0, PaymentEntry::count());
    }

    public function test_store_accepts_the_owner_of_the_invoice_and_invoices_without_an_owner(): void {
        $customerId = $this->makeCustomerId();
        $supplierId = $this->makeSupplierId();

        $this->http()->post('/paymentEntries', $this->paymentPayload('receive', 'customer', $customerId, $this->salesInvoiceOf($customerId)->id))->assertSessionHasNoErrors();
        $this->http()->post('/paymentEntries', $this->paymentPayload('pay', 'supplier', $supplierId, $this->purchaseInvoiceOf($supplierId)->id))->assertSessionHasNoErrors();
        // Invoice tanpa pelanggan: tidak ada yang bisa dibandingkan, tidak ditolak oleh aturan ini.
        $this->http()->post('/paymentEntries', $this->paymentPayload('receive', 'customer', $this->makeCustomerId(), $this->salesInvoiceOf(null)->id))->assertSessionHasNoErrors();

        $this->assertSame(3, PaymentEntry::count());
    }

    public function test_update_rejects_a_party_who_does_not_own_the_invoice_and_keeps_the_draft(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->salesInvoiceOf($customerId);
        $payment    = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId]);

        $response = $this->http()->put('/paymentEntries/' . $payment->id, $this->paymentPayload('receive', 'customer', $this->makeCustomerId(), $invoice->id, 250_000));

        $response->assertSessionHasErrors(['partyable' => $this->ownerMessage()]);
        $this->assertSame($customerId, $payment->fresh()->partyable_id);
        $this->assertEqualsWithDelta(400_000, $payment->fresh()->paid_amount, 0.01);
    }

    public function test_the_service_rejects_a_foreign_party_even_without_the_request(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->salesInvoiceOf($customerId);
        $payment    = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash, ['partyable_id' => $customerId]);
        $data       = $this->paymentPayload('receive', 'customer', $this->makeCustomerId(), $invoice->id);
        $service    = app(PaymentEntryService::class);

        foreach (['create' => fn () => $service->create($data), 'update' => fn () => $service->update($payment, $data)] as $name => $call) {
            try {
                $call();
                $this->fail("{$name} harus ditolak.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('partyable', $exception->errors(), $name);
            }
        }

        $this->assertSame(1, PaymentEntry::count());
        $this->assertSame($customerId, $payment->fresh()->partyable_id);
        $this->assertSame(1, DB::transactionLevel(), 'Penolakan tidak boleh meninggalkan transaksi terbuka (1 = transaksi RefreshDatabase).');
    }

    public function test_the_ownership_rule_does_not_apply_to_internal_transfer(): void {
        $invoice = $this->salesInvoiceOf($this->makeCustomerId());
        $input   = $this->paymentPayload('internal_transfer', 'customer', $this->makeCustomerId(), $invoice->id);
        $errors  = function (array $data): array {
            $request = PaymentEntryRequest::create('/paymentEntries', 'POST', $data);
            $request->setContainer(app());

            return Validator::make($request->all(), ['partyable' => $request->rules()['partyable']])->errors()->get('partyable');
        };

        // internal_transfer ditolak oleh aturannya sendiri (R-2), bukan oleh aturan pemilik invoice.
        $this->assertSame([trans('finances/paymentEntry.errors.internal_transfer_party')], $errors($input));
        $this->assertSame([$this->ownerMessage()], $errors([...$input, 'payment_type' => 'receive']), 'Kontrol: tipe receive diperiksa.');
    }

    public function test_the_ownership_error_is_translated(): void {
        $this->assertNotSame('finances/paymentEntry.errors.party_not_invoice_owner', $this->ownerMessage('en'));
        $this->assertNotSame('finances/paymentEntry.errors.party_not_invoice_owner', $this->ownerMessage('id'));
        $this->assertNotSame($this->ownerMessage('en'), $this->ownerMessage('id'));
    }

    /**
     * Query Builder meratakan nilai array pada `where` (aturan exists) dan pada binding UPDATE: `paymentable.id`
     * berbentuk array tidak boleh dipakai untuk menyimpan invoice milik pihak lain.
     */
    public function test_an_array_invoice_id_cannot_bypass_the_ownership_rule(): void {
        $customerId = $this->makeCustomerId();
        $own        = $this->salesInvoiceOf($customerId);
        $foreign    = $this->salesInvoiceOf($this->makeCustomerId());
        $payment    = $this->makePaymentEntry($own, 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId]);
        $data       = [...$this->paymentPayload('receive', 'customer', $customerId, $own->id, 250_000), 'paymentable' => ['id' => [$foreign->id]]];

        $response = $this->http()->put('/paymentEntries/' . $payment->id, $data);

        $this->assertSame($own->id, $payment->fresh()->paymentable_id, 'Invoice pada draft tidak boleh berpindah.');
        // Aturan id menolak array lebih dulu; pemeriksaan pemilik di service diuji di bawah sebagai lapisan kedua.
        $response->assertSessionHasErrors('paymentable.id');

        try {
            app(PaymentEntryService::class)->update($payment, $data);
            $this->fail('update harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('partyable', $exception->errors());
        }
        $this->assertSame($own->id, $payment->fresh()->paymentable_id);
    }

    // ---------------------------------------------------------------------------------------------------------
    // R-1: aturan pemilik invoice diperiksa lagi saat disetujui (keputusan pemilik produk 3 Desember 2026)
    // ---------------------------------------------------------------------------------------------------------

    private function approvalMessage(string $locale = 'en'): string {
        return trans('finances/paymentEntry.errors.party_not_invoice_owner_approval', [], $locale);
    }

    private function assertNothingWasApplied(PaymentEntry $payment, SalesInvoice|PurchaseInvoice $invoice, string $code, int $level): void {
        $fresh = $payment->fresh();
        $this->assertContains(FormStatus::DRAFT, $fresh->status);
        $this->assertSame($code, $fresh->code, 'Kode tidak boleh berganti.');
        $this->assertSame(0, Journal::query()->count());
        $this->assertSame(0, DB::table('general_ledgers')->count());
        $this->assertEqualsWithDelta(0, (float) $invoice->fresh()->paid_amount, 0.01);
        $this->assertEqualsWithDelta(0, (float) PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->sum('paid_amount'), 0.01);
        $this->assertSame($level, DB::transactionLevel(), 'Tidak ada transaksi menggantung.');
    }

    public function test_submitting_a_draft_whose_party_is_not_the_invoice_owner_is_rejected_without_side_effects(): void {
        $invoice = $this->salesInvoiceOf($this->makeCustomerId());
        // Draft lama: pihak tidak sama dengan pelanggan faktur.
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash);
        $code    = $payment->code;
        $level   = DB::transactionLevel();

        $response = $this->http()->put('/paymentEntries/' . $payment->id . '/submit');

        $response->assertSessionHasErrors(['partyable' => $this->approvalMessage()]);
        $this->assertNothingWasApplied($payment, $invoice, $code, $level);
    }

    public function test_approval_rejects_a_foreign_supplier_and_a_party_of_the_wrong_type(): void {
        $supplierId = $this->makeSupplierId();
        $purchase   = $this->purchaseInvoiceOf($supplierId);
        $foreign    = $this->makePaymentEntry($purchase, 400_000, $this->cash, $this->payable);
        $customerId = $this->makeCustomerId();
        $sales      = $this->salesInvoiceOf($customerId);
        $wrongType  = $this->makePaymentEntry($sales, 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId, 'partyable_type' => Supplier::class]);
        $level      = DB::transactionLevel();

        foreach ([[$foreign, $purchase], [$wrongType, $sales]] as [$payment, $invoice]) {
            try {
                app(PaymentEntryService::class)->onApproved($payment->fresh());
                $this->fail('Persetujuan harus ditolak.');
            } catch (ValidationException $exception) {
                $this->assertSame([$this->approvalMessage()], $exception->errors()['partyable']);
            }
            $this->assertNothingWasApplied($payment, $invoice, $payment->code, $level);
        }
    }

    public function test_approval_applies_a_payment_by_the_owner_and_for_an_invoice_without_an_owner(): void {
        $customerId = $this->makeCustomerId();
        $owned      = $this->makePaymentEntry($this->salesInvoiceOf($customerId), 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId]);
        $ownerless  = $this->makePaymentEntry($this->salesInvoiceOf(null), 400_000, $this->receivable, $this->cash);

        foreach ([$owned, $ownerless] as $payment) {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        }
    }

    public function test_an_applied_mismatched_payment_can_still_be_canceled_but_its_amendment_cannot_be_approved(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->salesInvoiceOf($customerId);
        $payment    = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId]);
        app(PaymentEntryService::class)->onApproved($payment->fresh());
        // Data lama: sudah disetujui sebelum aturan ada, pihaknya tidak cocok.
        DB::table('payment_entries')->where('id', $payment->id)->update(['partyable_id' => $this->makeCustomerId()]);

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertEqualsWithDelta(0, (float) $invoice->fresh()->paid_amount, 0.01);

        $amended = $payment->fresh()->amend();
        try {
            app(PaymentEntryService::class)->submit($amended->fresh());
            $this->fail('Revisi dengan pihak tidak cocok harus ditolak saat diajukan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('partyable', $exception->errors());
        }
        $this->assertContains(FormStatus::DRAFT, $amended->fresh()->status);
        $this->assertEqualsWithDelta(0, (float) $invoice->fresh()->paid_amount, 0.01);
    }

    public function test_the_approval_ownership_error_is_translated(): void {
        $this->assertNotSame('finances/paymentEntry.errors.party_not_invoice_owner_approval', $this->approvalMessage('en'));
        $this->assertNotSame('finances/paymentEntry.errors.party_not_invoice_owner_approval', $this->approvalMessage('id'));
        $this->assertNotSame($this->approvalMessage('en'), $this->approvalMessage('id'));
    }

    // ---------------------------------------------------------------------------------------------------------
    // K-2: pihak yang tidak diisi diambil dari pemilik invoice (keputusan pemilik produk 4 Desember 2026)
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function paymentDirections(): array {
        return ['receive' => ['receive'], 'pay' => ['pay']];
    }

    /**
     * @return array{0: SalesInvoice|PurchaseInvoice, 1: array{party_type: string, partyable_type: string, partyable_id: string}}
     */
    private function ownedInvoice(string $paymentType): array {
        if ($paymentType === 'pay') {
            $ownerId = $this->makeSupplierId();

            return [$this->purchaseInvoiceOf($ownerId), ['party_type' => 'supplier', 'partyable_type' => Supplier::class, 'partyable_id' => $ownerId]];
        }

        $ownerId = $this->makeCustomerId();

        return [$this->salesInvoiceOf($ownerId), ['party_type' => 'customer', 'partyable_type' => Customer::class, 'partyable_id' => $ownerId]];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function partylessPayload(string $paymentType, string $invoiceId, array $extra = []): array {
        return ['date' => now()->toDateString(), 'payment_type' => $paymentType, 'paid_amount' => 1000, 'paymentable' => ['id' => $invoiceId], ...$extra];
    }

    /**
     * Keputusan pemilik produk 26 Desember 2026, no. 1: sakelar alokasi mati (bawaan) = pembayaran valas ditolak.
     */
    #[DataProvider('paymentDirections')]
    public function test_a_foreign_currency_payment_is_rejected_while_allocation_is_off(string $paymentType): void {
        foreach (['IDR', 'USD'] as $code) {
            Currency::query()->withoutGlobalScopes()->updateOrCreate(['code' => $code], ['name' => $code, 'symbol' => $code, 'minor_unit' => 2]);
        }
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        [$invoice] = $this->ownedInvoice($paymentType);
        $message   = __('finances/paymentEntry.errors.foreign_currency_switch_off', [], 'en');

        $this->http()->post(route('paymentEntries.store'), $this->partylessPayload($paymentType, $invoice->id, ['currency' => ['code' => 'USD'], 'exchange_rate' => 16000]))
            ->assertSessionHasErrors(['currency' => $message]);

        // Faktur valas yang dibayar dengan angka rupiah sama kelirunya.
        $invoice->forceFill(['currency_code' => 'USD'])->saveQuietly();
        $this->http()->post(route('paymentEntries.store'), $this->partylessPayload($paymentType, $invoice->id, ['currency' => ['code' => 'IDR']]))
            ->assertSessionHasErrors(['currency' => $message]);
        $this->assertSame(0, PaymentEntry::query()->count());

        // Draft lama ditolak saat diajukan dan saat disetujui, tanpa efek.
        $payment = $this->partylessDraft($invoice, ['currency_code' => 'USD']);
        foreach (['submit', 'onApproved'] as $action) {
            try {
                app(PaymentEntryService::class)->{$action}($payment->fresh());
                $this->fail("{$action} seharusnya ditolak.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('currency', $exception->errors());
            }
        }
        $this->assertSame([FormStatus::DRAFT], (array) $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->where('source_id', $payment->id)->count());
    }

    /**
     * @return array<string, string|null>
     */
    private function storedParty(string $paymentId): array {
        return (array) DB::table('payment_entries')->where('id', $paymentId)->first(['party_type', 'partyable_type', 'partyable_id']);
    }

    private const NO_PARTY = ['party_type' => null, 'partyable_type' => null, 'partyable_id' => null];

    /**
     * @param  array<string, mixed>  $extra
     */
    private function partylessDraft(SalesInvoice|PurchaseInvoice $invoice, array $extra = []): PaymentEntry {
        [$from, $to] = $invoice instanceof PurchaseInvoice ? [$this->cash, $this->payable] : [$this->receivable, $this->cash];

        return $this->makePaymentEntry($invoice, 400_000, $from, $to, ['partyable_id' => null, 'partyable_type' => null, ...$extra]);
    }

    #[DataProvider('paymentDirections')]
    public function test_store_without_a_party_takes_the_invoice_owner(string $paymentType): void {
        [$invoice, $party] = $this->ownedInvoice($paymentType);

        foreach ([[], ['party_type' => null, 'partyable' => null], ['party_type' => $party['party_type'], 'partyable' => ['id' => null]]] as $extra) {
            $this->http()->post('/paymentEntries', $this->partylessPayload($paymentType, $invoice->id, $extra))->assertSessionHasNoErrors();
        }

        $this->assertSame(3, PaymentEntry::count());
        foreach (PaymentEntry::query()->pluck('id') as $id) {
            $this->assertEquals($party, $this->storedParty($id));
        }
    }

    public function test_update_without_a_party_takes_the_owner_of_the_new_invoice(): void {
        [$first, $firstParty] = $this->ownedInvoice('receive');
        [$second, $party]     = $this->ownedInvoice('receive');
        $payment              = $this->makePaymentEntry($first, 1000, $this->receivable, $this->cash, ['partyable_id' => $firstParty['partyable_id']]);

        $this->http()->put('/paymentEntries/' . $payment->id, $this->partylessPayload('receive', $second->id))->assertSessionHasNoErrors();

        $this->assertEquals($party, $this->storedParty($payment->id));
    }

    #[DataProvider('paymentDirections')]
    public function test_the_service_fills_the_owner_on_create_and_update_without_the_request(string $paymentType): void {
        [$invoice, $party] = $this->ownedInvoice($paymentType);
        $service           = app(PaymentEntryService::class);

        $payment = $service->create($this->partylessPayload($paymentType, $invoice->id));
        $this->assertEquals($party, $this->storedParty($payment->id));

        DB::table('payment_entries')->where('id', $payment->id)->update(self::NO_PARTY);
        $service->update($payment, $this->partylessPayload($paymentType, $invoice->id));

        $this->assertEquals($party, $this->storedParty($payment->id));
    }

    public function test_an_invoice_without_an_owner_is_not_filled(): void {
        $invoice = $this->salesInvoiceOf(null);

        // Lewat HTTP pihak tetap wajib diisi pengguna seperti sebelumnya.
        $this->http()->post('/paymentEntries', $this->partylessPayload('receive', $invoice->id))->assertSessionHasErrors(['party_type', 'partyable']);
        $this->assertSame(0, PaymentEntry::count());

        $payment = app(PaymentEntryService::class)->create($this->partylessPayload('receive', $invoice->id));
        $this->assertNull($this->storedParty($payment->id)['partyable_id']);

        $draft = $this->partylessDraft($this->salesInvoiceOf(null));
        app(PaymentEntryService::class)->onApproved($draft->fresh());
        $this->assertContains(FormStatus::PAID, $draft->fresh()->status);
        $this->assertNull($this->storedParty($draft->id)['partyable_id']);
    }

    public function test_a_party_type_that_does_not_fit_the_payment_type_is_not_filled(): void {
        [$sales] = $this->ownedInvoice('receive');
        $return  = $this->salesInvoiceOf($this->makeCustomerId());
        DB::table('sales_invoices')->where('id', $return->id)->update(['return_against_id' => $sales->id]);

        $this->http()->post('/paymentEntries', $this->partylessPayload('receive', $sales->id, ['party_type' => 'supplier']))->assertSessionHasErrors('partyable');
        // Arah yang terbalik untuk dokumennya tidak diisi otomatis: `receive` atas retur penjualan.
        $this->http()->post('/paymentEntries', $this->partylessPayload('receive', $return->id, ['party_type' => 'customer']))->assertSessionHasErrors('partyable');

        $this->assertSame(0, PaymentEntry::count());
    }

    #[DataProvider('paymentDirections')]
    public function test_approving_an_old_draft_without_a_party_fills_the_owner_before_posting(string $paymentType): void {
        [$invoice, $party] = $this->ownedInvoice($paymentType);
        $payment           = $this->partylessDraft($invoice);

        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $this->assertEquals($party, $this->storedParty($payment->id));
        $control = $paymentType === 'pay' ? $this->payable : $this->receivable;
        $line    = DB::table('general_ledgers')->where('referenceable_id', $payment->id)->where('account_id', $control->id)->first(['partyable_type', 'partyable_id']);
        $this->assertSame([$party['partyable_type'], $party['partyable_id']], [$line->partyable_type, $line->partyable_id]);
    }

    /** Keputusan pemilik produk 4 Desember 2026 (R2): arah retur sudah diputuskan, jadi pihaknya ikut diisi (K-2). */
    public function test_approving_a_partyless_refund_of_a_return_fills_the_owner(): void {
        [$original] = $this->ownedInvoice('receive');
        $customerId = $this->makeCustomerId();
        $return     = $this->salesInvoiceOf($customerId);
        DB::table('sales_invoices')->where('id', $return->id)->update(['return_against_id' => $original->id]);
        $payment = $this->partylessDraft($return->fresh(), ['payment_type' => 'pay']);

        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $this->assertEquals(['party_type' => 'customer', 'partyable_type' => Customer::class, 'partyable_id' => $customerId], $this->storedParty($payment->id));
    }

    public function test_a_rejected_approval_does_not_keep_the_filled_party(): void {
        [$invoice] = $this->ownedInvoice('receive');
        $payment   = $this->partylessDraft($invoice, ['paid_amount' => 2_000_000]);

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Persetujuan harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('paid_amount', $exception->errors());
        }

        $this->assertSame(self::NO_PARTY, $this->storedParty($payment->id));
    }

    // ---------------------------------------------------------------------------------------------------------
    // R-2: internal_transfer tidak membawa pihak maupun dokumen yang dibayar (keputusan pemilik produk 3 Desember 2026)
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Isian persis yang dikirim form untuk internal_transfer: field pihak disembunyikan, `party_type` dan
     * `payment_method` bernilai null, akun asal dan tujuan dipilih (T-4).
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function transferPayload(array $extra = []): array {
        return [
            'date'              => now()->toDateString(),
            'payment_type'      => 'internal_transfer',
            'party_type'        => null,
            'payment_method'    => null,
            'paid_amount'       => 1000,
            'account_paid_from' => ['id' => $this->bankA->id],
            'account_paid_to'   => ['id' => $this->bankB->id],
            ...$extra,
        ];
    }

    private function transferMessage(string $locale = 'en'): string {
        return trans('finances/paymentEntry.errors.internal_transfer_party', [], $locale);
    }

    private function assertCarriesNoParty(PaymentEntry $payment): void {
        $row = (array) DB::table('payment_entries')->where('id', $payment->id)->first(['party_type', 'partyable_type', 'partyable_id', 'paymentable_type', 'paymentable_id']);
        $this->assertSame(['party_type' => null, 'partyable_type' => null, 'partyable_id' => null, 'paymentable_type' => null, 'paymentable_id' => null], $row);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function emptyTransferValues(): array {
        return [
            'tanpa field'     => [[]],
            'null'            => [['partyable' => null, 'paymentable' => null]],
            'string kosong'   => [['party_type' => '', 'partyable' => '', 'paymentable' => '']],
            'array kosong'    => [['partyable' => [], 'paymentable' => []]],
            'objek id kosong' => [['partyable' => ['id' => null], 'paymentable' => ['id' => '']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('emptyTransferValues')]
    public function test_an_internal_transfer_without_party_is_saved_as_a_draft(array $values): void {
        $response = $this->http()->post('/paymentEntries', $this->transferPayload($values));

        $response->assertSessionHasNoErrors();
        $payment = PaymentEntry::query()->firstOrFail();
        $response->assertRedirect(route('paymentEntries.show', $payment));
        $this->assertCarriesNoParty($payment);
        $this->http()->get('/paymentEntries/' . $payment->id)->assertOk();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function forbiddenTransferFields(): array {
        return ['party_type' => ['party_type'], 'partyable' => ['partyable'], 'paymentable' => ['paymentable']];
    }

    #[DataProvider('forbiddenTransferFields')]
    public function test_an_internal_transfer_rejects_a_filled_party_or_document_on_create_and_update(string $field): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->salesInvoiceOf($customerId);
        $payment    = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId]);
        $value      = ['party_type' => 'customer', 'partyable' => ['id' => $customerId], 'paymentable' => ['id' => $invoice->id]][$field];
        $data       = $this->transferPayload([$field => $value]);

        $this->http()->post('/paymentEntries', $data)->assertSessionHasErrors([$field => $this->transferMessage()]);
        $this->http()->put('/paymentEntries/' . $payment->id, $data)->assertSessionHasErrors([$field => $this->transferMessage()]);

        $service = app(PaymentEntryService::class);
        foreach (['create' => fn () => $service->create($data), 'update' => fn () => $service->update($payment, $data)] as $name => $call) {
            try {
                $call();
                $this->fail("{$name} harus ditolak.");
            } catch (ValidationException $exception) {
                $this->assertSame([$this->transferMessage()], $exception->errors()[$field] ?? null, $name);
            }
        }

        $this->assertSame(1, PaymentEntry::count());
        $this->assertSame('receive', $payment->fresh()->payment_type);
        $this->assertSame($invoice->id, $payment->fresh()->paymentable_id);
    }

    public function test_changing_a_draft_to_an_internal_transfer_clears_the_party_and_document(): void {
        $customerId = $this->makeCustomerId();
        $payment    = $this->makePaymentEntry($this->salesInvoiceOf($customerId), 400_000, $this->receivable, $this->cash, ['partyable_id' => $customerId, 'party_type' => 'customer']);

        $this->http()->put('/paymentEntries/' . $payment->id, $this->transferPayload())->assertSessionHasNoErrors();

        $this->assertSame('internal_transfer', $payment->fresh()->payment_type);
        $this->assertCarriesNoParty($payment);
    }

    public function test_the_cleared_leftover_notice_is_translated(): void {
        $key = 'finances/paymentEntry.transfer_leftover_cleared';

        $this->assertNotSame($key, trans($key, [], 'en'));
        $this->assertNotSame($key, trans($key, [], 'id'));
        $this->assertNotSame(trans($key, [], 'en'), trans($key, [], 'id'));
    }

    public function test_the_internal_transfer_error_is_translated(): void {
        $this->assertNotSame('finances/paymentEntry.errors.internal_transfer_party', $this->transferMessage('en'));
        $this->assertNotSame('finances/paymentEntry.errors.internal_transfer_party', $this->transferMessage('id'));
        $this->assertNotSame($this->transferMessage('en'), $this->transferMessage('id'));
    }

    // ---------------------------------------------------------------------------------------------------------
    // T-4: pemindahan dana antar rekening (keputusan pemilik produk 13 Desember 2026; menggantikan penolakan R2-1)
    // ---------------------------------------------------------------------------------------------------------

    private function transferDraft(): PaymentEntry {
        $this->http()->post('/paymentEntries', $this->transferPayload())->assertSessionHasNoErrors();

        return PaymentEntry::query()->where('payment_type', 'internal_transfer')->firstOrFail();
    }

    public function test_an_internal_transfer_draft_stores_the_chosen_accounts_and_none_for_other_types(): void {
        $payment = $this->transferDraft();

        $this->assertSame($this->bankA->id, $payment->account_paid_from_id);
        $this->assertSame($this->bankB->id, $payment->account_paid_to_id);

        // Jenis lain tetap mengosongkan kolom akun walau form mengirimnya (Q-P2-23).
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $receive = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash);
        $this->http()->put('/paymentEntries/' . $receive->id, [...$this->receivePayload($receive, 100), 'account_paid_from' => ['id' => $this->bankA->id], 'account_paid_to' => ['id' => $this->bankB->id]])->assertSessionHasNoErrors();
        $this->assertNull($receive->fresh()->account_paid_from_id);
        $this->assertNull($receive->fresh()->account_paid_to_id);
    }

    /**
     * @return array<string, array{0: string, 1: callable(self): array<string, mixed>, 2: string, 3: string}>
     */
    public static function invalidTransferAccounts(): array {
        return [
            'asal kosong'                                   => ['account_paid_from', fn (self $t) => ['account_paid_from' => null], 'transfer_account_required', 'en'],
            'tujuan kosong'                                 => ['account_paid_to', fn (self $t) => ['account_paid_to' => ['id' => null]], 'transfer_account_required', 'en'],
            'asal sama tujuan'                              => ['account_paid_to', fn (self $t) => ['account_paid_to' => ['id' => $t->bankA->id]], 'transfer_same_account', 'en'],
            'bukan kas/bank'                                => ['account_paid_to', fn (self $t) => ['account_paid_to' => ['id' => $t->receivable->id]], 'transfer_account_not_cash_bank', 'en'],
            'akun induk'                                    => ['account_paid_to', fn (self $t) => ['account_paid_to' => ['id' => $t->groupBank->id]], 'transfer_account_not_cash_bank', 'en'],
            'akun nonaktif'                                 => ['account_paid_to', fn (self $t) => ['account_paid_to' => ['id' => $t->disabledBank->id]], 'transfer_account_not_cash_bank', 'en'],
            'akun tidak ada'                                => ['account_paid_to', fn () => ['account_paid_to' => ['id' => '01JNONEXISTENT00000000000']], 'transfer_account_not_cash_bank', 'en'],
            'mata uang akun asal'                           => ['account_paid_from', fn (self $t) => ['account_paid_from' => ['id' => $t->usdBank->id]], 'transfer_account_currency', 'id'],
            'tujuan lintas mata uang tanpa jumlah diterima' => ['transfer_received_amount', fn (self $t) => ['account_paid_to' => ['id' => $t->usdBank->id]], 'transfer_received_required', 'id'],
        ];
    }

    #[DataProvider('invalidTransferAccounts')]
    public function test_an_internal_transfer_rejects_invalid_accounts_on_create_and_update(string $field, callable $override, string $key, string $locale): void {
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        $this->groupBank    = $this->makeAccount('1190', 'Bank Induk', 'asset', 'debit', 'bank');
        $this->disabledBank = $this->makeAccount('1191', 'Bank Nonaktif', 'asset', 'debit', 'bank');
        $this->usdBank      = $this->makeAccount('1192', 'Bank USD', 'asset', 'debit', 'bank');
        Account::whereKey($this->groupBank->id)->update(['is_group' => true]);
        Account::whereKey($this->disabledBank->id)->update(['is_disabled' => true]);
        Account::whereKey($this->usdBank->id)->update(['currency_code' => 'USD']);
        $data     = $this->transferPayload($override($this));
        $expected = trans("finances/paymentEntry.errors.{$key}", [], 'en');
        // Mata uang dasar IDR: akun asal USD ditolak; tujuan USD wajib jumlah diterima (T-4a).
        $this->http()->post('/paymentEntries', $data)->assertSessionHasErrors([$field => $expected]);
        $this->assertSame(0, PaymentEntry::count());

        $draft = $this->transferDraftFor();
        $this->http()->put('/paymentEntries/' . $draft->id, $data)->assertSessionHasErrors([$field => $expected]);
        $this->assertSame($this->bankB->id, $draft->fresh()->account_paid_to_id);
    }

    private function transferDraftFor(): PaymentEntry {
        return PaymentEntry::query()->withoutGlobalScopes()->firstOr(fn () => $this->transferDraft());
    }

    public function test_the_service_rejects_invalid_transfer_accounts_without_the_request_layer(): void {
        $service = app(PaymentEntryService::class);
        $data    = [...$this->transferPayload(['account_paid_to' => ['id' => $this->bankA->id]]), 'date' => now()->toDateString()];

        try {
            $service->create($data);
            $this->fail('Akun asal dan tujuan yang sama harus ditolak service.');
        } catch (ValidationException $exception) {
            $this->assertSame([trans('finances/paymentEntry.errors.transfer_same_account', [], 'en')], $exception->errors()['account_paid_to']);
        }
        $this->assertSame(0, PaymentEntry::count());
    }

    public function test_submitting_an_internal_transfer_without_a_scheme_posts_it(): void {
        $payment = $this->transferDraft();

        $this->http()->put('/paymentEntries/' . $payment->id . '/submit')->assertRedirect()->assertSessionHasNoErrors();

        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $this->assertSame(1, Journal::query()->count());
    }

    public function test_submitting_a_legacy_internal_transfer_without_accounts_is_rejected_without_side_effects(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 1000, $this->receivable, $this->cash);
        DB::table('payment_entries')->where('id', $payment->id)->update(['payment_type' => 'internal_transfer', 'account_paid_from_id' => null, 'account_paid_to_id' => null, 'paymentable_type' => null, 'paymentable_id' => null, 'partyable_type' => null, 'partyable_id' => null]);
        $code  = $payment->fresh()->code;
        $level = DB::transactionLevel();
        Event::fake([DocumentSubmitted::class]);

        $this->http()->put('/paymentEntries/' . $payment->id . '/submit')
            ->assertRedirect()
            ->assertSessionHasErrors(['account_paid_from' => trans('finances/paymentEntry.errors.transfer_account_required', [], 'en')]);

        Event::assertNotDispatched(DocumentSubmitted::class);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame($code, $payment->fresh()->code);
        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_a_legacy_internal_transfer_still_carrying_a_document_is_rejected_at_submit(): void {
        $payment = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1_000_000), 1000, $this->bankA, $this->bankB);
        DB::table('payment_entries')->where('id', $payment->id)->update(['payment_type' => 'internal_transfer']);

        $this->http()->put('/paymentEntries/' . $payment->id . '/submit')
            ->assertRedirect()
            ->assertSessionHasErrors(['payment_type' => trans('finances/paymentEntry.errors.internal_transfer_party', [], 'en')]);

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_an_internal_transfer_draft_can_still_be_deleted(): void {
        $payment = $this->transferDraft();
        $session = $this->sessionWithPermission();

        $session['permissions'][PaymentEntry::class][0][0]['permissions']['delete'] = true;

        $this->http()->withSession($session)->delete('/paymentEntries/' . $payment->id)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSoftDeleted('payment_entries', ['id' => $payment->id]);
    }

    public function test_the_transfer_account_errors_are_translated(): void {
        foreach (['transfer_account_required', 'transfer_same_account', 'transfer_account_not_cash_bank', 'transfer_account_currency', 'transfer_changed'] as $key) {
            $en = trans("finances/paymentEntry.errors.{$key}", [], 'en');
            $id = trans("finances/paymentEntry.errors.{$key}", [], 'id');
            $this->assertNotSame("finances/paymentEntry.errors.{$key}", $en);
            $this->assertNotSame("finances/paymentEntry.errors.{$key}", $id);
            $this->assertNotSame($en, $id);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function receivePayloadWithoutAccounts(PaymentEntry $payment, float $amount): array {
        $payload = $this->receivePayload($payment, $amount);
        unset($payload['account_paid_from'], $payload['account_paid_to']);

        return $payload;
    }

    public function test_create_page_does_not_prefill_accounts_or_send_the_removed_mode_prop(): void {
        $payable = $this->payable;
        $bank    = $this->makeAccount('1110', 'Bank', 'asset', 'debit', 'bank');
        $invoice = $this->makeUnpaidPurchaseInvoice(1_000_000);
        $method  = PaymentMethod::create(['name' => 'Transfer', 'default_account_id' => $bank->id]);
        PaymentSchedule::where('payment_scheduleable_id', $invoice->id)->update(['payment_method_id' => $method->id]);
        PurchaseInvoice::whereKey($invoice->id)->update(['credit_account_id' => $payable->id]);

        $this->http()->get('/paymentEntries/create/purchaseInvoice/' . $invoice->id)->assertInertia(
            fn ($page) => $page
                ->component('Finances/PaymentEntries/Show')
                ->missing('accountsManagedByEngine')
                ->where('defaultData.payment_type', 'pay')
                ->missing('defaultData.account_paid_from')
                ->missing('defaultData.account_paid_to')
                ->where('defaultData.payment_method.id', $method->id),
        );

        $sales = $this->makeUnpaidSalesInvoice(1_000_000);
        $this->http()->get('/paymentEntries/create/salesInvoice/' . $sales->id)->assertInertia(
            fn ($page) => $page
                ->missing('accountsManagedByEngine')
                ->missing('defaultData.account_paid_from')
                ->missing('defaultData.account_paid_to'),
        );

        $this->http()->get('/paymentEntries/create')->assertInertia(fn ($page) => $page->missing('accountsManagedByEngine'));
    }

    public function test_show_page_does_not_send_the_removed_mode_prop(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash);

        $this->http()->get('/paymentEntries/' . $payment->id)->assertInertia(
            fn ($page) => $page->missing('accountsManagedByEngine'),
        );
    }

    public function test_store_without_accounts_succeeds_and_leaves_account_columns_null(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash);

        $response = $this->http()->post('/paymentEntries', $this->receivePayloadWithoutAccounts($payment, 250_000));

        $response->assertSessionHasNoErrors();
        $created = PaymentEntry::query()->whereKeyNot($payment->id)->firstOrFail();
        $this->assertEqualsWithDelta(250_000, $created->paid_amount, 0.01);
        $this->assertNull($created->account_paid_to_id);
        $this->assertNull($created->account_paid_from_id);
    }

    public function test_store_discards_account_columns_sent_by_a_client(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 100, $this->receivable, $this->cash);

        $this->http()->post('/paymentEntries', $this->receivePayload($payment, 250_000))->assertSessionHasNoErrors();

        $created = PaymentEntry::query()->whereKeyNot($payment->id)->firstOrFail();
        $this->assertNull($created->account_paid_to_id, 'P-14: akun kiriman klien dibuang.');
        $this->assertNull($created->account_paid_from_id);
    }

    public function test_update_of_a_draft_clears_recorded_accounts_for_the_engine_to_fill(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->receivable, $this->cash);

        $this->http()->put('/paymentEntries/' . $payment->id, $this->receivePayloadWithoutAccounts($payment, 250_000))->assertSessionHasNoErrors();

        $fresh = $payment->fresh();
        $this->assertEqualsWithDelta(250_000, $fresh->paid_amount, 0.01);
        // Keputusan pemilik produk 2026-11-22 (Q-P2-23): update draft tidak wajib mempertahankan akun lama.
        $this->assertNull($fresh->account_paid_to_id, 'Akun lama dikosongkan; engine yang mengisinya.');
        $this->assertNull($fresh->account_paid_from_id);
    }
}
