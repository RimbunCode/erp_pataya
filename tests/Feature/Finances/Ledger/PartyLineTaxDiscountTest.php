<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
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
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\PartyLineBackfillService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use Carbon\CarbonImmutable;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.4 (Requirement 4.1; temuan review S-6): pada dokumen sungguhan dengan pajak potong, baris pajak
 * terpisah, dan diskon terpisah, HANYA baris piutang/utang yang membawa pihak; baris pajak, pajak potong, diskon,
 * pendapatan, dan beban tetap tanpa pihak. Backfill atas data yang sama (pihak dikosongkan) memberi hasil yang sama.
 */
class PartyLineTaxDiscountTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $receivable;
    private Account $income;
    private Account $expense;
    private Account $payable;
    private Account $withholdingReceivable;
    private Account $withholdingPayable;
    private Account $taxOutput;
    private Account $taxInput;
    private Account $discountSales;
    private Account $discountPurchase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, SalesInvoice::class, SalesOrder::class, PurchaseInvoice::class, PurchaseOrder::class]);

        if (! Schema::hasColumn('suppliers', 'lft')) {
            Schema::table('suppliers', function ($table): void {
                $table->unsignedInteger('lft')->default(0);
                $table->unsignedInteger('rgt')->default(0);
                $table->unsignedInteger('depth')->default(0);
            });
        }

        $this->receivable            = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $this->income                = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'income_account');
        $this->expense               = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->payable               = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'payable');
        $this->withholdingReceivable = $this->makeAccount('1310', 'PPh Dibayar Dimuka', 'asset', 'debit');
        $this->withholdingPayable    = $this->makeAccount('2310', 'Utang PPh', 'liability', 'credit', 'tax');
        $this->taxOutput             = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit', 'tax');
        $this->taxInput              = $this->makeAccount('1300', 'PPN Masukan', 'asset', 'debit');
        $this->discountSales         = $this->makeAccount('4900', 'Potongan Penjualan', 'income', 'debit');
        $this->discountPurchase      = $this->makeAccount('5900', 'Potongan Pembelian', 'expense', 'credit');

        $profiles = app(PostingProfileService::class);
        $profiles->activate($profiles->createDraft('Profil pajak dan diskon', '2020-01-01', null, [
            'receivable'             => $this->receivable->id,
            'revenue'                => $this->income->id,
            'payable'                => $this->payable->id,
            'expense'                => $this->expense->id,
            'withholding_receivable' => $this->withholdingReceivable->id,
            'withholding_payable'    => $this->withholdingPayable->id,
            'tax_output'             => $this->taxOutput->id,
            'tax_input'              => $this->taxInput->id,
            'discount'               => $this->discountSales->id,
        ], [['role' => 'discount', 'account_id' => $this->discountPurchase->id, 'document_type' => 'purchase_invoice']]));

        $today = CarbonImmutable::parse(app(FiscalPeriodService::class)->businessDay(now()))->toDateString();
        app(SettingsService::class)->updateInternal(FinanceSetting::class, ['tax_split_from' => ['sales_invoice' => $today, 'purchase_invoice' => $today]]);
        app(SettingsService::class)->update(FinanceSetting::class, [
            FinanceSetting::DISCOUNT_SPLIT_COLUMNS['sales_invoice']    => $today,
            FinanceSetting::DISCOUNT_SPLIT_COLUMNS['purchase_invoice'] => $today,
        ]);
    }

    /**
     * @return list<string> id PPN dan PPh 23 (potong) dengan versi aturan aktif
     */
    private function taxes(): array {
        $versions = app(TaxRuleVersionService::class);
        $make     = function (string $name, float $rate, array $attributes) use ($versions): string {
            $tax = Tax::query()->create(['name' => $name, 'rate' => $rate, ...$attributes]);
            $versions->activate($versions->createDraft($tax, ['effective_from' => '2026-01-01', 'rate' => $rate, 'dpp_numerator' => 1, 'dpp_denominator' => 1]));

            return (string) $tax->getKey();
        };

        return [
            $make('PPN 11', 11, ['category' => Tax::CATEGORY_PPN_STANDARD]),
            $make('PPh 23', 2, ['category' => Tax::CATEGORY_PPH_23, 'behavior' => Tax::BEHAVIOR_WITHHOLDING]),
        ];
    }

    /**
     * @param  list<string>  $taxIds
     * @return array<string, mixed>
     */
    private function itemPayload(array $taxIds, string $priceKey): array {
        return [
            'id'       => (string) Str::ulid(),
            'item'     => ['id' => ItemVariantFactory::new()->create(['is_stock_item' => false])->id],
            'unit'     => ['id' => null],
            'quantity' => 1,
            $priceKey  => 1_000_000,
            'taxes'    => array_map(fn (string $id): array => ['id' => $id], $taxIds),
        ];
    }

    private function approvedSalesInvoice(): SalesInvoice {
        $country  = Country::query()->find('IDN') ?? CountryFactory::new()->create(['code' => 'IDN']);
        $customer = CustomerFactory::new()->create(['country_id' => $country->code]);
        $branch   = Branch::where('branchable_type', Customer::class)->where('branchable_id', $customer->id)->where('is_main_branch', true)->firstOrFail();

        $invoice = app(SalesInvoiceService::class)->create([
            'customer'        => ['id' => $customer->id],
            'customer_branch' => ['id' => $branch->id],
            'branch'          => ['code' => 'HQ', 'name' => 'Head Office'],
            'date'            => app(FiscalPeriodService::class)->businessDay(now()),
            'items'           => [$this->itemPayload($this->taxes(), 'price')],
            // Diskon tingkat dokumen; service membaginya ke `discount_amount` tiap item.
            'discount_on'     => 'net_total',
            'discount_amount' => 100_000,
        ]);
        $invoice->update(['status' => [FormStatus::SUBMITTED]]);
        app(SalesInvoiceService::class)->onApproved($invoice->fresh());

        return $invoice->fresh();
    }

    private function approvedPurchaseInvoice(): PurchaseInvoice {
        $supplier = Supplier::query()->create(['name' => 'PT Pemasok', 'is_disabled' => false, 'country_id' => CountryFactory::new()->create()->code]);
        $order    = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-PTD-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));

        $invoice = app(PurchaseInvoiceService::class)->create([
            'purchase_order' => ['id' => $order->id],
            'supplier'       => ['id' => $supplier->id],
            'branch'         => ['code' => 'HQ', 'name' => 'Head Office'],
            'date'           => app(FiscalPeriodService::class)->businessDay(now()),
            'items'          => [$this->itemPayload($this->taxes(), 'rate')],
            // Diskon tingkat dokumen; service membaginya ke `discount_amount` tiap item.
            'discount_on'     => 'net_total',
            'discount_amount' => 100_000,
        ]);
        $invoice->update(['status' => [FormStatus::SUBMITTED]]);
        app(PurchaseInvoiceService::class)->onApproved($invoice->fresh());

        return $invoice->fresh();
    }

    /**
     * @param  list<Account>  $otherAccounts  akun yang wajib muncul di jurnal dan harus tanpa pihak
     */
    private function assertOnlyControlRowsCarryTheParty(string $sourceId, Account $control, array $otherAccounts, string $partyType, string $partyId): void {
        $journalIds = Journal::query()->where('source_id', $sourceId)->pluck('id');
        $rows       = GeneralLedger::query()->whereIn('journal_id', $journalIds)->get();

        foreach ([$control, ...$otherAccounts] as $account) {
            $this->assertTrue($rows->contains('account_id', $account->id), "Jurnal harus memuat akun {$account->account_name}.");
        }
        foreach ($rows as $row) {
            if ($row->account_id === $control->id) {
                $this->assertSame([$partyType, $partyId], [$row->partyable_type, $row->partyable_id], 'Baris piutang/utang harus berpihak.');
            } else {
                $this->assertSame([null, null], [$row->partyable_type, $row->partyable_id], 'Baris selain piutang/utang harus tanpa pihak.');
            }
        }
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null}>
     */
    private function partyColumns(): array {
        return DB::table('general_ledgers')->orderBy('id')->get(['id', 'partyable_type', 'partyable_id'])
            ->mapWithKeys(fn (object $row) => [$row->id => [$row->partyable_type, $row->partyable_id]])
            ->all();
    }

    private function assertBackfillReproducesThePosting(): void {
        $expected = $this->partyColumns();
        DB::table('general_ledgers')->update(['partyable_type' => null, 'partyable_id' => null]);

        app(PartyLineBackfillService::class)->run();

        $this->assertSame($expected, $this->partyColumns(), 'Pihak hasil backfill harus sama dengan hasil posting baru (K3).');
    }

    public function test_sales_invoice_with_withholding_split_tax_and_split_discount_gives_the_party_to_the_receivable_row_only(): void {
        $invoice = $this->approvedSalesInvoice();

        $this->assertOnlyControlRowsCarryTheParty($invoice->id, $this->receivable, [$this->income, $this->withholdingReceivable, $this->taxOutput, $this->discountSales], Customer::class, $invoice->customer_id);
        $this->assertBackfillReproducesThePosting();
    }

    public function test_purchase_invoice_with_withholding_split_tax_and_split_discount_gives_the_party_to_the_payable_row_only(): void {
        $invoice = $this->approvedPurchaseInvoice();

        $this->assertOnlyControlRowsCarryTheParty($invoice->id, $this->payable, [$this->expense, $this->withholdingPayable, $this->taxInput, $this->discountPurchase], Supplier::class, $invoice->supplier_id);
        $this->assertBackfillReproducesThePosting();
    }
}
