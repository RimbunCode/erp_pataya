<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\Country;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use App\Services\Finances\TaxInvoice\PurchaseInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Carbon\CarbonImmutable;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 8.2 (Requirement 8.1 dan U-5-43): Rekap Pajak pada jurnal yang dibentuk mesin posting sungguhan,
 * bukan jurnal yang dirangkai tangan. Faktur dibuat dan disetujui lewat service (rincian pajak, jurnal terpisah, pajak potong,
 * valas), lalu `tax_breakdown` dokumen harus cocok dengan baris jurnalnya dan angka rekap sama dengan angka dokumen.
 * Hari uji 3 Desember 2026, pemisahan pajak aktif sejak 1 Desember 2026.
 */
class TaxSummaryPostingEngineTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [GeneralLedger::class, SalesInvoice::class, PurchaseInvoice::class];

    private Tax $ppn;
    private Tax $pph23;
    private Tax $pph42;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpReportContext([SalesInvoice::class, SalesOrder::class, PurchaseInvoice::class, PurchaseOrder::class, PostingProfile::class]);
        $this->withoutVite();
        if (! Schema::hasColumn('suppliers', 'lft')) {
            Schema::table('suppliers', function ($table): void {
                $table->unsignedInteger('lft')->default(0);
                $table->unsignedInteger('rgt')->default(0);
                $table->unsignedInteger('depth')->default(0);
            });
        }
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00:00', 'UTC'));

        $this->enableEnginePosting([
            'receivable'             => $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable'),
            'revenue'                => $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales'),
            'payable'                => $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable'),
            'expense'                => $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit'),
            'tax_output'             => $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit'),
            'tax_input'              => $this->makeAccount('1300', 'PPN Masukan', 'asset', 'debit'),
            'withholding_receivable' => $this->makeAccount('1310', 'PPh Dibayar Dimuka', 'asset', 'debit'),
            'withholding_payable'    => $this->makeAccount('2310', 'Utang PPh', 'liability', 'credit'),
        ]);
        app(SettingsService::class)->updateInternal(FinanceSetting::class, ['tax_split_from' => ['sales_invoice' => '2026-12-01', 'purchase_invoice' => '2026-12-01']]);

        $this->ppn   = $this->tax('PPN 12', 12, 11, 12, Tax::CATEGORY_PPN_STANDARD);
        $this->pph23 = $this->tax('PPh 23', 2, 1, 1, Tax::CATEGORY_PPH_23, Tax::BEHAVIOR_WITHHOLDING);
        $this->pph42 = $this->tax('PPh 4(2)', 10, 1, 1, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
    }

    public function test_a_rupiah_sales_invoice_with_vat_and_withholding_matches_its_breakdown_and_faktur(): void {
        $invoice = $this->approveSales($this->salesInvoice([[$this->ppn, 12_000_000], [$this->pph23, 10_000_000]]));
        $this->issueFaktur($invoice);

        $props = $this->summary();

        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('1320000.0000', $rows['PPN 12']['ledger']);
        $this->assertSame('1320000.0000', $rows['PPN 12']['document']);
        $this->assertSame('200000.0000', $rows['PPh 23']['ledger']);
        $this->assertSame('0.0000', $rows['PPh 23']['difference']);
        $this->assertSame(['ok', 'ok', 'ok'], array_column($props['checks'], 'status'));
        $this->assertSame('0.0000', $props['faktur']['difference']);
        $this->assertSame('1320000.0000', $props['faktur']['faktur']);
    }

    public function test_a_foreign_sales_invoice_with_vat_and_one_withholding_tax_and_odd_amounts_matches_its_breakdown(): void {
        $rows    = [[$this->ppn, 1_001.37, 3], [$this->pph23, 333.33, 1], [$this->ppn, 87.65, 11]];
        $invoice = $this->approveSales($this->salesInvoice($rows, ['currency' => ['code' => 'USD'], 'exchange_rate' => 15123.45]));
        $this->issueFaktur($invoice);

        $props = $this->summary();

        $this->assertSame(['ok', 'ok', 'ok'], array_column($props['checks'], 'status'), json_encode($props['sections']));
        foreach ($props['sections'][0]['rows'] as $row) {
            $this->assertSame('0.0000', $row['difference'], "{$row['tax']}: " . json_encode($row));
        }
        $this->assertSame('0.0000', $props['faktur']['difference'], json_encode($props['faktur']));
    }

    /**
     * Temuan nyata (6 Desember 2026): pada faktur valas dengan DUA pajak potong, `DocumentFxScaler::components` membulatkan
     * pajak potong pertama sendiri dan menaruh sisanya pada pajak potong terakhir, supaya jumlah potongan sama dengan
     * `base(jumlah potongan asing)`. Rekap membulatkan per (dokumen, pajak), sehingga pajak potong terakhir berbeda satu satuan
     * terkecil (0,01) dari rincian dokumennya, sedangkan jumlah kedua pajak potong di jurnal sama dengan jumlah yang benar.
     * Mesin posting tidak diubah. Keputusan pemilik produk 6 Desember 2026 (U-5-43): selisih sebesar (jumlah pajak potong - 1)
     * satuan terkecil pada faktur valas dianggap pembulatan; pemeriksaan tetap OK dan selisihnya tampil sebagai "pembulatan".
     */
    public function test_a_foreign_invoice_with_two_withholding_taxes_shows_the_posting_engines_one_minor_unit_remainder_as_rounding(): void {
        $this->approveSales($this->salesInvoice([[$this->ppn, 1_001.37, 3], [$this->pph23, 333.33, 1], [$this->pph42, 217.19, 7]], ['currency' => ['code' => 'USD'], 'exchange_rate' => 15123.45]));

        $props = $this->summary();

        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('0.0000', $rows['PPN 12']['difference']);
        $this->assertSame('0.0000', $rows['PPh 23']['difference']);
        $this->assertSame('0.0100', $rows['PPh 4(2)']['difference'], 'Sisa pembulatan jatuh pada pajak potong terakhir dan tetap tampil.');
        $this->assertSame(['rounding' => '0.0100'], array_column($rows['PPh 4(2)']['explained'], 'amount', 'key'));
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status'], json_encode($props['checks']));

        // 6,67 + 152,03 = 158,70 USD x 15.123,45 = 2.400.091,515 dibulatkan HALF_UP; jumlah di jurnal sama dengan itu,
        // sedangkan pembulatan per pajak pada rincian dokumen menghasilkan 2.400.091,51.
        $this->assertEqualsWithDelta(2_400_091.52, (float) $rows['PPh 23']['ledger'] + (float) $rows['PPh 4(2)']['ledger'], 0.00001);
        $this->assertEqualsWithDelta(2_400_091.51, (float) $rows['PPh 23']['document'] + (float) $rows['PPh 4(2)']['document'], 0.00001);
    }

    /**
     * Sisi pembelian memakai `DocumentFxScaler` yang sama: faktur pembelian valas dengan dua pajak potong juga mendapat jatah
     * pembulatan (pajak potong atas pembelian bersisi kredit), dan pemeriksaan tetap OK.
     */
    public function test_a_foreign_purchase_invoice_with_two_withholding_taxes_gets_the_same_rounding_allowance(): void {
        $this->approvePurchase($this->purchaseInvoice([[$this->ppn, 1_001.37, 3], [$this->pph23, 333.33, 1], [$this->pph42, 217.19, 7]], ['currency' => ['code' => 'USD'], 'exchange_rate' => 15123.45]));

        $props = $this->summary();

        $this->assertSame(['purchase'], array_column($props['sections'], 'side'));
        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('0.0000', $rows['PPN 12']['difference']);
        $this->assertSame('0.0000', $rows['PPh 23']['difference']);
        $this->assertSame('0.0100', $rows['PPh 4(2)']['difference'], 'Sisa pembulatan jatuh pada pajak potong terakhir.');
        $this->assertSame(['rounding' => '0.0100'], array_column($rows['PPh 4(2)']['explained'], 'amount', 'key'));
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status'], json_encode($props['checks']));
    }

    public function test_fractional_rupiah_amounts_keep_the_rounding_remainder_off_the_tax_lines(): void {
        $invoice = $this->approveSales($this->salesInvoice([[$this->ppn, 1_001.37, 3], [$this->ppn, 7.77, 13], [$this->ppn, 333.33, 7], [$this->pph23, 99.95, 9]]));
        $this->issueFaktur($invoice);

        $props = $this->summary();

        $this->assertSame(['ok', 'ok', 'ok'], array_column($props['checks'], 'status'), json_encode($props['sections']));
        foreach ($props['sections'][0]['rows'] as $row) {
            $this->assertSame('0.0000', $row['difference'], "{$row['tax']}: " . json_encode($row));
        }
        $this->assertSame('0.0000', $props['faktur']['difference']);
    }

    public function test_a_rupiah_purchase_invoice_with_input_vat_and_withholding_matches_its_breakdown(): void {
        $this->approvePurchase($this->purchaseInvoice([[$this->ppn, 6_000_000], [$this->pph23, 4_000_000]]));

        $props = $this->summary();

        $this->assertSame(['purchase'], array_column($props['sections'], 'side'));
        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('660000.0000', $rows['PPN 12']['ledger']);
        $this->assertSame('80000.0000', $rows['PPh 23']['ledger'], 'Pajak potong atas pembelian bersisi kredit.');
        $this->assertSame(['ok', 'ok', 'ok'], array_column($props['checks'], 'status'));
        $this->assertSame('0.0000', $props['faktur']['faktur'], 'Blok Faktur Pajak keluaran hanya untuk penjualan.');
        $this->assertSame('660000.0000', $props['fakturInput']['ledger'], 'PPN Masukan dari mesin posting.');
        $this->assertSame(['not_issued' => '-660000.0000'], array_column($props['fakturInput']['components'], 'amount', 'key'), 'Faktur Pajak Masukan belum dicatat.');
        $this->assertSame('0.0000', $rows['PPN 12']['difference']);
    }

    public function test_a_purchase_invoice_with_a_recorded_input_tax_invoice_reconciles_to_zero(): void {
        $invoice = $this->approvePurchase($this->purchaseInvoice([[$this->ppn, 6_000_000], [$this->pph23, 4_000_000]]));
        $this->actingAs($this->user);
        app(PurchaseInvoiceTaxInvoiceService::class)->record($invoice, '01', '010.000-26.00000001', CarbonImmutable::now()->toDateString());

        $props = $this->summary();

        $this->assertSame('660000.0000', $props['fakturInput']['faktur']);
        $this->assertSame('660000.0000', $props['fakturInput']['ledger']);
        $this->assertSame('0.0000', $props['fakturInput']['difference']);
        $this->assertSame([], $props['fakturInput']['components']);
        $this->assertSame(1, $props['fakturInput']['documents']);
        $this->assertSame('ok', collect($props['checks'])->firstWhere('key', 'tax_faktur_input')['status']);
    }

    public function test_a_foreign_purchase_invoice_with_fractional_amounts_matches_its_breakdown(): void {
        $this->approvePurchase($this->purchaseInvoice([[$this->ppn, 1_234.57, 3], [$this->pph23, 99.99, 1]], ['currency' => ['code' => 'USD'], 'exchange_rate' => 15432.12]));

        $props = $this->summary();

        foreach ($props['sections'][0]['rows'] as $row) {
            $this->assertSame('0.0000', $row['difference'], "{$row['tax']}: " . json_encode($row));
        }
        $this->assertSame('ok', $props['checks'][0]['status'], json_encode($props['checks']));
    }

    // ---------------------------------------------------------------- pembantu

    /**
     * @return array<string, mixed>
     */
    private function summary(): array {
        return $this->actingWithAccess(self::GRANTS)->reportProps('reports.taxSummary', ['month' => '2026-12', 'branch_id' => '']);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function check(array $props, string $key): array {
        return collect($props['checks'])->firstWhere('key', $key);
    }

    private function tax(string $name, float $rate, int $numerator, int $denominator, string $category, string $behavior = Tax::BEHAVIOR_ADDITIVE): Tax {
        $model    = Tax::query()->create(['name' => $name, 'rate' => $rate, 'category' => $category, 'behavior' => $behavior]);
        $versions = app(TaxRuleVersionService::class);
        $versions->activate($versions->createDraft($model, ['effective_from' => '2026-01-01', 'rate' => $rate, 'dpp_numerator' => $numerator, 'dpp_denominator' => $denominator]));

        return $model;
    }

    /**
     * @param  list<array{0: Tax, 1: float|int, 2?: float|int}>  $rows  pajak, harga, jumlah
     * @param  array<string, mixed>  $extra
     */
    private function salesInvoice(array $rows, array $extra = []): SalesInvoice {
        $country  = Country::query()->find('IDN') ?? CountryFactory::new()->create(['code' => 'IDN']);
        $customer = CustomerFactory::new()->create(['country_id' => $country->code]);
        $branch   = Branch::where('branchable_type', Customer::class)->where('branchable_id', $customer->id)->where('is_main_branch', true)->firstOrFail();

        return app(SalesInvoiceService::class)->create([
            'customer'        => ['id' => $customer->id],
            'customer_branch' => ['id' => $branch->id],
            'branch'          => ['code' => 'HQ', 'name' => 'Head Office'],
            'date'            => '2026-12-02',
            'items'           => array_map(fn (array $row): array => [
                'id'       => (string) Str::ulid(),
                'item'     => ['id' => ItemVariantFactory::new()->create()->id],
                'unit'     => ['id' => null],
                'tax'      => ['id' => $row[0]->getKey()],
                'quantity' => $row[2] ?? 1,
                'price'    => $row[1],
            ], $rows),
            ...$extra,
        ]);
    }

    /**
     * @param  list<array{0: Tax, 1: float|int, 2?: float|int}>  $rows  pajak, harga, jumlah
     * @param  array<string, mixed>  $extra
     */
    private function purchaseInvoice(array $rows, array $extra = []): PurchaseInvoice {
        $supplier = Supplier::query()->create(['name' => 'PT Pemasok', 'is_disabled' => false, 'country_id' => CountryFactory::new()->create()->code]);
        $order    = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-TAXSUM-' . Str::random(6),
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));

        return app(PurchaseInvoiceService::class)->create([
            'purchase_order' => ['id' => $order->id],
            'supplier'       => ['id' => $supplier->id],
            'branch'         => ['code' => 'HQ', 'name' => 'Head Office'],
            'date'           => '2026-12-02',
            'items'          => array_map(fn (array $row): array => [
                'id'       => (string) Str::ulid(),
                'item'     => ['id' => ItemVariantFactory::new()->create()->id],
                'unit'     => ['id' => null],
                'tax'      => ['id' => $row[0]->getKey()],
                'quantity' => $row[2] ?? 1,
                'rate'     => $row[1],
            ], $rows),
            ...$extra,
        ]);
    }

    private function approveSales(SalesInvoice $invoice): SalesInvoice {
        $invoice->update(['status' => [FormStatus::SUBMITTED]]);
        app(SalesInvoiceService::class)->onApproved($invoice->fresh());

        return $invoice->fresh();
    }

    private function approvePurchase(PurchaseInvoice $invoice): PurchaseInvoice {
        $invoice->update(['status' => [FormStatus::SUBMITTED]]);
        app(PurchaseInvoiceService::class)->onApproved($invoice->fresh());

        return $invoice->fresh();
    }

    private int $fakturSequence = 0;

    /**
     * Faktur Pajak dicatat lewat jalur service yang sama dengan aplikasi (`SalesInvoiceTaxInvoiceService::record`: nomor
     * dari Coretax, jumlah dari rincian pajak). Tanggalnya hari faktur.
     */
    private function issueFaktur(SalesInvoice $invoice): void {
        $invoice = $invoice->fresh();
        app(SalesInvoiceTaxInvoiceService::class)->record(
            $invoice,
            TaxInvoiceSerialAllocator::TRANSACTION_CODES[0],
            '0100002600' . str_pad((string) ++$this->fakturSequence, 6, '0', STR_PAD_LEFT),
            TaxInvoiceRules::dateBounds($invoice->date)[0],
        );
    }
}
