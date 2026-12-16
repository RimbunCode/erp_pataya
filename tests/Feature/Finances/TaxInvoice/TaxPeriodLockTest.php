<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Exceptions\Finances\TaxPeriodLockedException;
use App\Models\Core\Log;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\TaxLockChange;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\Tax\TaxPeriodLockService;
use App\Services\Finances\TaxInvoice\PurchaseInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 12 (Requirement 11): kunci masa pajak PPN. Hari uji 11 Desember 2026 (zona UTC). Titik penegakan:
 * aksi Faktur Pajak (catat, batal, ganti, Faktur Pajak Masukan, pembatalan Purchase Invoice) dan jurnal berakun peran PPN.
 */
class TaxPeriodLockTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private TaxPeriodLockService $lock;
    private User $locker;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
        FiscalPeriod::initPermissions();
        $this->lock   = app(TaxPeriodLockService::class);
        $this->locker = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->locker, ['lock_tax_period']);
    }

    private function enforce(bool $on = true): void {
        $this->switchPeriodEnforcement($on);
    }

    private function setLock(?string $date, string $reason = 'uji'): void {
        $this->lock->change($date, $reason, $this->locker);
    }

    private function assertLockedFor(callable $action): void {
        try {
            $action();
            $this->fail('Aksi harus ditolak oleh kunci masa pajak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tax_invoice', $e->errors());
            $this->assertStringContainsString('locked tax period', $e->errors()['tax_invoice'][0]);
        }
    }

    /* ------------------------------------------------------------------ mengubah kunci */

    public function test_changing_the_lock_requires_the_permission_from_the_database_roles(): void {
        $nobody = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        $this->lock->change('2026-11-30', null, $nobody);
    }

    public function test_moving_forward_needs_no_reason_and_is_recorded_and_audited(): void {
        $first = $this->lock->change('2026-10-31', null, $this->locker);
        $this->lock->change('2026-11-30', null, $this->locker);

        $this->assertSame('2026-11-30', $this->lock->lockDate());
        $this->assertNull($first->old_date);
        $this->assertSame('2026-10-31', $first->new_date->toDateString());
        $this->assertSame($this->locker->id, $first->changed_by_id);
        $this->assertSame(2, TaxLockChange::query()->count());
        $this->assertSame(2, Log::query()->where('action', 'tax_lock_changed')->count());
    }

    public function test_moving_back_or_releasing_requires_a_reason_and_keeps_the_old_value_when_refused(): void {
        $this->setLock('2026-11-30');

        foreach ([['2026-10-31', null], ['2026-10-31', '   '], [null, null]] as [$date, $reason]) {
            try {
                $this->lock->change($date, $reason, $this->locker);
                $this->fail('Alasan wajib.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('reason', $e->errors());
            }
            $this->assertSame('2026-11-30', $this->lock->lockDate());
        }

        $this->lock->change('2026-10-31', ' SPT dibetulkan ', $this->locker);
        $this->assertSame('2026-10-31', $this->lock->lockDate());
        $this->assertSame('SPT dibetulkan', TaxLockChange::query()->latest('created_at')->latest('id')->first()->reason);

        $this->lock->change(null, 'Kunci dilepas', $this->locker);
        $this->assertNull($this->lock->lockDate());
    }

    public function test_an_unchanged_value_records_nothing_and_a_future_or_malformed_date_is_refused(): void {
        $this->setLock('2026-11-30');
        $count = TaxLockChange::query()->count();

        $this->assertNull($this->lock->change('2026-11-30', null, $this->locker));
        $this->assertSame($count, TaxLockChange::query()->count());

        foreach (['2026-12-12', '2026-13-45', 'bukan-tanggal'] as $date) {
            try {
                $this->lock->change($date, 'x', $this->locker);
                $this->fail('Tanggal harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('tax_lock_date', $e->errors());
            }
        }
        $this->assertSame('2026-11-30', $this->lock->lockDate());
    }

    public function test_the_general_settings_form_cannot_write_the_lock(): void {
        $this->expectException(ValidationException::class);
        app(SettingsService::class)->update(FinanceSetting::class, ['tax_lock_date' => '2026-11-30']);
    }

    /* ------------------------------------------------------------------ Faktur Pajak Keluaran */

    public function test_recording_a_sales_tax_invoice_on_or_before_the_lock_date_is_refused(): void {
        $this->enforce();
        $this->setLock('2026-12-05');
        $service = app(SalesInvoiceTaxInvoiceService::class);
        $invoice = $this->taxSalesInvoice();

        $this->assertLockedFor(fn () => $service->record($invoice, '01', '010.000-26.00000001', '2026-12-05'));
        $this->assertLockedFor(fn () => $service->record($invoice, '01', '010.000-26.00000001', '2026-12-03'));
        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);

        $service->record($invoice, '01', '010.000-26.00000001', '2026-12-06');
        $this->assertSame('010.000-26.00000001', $invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_marking_a_sales_tax_invoice_canceled_in_a_locked_month_is_refused(): void {
        $this->enforce();
        $service = app(SalesInvoiceTaxInvoiceService::class);
        $invoice = $this->taxSalesInvoice();
        $service->record($invoice, '01', '010.000-26.00000001', '2026-12-05');

        $this->setLock('2026-12-05');
        $this->assertLockedFor(fn () => $service->markCanceled($invoice->fresh(), 'Salah nama'));
        $this->assertSame('010.000-26.00000001', $invoice->fresh()->tax_invoice_serial_number);

        $this->setLock('2026-12-04', 'dibuka kembali');
        $service->markCanceled($invoice->fresh(), 'Salah nama');
        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_replacing_a_sales_tax_invoice_is_refused_when_the_replaced_one_is_locked_even_if_the_new_date_is_open(): void {
        $this->enforce();
        $service = app(SalesInvoiceTaxInvoiceService::class);
        $invoice = $this->taxSalesInvoice();
        $service->record($invoice, '01', '010.000-26.00000001', '2026-12-05');

        $this->setLock('2026-12-06');
        $this->assertLockedFor(fn () => $service->recordReplacement($invoice->fresh(), '01', '010.000-26.00000002', '2026-12-08'));

        $this->setLock('2026-12-04', 'dibuka kembali');
        $service->recordReplacement($invoice->fresh(), '01', '010.000-26.00000002', '2026-12-08');
        $this->assertSame('010.000-26.00000002', $invoice->fresh()->tax_invoice_serial_number);
    }

    /* ------------------------------------------------------------------ Faktur Pajak Masukan */

    public function test_recording_or_editing_a_purchase_tax_invoice_in_a_locked_month_is_refused(): void {
        $this->enforce();
        $service = app(PurchaseInvoiceTaxInvoiceService::class);
        $invoice = $this->taxPurchaseInvoice();
        $service->record($invoice, '01', '010.000-26.00000101', '2026-12-03');

        $this->setLock('2026-12-05');
        // Tanggal baru terkunci.
        $this->assertLockedFor(fn () => $service->record($invoice->fresh(), '01', '010.000-26.00000102', '2026-12-04'));
        // Tanggal baru terbuka, tetapi yang tercatat berada pada masa terkunci: tidak boleh diubah.
        $this->assertLockedFor(fn () => $service->record($invoice->fresh(), '01', '010.000-26.00000102', '2026-12-08'));
        $this->assertSame('010.000-26.00000101', $invoice->fresh()->tax_invoice_serial_number);

        // Faktur lain yang belum punya Faktur Pajak: tanggal terbuka lolos.
        $other = $this->taxPurchaseInvoice();
        $service->record($other, '01', '010.000-26.00000103', '2026-12-08');
        $this->assertSame('010.000-26.00000103', $other->fresh()->tax_invoice_serial_number);
    }

    public function test_canceling_a_purchase_invoice_with_a_locked_tax_invoice_is_refused_and_changes_nothing(): void {
        $this->enforce();
        $invoice = $this->taxPurchaseInvoice();
        app(PurchaseInvoiceTaxInvoiceService::class)->record($invoice, '01', '010.000-26.00000101', '2026-12-03');

        $this->setLock('2026-12-05');
        $this->assertLockedFor(fn () => app(PurchaseInvoiceService::class)->cancel($invoice->fresh()));
        $fresh = $invoice->fresh();
        $this->assertSame('010.000-26.00000101', $fresh->tax_invoice_serial_number);
        $this->assertNotContains(FormStatus::CANCELED->value, array_map(fn ($s) => $s instanceof FormStatus ? $s->value : $s, (array) $fresh->status));
    }

    /* ------------------------------------------------------------------ sakelar dan null */

    public function test_nothing_is_enforced_while_period_enforcement_is_off_or_the_lock_is_empty(): void {
        $service = app(SalesInvoiceTaxInvoiceService::class);

        // Kunci terpasang tetapi penegakan periode nonaktif.
        $this->setLock('2026-12-10');
        $this->assertNull($this->lock->enforcedLockDate());
        $first = $this->taxSalesInvoice();
        $service->record($first, '01', '010.000-26.00000001', '2026-12-03');
        $this->assertSame('010.000-26.00000001', $first->fresh()->tax_invoice_serial_number);

        // Penegakan aktif tetapi tanpa kunci.
        $this->enforce();
        $this->setLock(null, 'dilepas');
        $this->assertNull($this->lock->enforcedLockDate());
        $second = $this->taxSalesInvoice();
        $service->record($second, '01', '010.000-26.00000002', '2026-12-03');
        $this->assertSame('010.000-26.00000002', $second->fresh()->tax_invoice_serial_number);
    }

    /* ------------------------------------------------------------------ jurnal berakun PPN */

    /**
     * @return array{0: Account, 1: Account, 2: Account} kas, PPN keluaran, penjualan
     */
    private function journalFixtures(string $profileStatus = 'active'): array {
        FiscalYear::initPermissions();
        app(FiscalPeriodService::class)->generateYear(2026);
        $cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $ppn     = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit');
        $revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');

        $profiles = app(PostingProfileService::class);
        $profile  = $profiles->createDraft('Profil PPN', '2020-01-01', null, ['tax_output' => $ppn->id]);
        if ($profileStatus === 'active') {
            $profiles->activate($profile);
        }

        return [$cash, $ppn, $revenue];
    }

    private function postVat(Account $cash, Account $ppn, string $date): void {
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date, 'UTC'),
            lines: [
                new JournalLineDraft($cash->id, 1100, 0, againstAccountId: $ppn->id),
                new JournalLineDraft($ppn->id, 0, 1100, againstAccountId: $cash->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    public function test_a_journal_with_a_vat_account_on_or_before_the_lock_date_is_refused_and_a_later_one_passes(): void {
        [$cash, $ppn] = $this->journalFixtures();
        $this->enforce();
        $this->setLock('2026-10-31');

        foreach (['2026-10-15', '2026-10-31'] as $date) {
            try {
                $this->postVat($cash, $ppn, $date);
                $this->fail('Jurnal berakun PPN pada masa terkunci harus ditolak.');
            } catch (TaxPeriodLockedException $e) {
                $this->assertInstanceOf(ClosedPeriodException::class, $e);
                $this->assertStringContainsString('locked tax period', $e->getMessage());
            }
        }

        $this->postVat($cash, $ppn, '2026-11-01');
        $this->assertSame(1, Journal::query()->count());
    }

    public function test_a_journal_without_vat_accounts_is_not_affected_by_the_lock(): void {
        [$cash, , $revenue] = $this->journalFixtures();
        $this->enforce();
        $this->setLock('2026-10-31');

        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-10-15', 'UTC'),
            lines: [
                new JournalLineDraft($cash->id, 1000, 0, againstAccountId: $revenue->id),
                new JournalLineDraft($revenue->id, 0, 1000, againstAccountId: $cash->id),
            ],
            branchId: $this->branch->id,
        ));

        $this->assertSame(1, Journal::query()->count());
    }

    public function test_vat_journals_post_while_enforcement_is_off_no_lock_is_set_or_the_role_is_only_in_a_draft_profile(): void {
        [$cash, $ppn] = $this->journalFixtures();

        // Penegakan nonaktif.
        $this->setLock('2026-10-31');
        $this->postVat($cash, $ppn, '2026-10-15');

        // Penegakan aktif tetapi kunci dilepas.
        $this->enforce();
        $this->setLock(null, 'dilepas');
        $this->postVat($cash, $ppn, '2026-10-16');
        $this->assertSame(2, Journal::query()->count());
    }

    public function test_an_account_mapped_only_in_a_draft_profile_does_not_count_as_a_vat_account(): void {
        [$cash, $ppn] = $this->journalFixtures('draft');
        $this->enforce();
        $this->setLock('2026-10-31');

        $this->assertSame([], $this->lock->taxAccountIds());
        $this->postVat($cash, $ppn, '2026-10-15');
        $this->assertSame(1, Journal::query()->count());
    }
}
