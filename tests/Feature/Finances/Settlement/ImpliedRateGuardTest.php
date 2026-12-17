<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentImpliedRateGuard;
use App\Services\Finances\Settlement\PaymentRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementPreview;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Batas kurs tersirat pelunasan faktur valas yang dibayar mata uang dasar (keputusan pemilik produk 17 Desember 2026).
 * Kurs master USD/IDR = 15.500; toleransi bawaan 2 persen (`finance.payment_implied_rate_tolerance_percent`).
 */
class ImpliedRateGuardTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, EnablesPaymentSettlement, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private const FIELD = 'allocations.0.payment_amount';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15500', now()->subDays(10)->toDateString());
    }

    private function grantOverride(bool $granted = true): void {
        // Izin baca faktur dan alokasi disertakan agar penyunting dapat melihat baris draft (hanya izin kurs yang diubah-ubah).
        $entry = fn (string $model, array $permissions): array => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $permissions]]];
        Session::put('permissions', [
            PaymentEntry::class      => $entry(PaymentEntry::class, ['override_exchange_rate' => $granted, 'select' => true, 'read' => true, 'write' => true, 'create' => true]),
            SalesInvoice::class      => $entry(SalesInvoice::class, ['select' => true, 'read' => true, 'write' => true]),
            PaymentAllocation::class => $entry(PaymentAllocation::class, ['select' => true]),
        ]);
        $this->actingAs($this->user);
    }

    private function assertRejectedOnPaymentAmount(Closure $action, string $messageKey): void {
        try {
            $action();
            $this->fail('Pelunasan harus ditolak.');
        } catch (InvalidAllocationException $exception) {
            $this->assertArrayHasKey(self::FIELD, $exception->errors());
            $this->assertStringContainsString(__("finances/paymentAllocation.errors.{$messageKey}", ['percent' => app(PaymentImpliedRateGuard::class)->tolerancePercent()]), $exception->errors()[self::FIELD][0]);
        }
    }

    private function allocateReceipt(SalesInvoice $invoice, string $paymentAmount, ?string $reason = null, ?string $actorId = null): PaymentEntry {
        $payment = $this->unlinkedReceipt(20_000_000);
        if ($reason !== null || $actorId !== null) {
            $payment->forceFill(['exchange_rate_override_reason' => $reason, 'exchange_rate_override_by_id' => $actorId])->save();
        }

        return $this->approveWithAllocations($payment->fresh(), [[$invoice, '1000', $paymentAmount]]);
    }

    private function allocateDisbursement(PurchaseInvoice $invoice, string $paymentAmount, ?string $reason = null): PaymentEntry {
        $payment = $this->disbursement($this->makeUnpaidPurchaseInvoice(1), 20_000_000, null, ['paymentable_type' => null, 'paymentable_id' => null])->fresh();
        if ($reason !== null) {
            $payment->forceFill(['exchange_rate_override_reason' => $reason])->save();
        }

        return $this->approveWithAllocations($payment, [[$invoice, '1000', $paymentAmount]]);
    }

    public function test_a_receipt_within_the_tolerance_needs_no_permission(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->allocateReceipt($invoice, '15750000');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_a_receipt_beyond_the_tolerance_is_rejected_without_permission(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateReceipt($invoice, '1'), 'implied_rate_forbidden');

        $this->assertSame(0, DB::table('payment_allocations')->count());
        $this->assertSame(0.0, (float) $invoice->fresh()->paid_amount);
    }

    public function test_a_receipt_beyond_the_tolerance_needs_a_reason_even_with_permission(): void {
        $this->grantOverride();
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateReceipt($invoice, '14000000'), 'implied_rate_reason_required');

        $this->assertSame(0, DB::table('payment_allocations')->count());
    }

    public function test_a_receipt_beyond_the_tolerance_is_accepted_with_permission_and_reason(): void {
        $this->grantOverride();
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->allocateReceipt($invoice, '14000000', 'Potongan kurs disepakati');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_the_approver_without_permission_may_apply_an_override_recorded_by_an_authorized_user(): void {
        $this->grantOverride(false);
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->allocateReceipt($invoice, '14000000', 'Potongan kurs disepakati', (string) $this->user->id);

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_a_recorded_actor_without_a_reason_is_not_enough(): void {
        $this->grantOverride(false);
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateReceipt($invoice, '14000000', null, (string) $this->user->id), 'implied_rate_reason_required');
    }

    public function test_a_disbursement_beyond_the_tolerance_follows_the_same_rule(): void {
        $invoice = $this->bookedPurchaseInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateDisbursement($invoice, '17000000'), 'implied_rate_forbidden');

        $this->grantOverride();
        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateDisbursement($invoice, '17000000'), 'implied_rate_reason_required');

        $this->allocateDisbursement($invoice, '17000000', 'Selisih kurs disepakati pemasok');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_a_disbursement_within_the_tolerance_needs_no_permission(): void {
        $invoice = $this->bookedPurchaseInvoice(1000, '15500');

        $this->allocateDisbursement($invoice, '15200000');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_the_tolerance_is_configurable(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        config(['finance.payment_implied_rate_tolerance_percent' => 10]);

        $this->allocateReceipt($invoice, '14400000');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_a_zero_tolerance_rejects_any_difference_and_accepts_the_exact_master_rate(): void {
        config(['finance.payment_implied_rate_tolerance_percent' => 0]);
        $invoice = $this->bookedSalesInvoice(2000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateReceipt($invoice, '15500001'), 'implied_rate_forbidden');

        $this->allocateReceipt($invoice, '15500000');

        $this->assertSame(1000.0, (float) $invoice->fresh()->paid_amount);
    }

    public function test_without_a_master_rate_the_invoice_rate_is_the_reference(): void {
        DB::table('exchange_rates')->delete();
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->allocateReceipt($invoice, '1'), 'implied_rate_forbidden');

        $this->allocateReceipt($invoice, '15600000');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_a_base_currency_invoice_is_not_affected(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->unlinkedReceipt(1000);

        $this->approveWithAllocations($payment, [[$invoice, '1000']]);

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    private function applyAdvance(PaymentEntry $advance, SalesInvoice $invoice, string $paymentAmount, ?string $reason = null): void {
        app(PaymentAllocationService::class)->applyAdvance($advance->fresh(), [new AllocationInput($invoice::class, $invoice->id, '1000', $paymentAmount, $reason)]);
    }

    public function test_applying_an_advance_beyond_the_tolerance_needs_permission_and_a_reason(): void {
        $advance = $this->approveWithAllocations($this->unlinkedReceipt(20_000_000), []);
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => $this->applyAdvance($advance, $invoice, '14000000', 'Alasan'), 'implied_rate_forbidden');

        $this->grantOverride();
        $this->assertRejectedOnPaymentAmount(fn () => $this->applyAdvance($advance, $invoice, '14000000'), 'implied_rate_reason_required');
        $this->assertSame(0, DB::table('payment_allocations')->where('kind', 'advance_application')->count());

        Event::fake([AuditableModelSaved::class]);
        $this->applyAdvance($advance, $invoice, '14000000', 'Potongan kurs disepakati');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        Event::assertDispatched(AuditableModelSaved::class, fn (AuditableModelSaved $event): bool => $event->action === 'implied_rate_override'
            && $event->dataAfter['reason'] === 'Potongan kurs disepakati'
            && $event->dataAfter['actor_id'] === $this->user->id);
    }

    public function test_applying_an_advance_within_the_tolerance_needs_neither(): void {
        $advance = $this->approveWithAllocations($this->unlinkedReceipt(20_000_000), []);
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->applyAdvance($advance, $invoice, '15750000');

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function draftData(SalesInvoice $invoice, string $paymentAmount, ?string $reason): array {
        return [
            'date'                          => now()->toDateString(),
            'paid_amount'                   => 20_000_000,
            'payment_type'                  => 'receive',
            'party_type'                    => 'customer',
            'partyable'                     => ['id' => $this->customerId],
            'currency'                      => ['code' => 'IDR'],
            'branch_id'                     => $this->branch->id,
            'allocations'                   => [['id' => $invoice->id, 'amount' => '1000', 'payment_amount' => $paymentAmount]],
            'exchange_rate_override_reason' => $reason,
            'status'                        => [FormStatus::DRAFT],
        ];
    }

    public function test_saving_a_draft_beyond_the_tolerance_records_the_reason_and_the_authorized_actor(): void {
        $this->grantOverride();
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $draft = app(PaymentEntryService::class)->create($this->draftData($invoice, '14000000', 'Potongan kurs disepakati'));

        $this->assertSame('Potongan kurs disepakati', $draft->fresh()->exchange_rate_override_reason);
        $this->assertSame((string) $this->user->id, (string) $draft->fresh()->exchange_rate_override_by_id);
    }

    public function test_saving_a_draft_beyond_the_tolerance_is_rejected_without_permission_or_reason(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $this->assertRejectedOnPaymentAmount(fn () => app(PaymentEntryService::class)->create($this->draftData($invoice, '14000000', 'Alasan')), 'implied_rate_forbidden');

        $this->grantOverride();
        $this->assertRejectedOnPaymentAmount(fn () => app(PaymentEntryService::class)->create($this->draftData($invoice, '14000000', null)), 'implied_rate_reason_required');
    }

    public function test_a_draft_within_the_tolerance_stores_no_override_record(): void {
        $this->grantOverride();
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $draft = app(PaymentEntryService::class)->create($this->draftData($invoice, '15750000', 'Tidak dipakai'));

        $this->assertNull($draft->fresh()->exchange_rate_override_reason);
        $this->assertNull($draft->fresh()->exchange_rate_override_by_id);
    }

    public function test_the_screen_preview_flags_a_deviating_implied_rate_without_rejecting_it(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $input   = [
            'date'         => now()->toDateString(),
            'paid_amount'  => 20_000_000,
            'payment_type' => 'receive',
            'party_type'   => 'customer',
            'partyable'    => ['id' => $this->customerId],
            'currency'     => ['code' => 'IDR'],
            'allocations'  => [['id' => $invoice->id, 'amount' => '1000', 'payment_amount' => '14000000']],
        ];

        $result = app(PaymentSettlementPreview::class)->preview($input);

        $this->assertTrue($result['implied_rate']['deviates']);
        $this->assertArrayNotHasKey('allocations.0.payment_amount', $result['errors']);

        $input['allocations'][0]['payment_amount'] = '15500000';
        $this->assertFalse(app(PaymentSettlementPreview::class)->preview($input)['implied_rate']['deviates']);
    }

    public function test_a_stored_actor_survives_a_resave_of_the_same_draft_by_a_user_without_permission(): void {
        $this->grantOverride();
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $draft   = app(PaymentEntryService::class)->create($this->draftData($invoice, '14000000', 'Potongan kurs disepakati'));
        $actor   = (string) $draft->fresh()->exchange_rate_override_by_id;

        $this->grantOverride(false);
        app(PaymentEntryService::class)->update($draft->fresh(), $this->draftData($invoice, '14000000', 'Potongan kurs disepakati'));

        $this->assertSame($actor, (string) $draft->fresh()->exchange_rate_override_by_id);
    }

    public function test_changing_the_payment_day_drops_the_stored_actor(): void {
        $this->grantOverride();
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $draft   = app(PaymentEntryService::class)->create($this->draftData($invoice, '14000000', 'Potongan kurs disepakati'));

        $this->grantOverride(false);
        $changed = [...$this->draftData($invoice, '14000000', 'Potongan kurs disepakati'), 'date' => now()->subDay()->toDateString()];

        $this->assertRejectedOnPaymentAmount(fn () => app(PaymentEntryService::class)->update($draft->fresh(), $changed), 'implied_rate_forbidden');
    }

    /**
     * Draft beralasan dan berpelaku (pengguna berizin) pada kurs tersirat yang menyimpang; sesudahnya pengguna tanpa izin.
     */
    private function approvedDraft(SalesInvoice $invoice): PaymentEntry {
        $this->grantOverride();
        $draft = app(PaymentEntryService::class)->create($this->draftData($invoice, '14000000', 'Potongan kurs disepakati'));
        $this->grantOverride(false);

        return $draft->fresh();
    }

    public function test_changing_only_the_currency_drops_an_actor_stored_for_another_currency(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $draft   = $this->approvedDraft($invoice);
        // Baris alokasi dan alasan identik dengan input; hanya mata uang tersimpan yang berbeda.
        $draft->forceFill(['currency_code' => 'USD'])->save();

        $this->assertRejectedOnPaymentAmount(fn () => app(PaymentEntryService::class)->update($draft->fresh(), $this->draftData($invoice, '14000000', 'Potongan kurs disepakati')), 'implied_rate_forbidden');
    }

    public function test_changing_the_party_the_type_or_the_accounts_drops_the_stored_actor(): void {
        $invoice  = $this->bookedSalesInvoice(1000, '15500');
        $draft    = $this->approvedDraft($invoice);
        $account  = $this->makeAccount('1999', 'Kas Uji', 'asset', 'debit', 'cash');
        $original = $draft->only(['party_type', 'partyable_id', 'paymentable_id', 'account_paid_from_id', 'account_paid_to_id']);

        foreach ([['party_type', 'supplier'], ['partyable_id', (string) Str::ulid()], ['paymentable_id', (string) Str::ulid()], ['account_paid_from_id', $account->id], ['account_paid_to_id', $account->id]] as [$field, $value]) {
            $draft->forceFill([...$original, $field => $value])->save();

            $this->assertRejectedOnPaymentAmount(fn () => app(PaymentEntryService::class)->update($draft->fresh(), $this->draftData($invoice, '14000000', 'Potongan kurs disepakati')), 'implied_rate_forbidden');
        }
    }

    public function test_the_permission_is_read_from_the_roles_when_there_is_no_session(): void {
        $this->actingAs($this->user);
        Session::forget('permissions');
        $guard = app(PaymentImpliedRateGuard::class);
        $this->assertFalse($guard->mayOverride(null));

        $this->grantModelPermissions($this->user, PaymentEntry::class, [PaymentRateOverride::PERMISSION]);

        $this->assertTrue($guard->mayOverride(null));
    }

    public function test_the_role_fallback_ignores_disabled_deleted_and_only_creator_roles(): void {
        $this->actingAs($this->user);
        Session::forget('permissions');
        $guard = app(PaymentImpliedRateGuard::class);

        $this->grantModelPermissions($this->user, PaymentEntry::class, [PaymentRateOverride::PERMISSION], roleDisabled: true);
        $this->assertFalse($guard->mayOverride(null), 'Peran nonaktif');

        $this->grantModelPermissions($this->user, PaymentEntry::class, [PaymentRateOverride::PERMISSION], onlyCreator: true);
        $this->assertFalse($guard->mayOverride(null), 'Izin hanya milik sendiri');

        $deleted = $this->grantModelPermissions($this->user, PaymentEntry::class, [PaymentRateOverride::PERMISSION]);
        $this->assertTrue($guard->mayOverride(null));
        $deleted->delete();
        $this->assertFalse($guard->mayOverride(null), 'Peran terhapus lunak');
    }
}