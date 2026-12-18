<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\JournalVoucherItem;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\User\User;
use App\Services\Finances\JournalVoucherService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Tax\TaxPeriodLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Pembatalan dokumen menghapus jurnalnya (D-13). Keputusan pemilik produk 17 Desember 2026: pembatalan ditolak bila
 * jurnalnya berada di periode `hard_closed`, di tahun fiskal `closed`, atau memuat akun berperan PPN pada tanggal yang
 * terkunci kunci masa pajak; berlaku untuk semua dokumen yang lewat jalur void bersama, hanya bila penegakan periode aktif.
 */
class JournalVoidGuardTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        FiscalYear::initPermissions();
        FiscalPeriod::initPermissions();
        $periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subYear()->year, now()->year, now()->addYear()->year]) as $year) {
            $periods->generateYear($year);
        }
        $this->switchPeriodEnforcement(true);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function documentKinds(): array {
        return ['sales invoice' => ['sales'], 'purchase invoice' => ['purchase'], 'journal voucher' => ['voucher']];
    }

    private function bookedDocument(string $kind): SalesInvoice|PurchaseInvoice|JournalVoucher {
        return match ($kind) {
            'sales'    => $this->bookedSalesInvoice(1_000_000, null, null),
            'purchase' => $this->bookedPurchaseInvoice(1_000_000, null, null),
            default    => $this->postedVoucher(),
        };
    }

    private function postedVoucher(): JournalVoucher {
        $voucher = JournalVoucher::create([
            'code'      => 'JV-VOID-1',
            'date'      => now()->subDays(3),
            'branch_id' => $this->branch->id,
            'status'    => [FormStatus::DRAFT],
        ]);
        foreach ([['account_id' => $this->cash->id, 'debit' => 500_000, 'credit' => 0], ['account_id' => $this->sales->id, 'debit' => 0, 'credit' => 500_000]] as $index => $row) {
            JournalVoucherItem::create(['journal_voucher_id' => $voucher->id, 'line_no' => $index + 1, ...$row]);
        }
        app(JournalVoucherService::class)->onApproved($voucher->fresh());

        return $voucher->fresh();
    }

    private function cancelDocument(SalesInvoice|PurchaseInvoice|JournalVoucher $document): void {
        $service = match (true) {
            $document instanceof SalesInvoice    => app(SalesInvoiceService::class),
            $document instanceof PurchaseInvoice => app(PurchaseInvoiceService::class),
            default                              => app(JournalVoucherService::class),
        };
        $service->cancel($document->fresh());
    }

    private function journalOf(SalesInvoice|PurchaseInvoice|JournalVoucher $document): Journal {
        return Journal::query()->withoutGlobalScopes()->where('source_id', $document->id)->firstOrFail();
    }

    private function periodOfJournal(Journal $journal): FiscalPeriod {
        return app(FiscalPeriodService::class)->resolve(Carbon::parse($journal->transaction_date));
    }

    private function assertRejectedWithoutChange(SalesInvoice|PurchaseInvoice|JournalVoucher $document, Journal $journal, string $messageContains): void {
        $lines = DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNull('deleted_at')->count();
        $this->assertGreaterThan(0, $lines);

        try {
            $this->cancelDocument($document);
            $this->fail('Pembatalan harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
            $this->assertStringContainsString($messageContains, $exception->errors()['status'][0]);
        }

        $this->assertNotContains(FormStatus::CANCELED, $document->fresh()->status);
        $this->assertSame(JournalStatus::Posted->value, (string) $journal->fresh()->status);
        $this->assertSame($lines, DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNull('deleted_at')->count());
    }

    #[DataProvider('documentKinds')]
    public function test_cancel_in_an_open_period_is_allowed(string $kind): void {
        $document = $this->bookedDocument($kind);
        $journal  = $this->journalOf($document);

        $this->cancelDocument($document);

        $this->assertContains(FormStatus::CANCELED, $document->fresh()->status);
        $this->assertSame(JournalStatus::Voided->value, (string) $journal->fresh()->status);
    }

    #[DataProvider('documentKinds')]
    public function test_cancel_in_a_soft_closed_period_is_allowed(string $kind): void {
        $document = $this->bookedDocument($kind);
        $this->periodOfJournal($this->journalOf($document))->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();

        $this->cancelDocument($document);

        $this->assertContains(FormStatus::CANCELED, $document->fresh()->status);
    }

    #[DataProvider('documentKinds')]
    public function test_cancel_in_a_hard_closed_period_is_rejected_without_any_change(string $kind): void {
        $document = $this->bookedDocument($kind);
        $journal  = $this->journalOf($document);
        $this->periodOfJournal($journal)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();

        $this->assertRejectedWithoutChange($document, $journal, 'hard closed');
    }

    #[DataProvider('documentKinds')]
    public function test_cancel_in_a_closed_fiscal_year_is_rejected(string $kind): void {
        $document = $this->bookedDocument($kind);
        $journal  = $this->journalOf($document);
        $period   = $this->periodOfJournal($journal);
        FiscalYear::query()->whereKey($period->fiscal_year_id)->update(['status' => FiscalYear::STATUS_CLOSED]);

        $this->assertRejectedWithoutChange($document, $journal, 'fiscal year');
    }

    #[DataProvider('documentKinds')]
    public function test_cancel_is_not_blocked_when_period_enforcement_is_off(string $kind): void {
        $document = $this->bookedDocument($kind);
        $this->periodOfJournal($this->journalOf($document))->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $this->switchPeriodEnforcement(false);

        $this->cancelDocument($document);

        $this->assertContains(FormStatus::CANCELED, $document->fresh()->status);
    }

    public function test_cancel_is_allowed_again_after_the_period_is_reopened(): void {
        $document = $this->bookedDocument('sales');
        $period   = $this->periodOfJournal($this->journalOf($document));
        $period->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $period->forceFill(['status' => FiscalPeriod::STATUS_OPEN])->save();

        $this->cancelDocument($document);

        $this->assertContains(FormStatus::CANCELED, $document->fresh()->status);
    }

    private function lockTaxUntil(string $date): void {
        $locker = User::factory()->create();
        $this->grantFiscalPeriodPermissions($locker, ['lock_tax_period']);
        app(TaxPeriodLockService::class)->change($date, 'uji', $locker);
    }

    /**
     * Voucher yang memuat akun berperan PPN: dipetakan lewat profil posting bukan draft (sumber daftar akun PPN).
     */
    private function postedVatVoucher(): JournalVoucher {
        $vat      = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit');
        $profiles = app(PostingProfileService::class);
        $profiles->activate($profiles->createDraft('Profil PPN', '2010-01-01', '2019-12-31', ['tax_output' => $vat->id]));

        $voucher = JournalVoucher::create(['code' => 'JV-VAT-1', 'date' => now()->subDays(3), 'branch_id' => $this->branch->id, 'status' => [FormStatus::DRAFT]]);
        foreach ([['account_id' => $this->cash->id, 'debit' => 111_000, 'credit' => 0], ['account_id' => $vat->id, 'debit' => 0, 'credit' => 111_000]] as $index => $row) {
            JournalVoucherItem::create(['journal_voucher_id' => $voucher->id, 'line_no' => $index + 1, ...$row]);
        }
        app(JournalVoucherService::class)->onApproved($voucher->fresh());

        return $voucher->fresh();
    }

    public function test_cancel_of_a_vat_journal_on_or_before_the_tax_lock_date_is_rejected(): void {
        $voucher = $this->postedVatVoucher();
        $journal = $this->journalOf($voucher);
        $this->lockTaxUntil(now()->subDay()->toDateString());

        $this->assertRejectedWithoutChange($voucher, $journal, 'locked tax period');
    }

    public function test_cancel_of_a_vat_journal_after_the_tax_lock_date_is_allowed(): void {
        $voucher = $this->postedVatVoucher();
        $this->lockTaxUntil(now()->subDays(10)->toDateString());

        $this->cancelDocument($voucher);

        $this->assertContains(FormStatus::CANCELED, $voucher->fresh()->status);
    }

    public function test_the_tax_lock_does_not_block_cancel_of_a_journal_without_vat_accounts(): void {
        $document = $this->bookedDocument('voucher');
        $this->lockTaxUntil(now()->subDay()->toDateString());

        $this->cancelDocument($document);

        $this->assertContains(FormStatus::CANCELED, $document->fresh()->status);
    }

    public function test_the_tax_lock_is_not_enforced_while_period_enforcement_is_off(): void {
        $voucher = $this->postedVatVoucher();
        $this->lockTaxUntil(now()->subDay()->toDateString());
        $this->switchPeriodEnforcement(false);

        $this->cancelDocument($voucher);

        $this->assertContains(FormStatus::CANCELED, $voucher->fresh()->status);
    }
}
