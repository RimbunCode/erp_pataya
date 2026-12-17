<?php

namespace Tests\Feature\Finances\Ledger\Branch;

use App\Enums\FormStatus;
use App\Enums\RateType;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Property test B-2 dan B-3 (Finance G1b, Task 5.1, Requirement 4.3, 4.4, dan 11.3): dataset acak ber-seed yang
 * mencampur tiga cabang, dokumen tanpa cabang, jurnal multi-cabang per baris, pembalikan, pembatalan (dokumen dan
 * pembayaran), pelunasan lintas cabang, dan revaluasi selisih kurs (beserta pembaliknya). Setelah seluruh dataset
 * terbentuk dibuktikan:
 *
 *  - B-2, partisi: untuk setiap akun dan setiap rentang tanggal, jumlah mutasi (debit dan kredit) semua cabang ditambah
 *    kelompok tanpa cabang sama dengan mutasi laporan semua cabang (`BalanceReader::trialBalance`), baik lewat jalur view
 *    maupun lewat proyeksi `account_balances`;
 *  - B-3, keseimbangan: setiap jurnal seimbang pada setiap kelompok cabang barisnya (kelompok "tanpa cabang" dihitung
 *    sebagai satu kelompok); begitu pula total seluruh buku besar per cabang.
 *
 * Catatan: pada jalur view partisi hampir benar secara matematis (jumlah per `branch_id` ditambah null = total); nilai
 * utama B-2 ada pada jalur proyeksi dan pencocokan bucket `account_balances` per cabang.
 *
 * Generator deterministik per seed (`Mt19937`); pesan kegagalan selalu menyebut seed-nya sehingga dataset dapat
 * diulang dengan menjalankan test provider yang sama.
 */
class BranchPartitionPropertyTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    /** Rentang yang dibandingkan: seluruhnya, dua separuh Januari, dan Februari (tempat pembalik jatuh). */
    private const RANGES = [
        'semua'         => [null, null],
        'januari awal'  => ['2026-01-01', '2026-01-15'],
        'januari akhir' => ['2026-01-16', '2026-01-31'],
        'februari'      => ['2026-02-01', '2026-02-28'],
    ];

    private FxRevaluationService $revaluations;
    private Branch $other;
    private Branch $third;
    private Account $usdBank;
    private Account $equity;

    /** @var list<Account> akun bebas (bukan akun kontrol) untuk jurnal langsung */
    private array $ledgerAccounts = [];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $gain          = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $loss          = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $this->usdBank = $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $this->usdBank->forceFill(['currency_code' => 'USD'])->save();
        $this->equity = $this->makeAccount('3000', 'Modal', 'equity', 'credit');
        $profile      = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $gain, 'unrealized_fx_loss' => $loss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }
        $this->ledgerAccounts = [
            $this->makeAccount('8100', 'Aset Uji 1', 'asset', 'debit'),
            $this->makeAccount('8200', 'Aset Uji 2', 'asset', 'debit'),
            $this->makeAccount('8300', 'Utang Uji', 'liability', 'credit'),
            $this->makeAccount('8400', 'Pendapatan Uji', 'income', 'credit'),
            $this->makeAccount('8500', 'Beban Uji', 'expense', 'debit'),
        ];
        $this->other = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $this->third = Branch::create(['name' => 'Cabang Ketiga', 'code' => 'CK', 'is_main_branch' => false]);

        app(FiscalPeriodService::class)->generateYear(2026);
        $this->revaluations = app(FxRevaluationService::class);
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['select', 'read', 'post']);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function seeds(): array {
        $seeds = [20261201, 20261202, 20261203, 20261204];

        return array_combine(array_map(fn (int $seed): string => "seed {$seed}", $seeds), array_map(fn (int $seed): array => [$seed], $seeds));
    }

    // ------------------------------------------------------------------ generator

    /**
     * Cabang yang mungkin dipakai dokumen: tiga cabang dan "tanpa cabang" (null).
     *
     * @return list<string|null>
     */
    private function branchPool(): array {
        return [$this->branch->id, $this->other->id, $this->third->id, null];
    }

    private function pick(Randomizer $random, array $items): mixed {
        return $items[$random->getInt(0, \count($items) - 1)];
    }

    private function randomDate(Randomizer $random): CarbonImmutable {
        return CarbonImmutable::parse(sprintf('2026-01-%02d 05:00:00', $random->getInt(2, 28)), 'UTC');
    }

    /** Dua akun berbeda dari akun bebas: [debit, kredit]. */
    private function randomAccountPair(Randomizer $random): array {
        $keys = $random->pickArrayKeys($this->ledgerAccounts, 2);

        return [$this->ledgerAccounts[$keys[0]], $this->ledgerAccounts[$keys[1]]];
    }

    /** Jurnal dua baris dengan cabang draft acak (termasuk tanpa cabang). */
    private function postSingle(Randomizer $random, int $seed, int $step): Journal {
        [$debit, $credit] = $this->randomAccountPair($random);
        $amount           = (string) $random->getInt(1, 90_000);

        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: $this->randomDate($random),
            lines: [new JournalLineDraft($debit->id, debit: $amount), new JournalLineDraft($credit->id, credit: $amount)],
            postingKey: "property:{$seed}:{$step}:single",
            branchId: $this->pick($random, $this->branchPool()),
        ));
    }

    /**
     * Jurnal multi-cabang: dua atau tiga kelompok cabang, tiap kelompok seimbang sendiri (Requirement 3.2); kelompok
     * "tanpa cabang" ikut sebagai satu kelompok bila terpilih. Cabang header kosong.
     */
    private function postMulti(Randomizer $random, int $seed, int $step): Journal {
        $pool   = $this->branchPool();
        $groups = array_map(fn (int $key): ?string => $pool[$key], $random->pickArrayKeys($pool, $random->getInt(2, 3)));
        $lines  = [];
        foreach ($groups as $group) {
            [$debit, $credit] = $this->randomAccountPair($random);
            $amount           = (string) $random->getInt(1, 50_000);
            $lines[]          = new JournalLineDraft($debit->id, debit: $amount, branchId: $group);
            $lines[]          = new JournalLineDraft($credit->id, credit: $amount, branchId: $group);
        }

        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: $this->randomDate($random),
            lines: $lines,
            postingKey: "property:{$seed}:{$step}:multi",
            branchId: null,
        ));
    }

    /**
     * Faktur penjualan USD yang dibukukan oleh `$branch` (dokumen dan jurnal fakturnya bercabang itu). Bila `$branch` null,
     * cabang dokumen dikosongkan oleh trigger SQLite SEBELUM faktur disetujui, sehingga jurnalnya ikut tanpa cabang
     * (Requirement 1.3), seperti dokumen tanpa cabang yang sungguhan.
     */
    private function invoiceOf(?Branch $branch, float $usd, string $rate): SalesInvoice {
        $main         = $this->branch;
        $this->branch = $branch ?? $main;
        if ($branch === null) {
            foreach (['insert', 'update'] as $event) {
                DB::statement("create trigger prop_strip_sales_invoices_{$event} after {$event} on sales_invoices when new.branch_id is not null begin update sales_invoices set branch_id = null where id = new.id; end");
            }
        }
        try {
            $invoice = $this->bookedSalesInvoice($usd, $rate);
        } finally {
            $this->branch = $main;
            if ($branch === null) {
                foreach (['insert', 'update'] as $event) {
                    DB::statement("drop trigger if exists prop_strip_sales_invoices_{$event}");
                }
            }
        }
        $expected = $branch?->id;
        $this->assertSame($expected, DB::table('sales_invoices')->where('id', $invoice->id)->value('branch_id'));
        $journalBranches = DB::table('general_ledgers')->join('journals', 'journals.id', '=', 'general_ledgers.journal_id')->where('journals.source_id', $invoice->id)->pluck('general_ledgers.branch_id')->unique()->values()->all();
        $this->assertNotEmpty($journalBranches);
        $this->assertSame([$expected], $journalBranches, 'Jurnal faktur mengikuti cabang dokumennya, termasuk tanpa cabang.');

        return $invoice->fresh();
    }

    /** Trigger di tes ini khusus SQLite (driver tes di `phpunit.xml`). */
    private function skipUnlessSqlite(): void {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tes ini memakai trigger SQLite.');
        }
    }

    private function randomRate(Randomizer $random): string {
        return (string) $random->getInt(15000, 16500);
    }

    /**
     * Membangun satu dataset penuh. Seluruh jurnal baru memakai tanggal Januari 2026, kecuali pembalik (Januari-Februari).
     */
    private function buildDataset(int $seed): void {
        $random   = new Randomizer(new Mt19937($seed));
        $direct   = [];      // jurnal langsung yang belum dibalik
        $invoices = [];    // faktur yang belum dibatalkan dan belum dibayar
        $payments = [];    // pembayaran yang belum dibatalkan

        // Bagian tetap: faktur di cabang berbeda (termasuk satu tanpa cabang) dan satu baris bank tanpa cabang, supaya
        // revaluasi selalu punya posisi lintas cabang.
        foreach ([$this->branch, $this->other, $this->third, null] as $branch) {
            $invoices[] = $this->invoiceOf($branch, (float) $random->getInt(100, 900), $this->randomRate($random));
        }
        $bank = (string) ($random->getInt(50, 300) * 15500);
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-01-05 05:00:00', 'UTC'),
            [
                new JournalLineDraft($this->usdBank->id, debit: $bank, foreign: new ForeignAmount('USD', (string) intdiv((int) $bank, 15500), '15500')),
                new JournalLineDraft($this->equity->id, credit: $bank),
            ],
            postingKey: "property:{$seed}:bank",
        ));

        // Bagian tetap kedua (cakupan tidak bergantung pada keberuntungan): jurnal multi-cabang yang dibalik, pelunasan
        // cabang utama atas faktur cabang lain dan faktur tanpa cabang, pembatalan salah satu pembayaran itu, dan satu
        // dokumen yang dibatalkan (void).
        $multi = $this->postMulti($random, $seed, -1);
        app(JournalReversalService::class)->reverse($multi, CarbonImmutable::parse('2026-02-02 05:00:00', 'UTC'), "property {$seed}");
        foreach ([$invoices[1], $invoices[3]] as $crossInvoice) {
            $fresh      = $crossInvoice->fresh();
            $payments[] = $this->approve($this->receipt($fresh, round((float) $fresh->outstanding_amount * $random->getInt(10, 60) / 100, 2), $this->randomRate($random)));
        }
        app(PaymentEntryService::class)->cancel(array_shift($payments)->fresh());
        $this->invoiceOf($this->third, (float) $random->getInt(100, 500), $this->randomRate($random))->update(['status' => [FormStatus::CANCELED]]);

        $steps = $random->getInt(14, 20);
        for ($step = 0; $step < $steps; $step++) {
            switch ($random->getInt(1, 10)) {
                case 1:
                case 2:
                case 3:
                    $direct[] = $this->postSingle($random, $seed, $step);

                    break;
                case 4:
                case 5:
                    $direct[] = $this->postMulti($random, $seed, $step);

                    break;
                case 6:
                    // Pembalikan jurnal langsung (jurnal multi-cabang ikut: baris disalin per cabang).
                    if ($direct !== []) {
                        $index   = $random->getInt(0, \count($direct) - 1);
                        $journal = array_splice($direct, $index, 1)[0];
                        app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse(sprintf('2026-02-%02d 05:00:00', $random->getInt(1, 10)), 'UTC'), "property {$seed}");
                    }

                    break;
                case 7:
                    // Pelunasan sebagian dari cabang aktif (utama) atas faktur cabang lain atau tanpa cabang.
                    if ($invoices !== []) {
                        $invoice     = $this->pick($random, $invoices);
                        $outstanding = (float) $invoice->fresh()->outstanding_amount;
                        $amount      = round($outstanding * $random->getInt(10, 60) / 100, 2);
                        if ($amount > 0) {
                            $payments[] = $this->approve($this->receipt($invoice->fresh(), $amount, $this->randomRate($random)));
                        }
                    }

                    break;
                case 8:
                    // Pembatalan pembayaran (jurnal pelunasan dibalik).
                    if ($payments !== []) {
                        $payment = array_splice($payments, $random->getInt(0, \count($payments) - 1), 1)[0];
                        app(PaymentEntryService::class)->cancel($payment->fresh());
                    }

                    break;
                case 9:
                    // Pembatalan dokumen: jurnal sumber ditandai voided dan barisnya dihapus lunak (Submitable).
                    $invoice = $this->invoiceOf($this->pick($random, [$this->branch, $this->other, $this->third, null]), (float) $random->getInt(100, 500), $this->randomRate($random));
                    $invoice->update(['status' => [FormStatus::CANCELED]]);

                    break;
                default:
                    $invoices[] = $this->invoiceOf($this->pick($random, [$this->branch, $this->other, $this->third, null]), (float) $random->getInt(100, 900), $this->randomRate($random));
            }
        }

        // Revaluasi akhir Januari, lalu pembaliknya (Februari).
        $this->makeRate('USD', 'IDR', $this->randomRate($random), '2026-01-31', RateType::Closing);
        $revaluation = $this->revaluations->post(FiscalPeriod::query()->where('name', '2026-01')->firstOrFail(), $this->user);
        $this->revaluations->reverse($revaluation, $this->user, "property {$seed}");
    }

    // ------------------------------------------------------------------ pembaca

    /**
     * Mutasi per akun dari baris view untuk satu kelompok cabang (`false` = semua kelompok, null = tanpa cabang).
     *
     * @return array<string, array{0: string, 1: string}> account_id => [debit, kredit]
     */
    private function viewMovement(string|false|null $branch, ?string $from, ?string $to): array {
        $query = DB::table('report_ledger_line_view')
            ->when($branch === null, fn ($q) => $q->whereNull('branch_id'))
            ->when(\is_string($branch), fn ($q) => $q->where('branch_id', $branch))
            ->when($from !== null, fn ($q) => $q->where('transaction_date', '>=', $from . ' 00:00:00'))
            ->when($to !== null, fn ($q) => $q->where('transaction_date', '<', CarbonImmutable::parse($to)->addDay()->format('Y-m-d') . ' 00:00:00'));
        $sums = [];
        foreach ($query->get(['account_id', 'debit', 'credit']) as $row) {
            $sums[$row->account_id] = [
                bcadd($sums[$row->account_id][0] ?? '0', (string) $row->debit, 4),
                bcadd($sums[$row->account_id][1] ?? '0', (string) $row->credit, 4),
            ];
        }

        return $sums;
    }

    /**
     * @return array<string, array{0: string, 1: string}> account_id => [debit, kredit] menurut `BalanceReader`
     */
    private function readerMovement(?string $branchId, ?string $from, ?string $to): array {
        $movement = [];
        foreach (app(BalanceReader::class)->trialBalance(new DateRange($from, $to), $branchId) as $accountId => $row) {
            $movement[$accountId] = [bcadd($row['debit'], '0', 4), bcadd($row['credit'], '0', 4)];
        }

        return $movement;
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  ...$parts
     * @return array<string, array{0: string, 1: string}>
     */
    private function sumParts(array ...$parts): array {
        $sum = [];
        foreach ($parts as $part) {
            foreach ($part as $accountId => [$debit, $credit]) {
                $sum[$accountId] = [bcadd($sum[$accountId][0] ?? '0', $debit, 4), bcadd($sum[$accountId][1] ?? '0', $credit, 4)];
            }
        }

        return $sum;
    }

    /**
     * Membuang akun yang debit dan kreditnya nol supaya dua sisi perbandingan memakai kunci yang sama.
     *
     * @param  array<string, array{0: string, 1: string}>  $movement
     * @return array<string, array{0: string, 1: string}>
     */
    private function nonZero(array $movement): array {
        $movement = array_filter($movement, fn (array $pair): bool => bccomp($pair[0], '0', 4) !== 0 || bccomp($pair[1], '0', 4) !== 0);
        ksort($movement);

        return $movement;
    }

    private function assertPartition(string $label, int $seed): void {
        $branchIds = [$this->branch->id, $this->other->id, $this->third->id];
        foreach (self::RANGES as $name => [$from, $to]) {
            $everything = $this->nonZero($this->readerMovement(null, $from, $to));
            $parts      = array_map(fn (string $id): array => $this->readerMovement($id, $from, $to), $branchIds);
            $parts[]    = $this->viewMovement(null, $from, $to);

            $this->assertSame($everything, $this->nonZero($this->sumParts(...$parts)), "[{$label}] seed {$seed}, rentang {$name}: cabang + tanpa cabang harus sama dengan semua cabang.");
            // Pembaca semua cabang sama dengan jumlah seluruh baris view (tidak ada baris yang hilang dari partisi).
            $this->assertSame($everything, $this->nonZero($this->viewMovement(false, $from, $to)), "[{$label}] seed {$seed}, rentang {$name}: pembaca = view.");
        }
    }

    /** Setiap jurnal seimbang pada setiap kelompok cabang barisnya, dan total buku besar seimbang per cabang. */
    private function assertBalancedPerBranchGroup(int $seed): void {
        $perJournal = [];
        $perBranch  = [];
        foreach (DB::table('general_ledgers')->whereNull('deleted_at')->get(['journal_id', 'branch_id', 'debit', 'credit']) as $line) {
            $difference                           = bcsub((string) $line->debit, (string) $line->credit, 4);
            $key                                  = $line->journal_id . '|' . ($line->branch_id ?? '');
            $perJournal[$key]                     = bcadd($perJournal[$key] ?? '0', $difference, 4);
            $perBranch[(string) $line->branch_id] = bcadd($perBranch[(string) $line->branch_id] ?? '0', $difference, 4);
        }
        $this->assertNotEmpty($perJournal, "seed {$seed}: dataset kosong.");
        foreach ($perJournal as $key => $difference) {
            $this->assertSame('0.0000', $difference, "seed {$seed}: jurnal|cabang {$key} tidak seimbang.");
        }
        foreach ($perBranch as $branchId => $difference) {
            $this->assertSame('0.0000', $difference, "seed {$seed}: total buku besar cabang '{$branchId}' tidak seimbang.");
        }
    }

    #[DataProvider('seeds')]
    public function test_b2_b3_random_multi_branch_datasets_partition_and_balance_per_branch(int $seed): void {
        $this->skipUnlessSqlite();
        $this->buildDataset($seed);

        // Dataset benar-benar bercampur: setiap kelompok cabang muncul, termasuk baris non-bank tanpa cabang (jurnal faktur
        // dokumen tanpa cabang), dan tiap jenis langkah yang dijanjikan Requirement 11.3 ada sedikitnya satu.
        $used = DB::table('general_ledgers')->whereNull('deleted_at')->distinct()->pluck('branch_id')->all();
        $this->assertContains($this->branch->id, $used);
        $this->assertContains($this->other->id, $used);
        $this->assertContains($this->third->id, $used);
        $this->assertGreaterThanOrEqual(1, DB::table('general_ledgers')->whereNull('deleted_at')->whereNull('branch_id')->whereNotIn('account_id', [$this->usdBank->id, $this->equity->id])->count(), "seed {$seed}: tidak ada baris non-bank tanpa cabang.");
        $this->assertGreaterThanOrEqual(1, Journal::query()->withoutGlobalScopes()->where('status', 'reversed')->where('is_revaluation', false)->count(), "seed {$seed}: tidak ada jurnal langsung yang dibalik.");
        $this->assertGreaterThanOrEqual(1, Journal::query()->withoutGlobalScopes()->where('status', 'voided')->count(), "seed {$seed}: tidak ada jurnal void.");
        $this->assertGreaterThanOrEqual(1, DB::table('payment_entries as pe')->join('sales_invoices as si', 'si.id', '=', 'pe.paymentable_id')->where(fn ($q) => $q->whereNull('si.branch_id')->orWhereColumn('si.branch_id', '<>', 'pe.branch_id'))->count(), "seed {$seed}: tidak ada pelunasan lintas cabang.");
        $this->assertGreaterThanOrEqual(1, DB::table('payment_entries')->where('status', 'like', '%canceled%')->count(), "seed {$seed}: tidak ada pembayaran yang dibatalkan.");
        $this->assertGreaterThanOrEqual(1, Journal::query()->withoutGlobalScopes()->where('is_revaluation', true)->whereNotNull('reverses_journal_id')->count(), "seed {$seed}: pembalik revaluasi tidak ada.");

        $this->assertBalancedPerBranchGroup($seed);

        // Jalur view (proyeksi belum dinyatakan sehat).
        app(BalanceProjectionStatus::class)->forget();
        $this->assertFalse(app(BalanceReader::class)->usesProjection());
        $this->assertPartition('view', $seed);

        // Jalur proyeksi: bangun ulang, nyatakan sehat, lalu partisi yang sama harus tetap berlaku dan bucket per cabang
        // proyeksi sama dengan jumlah baris view per cabang.
        app(AccountBalanceProjector::class)->rebuild();
        app(BalanceProjectionStatus::class)->record(false, 0, [], app(FiscalPeriodService::class)->companyTimezone());
        $this->assertTrue(app(BalanceReader::class)->usesProjection());
        $this->assertPartition('proyeksi', $seed);
        foreach ([$this->branch->id, $this->other->id, $this->third->id, null] as $branchId) {
            $projected = DB::table('account_balances')
                ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))
                ->selectRaw('account_id, SUM(debit_total) as debit, SUM(credit_total) as credit')->groupBy('account_id')->get();
            $fromProjection = [];
            foreach ($projected as $row) {
                $fromProjection[$row->account_id] = [bcadd((string) $row->debit, '0', 4), bcadd((string) $row->credit, '0', 4)];
            }
            $this->assertSame($this->nonZero($this->viewMovement($branchId, null, null)), $this->nonZero($fromProjection), "seed {$seed}: bucket proyeksi cabang '" . ($branchId ?? 'tanpa cabang') . "' harus sama dengan baris view.");
        }
    }
}
