<?php

namespace Tests\Feature\Finances\Currency;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Enums\RateType;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Listeners\Asset\Rental\PostAssetDisposalGainLoss;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\ExchangeRate;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Currency\FxConversion;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Posting\Contexts\LineAttributes;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\Contexts\TaxComponentLine;
use App\Services\Finances\Posting\PostingService;
use App\Services\Finances\SalesInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsPostingParity;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 4: tindak lanjut review PR #344 (kunci kurs sebelum membaca, presisi jumlah asing tersimpan,
 * penjualan aset valas, validasi masukan kurs, canDelete tanpa N+1, retur/legacy/pajak potong/diskon terpisah valas).
 */
class DocumentFxReviewFollowUpTest extends TestCase {
    use AssertsPostingParity, BuildsAssetFixtures, BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $receivable;
    private Account $sales;
    private Account $discount;
    private Account $withholding;
    private Account $taxOut;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PostingProfile::class, Journal::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        $this->receivable  = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->sales       = $this->makeAccount('4100', 'Penjualan', 'income', 'credit', 'sales');
        $this->discount    = $this->makeAccount('4900', 'Potongan Penjualan', 'income', 'debit');
        $this->withholding = $this->makeAccount('1400', 'Piutang Pajak', 'asset', 'debit');
        $this->taxOut      = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'revenue' => $this->sales, 'discount' => $this->discount, 'withholding_receivable' => $this->withholding, 'tax_output' => $this->taxOut]);
    }

    private function approve(SalesInvoice $invoice): SalesInvoice {
        app(SalesInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $itemAttributes
     */
    private function usdInvoice(array $attributes = [], array $itemAttributes = []): SalesInvoice {
        return $this->makeSalesInvoice($this->receivable, $this->sales, ['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000, ...$attributes], $itemAttributes);
    }

    // --- #1 kunci dulu, pakai nilai berkunci -----------------------------------------------------------

    public function test_rate_value_comes_from_the_locked_row_not_the_stale_lookup(): void {
        $row = $this->makeRate('USD', 'IDR', '15600', '2026-11-27');

        // Pencarian basi melaporkan 15500 (snapshot lama) untuk baris yang sudah dikoreksi menjadi 15600.
        $stale = new FxConversion('15500', '15500', RateType::Transaction, CarbonImmutable::parse('2026-11-27'), 'manual', false, 'USD', 'IDR', $row->id, '15500');
        $this->app->instance(FxEngine::class, \Mockery::mock(FxEngine::class, fn ($mock) => $mock->shouldReceive('baseCurrency')->andReturn('IDR')->shouldReceive('convert')->andReturn($stale)));

        $result = app(DocumentExchangeRateResolver::class)->resolve('USD', '2026-11-27', null);

        $this->assertSame('15600.00000000', $result['exchange_rate']);
        $this->assertSame($row->id, $result['exchange_rate_id']);
    }

    public function test_rate_deleted_between_lookup_and_lock_is_rejected_with_a_not_found_message(): void {
        $gone = new FxConversion('1', '15500', RateType::Transaction, CarbonImmutable::parse('2026-11-27'), 'manual', false, 'USD', 'IDR', '01HZZZZZZZZZZZZZZZZZZZZZZZ', '15500');
        $this->app->instance(FxEngine::class, \Mockery::mock(FxEngine::class, fn ($mock) => $mock->shouldReceive('baseCurrency')->andReturn('IDR')->shouldReceive('convert')->andReturn($gone)));

        try {
            app(DocumentExchangeRateResolver::class)->resolve('USD', '2026-11-27', null);
            $this->fail('Kurs yang tidak ada harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(__('finances/exchangeRate.errors.not_found'), $e->errors()['exchange_rate'][0]);
            $this->assertNotSame(__('finances/exchangeRate.errors.immutable_referenced'), $e->errors()['exchange_rate'][0]);
        }
    }

    // --- #2 presisi jumlah asing tersimpan --------------------------------------------------------------

    public function test_foreign_total_with_more_than_four_decimals_posts_and_reverses_without_foreign_mismatch(): void {
        // 2,25 x 10,125 = 22,78125 USD: tersimpan 22,7813, nilai dasar harus diturunkan dari angka tersimpan.
        $invoice = $this->approve($this->usdInvoice([], ['quantity' => 2.25, 'price' => 10.125, 'tax_rate' => 0]));

        $receivable = $this->ledgerOf($invoice)->firstWhere('account_id', $this->receivable->id);
        $this->assertSame('USD', $receivable->foreign_currency_code);
        $this->assertLessThanOrEqual(4, \strlen(substr((string) $receivable->foreign_debit, (int) strpos((string) $receivable->foreign_debit, '.') + 1)));
        $this->assertEqualsWithDelta(round((float) $receivable->foreign_debit * 15000, 2), $receivable->debit, 0.011);
        $this->assertEqualsWithDelta($receivable->debit, $this->ledgerOf($invoice)->firstWhere('account_id', $this->sales->id)->credit, 0.011);

        $journal  = Journal::query()->where('source_id', $invoice->id)->firstOrFail();
        $reversal = app(JournalReversalService::class)->reverse($journal);

        $this->assertEquals($receivable->foreign_debit, GeneralLedger::query()->where('journal_id', $reversal->id)->where('account_id', $this->receivable->id)->value('foreign_credit'));
    }

    // --- #5 + #9 pajak potong, tax_split, diskon terpisah: jurnal seimbang -------------------------------

    /**
     * @param  array<string, mixed>  $flags
     * @param  list<TaxComponentLine>  $components
     * @param  list<LineAttributes>  $lines
     */
    private function postFxContext(float $foreignTotal, array $flags, array $components, array $lines, float $withholdingForeign = 0.0): Journal {
        $fx     = DocumentFxScaler::fromDocument((new SalesInvoice)->forceFill(['currency_code' => 'USD', 'exchange_rate' => '15432.12345678']));
        $totals = $fx->totals($foreignTotal, $withholdingForeign);
        $ctx    = new PostingContext(
            documentType: PostingDocumentType::SalesInvoice,
            sourceType: (new SalesInvoice)->getMorphClass(),
            sourceId: (string) Str::ulid(),
            transactionDate: CarbonImmutable::parse('2026-11-27'),
            branchId: null,
            amounts: ['total' => $totals['base'], 'withholding' => $withholdingForeign, 'gross_amount' => array_sum(array_map(fn (LineAttributes $l) => $l->amount('gross_amount'), $fx->lines($lines, $totals['delta']))), 'discount_amount' => array_sum(array_map(fn (LineAttributes $l) => $l->amount('discount_amount'), $fx->lines($lines)))],
            flags: $flags,
            lines: $fx->lines($lines, $totals['delta']),
            taxComponents: $fx->components($components),
            controlForeign: $totals['control'],
        );

        $outcome = app(PostingService::class)->post($ctx, checkCanceled: false);

        return $outcome->journals[0];
    }

    public function test_withholding_foreign_invoice_posts_balanced_and_converts_line_shares(): void {
        $withholding = new TaxComponentLine(null, AccountRole::WithholdingReceivable->value, 33.3333, true, true, ['L1' => 33.3333], null, true);
        $line        = new LineAttributes(['amount' => 1000.12345, 'gross_amount' => 1000.12345, 'discount_amount' => 0], lineId: 'L1');

        $converted = DocumentFxScaler::fromDocument((new SalesInvoice)->forceFill(['currency_code' => 'USD', 'exchange_rate' => '15432.12345678']))->components([$withholding]);
        $this->assertEqualsWithDelta(33.3333 * 15432.12345678, $converted[0]->amount, 0.01);
        $this->assertEqualsWithDelta(33.3333 * 15432.12345678, $converted[0]->lineShares['L1'], 0.01, 'lineShares ikut dikonversi.');

        $journal = $this->postFxContext(1000.12345, [], [$withholding], [$line], 33.3333);

        $this->assertEquals($journal->total_debit, $journal->total_credit);
        $receivable = $journal->lines->firstWhere('account_id', $this->receivable->id);
        $this->assertEqualsWithDelta(1000.1235 - 33.3333, (float) $receivable->foreign_debit, 0.00005);
    }

    public function test_tax_split_and_discount_split_foreign_invoice_posts_balanced(): void {
        $tax  = new TaxComponentLine('11111111-1111-1111-1111-111111111111', AccountRole::TaxOutput->value, 110.12345, true, true, ['L1' => 110.12345]);
        $line = new LineAttributes(['amount' => 1000.54321, 'gross_amount' => 1050.54321, 'discount_amount' => 50], isStockItem: false, lineId: 'L1');

        $journal = $this->postFxContext(1000.54321, ['tax_split' => true, 'discount_split' => true], [$tax], [$line]);

        $this->assertEquals($journal->total_debit, $journal->total_credit);
        $this->assertNotNull($journal->lines->firstWhere('account_id', $this->taxOut->id));
        $this->assertNotNull($journal->lines->firstWhere('account_id', $this->discount->id));
    }

    // --- #9 retur dan legacy ------------------------------------------------------------------------------

    public function test_foreign_return_invoice_posts_foreign_credit_on_the_receivable_and_reverses(): void {
        $original     = $this->approve($this->usdInvoice());
        $originalItem = $original->items()->first();
        $return       = $this->approve($this->usdInvoice(['return_against_id' => $original->id], ['quantity' => 1, 'return_against_item_id' => $originalItem->id]));

        $receivable = $this->ledgerOf($return)->firstWhere('account_id', $this->receivable->id);
        $this->assertGreaterThan(0, (float) $receivable->foreign_credit);
        $this->assertNull($receivable->foreign_debit);
        $this->assertEqualsWithDelta((float) $receivable->foreign_credit * 15000, $receivable->credit, 0.011);

        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $return->id)->firstOrFail());
        $this->assertTrue(true);
    }

    public function test_legacy_foreign_invoice_without_trace_posts_and_reverses(): void {
        $invoice = $this->approve($this->usdInvoice(['exchange_rate_id' => null, 'exchange_rate_type' => null, 'exchange_rate_date' => null, 'exchange_rate_source' => null]));

        $receivable = $this->ledgerOf($invoice)->firstWhere('account_id', $this->receivable->id);
        $this->assertSame('USD', $receivable->foreign_currency_code);
        $this->assertNull($receivable->exchange_rate_id);

        $reversal = app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail());
        $this->assertNotNull($reversal->id);
        // Posting ulang kunci yang sama idempoten: tidak menambah jurnal.
        $this->assertSame(2, Journal::query()->where('source_id', $invoice->id)->count());
    }

    // --- #3 penjualan aset valas ---------------------------------------------------------------------------

    public function test_asset_sale_on_a_foreign_invoice_reverses_revenue_in_base_currency(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['opening_accumulated_depreciation' => 400]);
        $invoice            = $this->usdInvoice();
        $line               = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 700]);

        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($line, null));

        $signature = $this->journalSignature($asset)["disposal:{$line->id}"] ?? null;
        $this->assertNotNull($signature);
        $lines = [];
        foreach ($signature['lines'] as [$account, $debit, $credit]) {
            $lines[$account] = [$debit, $credit];
        }

        // Hasil 700 USD x 15.000 = 10.500.000 dibalik dari pendapatan; untung = 10.500.000 - nilai buku 600.
        $this->assertSame([10500000.0, 0.0], $lines['4100']);
        $this->assertSame([0.0, 10499400.0], $lines['7100']);
    }

    // --- #4 validasi masukan kurs -------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function rateInputs(): array {
        return [
            'plain'          => ['15500', true],
            'eight decimals' => ['15500.12345678', true],
            'nine decimals'  => ['15500.123456789', false],
            'scientific'     => ['1e-5', false],
            'leading dot'    => ['.5', false],
            'trailing dot'   => ['5.', false],
            'negative'       => ['-1', false],
            'zero'           => ['0', false],
            'too large'      => ['1000000000000', false],
            'largest'        => ['999999999999.99999999', true],
        ];
    }

    #[DataProvider('rateInputs')]
    public function test_rate_input_rules(mixed $value, bool $valid): void {
        $validator = Validator::make(['exchange_rate' => $value], ['exchange_rate' => ExchangeRateInputRules::make()]);

        $this->assertSame($valid, ! $validator->fails());
    }

    public function test_payment_entry_rule_allows_the_zero_default_but_not_negative_or_malformed(): void {
        $rules = ['exchange_rate' => ExchangeRateInputRules::make(allowZero: true)];

        $this->assertFalse(Validator::make(['exchange_rate' => '0'], $rules)->fails());
        $this->assertTrue(Validator::make(['exchange_rate' => '-1'], $rules)->fails());
        $this->assertTrue(Validator::make(['exchange_rate' => '1e-5'], $rules)->fails());
    }

    public function test_resolver_turns_malformed_or_negative_input_into_validation_exceptions_not_500s(): void {
        foreach (['-5', '1e-5'] as $bad) {
            try {
                app(DocumentExchangeRateResolver::class)->resolve('USD', '2026-11-27', $bad);
                $this->fail("Masukan {$bad} harus ditolak.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- #6 canDelete tanpa N+1 -----------------------------------------------------------------------------------

    public function test_can_delete_uses_a_fixed_number_of_queries_for_a_page_of_rates(): void {
        $rates = [];
        foreach (range(1, 8) as $day) {
            $rates[] = $this->makeRate('USD', 'IDR', (string) (15000 + $day), '2026-11-' . str_pad((string) $day, 2, '0', STR_PAD_LEFT));
        }
        $this->referenceRate($rates[0]);
        $rates = ExchangeRate::query()->get();

        DB::enableQueryLog();
        $flags   = $rates->map(fn (ExchangeRate $rate) => $rate->canDelete())->all();
        $queries = \count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, $queries, 'canDelete tidak boleh melakukan query per baris.');
        $this->assertSame(1, \count(array_filter($flags, fn ($can) => ! $can)));
    }
}
