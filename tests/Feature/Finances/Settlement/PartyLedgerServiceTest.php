<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\JournalStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\PartyLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.2 (Requirement 4.3-4.5; keputusan pemilik produk 2 Desember 2026, K5-K7): `PartyLedgerService`
 * (`balance`, `balanceUnassigned`, `statement`) berbasis baris jurnal akun kontrol. Data dibuat lewat `JournalService`
 * (jurnal manual berpihak) supaya semantik ledger yang diuji, bukan rule posting; satu tes ujung ke ujung memakai
 * Sales Invoice dan Payment Entry sungguhan untuk memastikan pihak invoice dan pembayaran jatuh ke wadah yang sama.
 */
class PartyLedgerServiceTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $receivable;
    private Account $payable;
    private Account $sales;
    private Account $cash;
    private string $customerA;
    private string $customerB;
    private string $supplierA;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        // Hari perusahaan = UTC agar jam pada data uji sama dengan hari kalendernya; tes zona waktu mengubahnya sendiri.
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);

        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->payable    = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->sales      = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');

        $this->enableEnginePosting(['receivable' => $this->receivable, 'payable' => $this->payable, 'revenue' => $this->sales]);

        $this->customerA = $this->makeCustomerId();
        $this->customerB = $this->makeCustomerId();
        $this->supplierA = $this->makeSupplierId();
    }

    private function service(): PartyLedgerService {
        return app(PartyLedgerService::class);
    }

    /**
     * @return array{type: string, id: string}
     */
    private function customer(string $id): array {
        return ['type' => Customer::class, 'id' => $id];
    }

    /**
     * @return array{type: string, id: string}
     */
    private function supplier(string $id): array {
        return ['type' => Supplier::class, 'id' => $id];
    }

    /**
     * Satu baris draft: akun, sisi (positif = debit, negatif = kredit), dan pihak opsional.
     *
     * @param  array{type: string, id: string}|null  $party
     */
    private function line(Account $account, float $signedAmount, ?array $party = null, ?Account $against = null): JournalLineDraft {
        return new JournalLineDraft(
            $account->id,
            debit: $signedAmount > 0 ? $signedAmount : 0,
            credit: $signedAmount < 0 ? -$signedAmount : 0,
            againstAccountId: ($against ?? $this->sales)->id,
            partyType: $party['type'] ?? null,
            partyId: $party['id'] ?? null,
        );
    }

    /**
     * Jurnal dua baris: akun kontrol berpihak (debit bila `$amount` positif) dan lawannya di `$counter` tanpa pihak.
     *
     * @param  array{type: string, id: string}|null  $party
     */
    private function postControl(string $date, Account $control, float $amount, ?array $party, ?Account $counter = null): Journal {
        $counter ??= $this->sales;

        return app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse($date, 'UTC'),
            [
                $this->line($control, $amount, $party, $counter),
                $this->line($counter, -$amount, null, $control),
            ],
            branchId: $this->branch->id,
        ));
    }

    /**
     * Saldo akun-akun itu menurut jumlah baris aktif jurnal `posted`/`reversed`, dihitung bebas dari service.
     *
     * @param  list<Account>  $accounts
     */
    private function independentGlBalance(array $accounts): float {
        $row = DB::table('general_ledgers as gl')
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereIn('gl.account_id', array_map(fn (Account $account) => $account->id, $accounts))
            ->selectRaw('SUM(gl.debit) as d, SUM(gl.credit) as c')
            ->first();

        return round((float) $row->d - (float) $row->c, 4);
    }

    public function test_balance_sums_the_party_control_rows_and_does_not_leak_to_other_parties(): void {
        $this->postControl('2026-11-01 10:00:00', $this->receivable, 1000, $this->customer($this->customerA));
        $this->postControl('2026-11-02 10:00:00', $this->receivable, 250, $this->customer($this->customerA));
        $this->postControl('2026-11-02 11:00:00', $this->receivable, 400, $this->customer($this->customerB));
        $this->postControl('2026-11-03 10:00:00', $this->payable, -500, $this->supplier($this->supplierA));

        $this->assertSame('1250.0000', $this->service()->balance($this->customer($this->customerA), '2026-12-31'));
        $this->assertSame('400.0000', $this->service()->balance($this->customer($this->customerB), '2026-12-31'));
        // Saldo pemasok bertanda mentah (kredit lebih besar = negatif).
        $this->assertSame('-500.0000', $this->service()->balance($this->supplier($this->supplierA), '2026-12-31'));
        // Pihak lain yang tidak punya baris: nol, bukan bocoran dari pihak mana pun.
        $this->assertSame('0.0000', $this->service()->balance($this->customer($this->makeCustomerId()), '2026-12-31'));
    }

    public function test_party_balance_counts_only_control_account_rows(): void {
        // Baris pendapatan juga membawa pihak (mis. data legacy): bukan akun kontrol, tidak boleh ikut.
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-11-01 10:00:00', 'UTC'),
            [
                $this->line($this->receivable, 900, $this->customer($this->customerA), $this->sales),
                $this->line($this->sales, -900, $this->customer($this->customerA), $this->receivable),
            ],
            branchId: $this->branch->id,
        ));

        $this->assertSame('900.0000', $this->service()->balance($this->customer($this->customerA), '2026-11-30'));
    }

    public function test_party_may_be_given_as_a_model_or_an_array_and_invalid_party_is_rejected(): void {
        $this->postControl('2026-11-01 10:00:00', $this->receivable, 700, $this->customer($this->customerA));

        $model = new Customer;
        $model->setAttribute('id', $this->customerA);

        $this->assertSame('700.0000', $this->service()->balance($model, '2026-11-30'));
        $this->assertSame('700.0000', $this->service()->balance($this->customer($this->customerA), '2026-11-30'));

        $this->expectException(InvalidArgumentException::class);
        $this->service()->balance(['type' => Customer::class, 'id' => ''], '2026-11-30');
    }

    public function test_as_of_includes_the_whole_day_and_excludes_later_days(): void {
        $this->postControl('2026-11-01 10:00:00', $this->receivable, 100, $this->customer($this->customerA));
        $this->postControl('2026-11-10 23:59:59', $this->receivable, 20, $this->customer($this->customerA));
        $this->postControl('2026-11-11 00:00:00', $this->receivable, 3, $this->customer($this->customerA));

        $party = $this->customer($this->customerA);
        $this->assertSame('0.0000', $this->service()->balance($party, '2026-10-31'));
        $this->assertSame('100.0000', $this->service()->balance($party, '2026-11-01'));
        $this->assertSame('120.0000', $this->service()->balance($party, '2026-11-10'));
        $this->assertSame('123.0000', $this->service()->balance($party, '2026-11-11'));
        // Instan (Carbon) dipetakan ke hari kalender perusahaan.
        $this->assertSame('120.0000', $this->service()->balance($party, CarbonImmutable::parse('2026-11-10 08:00:00', 'UTC')));
    }

    public function test_as_of_day_follows_the_company_timezone(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);

        // 17.30 UTC tanggal 4 = 00.30 WIB tanggal 5.
        $this->postControl('2026-11-04 17:30:00', $this->receivable, 100, $this->customer($this->customerA));

        $party = $this->customer($this->customerA);
        $this->assertSame('0.0000', $this->service()->balance($party, '2026-11-04'));
        $this->assertSame('100.0000', $this->service()->balance($party, '2026-11-05'));

        $statement = $this->service()->statement($party, '2026-11-05', '2026-11-05');
        $this->assertCount(1, $statement['rows']);
        $this->assertSame('0.0000', $this->service()->statement($party, '2026-11-04', '2026-11-04')['closing']);
    }

    public function test_control_rows_without_party_are_reported_separately_and_partition_the_gl_balance(): void {
        $this->postControl('2026-11-01 10:00:00', $this->receivable, 1000, $this->customer($this->customerA));
        $this->postControl('2026-11-02 10:00:00', $this->receivable, 300, $this->customer($this->customerB));
        $this->postControl('2026-11-03 10:00:00', $this->payable, -800, $this->supplier($this->supplierA));
        // Journal Voucher manual pada akun kontrol tanpa pihak, dan data legacy dengan satu kolom pihak kosong.
        $this->postControl('2026-11-04 10:00:00', $this->receivable, 55, null);
        $this->postControl('2026-11-05 10:00:00', $this->payable, -45, null);
        $half = $this->postControl('2026-11-06 10:00:00', $this->receivable, 7, $this->customer($this->customerA));
        DB::table('general_ledgers')->where('journal_id', $half->id)->where('account_id', $this->receivable->id)->update(['partyable_id' => null]);

        $service = $this->service();
        // 55 - 45 dari dua jurnal tanpa pihak, ditambah 7 dari baris yang kolom pihaknya hanya terisi separuh.
        $this->assertSame('17.0000', $service->balanceUnassigned('2026-11-30'));
        $this->assertSame('1000.0000', $service->balance($this->customer($this->customerA), '2026-11-30'));
        $this->assertSame('300.0000', $service->balance($this->customer($this->customerB), '2026-11-30'));
        $this->assertSame('-800.0000', $service->balance($this->supplier($this->supplierA), '2026-11-30'));

        // P-5: Σ saldo pihak + tanpa pihak = saldo GL akun kontrol.
        $sum = (float) $service->balance($this->customer($this->customerA), '2026-11-30')
            + (float) $service->balance($this->customer($this->customerB), '2026-11-30')
            + (float) $service->balance($this->supplier($this->supplierA), '2026-11-30')
            + (float) $service->balanceUnassigned('2026-11-30');
        $this->assertEqualsWithDelta($this->independentGlBalance([$this->receivable, $this->payable]), $sum, 0.00001);
        $this->assertEqualsWithDelta(1000 + 300 - 800 + 55 - 45 + 7, $sum, 0.00001);
    }

    public function test_several_control_accounts_are_summed_and_can_be_narrowed_by_account(): void {
        $second = $this->makeAccount('1210', 'Piutang Usaha Valas', 'asset', 'debit');
        // Akun kedua hanya dikenal lewat aturan bersyarat pada profil yang sudah pensiun.
        $this->insertProfile('retired', [], [['role' => 'receivable', 'account_id' => $second->id, 'document_type' => 'sales_invoice']]);

        $party = $this->customer($this->customerA);
        $this->postControl('2026-11-01 10:00:00', $this->receivable, 600, $party);
        $this->postControl('2026-11-02 10:00:00', $second, 150, $party);

        $this->assertSame('750.0000', $this->service()->balance($party, '2026-11-30'));
        $this->assertSame('150.0000', $this->service()->balance($party, '2026-11-30', [$second->id]));
        $this->assertSame('600.0000', $this->service()->balance($party, '2026-11-30', [$this->receivable->id]));
        // Akun di luar himpunan akun kontrol tidak dapat dipaksa masuk lewat penyaring.
        $this->assertSame('0.0000', $this->service()->balance($party, '2026-11-30', [$this->sales->id]));
    }

    public function test_reversed_journal_and_its_reversal_cancel_out(): void {
        $party    = $this->customer($this->customerA);
        $original = $this->postControl('2026-11-01 10:00:00', $this->receivable, 1000, $party);
        $this->postControl('2026-11-02 10:00:00', $this->receivable, 200, $party);

        app(JournalReversalService::class)->reverse($original, CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'), 'uji');

        $this->assertSame(JournalStatus::Reversed->value, $original->fresh()->status);
        $this->assertSame('200.0000', $this->service()->balance($party, '2026-11-30'));
        // Sebelum tanggal pembalik, jurnal asal (berstatus reversed) tetap tercermin.
        $this->assertSame('1200.0000', $this->service()->balance($party, '2026-11-19'));
        // Pembalik menyalin pihak, jadi tidak ada sisa di "tanpa pihak".
        $this->assertSame('0.0000', $this->service()->balanceUnassigned('2026-11-30'));
    }

    public function test_voided_journals_and_soft_deleted_rows_are_excluded(): void {
        $party  = $this->customer($this->customerA);
        $voided = $this->postControl('2026-11-01 10:00:00', $this->receivable, 111, $party);
        $this->postControl('2026-11-02 10:00:00', $this->receivable, 222, $party);
        $deleted = $this->postControl('2026-11-03 10:00:00', $this->receivable, 333, $party);

        // Void legacy: status `voided` dan barisnya di-soft-delete; di sini status saja sudah harus mengeluarkannya.
        DB::table('journals')->where('id', $voided->id)->update(['status' => JournalStatus::Voided->value]);
        // Baris soft-deleted pada jurnal yang masih posted.
        DB::table('general_ledgers')->where('journal_id', $deleted->id)->where('account_id', $this->receivable->id)->update(['deleted_at' => now()]);

        $this->assertSame('222.0000', $this->service()->balance($party, '2026-11-30'));
    }

    public function test_example_data_and_legacy_unbalanced_journals_are_included(): void {
        $party = $this->customer($this->customerA);
        $one   = $this->postControl('2026-11-01 10:00:00', $this->receivable, 100, $party);
        $two   = $this->postControl('2026-11-02 10:00:00', $this->receivable, 20, $party);

        DB::table('general_ledgers')->where('journal_id', $one->id)->update(['is_example' => true]);
        DB::table('journals')->where('id', $one->id)->update(['is_example' => true]);
        DB::table('journals')->where('id', $two->id)->update(['legacy_unbalanced' => true, 'legacy_origin' => true]);

        $this->assertSame('120.0000', $this->service()->balance($party, '2026-11-30'));
    }

    public function test_amounts_are_summed_exactly_without_float_drift(): void {
        $party = $this->customer($this->customerA);
        foreach (range(1, 10) as $day) {
            $this->postControl(sprintf('2026-11-%02d 10:00:00', $day), $this->receivable, 0.1, $party);
        }
        $this->postControl('2026-11-20 10:00:00', $this->receivable, -0.3, $party);

        $this->assertSame('0.7000', $this->service()->balance($party, '2026-11-30'));
    }

    /**
     * SUM decimal pada SQLite bertipe float; hasilnya harus tetap tepat 4 desimal (temuan review S-7).
     */
    public function test_large_sums_with_four_decimals_are_returned_without_float_noise(): void {
        $party = $this->customer($this->customerA);
        foreach (['99999999.9999', '0.0001', '0.1001', '0.1001', '0.1001'] as $index => $amount) {
            $journal = $this->postControl(sprintf('2026-11-%02d 10:00:00', $index + 1), $this->receivable, 1, $party);
            // Posting membulatkan ke minor unit mata uang dasar (2 desimal), jadi nilai 4 desimal (skala kolom) ditulis
            // langsung ke database tes, seperti data hasil konversi kolom ke decimal.
            DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->receivable->id)->update(['debit' => $amount]);
        }
        // Prasyarat temuan: pada SQLite hasil SUM bertipe float.
        $this->assertIsFloat(DB::table('general_ledgers')->where('account_id', $this->receivable->id)->sum('debit'));

        $this->assertSame('100000000.3003', $this->service()->balance($party, '2026-11-30'));
        $this->assertSame('100000000.3003', $this->service()->statement($party, '2026-11-01', '2026-11-30')['closing']);
        $this->assertSame('0.0000', $this->service()->balanceUnassigned('2026-11-30'));
    }

    /**
     * Statement dibaca per kelompok (temuan review S-5): urutan, jumlah baris, dan saldo berjalan tetap benar saat
     * jumlah baris melewati satu kelompok.
     */
    public function test_statement_stays_ordered_and_complete_across_read_batches(): void {
        $party    = $this->customer($this->customerA);
        $journal  = $this->postControl('2026-11-05 10:00:00', $this->receivable, 1, $party);
        $template = (array) DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->receivable->id)->first();
        // Kolom generated tidak boleh diisi; id dibuat acak agar urutan id berbeda dari urutan baris.
        $total = 1_203;
        $rows  = [];
        foreach (range(2, $total) as $lineNo) {
            $rows[] = [...$template, 'id' => (string) Str::ulid(), 'code' => (string) Str::ulid(), 'line_no' => $total + 2 - $lineNo];
        }
        foreach (array_chunk($rows, 50) as $batch) {
            DB::table('general_ledgers')->insert($batch);
        }

        $statement = $this->service()->statement($party, '2026-11-01', '2026-11-30');

        $this->assertCount($total, $statement['rows']);
        $this->assertSame(range(1, $total), array_column($statement['rows'], 'line_no'));
        $this->assertCount($total, array_unique(array_column($statement['rows'], 'id')));
        $this->assertSame("{$total}.0000", $statement['closing']);
        $this->assertSame("{$total}.0000", $statement['rows'][$total - 1]['running_balance']);
        $this->assertSame($journal->code, $statement['rows'][$total - 1]['journal_code']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function changesBetweenStatementReads(): array {
        return ['baris di-soft-delete' => ['soft_delete'], 'jurnal di-void' => ['void']];
    }

    /**
     * Statement membaca dalam beberapa query (temuan review R-3): baris yang berhenti aktif di antara pembacaan daftar id
     * dan pembacaan isinya tidak boleh tetap tampil, supaya `closing` sama dengan `balance($party, $to)`. Perubahan
     * ditulis lewat koneksi yang sama (SQLite `:memory:`), jadi tes ini membuktikan saringan ulang, bukan snapshot.
     */
    #[DataProvider('changesBetweenStatementReads')]
    public function test_statement_drops_rows_that_stop_being_active_between_its_reads(string $change): void {
        $party = $this->customer($this->customerA);
        $this->postControl('2026-10-15 10:00:00', $this->receivable, 500, $party);
        $this->postControl('2026-11-05 10:00:00', $this->receivable, 300, $party);
        $removed = $this->postControl('2026-11-06 10:00:00', $this->receivable, 40, $party);
        $rowId   = (string) DB::table('general_ledgers')->where('journal_id', $removed->id)->where('account_id', $this->receivable->id)->value('id');

        $fired = false;
        DB::listen(function (QueryExecuted $query) use (&$fired, $change, $removed, $rowId): void {
            // Query pertama statement yang mengambil daftar id (bukan isi baris).
            if ($fired || ! str_starts_with($query->sql, 'select "gl"."id" from')) {
                return;
            }
            $fired = true;

            match ($change) {
                'soft_delete' => DB::table('general_ledgers')->where('id', $rowId)->update(['deleted_at' => now()]),
                'void'        => DB::table('journals')->where('id', $removed->id)->update(['status' => JournalStatus::Voided->value]),
            };
        });

        $statement = $this->service()->statement($party, '2026-11-01', '2026-11-30');

        $this->assertTrue($fired, 'Perubahan harus terjadi di antara dua pembacaan statement.');
        $this->assertNotContains($rowId, array_column($statement['rows'], 'id'));
        $this->assertSame($this->service()->balance($party, '2026-11-30'), $statement['closing']);
        // closing = opening + jumlah baris yang tampil.
        $this->assertSame('500.0000', $statement['opening']);
        $this->assertSame(['300.0000'], array_column($statement['rows'], 'debit'));
        $this->assertSame('800.0000', $statement['closing']);
    }

    /**
     * Saldo awal, daftar id, dan isi baris dibaca dalam satu transaksi, sehingga pada MySQL (REPEATABLE READ) ketiganya
     * melihat snapshot yang sama (temuan review R-3).
     */
    public function test_statement_reads_opening_ids_and_lines_inside_one_transaction(): void {
        $party = $this->customer($this->customerA);
        $this->postControl('2026-11-05 10:00:00', $this->receivable, 300, $party);

        $outside = DB::transactionLevel();
        $levels  = [];
        DB::listen(function (QueryExecuted $query) use (&$levels): void {
            if (str_contains($query->sql, 'from "general_ledgers"')) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->service()->statement($party, '2026-11-01', '2026-11-30');

        $this->assertSame([$outside + 1, $outside + 1, $outside + 1], $levels);
        $this->assertSame($outside, DB::transactionLevel());
    }

    public function test_statement_has_opening_running_balance_closing_and_stable_order(): void {
        $party = $this->customer($this->customerA);
        $other = $this->customer($this->customerB);

        $this->postControl('2026-10-15 10:00:00', $this->receivable, 500, $party);   // saldo awal
        $this->postControl('2026-10-20 10:00:00', $this->receivable, -100, $party);  // saldo awal
        $this->postControl('2026-11-05 10:00:00', $this->receivable, 300, $party);
        $this->postControl('2026-11-02 10:00:00', $this->receivable, 50, $party);    // dibuat belakangan, tanggal lebih awal
        $this->postControl('2026-11-05 10:00:00', $this->receivable, -80, $party);   // tanggal sama dengan baris 300, jurnal sesudahnya
        $this->postControl('2026-11-30 23:59:59', $this->receivable, 10, $party);
        $this->postControl('2026-12-01 00:00:00', $this->receivable, 999, $party);   // di luar rentang
        $this->postControl('2026-11-03 10:00:00', $this->receivable, 7777, $other);  // pihak lain

        $statement = $this->service()->statement($party, '2026-11-01', '2026-11-30');

        $this->assertSame('400.0000', $statement['opening']);
        $this->assertSame(['50.0000', '300.0000', '0.0000', '10.0000'], array_column($statement['rows'], 'debit'));
        $this->assertSame(['0.0000', '0.0000', '80.0000', '0.0000'], array_column($statement['rows'], 'credit'));
        $this->assertSame(['450.0000', '750.0000', '670.0000', '680.0000'], array_column($statement['rows'], 'running_balance'));
        $this->assertSame('360.0000', $statement['total_debit']);
        $this->assertSame('80.0000', $statement['total_credit']);
        $this->assertSame('680.0000', $statement['closing']);
        $this->assertSame($this->service()->balance($party, '2026-11-30'), $statement['closing']);
        $this->assertSame($this->service()->balance($party, '2026-10-31'), $statement['opening']);

        $dates = array_column($statement['rows'], 'transaction_date');
        $this->assertSame($dates, collect($dates)->sort()->values()->all());
        $this->assertNotSame('', $statement['rows'][0]['journal_code']);
        $this->assertSame($this->receivable->id, $statement['rows'][0]['account_id']);
    }

    public function test_statement_orders_lines_of_one_journal_by_line_number(): void {
        $party   = $this->customer($this->customerA);
        $journal = app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-11-05 10:00:00', 'UTC'),
            [
                $this->line($this->receivable, 100, $party),
                $this->line($this->receivable, -30, $party),
                $this->line($this->sales, -70, null, $this->receivable),
            ],
            branchId: $this->branch->id,
        ));

        $statement = $this->service()->statement($party, '2026-11-01', '2026-11-30');

        $this->assertSame([1, 2], array_column($statement['rows'], 'line_no'));
        $this->assertSame(['100.0000', '70.0000'], array_column($statement['rows'], 'running_balance'));
        $this->assertSame([$journal->id, $journal->id], array_column($statement['rows'], 'journal_id'));
    }

    public function test_statement_for_a_party_without_rows_is_empty_and_rejects_reversed_ranges(): void {
        $statement = $this->service()->statement($this->customer($this->customerA), '2026-11-01', '2026-11-30');
        $this->assertSame(['opening' => '0.0000', 'closing' => '0.0000', 'total_debit' => '0.0000', 'total_credit' => '0.0000', 'rows' => []], $statement);

        $this->expectException(InvalidArgumentException::class);
        $this->service()->statement($this->customer($this->customerA), '2026-11-30', '2026-11-01');
    }

    public function test_invoice_and_receipt_of_the_same_customer_land_in_the_same_bucket(): void {
        $customerId = $this->customerA;
        $invoice    = $this->makeSalesInvoice($this->receivable, $this->sales, ['customer_id' => $customerId]);
        app(SalesInvoiceService::class)->onApproved($invoice);

        $receivableRow = DB::table('general_ledgers')->where('account_id', $this->receivable->id)->where('referenceable_id', $invoice->id)->first();
        $this->assertNotNull($receivableRow);
        $invoiceAmount = (float) $receivableRow->debit;
        $this->assertGreaterThan(0, $invoiceAmount);

        $unpaid  = $this->makeUnpaidSalesInvoice(1_000_000);
        $method  = $this->makeCashPaymentMethod($this->cash);
        $payment = $this->makePaymentEntry($unpaid, 500, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_id' => $customerId]);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $paymentRow = DB::table('general_ledgers')->where('account_id', $this->receivable->id)->where('referenceable_id', $payment->id)->first();
        $this->assertSame($receivableRow->partyable_type, $paymentRow->partyable_type, 'Pihak invoice dan pembayaran harus bertipe sama.');

        $party = $this->customer($customerId);
        $this->assertEqualsWithDelta($invoiceAmount - 500, (float) $this->service()->balance($party, now()->addDay()->toDateString()), 0.0001);
        $this->assertSame('0.0000', $this->service()->balanceUnassigned(now()->addDay()->toDateString()));
        $this->assertSame(2, \count($this->service()->statement($party, now()->subYear()->toDateString(), now()->addDay()->toDateString())['rows']));
    }

    /**
     * Profil langsung ke tabel (tanpa service) agar status `retired`/`draft` dapat dibuat bebas.
     *
     * @param  array<string, string>  $accounts  peran => id akun
     * @param  list<array<string, mixed>>  $rules  baris `posting_profile_rules` (role, account_id, ...)
     */
    private function insertProfile(string $status, array $accounts, array $rules = []): string {
        $id = (string) Str::ulid();
        DB::table('posting_profiles')->insert([
            'id'     => $id, 'name' => 'Profil ' . $status, 'effective_from' => '2019-01-01', 'effective_to' => '2019-12-31',
            'status' => $status, 'version' => 1, 'created_at' => now(), 'updated_at' => now(), 'is_example' => false, 'have_transactions' => false,
        ]);
        foreach ($accounts as $role => $accountId) {
            DB::table('posting_profile_accounts')->insert(['id' => (string) Str::ulid(), 'posting_profile_id' => $id, 'role' => $role, 'account_id' => $accountId, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($rules as $rule) {
            DB::table('posting_profile_rules')->insert(['id' => (string) Str::ulid(), 'posting_profile_id' => $id, 'priority' => 0, 'created_at' => now(), 'updated_at' => now(), ...$rule]);
        }

        return $id;
    }
}
