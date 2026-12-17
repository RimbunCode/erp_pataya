<?php

namespace Tests\Feature\Finances\Ledger\Branch;

use App\Enums\RateType;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Golden lintas jenis posting, bagian jalur pelunasan, retur, dan revaluasi (Finance G1b, Task 3.6, B-1, Requirement 4.1
 * dan 11.2): skenario yang sama diposting dua kali, sekali dengan dokumen bercabang dan sekali dengan dokumen tanpa cabang,
 * lalu seluruh baris Buku Besar dibandingkan sebagai multiset (akun, debit, kredit, pihak, kolom asing, kurs, versi pajak,
 * tanggal, periode, kunci posting). Hanya `branch_id` baris yang boleh berbeda.
 *
 * Sepuluh jenis posting dokumen (Sales Invoice, Purchase Invoice, Payment Entry bentuk Fase 2, Delivery Note, Purchase
 * Receipt, Stock Entry, dan empat jalur aset) sudah dibandingkan dengan cara yang sama di
 * `AutomaticJournalBranchTest::test_the_same_document_without_a_branch_posts_identical_lines_and_no_branch`; berkas ini
 * melengkapinya dengan jalur yang belum tercakup di sana: retur penjualan dan pembelian (nota kredit), pelunasan dan
 * pembayaran Fase 4, penerapan uang muka, dan revaluasi selisih kurs. Tidak dicakup: Journal Voucher (tidak diubah G1b),
 * pembalikan jurnal (B-6 di tes pembalikan), dan jurnal penutup tahun (selalu tanpa cabang, U-G1b-9). Tes memakai trigger
 * SQLite dan dilewati pada driver lain.
 */
class CrossPostingBranchParityTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $unrealizedGain;
    private Account $unrealizedLoss;
    private Account $usdBank;
    private Account $equity;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $this->unrealizedGain = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $this->unrealizedLoss = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $this->usdBank        = $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $this->usdBank->forceFill(['currency_code' => 'USD'])->save();
        $this->equity = $this->makeAccount('3000', 'Modal', 'equity', 'credit');
        $profile      = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $this->unrealizedGain, 'unrealized_fx_loss' => $this->unrealizedLoss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['select', 'read', 'post']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function scenarios(): array {
        $names = ['salesReturn', 'purchaseReturn', 'salesSettlement', 'purchaseDisbursement', 'advanceApplication'];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    // ------------------------------------------------------------------ skenario

    private function runSalesReturn(): void {
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->bookedSalesReturn($original, 300, '15600');
    }

    private function runPurchaseReturn(): void {
        $original = $this->bookedPurchaseInvoice(1000, '15500');
        $this->bookedPurchaseReturn($original, 400, '15600');
    }

    private function runSalesSettlement(): void {
        $this->approve($this->receipt($this->bookedSalesInvoice(1000, '15500'), 400, '15700'));
    }

    private function runPurchaseDisbursement(): void {
        $this->approve($this->disbursement($this->bookedPurchaseInvoice(1000, '15500'), 600, '15400'));
    }

    private function runAdvanceApplication(): void {
        $payment = $this->approveWithAllocations($this->unlinkedReceipt(1000), []);
        $invoice = $this->bookedSalesInvoice(700, null, null);
        app(PaymentAllocationService::class)->applyAdvance($payment->fresh(), [AllocationInput::for($invoice, 600)]);
    }

    private function runFxRevaluation(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $this->bookedSalesInvoice(1000, '15500');
        $base = '1550000.00';
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-01-05 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($this->usdBank->id, debit: $base, foreign: new ForeignAmount('USD', '100', '15500')),
                new JournalLineDraft($this->equity->id, credit: $base),
            ],
        ));
        app(FxRevaluationService::class)->post(FiscalPeriod::query()->where('name', '2026-01')->firstOrFail(), $this->user);
    }

    // ------------------------------------------------------------------ pembanding

    /**
     * Menjalankan `$posting` di dalam savepoint (dibatalkan sesudahnya) dan mengembalikan baris Buku Besar. Bila
     * `$withBranch` false, dokumen sumber dikosongkan cabangnya oleh trigger SQLite (DDL ikut transaksi sehingga hilang
     * bersama rollback).
     *
     * @return list<object>
     */
    private function ledgerOf(Closure $posting, bool $withBranch): array {
        DB::beginTransaction();

        try {
            if (! $withBranch) {
                $this->stripDocumentBranchesOnWrite();
            }
            app(SourceBranchRegistry::class)->flush();
            // Metode Pembayaran yang dibuat di run sebelumnya ikut dibatalkan; buang cache id-nya agar dibuat ulang.
            $this->cashPaymentMethodIds = [];
            $posting();

            return DB::table('general_ledgers as gl')
                ->join('accounts as a', 'a.id', '=', 'gl.account_id')
                ->join('journals as j', 'j.id', '=', 'gl.journal_id')
                ->whereNull('gl.deleted_at')
                ->orderBy('gl.journal_id')->orderBy('gl.line_no')
                ->get([
                    'a.account_number as code', 'gl.debit', 'gl.credit', 'gl.branch_id', 'gl.line_no', 'gl.partyable_type', 'gl.partyable_id',
                    'gl.foreign_currency_code', 'gl.foreign_debit', 'gl.foreign_credit', 'gl.exchange_rate', 'gl.tax_rule_version_id',
                    'j.posting_key', 'j.transaction_date', 'j.fiscal_period_id', 'j.source_type', 'j.is_revaluation',
                ])->all();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Baris tanpa `branch_id` (termasuk `line_no`, pihak, periode, dan versi pajak persis; setUp membuat pihak dan periode di luar
     * savepoint sehingga id-nya sama antar run). ULID dokumen pada kunci posting dinormalkan karena dokumen dibuat ulang tiap
     * run. Diurutkan sebagai multiset.
     *
     * @param  list<object>  $rows
     * @return list<array<int, mixed>>
     */
    private function multiset(array $rows): array {
        $ulid  = '/[0-9a-z]{26}/i';
        $strip = fn (object $row): array => [
            $row->code, $row->line_no, (string) $row->debit, (string) $row->credit, $row->partyable_type, $row->partyable_id,
            $row->foreign_currency_code, $row->foreign_debit === null ? null : (string) $row->foreign_debit, $row->foreign_credit === null ? null : (string) $row->foreign_credit,
            $row->exchange_rate === null ? null : (string) $row->exchange_rate, $row->tax_rule_version_id,
            $row->posting_key === null ? null : preg_replace($ulid, '#', $row->posting_key), substr((string) $row->transaction_date, 0, 10),
            $row->fiscal_period_id, $row->source_type, (bool) $row->is_revaluation,
        ];
        $flat = array_map(fn (object $row): array => $strip($row), $rows);
        usort($flat, fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));

        return $flat;
    }

    /**
     * @param  list<object>  $rows
     * @return list<string|null>
     */
    private function branchesOf(array $rows): array {
        return array_values(array_unique(array_map(fn (object $row): ?string => $row->branch_id, $rows), SORT_REGULAR));
    }

    #[DataProvider('scenarios')]
    public function test_the_same_scenario_without_branches_posts_the_same_multiset_of_lines_and_only_the_branch_differs(string $scenario): void {
        $this->skipUnlessSqlite();
        $posting = fn () => $this->{'run' . ucfirst($scenario)}();

        $with    = $this->ledgerOf($posting, true);
        $without = $this->ledgerOf($posting, false);

        $this->assertNotEmpty($with);
        $this->assertSame($this->multiset($with), $this->multiset($without), "Skenario {$scenario}: baris jurnal harus identik kecuali cabang.");
        // Dokumen bercabang: seluruh baris di cabang dokumen. Dokumen tanpa cabang: tetap terposting, tanpa cabang (Requirement 1.3).
        $this->assertSame([$this->branch->id], $this->branchesOf($with));
        $this->assertSame([null], $this->branchesOf($without));
    }

    /**
     * Revaluasi (Requirement 9.1): baris lawan untung/rugi dipecah per kelompok cabang, jadi jumlah barisnya dapat berbeda
     * dari posting tanpa cabang; yang harus sama adalah total debit dan kredit per akun, kunci posting, tanggal, dan
     * penanda revaluasi. Setiap kelompok cabang pada jurnal bercabang seimbang sendiri.
     */
    public function test_a_revaluation_posts_the_same_totals_per_account_with_or_without_document_branches(): void {
        $this->skipUnlessSqlite();
        $posting = fn () => $this->runFxRevaluation();

        $with    = $this->ledgerOf($posting, true);
        $without = $this->ledgerOf($posting, false);

        $this->assertNotEmpty($with);
        $this->assertSame([null], $this->branchesOf($without), 'Run tanpa cabang harus benar-benar tanpa cabang.');
        $perAccount = function (array $rows): array {
            $sums = [];
            foreach ($rows as $row) {
                $key        = $row->code . '|' . preg_replace('/[0-9a-z]{26}/i', '#', (string) $row->posting_key) . '|' . substr((string) $row->transaction_date, 0, 10) . '|' . (int) $row->is_revaluation;
                $sums[$key] = bcadd($sums[$key] ?? '0', bcsub((string) $row->debit, (string) $row->credit, 4), 4);
            }
            ksort($sums);

            return $sums;
        };
        $this->assertSame($perAccount($with), $perAccount($without));
        // Jurnal bercabang: faktur di cabang dokumen, kas/bank tanpa cabang; keduanya muncul dan seimbang per kelompok.
        $this->assertEqualsCanonicalizing([$this->branch->id, null], $this->branchesOf($with));
        $groups = [];
        foreach ($with as $row) {
            $groups[(string) $row->branch_id] = bcadd($groups[(string) $row->branch_id] ?? '0', bcsub((string) $row->debit, (string) $row->credit, 4), 4);
        }
        foreach ($groups as $key => $difference) {
            $this->assertSame('0.0000', $difference, "Kelompok cabang '{$key}' harus seimbang sendiri.");
        }
    }

    /** Trigger dan DDL dalam savepoint di tes ini khusus SQLite (driver tes di `phpunit.xml`). */
    private function skipUnlessSqlite(): void {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tes ini memakai trigger SQLite.');
        }
    }

    /**
     * Membuat semua dokumen sumber dalam run ini tanpa cabang, walau fixture bersama mengisinya: trigger SQLite
     * mengosongkannya setelah setiap tulis.
     */
    private function stripDocumentBranchesOnWrite(): void {
        foreach (['sales_invoices', 'purchase_invoices', 'payment_entries'] as $table) {
            foreach (['insert', 'update'] as $event) {
                DB::statement("create trigger strip_{$table}_{$event} after {$event} on {$table} when new.branch_id is not null begin update {$table} set branch_id = null where id = new.id; end");
            }
        }
    }
}
