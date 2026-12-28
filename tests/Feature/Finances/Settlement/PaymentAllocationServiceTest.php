<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Exceptions\Finances\ImmutableAllocationException;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\User\Permission;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 6.1, 6.3, 6.4 (Requirement 5.1-5.7, 7.7, 12.3, 12.4; P-4): tabel `payment_allocations`,
 * `PaymentAllocationService`, dan jalur persetujuan, pembatalan, serta perubahan dokumen yang menyentuhnya.
 *
 * SQLite tidak punya kunci baris, jadi konkurensi diuji lewat pemeriksaan ulang di bawah kunci: model basi yang dibaca
 * sebelum pembayaran lain diterapkan tidak boleh menghasilkan alokasi berlebih.
 */
class PaymentAllocationServiceTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, EnablesPaymentSettlement, RefreshDatabase;

    private Account $cash;
    private Account $receivable;
    private Account $payable;
    private string $customerId;
    private string $supplierId;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, PaymentAllocation::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);

        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $this->payable    = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'payable');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'payable' => $this->payable]);

        $this->customerId = $this->makeCustomerId();
        $this->supplierId = $this->makeSupplierId();
    }

    // ------------------------------------------------------------------ 6.1 skema dan model

    public function test_init_permissions_does_not_change_the_table_and_registers_select_and_read(): void {
        $before = $this->columns();

        PaymentAllocation::initPermissions();

        $this->assertSame($before, $this->columns(), 'initPermissions() mengubah skema payment_allocations (F-12).');
        $permission = Permission::withoutGlobalScopes()->where('model', PaymentAllocation::class)->firstOrFail();
        $this->assertEqualsCanonicalizing(['select', 'read'], $permission->permissions);
        $this->assertTrue(PaymentAllocation::lookupRequiresSelectPermission());
    }

    public function test_the_table_has_the_effective_date_columns_and_short_index_names(): void {
        $this->assertTrue(Schema::hasColumns('payment_allocations', [
            'payment_entry_id', 'allocatable_type', 'allocatable_id', 'kind', 'allocated_amount', 'payment_amount', 'invoice_rate',
            'payment_rate', 'base_at_invoice_rate', 'base_at_payment_rate', 'realized_fx', 'status', 'allocated_at', 'reversed_at',
            'legacy', 'journal_id',
        ]));

        $indexes = array_column(Schema::getIndexes('payment_allocations'), 'name');
        $this->assertContains('payment_allocations_allocatable_status_index', $indexes);
        $this->assertContains('payment_allocations_payment_entry_index', $indexes);
        foreach ($indexes as $name) {
            $this->assertLessThanOrEqual(64, \strlen($name), "Nama indeks {$name} melewati batas MySQL.");
        }
    }

    public function test_mass_assignment_is_blocked(): void {
        $this->expectException(MassAssignmentException::class);

        (new PaymentAllocation)->fill(['payment_entry_id' => 'x', 'allocated_amount' => '1']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function forbiddenChanges(): array {
        return [
            'jumlah'                     => [['allocated_amount' => '1']],
            'dokumen'                    => [['allocatable_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']],
            'dibalik tanpa tanggal'      => [['status' => 'reversed']],
            'dibalik sambil ubah jumlah' => [['status' => 'reversed', 'reversed_at' => '2026-12-04', 'allocated_amount' => '1']],
            'tanggal alokasi'            => [['allocated_at' => '2020-01-01']],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('forbiddenChanges')]
    public function test_an_active_allocation_cannot_be_changed(array $changes): void {
        $allocation = $this->allocationOfAPaidInvoice();

        try {
            $allocation->forceFill($changes)->save();
            $this->fail('Alokasi aktif tidak boleh diubah.');
        } catch (ImmutableAllocationException) {
            $this->assertSame('1000.0000', $allocation->fresh()->allocated_amount);
            $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $allocation->fresh()->status);
        }
    }

    /** Task 7: satu-satunya update tambahan adalah mengisi `journal_id` yang masih kosong pada alokasi aktif. */
    public function test_the_journal_of_an_allocation_can_only_be_filled_once_while_it_is_active(): void {
        $allocation = $this->allocationOfAPaidInvoice();
        $journalId  = (string) $allocation->journal_id;
        $other      = $this->allocationOfAPaidInvoice($journalId)->journal_id;
        $rejected   = function (array $changes) use ($allocation): void {
            $before = (array) DB::table('payment_allocations')->where('id', $allocation->id)->first();
            try {
                $allocation->fresh()->forceFill($changes)->save();
                $this->fail('Perubahan harus ditolak: ' . json_encode($changes));
            } catch (ImmutableAllocationException) {
                $this->assertSame($before, (array) DB::table('payment_allocations')->where('id', $allocation->id)->first());
            }
        };
        $unlink = fn () => DB::table('payment_allocations')->where('id', $allocation->id)->update(['journal_id' => null]);

        $rejected(['journal_id' => $other]);
        $rejected(['journal_id' => null]);

        $unlink();
        $rejected(['journal_id' => $journalId, 'allocated_amount' => '1']);
        $allocation->fresh()->forceFill(['journal_id' => $journalId])->save();
        $this->assertSame($journalId, $allocation->fresh()->journal_id);

        $allocation->fresh()->forceFill(['status' => 'reversed', 'reversed_at' => '2026-12-04'])->save();
        $unlink();
        $rejected(['journal_id' => $journalId]);
    }

    public function test_a_reversed_allocation_cannot_be_reactivated_and_no_allocation_can_be_deleted(): void {
        $allocation = $this->allocationOfAPaidInvoice();
        $allocation->forceFill(['status' => 'reversed', 'reversed_at' => '2026-12-04'])->save();

        foreach ([
            fn () => $allocation->fresh()->forceFill(['status' => 'active', 'reversed_at' => null])->save(),
            fn () => $allocation->fresh()->forceFill(['reversed_at' => '2027-01-01'])->save(),
            fn () => $allocation->fresh()->delete(),
        ] as $change) {
            try {
                $change();
                $this->fail('Alokasi yang sudah dibalik tidak boleh diubah atau dihapus.');
            } catch (ImmutableAllocationException|ValidationException) {
                $this->assertSame('reversed', $allocation->fresh()->status);
            }
        }
        $this->assertSame('2026-12-04', DB::table('payment_allocations')->value('reversed_at'), 'Tanggal disimpan polos tanpa jam.');
    }

    // ------------------------------------------------------------------ alur satu-paymentable

    public function test_a_single_paymentable_payment_creates_one_allocation_equal_to_the_payment(): void {
        $invoice = $this->salesInvoice(1_000_000);
        $payment = $this->receipt($invoice, 400_000, ['date' => CarbonImmutable::parse('2026-11-20 23:30:00', 'UTC')]);

        $this->approve($payment);

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame($payment->id, $allocation->payment_entry_id);
        $this->assertSame([SalesInvoice::class, $invoice->id], [$allocation->allocatable_type, $allocation->allocatable_id]);
        $this->assertSame('invoice', $allocation->kind);
        $this->assertSame(['400000.0000', '400000.0000'], [$allocation->allocated_amount, $allocation->payment_amount]);
        $this->assertSame(['1.00000000', '1.00000000'], [$allocation->invoice_rate, $allocation->payment_rate]);
        $this->assertSame(['400000.0000', '400000.0000', '0.0000'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $this->assertSame('active', $allocation->status);
        $this->assertSame('2026-11-20', DB::table('payment_allocations')->value('allocated_at'));
        $this->assertNull($allocation->reversed_at);
        $this->assertSame(DB::table('journals')->where('posting_key', PaymentEntry::class . ":{$payment->id}:default")->value('id'), $allocation->journal_id, 'Alokasi mencatat jurnal pembayarannya (Task 7).');
        $this->assertFalse($allocation->legacy);
        $this->assertSame(400_000.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $invoice->fresh()->status);
        $this->assertSame([400_000.0], $this->schedulesOf($invoice));
        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
    }

    public function test_allocated_at_follows_the_company_calendar_day(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        $payment = $this->receipt($this->salesInvoice(1000), 1000, ['date' => CarbonImmutable::parse('2026-11-20 23:30:00', 'UTC')]);

        $this->approve($payment);

        $this->assertSame('2026-11-21', DB::table('payment_allocations')->value('allocated_at'));
    }

    public function test_a_purchase_payment_creates_one_allocation_on_the_purchase_invoice(): void {
        $invoice = $this->purchaseInvoice(750_000);

        $this->approve($this->disbursement($invoice, 750_000));

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame(PurchaseInvoice::class, $allocation->allocatable_type);
        $this->assertSame('750000.0000', $allocation->allocated_amount);
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    /** P-4: sisa dokumen tidak pernah negatif dan `paid_amount` = jumlah alokasi aktif. */
    public function test_p4_partial_payments_never_exceed_the_invoice_and_paid_amount_matches_allocations(): void {
        $invoice = $this->salesInvoice(1_000_000, [50, 50]);

        foreach ([250_000, 250_000, 499_999.5, 0.5] as $amount) {
            $this->approve($this->receipt($invoice, $amount));

            $allocated = (float) $this->activeAllocationsOf($invoice)->sum(fn (PaymentAllocation $row) => (float) $row->allocated_amount);
            $this->assertEqualsWithDelta($invoice->fresh()->paid_amount, $allocated, 0.00001);
            $this->assertGreaterThanOrEqual(0, $invoice->fresh()->amount - $allocated);
        }

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame([500_000.0, 500_000.0], $this->schedulesOf($invoice));
    }

    public function test_the_second_of_two_parallel_payments_is_rejected_and_changes_nothing(): void {
        $invoice = $this->salesInvoice(1_000_000);
        $first   = $this->receipt($invoice, 600_000);
        $second  = $this->receipt($invoice, 600_000);
        // Keduanya dimuat sebelum salah satu diterapkan, seperti dua persetujuan yang berjalan bersamaan.
        $staleFirst  = $first->fresh();
        $staleSecond = $second->fresh();
        $staleSecond->setRelation('paymentable', $invoice->fresh());
        app(PaymentEntryService::class)->onApproved($staleFirst);

        $this->assertRejected(fn () => app(PaymentEntryService::class)->onApproved($staleSecond), 'paid_amount');

        $this->assertSame(600_000.0, $invoice->fresh()->paid_amount);
        $this->assertSame([600_000.0], $this->schedulesOf($invoice));
        $this->assertSame(1, PaymentAllocation::query()->count());
        $this->assertContains(FormStatus::DRAFT, $second->fresh()->status);
        $this->assertCount(0, $this->ledgerOf($second));
    }

    public function test_the_remaining_amount_is_read_from_the_locked_invoice_not_from_a_stale_model(): void {
        $invoice = $this->salesInvoice(1_000_000);
        $payment = $this->receipt($invoice, 500_000)->load('paymentable');
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 999_000]);

        $this->assertRejected(fn () => app(PaymentAllocationService::class)->allocatePaymentable($payment, $this->markPaid(...)), 'paid_amount');

        $this->assertSame(0, PaymentAllocation::query()->count());
    }

    public function test_allocations_block_over_payment_even_when_paid_amount_lags_behind(): void {
        $invoice = $this->salesInvoice(1_000_000);
        $this->approve($this->receipt($invoice, 900_000));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 0]);

        $this->assertRejected(fn () => $this->approve($this->receipt($invoice, 200_000)), 'paid_amount');
    }

    public function test_a_legacy_paid_amount_without_allocations_limits_new_payments(): void {
        $invoice = $this->salesInvoice(1_000_000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 600_000]);

        $this->assertRejected(fn () => $this->approve($this->receipt($invoice, 500_000)), 'paid_amount');
        $this->approve($this->receipt($invoice, 400_000));

        $this->assertSame(1_000_000.0, $invoice->fresh()->paid_amount);
        $this->assertSame('400000.0000', PaymentAllocation::query()->sole()->allocated_amount);
    }

    /** Requirement 5.6/9.1b: `paid_amount` hanya bertambah sebesar yang dialokasikan, juga dalam toleransi form. */
    public function test_the_rounding_tolerance_of_the_form_is_accepted_but_only_the_allocated_amount_is_recorded(): void {
        $invoice = $this->salesInvoice(1000.3333);
        $payment = $this->receipt($invoice, 1000.338);

        $this->approve($payment);

        $this->assertSame('1000.3333', PaymentAllocation::query()->sole()->allocated_amount);
        $this->assertSame(1000.3333, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame([1000.3333], $this->schedulesOf($invoice));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertSame([0.0], $this->schedulesOf($invoice));
    }

    public function test_cancelling_a_capped_payment_subtracts_exactly_what_it_added(): void {
        $invoice = $this->salesInvoice(1000, [50, 50]);
        $this->approve($this->receipt($invoice, 400));
        $capped = $this->receipt($invoice, 600.004);
        $this->approve($capped);

        $this->assertSame(1000.0, $invoice->fresh()->paid_amount);
        $this->assertSame([500.0, 500.0], $this->schedulesOf($invoice));
        $this->assertSame(1000.0, (float) DB::table('payment_allocations')->where('status', 'active')->sum('allocated_amount'));

        app(PaymentEntryService::class)->cancel($capped->fresh());

        $this->assertSame(400.0, $invoice->fresh()->paid_amount);
        $this->assertSame([400.0, 0.0], $this->schedulesOf($invoice));
        $this->assertContains(FormStatus::PARTIALLY_PAID, $invoice->fresh()->status);
        $this->assertSame(400.0, (float) DB::table('payment_allocations')->where('status', 'active')->sum('allocated_amount'));
    }

    public function test_a_payment_when_nothing_remains_is_rejected_even_within_the_tolerance(): void {
        $invoice = $this->salesInvoice(1000);
        $this->approve($this->receipt($invoice, 1000));

        $this->assertRejected(fn () => $this->approve($this->receipt($invoice, 0.004)), 'paid_amount');

        $this->assertSame(1000.0, $invoice->fresh()->paid_amount);
        $this->assertSame(1, PaymentAllocation::query()->count());
    }

    /** Alokasi berskala 4 desimal: invoice dengan desimal lebih banyak tetap berstatus lunas. */
    public function test_an_invoice_with_more_decimals_than_an_allocation_is_still_settled(): void {
        $invoice = $this->salesInvoice(1000.33333);

        $this->approve($this->receipt($invoice, 1000.33333));

        $this->assertSame(1000.3333, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertNotContains(FormStatus::PARTIALLY_PAID, $invoice->fresh()->status);
    }

    /**
     * @return array<string, array{0: FormStatus}>
     */
    public static function unpayableStatuses(): array {
        return [
            'draft'         => [FormStatus::DRAFT],
            'need_approval' => [FormStatus::NEED_APPROVAL],
            'rejected'      => [FormStatus::REJECTED],
            'canceled'      => [FormStatus::CANCELED],
        ];
    }

    #[DataProvider('unpayableStatuses')]
    public function test_a_document_that_is_not_an_open_bill_cannot_be_paid(FormStatus $status): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->receipt($invoice, 1000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['status' => json_encode([$status->value])]);

        $this->assertRejected(fn () => $this->approve($payment), 'paymentable');

        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertSame(0, PaymentAllocation::query()->count());
    }

    public function test_a_wrong_direction_is_rejected_for_an_ordinary_invoice(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->receipt($invoice, 1000, ['payment_type' => 'pay']);

        $this->assertRejected(fn () => $this->approve($payment), 'paymentable');
    }

    public function test_a_return_refund_through_the_old_flow_still_works(): void {
        $original = $this->salesInvoice(1000);
        $return   = $this->salesInvoice(300);
        DB::table('sales_invoices')->where('id', $return->id)->update(['return_against_id' => $original->id, 'status' => json_encode(['returned'])]);

        $this->approve($this->receipt($return->fresh(), 300, ['payment_type' => 'pay']));

        $this->assertSame(300.0, $return->fresh()->paid_amount);
        $this->assertSame($return->id, PaymentAllocation::query()->sole()->allocatable_id);
    }

    /** K-1 (keputusan pemilik produk 4 Desember 2026): refund di atas nilai retur ditolak. */
    public function test_a_return_refund_above_the_return_value_is_rejected(): void {
        $original = $this->salesInvoice(1000);
        $return   = $this->salesInvoice(300);
        DB::table('sales_invoices')->where('id', $return->id)->update(['return_against_id' => $original->id, 'status' => json_encode(['returned'])]);
        $payment = $this->receipt($return->fresh(), 300.01, ['payment_type' => 'pay']);

        $this->assertRejected(fn () => $this->approve($payment), 'paid_amount');

        $this->assertSame(0.0, $return->fresh()->paid_amount);
        $this->assertSame(0, PaymentAllocation::query()->count());
    }

    // ------------------------------------------------------------------ mata uang

    public function test_a_same_foreign_currency_payment_records_base_values_and_realized_fx(): void {
        $invoice = $this->salesInvoice(1000, attributes: ['currency_code' => 'USD', 'exchange_rate' => 15500]);
        $payment = $this->receipt($invoice, 400, ['currency_code' => 'USD', 'exchange_rate' => 15800]);

        $this->approveLegacy($payment);

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame(['15500.00000000', '15800.00000000'], [$allocation->invoice_rate, $allocation->payment_rate]);
        $this->assertSame(['6200000.0000', '6320000.0000', '120000.0000'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $this->assertSame(400.0, $invoice->fresh()->paid_amount);
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null}>
     */
    public static function rejectedPaymentCurrencies(): array {
        return [
            'invoice dasar dibayar asing'                         => [null, 'USD'],
            'tiga mata uang'                                      => ['USD', 'EUR'],
            'invoice asing dibayar dasar lewat alur satu dokumen' => ['USD', null],
        ];
    }

    #[DataProvider('rejectedPaymentCurrencies')]
    public function test_unsupported_currency_pairs_are_rejected_on_the_old_flow(?string $invoiceCurrency, ?string $paymentCurrency): void {
        $invoice = $this->salesInvoice(1000, attributes: ['currency_code' => $invoiceCurrency, 'exchange_rate' => 15500]);
        $payment = $this->receipt($invoice, 100, ['currency_code' => $paymentCurrency, 'exchange_rate' => 15800]);

        $this->assertRejected(fn () => $this->approveLegacy($payment), 'currency');

        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_a_foreign_payment_without_a_rate_is_rejected(): void {
        $invoice = $this->salesInvoice(1000, attributes: ['currency_code' => 'USD', 'exchange_rate' => 15500]);
        $payment = $this->receipt($invoice, 100, ['currency_code' => 'USD', 'exchange_rate' => 0]);

        $this->assertRejected(fn () => $this->approveLegacy($payment), 'currency');
    }

    public function test_without_a_configured_base_currency_the_same_currency_needs_no_conversion(): void {
        CoreSetting::current()->forceFill(['default_currency_id' => null])->save();
        $invoice = $this->salesInvoice(1000, attributes: ['currency_code' => 'USD']);

        $this->approve($this->receipt($invoice, 1000));

        $this->assertSame(['1.00000000', '0.0000'], [PaymentAllocation::query()->sole()->invoice_rate, PaymentAllocation::query()->sole()->realized_fx]);
    }

    // ------------------------------------------------------------------ alokasi eksplisit

    public function test_one_payment_can_settle_several_invoices_and_leave_an_advance(): void {
        $first   = $this->salesInvoice(300_000);
        $second  = $this->salesInvoice(500_000, [50, 50]);
        $payment = $this->unlinkedReceipt(1_000_000);

        $allocations = $this->allocate($payment, [
            AllocationInput::for($first, '300000'),
            AllocationInput::for($second, 400_000),
        ]);

        $this->assertCount(2, $allocations);
        $this->assertSame(300_000.0, $first->fresh()->paid_amount);
        $this->assertContains(FormStatus::PAID, $first->fresh()->status);
        $this->assertSame(400_000.0, $second->fresh()->paid_amount);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $second->fresh()->status);
        $this->assertSame([250_000.0, 150_000.0], $this->schedulesOf($second));
        $this->assertSame(700_000.0, (float) DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->sum('payment_amount'));
    }

    public function test_no_allocation_lines_leaves_the_whole_payment_unallocated(): void {
        $payment = $this->unlinkedReceipt(100);

        $this->assertCount(0, $this->allocate($payment, []));
    }

    public function test_decimal_allocations_that_add_up_exactly_close_the_invoice(): void {
        $invoice = $this->salesInvoice(1000);

        foreach (['333.33', '333.33', '333.34'] as $amount) {
            $payment = $this->unlinkedReceipt(500);
            $this->allocate($payment, [AllocationInput::for($invoice, $amount)]);
        }

        $this->assertSame(1000.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_a_foreign_invoice_paid_in_base_currency_needs_the_payment_amount(): void {
        // Dibayar sebagian: fixture ini tidak punya jurnal, sedangkan pelunasan terakhir faktur valas dicocokkan ke buku besar.
        $invoice = $this->salesInvoice(2000, attributes: ['currency_code' => 'USD', 'exchange_rate' => 15500]);
        $payment = $this->unlinkedReceipt(15_750_000);

        $this->assertRejected(fn () => $this->allocate($payment, [AllocationInput::for($invoice, '1000')]), 'allocations.0.payment_amount');
        $this->allocate($payment, [AllocationInput::for($invoice, '1000', '15750000')]);

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame(['1000.0000', '15750000.0000'], [$allocation->allocated_amount, $allocation->payment_amount]);
        $this->assertSame(['15500000.0000', '15750000.0000', '250000.0000'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $this->assertSame(1000.0, $invoice->fresh()->paid_amount);
    }

    /**
     * @return array<string, array{0: string, 1: string}> skenario => [skenario, kunci galat]
     */
    public static function invalidAllocations(): array {
        $cases = [
            'melebihi sisa'                => 'allocations.0.amount',
            'melebihi pembayaran'          => 'allocations.1.amount',
            'bayar valas melebihi'         => 'allocations.0.payment_amount',
            'pihak lain'                   => 'allocations.0.document',
            'invoice tanpa pemilik'        => 'allocations.0.document',
            'pembayaran tanpa pihak'       => 'allocations.0.document',
            'arah salah'                   => 'allocations.0.document',
            'dokumen retur'                => 'allocations.0.document',
            'dokumen draft'                => 'allocations.0.document',
            'dokumen terhapus'             => 'allocations.0.document',
            'dokumen tidak ada'            => 'allocations.0.document',
            'dokumen ganda'                => 'allocations.1.document',
            'jenis dokumen tak dikenal'    => 'allocations.0.document',
            'id berbentuk array'           => 'allocations.0.document',
            'jenis berbentuk array'        => 'allocations.0.document',
            'bukan AllocationInput'        => 'allocations.0.document',
            'jumlah array'                 => 'allocations.0.amount',
            'jumlah boolean'               => 'allocations.0.amount',
            'jumlah negatif'               => 'allocations.0.amount',
            'jumlah nol'                   => 'allocations.0.amount',
            'jumlah presisi berlebih'      => 'allocations.0.amount',
            'jumlah float tidak eksak'     => 'allocations.0.amount',
            'jumlah notasi ilmiah'         => 'allocations.0.amount',
            'jumlah terlalu besar'         => 'allocations.0.amount',
            'jumlah bayar beda'            => 'allocations.0.payment_amount',
            'jumlah bayar negatif'         => 'allocations.0.payment_amount',
            'pembayaran punya paymentable' => 'paymentable',
            'pembayaran sudah paid'        => 'status',
            'pembayaran dibatalkan'        => 'status',
            'transfer internal'            => 'payment_type',
        ];

        return array_combine(array_keys($cases), array_map(fn (string $scenario, string $key): array => [$scenario, $key], array_keys($cases), $cases));
    }

    #[DataProvider('invalidAllocations')]
    public function test_an_invalid_explicit_allocation_is_rejected_and_writes_nothing(string $scenario, string $errorKey): void {
        $invoice = $this->salesInvoice(1000);
        $other   = $this->salesInvoice(1000);
        $payment = $this->unlinkedReceipt(1500);
        $inputs  = [AllocationInput::for($invoice, '100')];
        $update  = fn (string $table, string $id, array $values) => DB::table($table)->where('id', $id)->update($values);

        switch ($scenario) {
            case 'melebihi sisa':
                $inputs = [AllocationInput::for($invoice, '1000.0001')];
                break;
            case 'melebihi pembayaran':
                $inputs = [AllocationInput::for($invoice, '1000'), AllocationInput::for($other, '500.01')];
                break;
            case 'bayar valas melebihi':
                $update('sales_invoices', $invoice->id, ['currency_code' => 'USD', 'exchange_rate' => 15500]);
                $inputs = [AllocationInput::for($invoice, '1', '1500.01')];
                break;
            case 'pihak lain':
                $update('sales_invoices', $invoice->id, ['customer_id' => $this->makeCustomerId()]);
                break;
            case 'invoice tanpa pemilik':
                $update('sales_invoices', $invoice->id, ['customer_id' => null]);
                break;
            case 'pembayaran tanpa pihak':
                $update('payment_entries', $payment->id, ['partyable_id' => null, 'partyable_type' => null]);
                break;
            case 'arah salah':
                $inputs = [AllocationInput::for($this->purchaseInvoice(1000), '100')];
                break;
            case 'dokumen retur':
                $update('sales_invoices', $invoice->id, ['return_against_id' => $other->id]);
                break;
            case 'dokumen draft':
                $update('sales_invoices', $invoice->id, ['status' => json_encode(['draft'])]);
                break;
            case 'dokumen terhapus':
                $update('sales_invoices', $invoice->id, ['deleted_at' => now()]);
                break;
            case 'dokumen tidak ada':
                $inputs = [new AllocationInput(SalesInvoice::class, '01ARZ3NDEKTSV4RRFFQ69G5FAV', '100')];
                break;
            case 'dokumen ganda':
                $inputs = [AllocationInput::for($invoice, '100'), AllocationInput::for($invoice, '100')];
                break;
            case 'jenis dokumen tak dikenal':
                $inputs = [new AllocationInput(Account::class, $this->cash->id, '100')];
                break;
            case 'id berbentuk array':
                $inputs = [new AllocationInput(SalesInvoice::class, [$invoice->id, $other->id], '100')];
                break;
            case 'jenis berbentuk array':
                $inputs = [new AllocationInput([SalesInvoice::class], $invoice->id, '100')];
                break;
            case 'bukan AllocationInput':
                $inputs = [['document' => $invoice->id, 'amount' => 100]];
                break;
            case 'jumlah array':
                $inputs = [AllocationInput::for($invoice, ['100'])];
                break;
            case 'jumlah boolean':
                $inputs = [AllocationInput::for($invoice, true)];
                break;
            case 'jumlah negatif':
                $inputs = [AllocationInput::for($invoice, '-100')];
                break;
            case 'jumlah nol':
                $inputs = [AllocationInput::for($invoice, 0)];
                break;
            case 'jumlah presisi berlebih':
                $inputs = [AllocationInput::for($invoice, '1.00001')];
                break;
            case 'jumlah float tidak eksak':
                $inputs = [AllocationInput::for($invoice, 0.1 + 0.2)];
                break;
            case 'jumlah notasi ilmiah':
                $inputs = [AllocationInput::for($invoice, '1e2')];
                break;
            case 'jumlah terlalu besar':
                $inputs = [AllocationInput::for($invoice, '10000000000000000')];
                break;
            case 'jumlah bayar beda':
                $inputs = [AllocationInput::for($invoice, '100', '99')];
                break;
            case 'jumlah bayar negatif':
                $inputs = [AllocationInput::for($invoice, '100', '-100')];
                break;
            case 'pembayaran punya paymentable':
                $update('payment_entries', $payment->id, ['paymentable_type' => SalesInvoice::class, 'paymentable_id' => $invoice->id]);
                break;
            case 'pembayaran sudah paid':
                $update('payment_entries', $payment->id, ['status' => json_encode(['paid'])]);
                break;
            case 'pembayaran dibatalkan':
                $update('payment_entries', $payment->id, ['status' => json_encode(['canceled'])]);
                break;
            case 'transfer internal':
                $update('payment_entries', $payment->id, ['payment_type' => 'internal_transfer']);
                break;
        }

        $this->assertRejected(fn () => $this->allocate($payment, $inputs), $errorKey);

        $this->assertSame(0, DB::table('payment_allocations')->count());
        $this->assertSame(0.0, (float) DB::table('sales_invoices')->sum('paid_amount'));
        $this->assertSame(0.0, (float) DB::table('payment_schedules')->sum('paid_amount'));
    }

    public function test_an_applied_payment_takes_no_more_lines_and_the_invoice_remaining_holds_across_payments(): void {
        $first   = $this->salesInvoice(1000);
        $second  = $this->salesInvoice(1000);
        $payment = $this->unlinkedReceipt(1000);
        $this->allocate($payment, [AllocationInput::for($first, 800)]);

        // Pembayaran yang sudah diterapkan tidak menerima alokasi tambahan; sisa dokumen berlaku lintas pembayaran.
        $this->assertRejected(fn () => $this->allocate($payment, [AllocationInput::for($second, 200)]), 'status');
        $this->assertRejected(fn () => $this->allocate($this->unlinkedReceipt(1000), [AllocationInput::for($first, '200.01')]), 'allocations.0.amount');
        $this->allocate($this->unlinkedReceipt(1000), [AllocationInput::for($first, 200), AllocationInput::for($second, 100)]);

        $this->assertSame(1000.0, $first->fresh()->paid_amount);
        $this->assertSame(100.0, $second->fresh()->paid_amount);
    }

    // ------------------------------------------------------------------ pembatalan, penolakan, amend, hapus

    public function test_cancelling_a_payment_marks_its_allocation_reversed_on_the_cancel_day(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->receipt($invoice, 1000, ['date' => CarbonImmutable::parse('2026-11-20', 'UTC')]);
        $this->approve($payment);
        $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00:00', 'UTC'));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $row = DB::table('payment_allocations')->sole();
        $this->assertSame(['reversed', '2026-11-20', '2026-11-25'], [$row->status, $row->allocated_at, $row->reversed_at]);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::UNPAID, $invoice->fresh()->status);
        $this->assertSame([0.0], $this->schedulesOf($invoice));
        $this->assertTrue($this->ledgerOf($payment)->every(fn ($line) => $line->deleted_at !== null), 'D-13: jurnal di-soft-delete hook lama.');
    }

    /** K-5 (Requirement 5.5): status sesudah pembatalan juga dibandingkan pada 4 desimal. */
    public function test_after_a_cancel_an_invoice_short_by_a_thousandth_is_only_partially_paid(): void {
        $invoice = $this->salesInvoice(1000);
        $this->approve($this->receipt($invoice, 999.999));
        $last = $this->receipt($invoice, 0.001);
        $this->approve($last);
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);

        app(PaymentEntryService::class)->cancel($last->fresh());

        $this->assertSame(999.999, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $invoice->fresh()->status);
        $this->assertNotContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_after_a_cancel_a_tiny_remaining_payment_keeps_the_invoice_partially_paid(): void {
        $invoice = $this->salesInvoice(1000);
        $this->approve($this->receipt($invoice, 0.003));
        $second = $this->receipt($invoice, 500);
        $this->approve($second);

        app(PaymentEntryService::class)->cancel($second->fresh());

        $this->assertSame(0.003, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $invoice->fresh()->status);
        $this->assertNotContains(FormStatus::UNPAID, $invoice->fresh()->status);
    }

    public function test_cancelling_a_legacy_paid_payment_without_allocation_rows_still_reverses_the_invoice(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->receipt($invoice, 600, ['status' => [FormStatus::PAID]]);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 600, 'status' => json_encode(['partially_paid'])]);

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::UNPAID, $invoice->fresh()->status);
        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
    }

    public function test_cancelling_a_multi_invoice_payment_reverses_every_invoice(): void {
        $first  = $this->salesInvoice(1000);
        $second = $this->salesInvoice(1000);
        $other  = $this->receipt($second, 100);
        $this->approve($other);
        $payment = $this->unlinkedReceipt(1000);
        $this->allocate($payment, [AllocationInput::for($first, 600), AllocationInput::for($second, 400)]);

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame(0.0, $first->fresh()->paid_amount);
        $this->assertSame(100.0, $second->fresh()->paid_amount);
        $this->assertSame([100.0], $this->schedulesOf($second));
        $this->assertSame(2, DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->where('status', 'reversed')->count());
        $this->assertSame('active', DB::table('payment_allocations')->where('payment_entry_id', $other->id)->value('status'));
    }

    public function test_reversing_twice_does_not_subtract_twice(): void {
        $invoice = $this->salesInvoice(1000);
        $this->approve($this->receipt($invoice, 300));
        $payment = $this->receipt($invoice, 400);
        $this->approve($payment);
        $service = app(PaymentAllocationService::class);

        $service->reverse($payment->fresh(), CarbonImmutable::parse('2026-12-01', 'UTC'));
        $service->reverse($payment->fresh(), CarbonImmutable::parse('2026-12-02', 'UTC'));

        $this->assertSame(300.0, $invoice->fresh()->paid_amount);
        $this->assertSame('2026-12-01', DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->value('reversed_at'));
    }

    public function test_cancelling_a_payment_that_was_never_applied_writes_no_allocation_change(): void {
        $invoice = $this->salesInvoice(1000);
        $this->approve($this->receipt($invoice, 300));
        $pending = $this->receipt($invoice, 400, ['status' => [FormStatus::NEED_APPROVAL]]);

        app(PaymentEntryService::class)->cancel($pending->fresh());

        $this->assertSame(300.0, $invoice->fresh()->paid_amount);
        $this->assertSame(1, DB::table('payment_allocations')->where('status', 'active')->count());
    }

    public function test_rejecting_a_pending_payment_creates_no_allocation(): void {
        $payment = $this->receipt($this->salesInvoice(1000), 400, ['status' => [FormStatus::NEED_APPROVAL]]);

        app(PaymentEntryService::class)->onRejected($payment);

        $this->assertSame(0, DB::table('payment_allocations')->count());
    }

    public function test_amending_a_canceled_payment_does_not_copy_its_allocations(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->receipt($invoice, 1000);
        $this->approve($payment);
        app(PaymentEntryService::class)->cancel($payment->fresh());

        $amended = $payment->fresh()->amend();

        $this->assertSame(0, DB::table('payment_allocations')->where('payment_entry_id', $amended->id)->count());
        $this->assertSame(1, DB::table('payment_allocations')->count());
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_an_approved_payment_cannot_be_deleted(): void {
        $payment = $this->receipt($this->salesInvoice(1000), 1000);
        $this->approve($payment);

        try {
            $payment->fresh()->delete();
            $this->fail('Payment Entry yang sudah diterapkan tidak boleh dihapus.');
        } catch (ValidationException) {
            $this->assertNull(DB::table('payment_entries')->where('id', $payment->id)->value('deleted_at'));
            $this->assertSame('active', DB::table('payment_allocations')->value('status'));
        }
    }

    public function test_a_sales_invoice_with_an_active_allocation_cannot_be_canceled(): void {
        $original = $this->salesInvoice(1000);
        $return   = $this->salesInvoice(300);
        DB::table('sales_invoices')->where('id', $return->id)->update(['return_against_id' => $original->id, 'status' => json_encode(['returned'])]);
        $refund = $this->receipt($return->fresh(), 300, ['payment_type' => 'pay']);
        $this->approve($refund);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()), 'status');
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);

        app(PaymentEntryService::class)->cancel($refund->fresh());
        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_a_purchase_invoice_with_an_active_allocation_cannot_be_canceled(): void {
        $invoice = $this->purchaseInvoice(1000);
        $payment = $this->disbursement($invoice, 400);
        $this->approve($payment);

        // Model basi: pembayaran diterapkan sesudah halaman faktur dimuat.
        $this->assertRejected(fn () => app(PurchaseInvoiceService::class)->cancel($invoice), 'status');
        $this->assertNotContains(FormStatus::CANCELED, $invoice->fresh()->status);

        app(PaymentEntryService::class)->cancel($payment->fresh());
        app(PurchaseInvoiceService::class)->cancel($invoice->fresh());

        $this->assertContains(FormStatus::CANCELED, $invoice->fresh()->status);
    }

    // ------------------------------------------------------------------ hanya lewat persetujuan (Requirement 5.7, 12.4)

    public function test_explicit_allocations_that_do_not_end_with_an_applied_payment_are_rolled_back(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->unlinkedReceipt(1000);

        try {
            app(PaymentAllocationService::class)->allocate($payment, [AllocationInput::for($invoice, 400)], fn () => null);
            $this->fail('Alokasi tanpa persetujuan seharusnya digulung.');
        } catch (LogicException) {
            $this->assertNothingApplied($invoice, $payment);
        }
    }

    public function test_a_failing_approval_step_rolls_back_the_allocations(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->unlinkedReceipt(1000);

        try {
            app(PaymentAllocationService::class)->allocate($payment, [AllocationInput::for($invoice, 400)], fn () => throw new RuntimeException('posting gagal'));
            $this->fail('Galat persetujuan harus diteruskan.');
        } catch (RuntimeException) {
            $this->assertNothingApplied($invoice, $payment);
        }
    }

    public function test_the_single_document_flow_also_requires_an_applied_payment(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->receipt($invoice, 400)->fresh();

        try {
            app(PaymentAllocationService::class)->allocatePaymentable($payment, fn () => null);
            $this->fail('Alokasi tanpa persetujuan seharusnya digulung.');
        } catch (LogicException) {
            $this->assertNothingApplied($invoice, $payment);
        }
    }

    // ------------------------------------------------------------------ urutan kunci pembatalan

    public function test_cancelling_a_multi_invoice_payment_locks_documents_before_allocation_rows(): void {
        $invoice = $this->salesInvoice(1000);
        $payment = $this->unlinkedReceipt(1000);
        $this->allocate($payment, [AllocationInput::for($invoice, 600)]);

        $locked = $this->lockedQueriesDuring(fn () => app(PaymentEntryService::class)->cancel($payment->fresh()));

        $document   = $this->firstPosition($locked, 'from "sales_invoices"');
        $allocation = $this->firstPosition($locked, 'from "payment_allocations"');
        $this->assertLessThan($allocation, $document, 'Urutan kunci: dokumen dulu, baru baris alokasi (sama dengan pembatalan invoice).');
        // Jadwal dibaca terkunci (terkini): snapshot transaksi dapat lebih tua daripada kunci dokumen.
        $this->firstPosition($locked, 'from "payment_schedules"');
    }

    public function test_a_cancel_is_refused_when_the_allocations_change_before_the_payment_is_locked(): void {
        $first   = $this->salesInvoice(1000);
        $second  = $this->salesInvoice(1000);
        $payment = $this->unlinkedReceipt(1000);
        $this->allocate($payment, [AllocationInput::for($first, 600)]);
        $injected = false;
        // Meniru alokasi yang disimpan proses lain di antara pembacaan daftar dokumen dan penguncian Payment Entry.
        DB::listen(function (QueryExecuted $query) use (&$injected, $second): void {
            if ($injected || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, '"payment_allocations"')) {
                return;
            }
            $injected = true;
            $row      = (array) DB::table('payment_allocations')->first();
            DB::table('payment_allocations')->insert([...$row, 'id' => (string) Str::ulid(), 'allocatable_id' => $second->id]);
        });

        try {
            app(PaymentEntryService::class)->cancel($payment->fresh());
            $this->fail('Pembatalan atas alokasi yang berubah seharusnya ditolak.');
        } catch (InvalidAllocationException $exception) {
            $this->assertSame([__('finances/paymentAllocation.errors.allocations_changed')], $exception->errors()['status']);
        }

        $this->assertSame(600.0, $first->fresh()->paid_amount);
        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
    }

    // ------------------------------------------------------------------ pembantu

    /**
     * @param  list<AllocationInput|mixed>  $inputs
     * @return Collection<int, PaymentAllocation>
     */
    private function allocate(PaymentEntry $payment, array $inputs): Collection {
        return app(PaymentAllocationService::class)->allocate($payment, $inputs, $this->markPaid(...));
    }

    /** Langkah persetujuan minimal: Payment Entry yang terkunci menjadi `paid`. */
    private function markPaid(PaymentEntry $payment): void {
        $payment->update(['status' => [FormStatus::PAID]]);
    }

    private function assertNothingApplied(SalesInvoice $invoice, PaymentEntry $payment): void {
        $this->assertSame(0, DB::table('payment_allocations')->count());
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertSame([0.0], $this->schedulesOf($invoice));
        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
    }

    /**
     * SQL yang meminta kunci baris selama `$action`. SQLite mengabaikan `lockForUpdate`, jadi grammar diganti sementara
     * agar permintaan kuncinya terlihat pada teks SQL.
     *
     * @return list<string>
     */
    private function lockedQueriesDuring(callable $action): array {
        $connection = DB::connection();
        $original   = $connection->getQueryGrammar();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value) {
                return '/* locked */';
            }
        });
        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked): void {
            if (str_contains($query->sql, '/* locked */')) {
                $locked[] = $query->sql;
            }
        });

        try {
            $action();
        } finally {
            $connection->setQueryGrammar($original);
        }

        return $locked;
    }

    /**
     * @param  list<string>  $queries
     */
    private function firstPosition(array $queries, string $needle): int {
        foreach ($queries as $position => $sql) {
            if (str_contains($sql, $needle)) {
                return $position;
            }
        }

        $this->fail("Tidak ada query terkunci {$needle}.");
    }

    /**
     * @return list<string>
     */
    private function columns(): array {
        return array_map(fn (array $column): string => $column['name'] . ':' . $column['type'], Schema::getColumns('payment_allocations'));
    }

    /**
     * @param  list<float|int>  $portions
     * @param  array<string, mixed>  $attributes
     */
    private function salesInvoice(float $amount, array $portions = [100], array $attributes = []): SalesInvoice {
        $invoice = $this->makeUnpaidSalesInvoice($amount, $portions);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $this->customerId, ...$attributes]);

        return $invoice->fresh();
    }

    private function purchaseInvoice(float $amount): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice($amount);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['supplier_id' => $this->supplierId]);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function receipt(SalesInvoice $invoice, float $amount, array $extra = []): PaymentEntry {
        return $this->makePaymentEntry($invoice, $amount, $this->receivable, $this->cash, ['partyable_id' => $this->customerId, ...$extra]);
    }

    private function disbursement(PurchaseInvoice $invoice, float $amount): PaymentEntry {
        return $this->makePaymentEntry($invoice, $amount, $this->cash, $this->payable, ['partyable_id' => $this->supplierId]);
    }

    /** Penerimaan tanpa `paymentable`: pemakai `allocate()`, yang hanya berlaku saat sakelar pelunasan nyala (D2). */
    private function unlinkedReceipt(float $amount): PaymentEntry {
        $this->enableSettlement();

        return $this->receipt($this->salesInvoice(1), $amount, ['paymentable_type' => null, 'paymentable_id' => null])->fresh();
    }

    private function approve(PaymentEntry $payment): void {
        app(PaymentEntryService::class)->onApproved($payment->fresh());
    }

    private function allocationOfAPaidInvoice(?string $otherThanJournal = null): PaymentAllocation {
        $this->approve($this->receipt($this->salesInvoice(1000), 1000));

        return PaymentAllocation::query()->when($otherThanJournal !== null, fn ($query) => $query->where('journal_id', '!=', $otherThanJournal))->sole();
    }

    /**
     * @return Collection<int, PaymentAllocation>
     */
    private function activeAllocationsOf(SalesInvoice $invoice): Collection {
        return PaymentAllocation::query()->where('allocatable_id', $invoice->id)->where('status', 'active')->get();
    }

    /**
     * @return list<float>
     */
    private function schedulesOf(SalesInvoice|PurchaseInvoice $invoice): array {
        return PaymentSchedule::where('payment_scheduleable_id', $invoice->id)
            ->orderBy('due_date')->orderBy('id')
            ->pluck('paid_amount')
            ->map(fn ($value) => (float) $value)
            ->all();
    }

    private function assertRejected(callable $action, string $errorKey): void {
        try {
            $action();
        } catch (InvalidAllocationException $exception) {
            $this->assertArrayHasKey($errorKey, $exception->errors(), 'Galat: ' . json_encode($exception->errors()));

            return;
        }

        $this->fail("Seharusnya ditolak pada {$errorKey}.");
    }
}
