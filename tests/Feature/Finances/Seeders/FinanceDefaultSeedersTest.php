<?php

namespace Tests\Feature\Finances\Seeders;

use App\Enums\AccountRole;
use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Events\Asset\FixedAssetItemApproved;
use App\Models\Core\Currency;
use App\Models\Core\ModelConnection;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentTermTemplate;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Finances\Posting\Contexts\LineAttributes;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\Posting\PostingRoleRequirements;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Purchase\PurchaseReceiptService;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Database\Seeders\AccountSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\PaymentTermTemplateSeeder;
use Database\Seeders\PostingProfileSeeder;
use Database\Seeders\StandardTaxSeeder;
use Database\Seeders\TaxSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Data keuangan bawaan (spec `finance-default-seeders`): pemasangan baru langsung dapat memposting jurnal yang benar, dan
 * menjalankan seeder lagi tidak mengubah pilihan pengguna.
 */
class FinanceDefaultSeedersTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private const array SEEDERS = [
        AccountSeeder::class, TaxSeeder::class, StandardTaxSeeder::class, PaymentMethodSeeder::class,
        PaymentTermTemplateSeeder::class, FiscalYearSeeder::class, PostingProfileSeeder::class,
    ];
    private const array TABLES = [
        'accounts', 'taxes', 'tax_rule_versions', 'payment_methods', 'payment_term_templates', 'payment_term_template_items',
        'fiscal_years', 'fiscal_periods', 'posting_profiles', 'posting_profile_accounts', 'posting_profile_rules',
    ];

    private PurchaseOrder $po;
    private Warehouse $warehouse;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([
            PostingProfile::class, PurchaseInvoice::class, PurchaseOrder::class, PurchaseReceipt::class, Unit::class, Warehouse::class,
            Item::class, ItemVariant::class, StockLedgerEntry::class, Tax::class, PaymentMethod::class, PaymentTermTemplate::class,
        ]);
        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
    }

    #[Test]
    public function seeder_mengisi_data_keuangan_dan_mengaktifkan_profil_lengkap(): void {
        $this->travelTo(now()->setDate(now()->year + 1, 6, 15)->setTime(5, 0));
        $this->seed(self::SEEDERS);

        $profile = PostingProfile::query()->sole();
        $this->assertTrue($profile->isActive());
        $this->assertSame([], PostingRoleRequirements::unmapped($profile, FinanceSetting::TAX_SPLIT_DOCUMENT_TYPES, settlement: true));
        $this->assertSame($profile->effective_from->toDateString(), FinanceSetting::query()->sole()->tax_split_from['purchase_invoice']);

        $year = (int) now()->year;
        $this->assertSame([(string) $year, (string) ($year + 1)], FiscalYear::query()->orderBy('name')->pluck('name')->all());
        $this->assertSame(24, FiscalPeriod::query()->count());
        $this->assertSame(Tax::query()->count(), TaxRuleVersion::query()->where('status', TaxRuleVersion::STATUS_ACTIVE)->count());
        $luxury = Tax::query()->where('category', Tax::CATEGORY_PPN_LUXURY)->sole();
        $this->assertSame('2025-01-01', TaxRuleVersion::query()->where('tax_id', $luxury->id)->sole()->effective_from->toDateString());
        $this->assertSame(0, PaymentMethod::query()->whereNull('default_account_id')->count());
        foreach (PaymentTermTemplate::query()->with('items')->get() as $template) {
            $this->assertEqualsWithDelta(100, $template->items->sum('invoice_portion'), 0.00001, $template->name);
        }
        $this->assertSame([], Account::query()->where('report_type', 'balance_sheet')->where('is_group', false)->whereNull('cash_flow_category')->pluck('account_number')->all());
    }

    #[Test]
    public function pembelian_non_stok_tipe_apa_pun_punya_akun_sendiri(): void {
        $this->seed(self::SEEDERS);
        $context = new PostingContext(PostingDocumentType::PurchaseInvoice, '', '', CarbonImmutable::now(), null, []);

        foreach (['service' => '5270', 'inventory' => '1110', 'vehicle' => '1110', 'peralatan' => '1110'] as $type => $number) {
            $account = app(AccountRoleResolver::class)->resolve(AccountRole::Expense, $context, new LineAttributes(itemType: $type, isStockItem: false));
            $this->assertSame($number, $account->account_number, $type);
        }
    }

    #[Test]
    public function menjalankan_seeder_lagi_tidak_mengubah_apa_pun(): void {
        $this->seed(self::SEEDERS);
        Tax::query()->where('category', Tax::CATEGORY_OTHER)->update(['name' => 'Bebas pajak']);
        Tax::query()->where('category', Tax::CATEGORY_PPN_LUXURY)->delete();
        PaymentMethod::query()->where('name', 'QRIS')->delete();
        $before = $this->contents();

        $this->seed(self::SEEDERS);

        $this->assertSame($before, $this->contents());
    }

    #[Test]
    public function profil_yang_sudah_ada_tidak_disentuh_dan_pajak_dipisah_sejak_hari_ini_bila_sudah_ada_transaksi(): void {
        $this->seed([AccountSeeder::class, FiscalYearSeeder::class]);
        $own = app(PostingProfileService::class)->createDraft('Profil Saya', '2020-01-01');

        $this->seed(PostingProfileSeeder::class);
        $this->assertSame([$own->id], PostingProfile::query()->pluck('id')->all());

        $own->delete();
        BaseModel::withoutEvents(fn () => PurchaseInvoice::create(['code' => 'PI-LAMA', 'date' => now(), 'created_by_id' => $this->user->id]));
        $this->seed(PostingProfileSeeder::class);

        $this->assertTrue(PostingProfile::query()->sole()->isActive());
        $today = app(FiscalPeriodService::class)->businessDay(now());
        $this->assertSame(['sales_invoice' => $today, 'purchase_invoice' => $today], FinanceSetting::query()->sole()->tax_split_from);
    }

    #[Test]
    public function akun_yang_tidak_ditemukan_membuat_profil_tetap_draft(): void {
        $this->seed([AccountSeeder::class, FiscalYearSeeder::class]);
        Account::query()->where('account_number', '1271')->update(['is_disabled' => true]);

        $this->seed(PostingProfileSeeder::class);

        $this->assertTrue(PostingProfile::query()->sole()->isDraft());
    }

    /** @return array<string, array{0: bool}> */
    public static function orders(): array {
        return ['penerimaan dulu' => [true], 'faktur dulu' => [false]];
    }

    #[Test]
    #[DataProvider('orders')]
    public function pembelian_barang_jasa_dan_aset_masuk_akun_yang_benar(bool $receiptFirst): void {
        Event::fake([FixedAssetItemApproved::class]);
        $this->seed(self::SEEDERS);
        $lines = $this->purchaseLines();

        if ($receiptFirst) {
            $this->receive($lines);
            $this->bill($lines);
        } else {
            $this->bill($lines);
            $this->receive($lines);
        }

        // Akun 2214 (diterima belum ditagih) kembali nol, jadi tidak muncul.
        $this->assertEquals([
            '1110' => 2000000.0,  // aset tetap
            '1241' => 100000.0,   // barang stok
            '1271' => 236500.0,   // PPN Masukan 11%
            '2211' => -2386500.0, // utang pemasok
            '5270' => 50000.0,    // jasa
        ], $this->balances());

        // Aset tetap dan jasa tidak masuk stok, tetapi penerimaannya tetap memenuhi PO.
        $this->assertSame([$lines[0]['variant']->id], Stock::query()->where('quantity', '>', 0)->pluck('item_variant_id')->all());
        $this->assertSame([$lines[0]['variant']->id], StockLedgerEntry::query()->distinct()->pluck('item_id')->all());
        foreach ($lines as $line) {
            $this->assertEqualsWithDelta($line['quantity'], (float) $line['po_item']->fresh()->received_quantity, 0.0001);
        }
    }

    #[Test]
    public function retur_dan_batal_penerimaan_non_stok_membalik_pemenuhan_po(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $this->seed(self::SEEDERS);
        $service = $this->purchaseLines()[1];

        $receipt = $this->receive([$service]);
        $origin  = $receipt->items()->sole();
        $return  = $this->receive([[...$service, 'quantity' => 2]], $receipt, $origin->id);
        $this->assertEqualsWithDelta(3, (float) $service['po_item']->fresh()->received_quantity, 0.0001);
        $this->assertEqualsWithDelta(2, (float) $origin->fresh()->returned_quantity, 0.0001);

        app(PurchaseReceiptService::class)->cancel($return->fresh());
        $this->assertEqualsWithDelta(5, (float) $service['po_item']->fresh()->received_quantity, 0.0001);
        $this->assertEqualsWithDelta(0, (float) $origin->fresh()->returned_quantity, 0.0001);

        app(PurchaseReceiptService::class)->cancel($receipt->fresh());
        $this->assertEqualsWithDelta(0, (float) $service['po_item']->fresh()->received_quantity, 0.0001);
        $this->assertSame(0, StockLedgerEntry::query()->count());
        $this->assertSame([], $this->balances());
    }

    #[Test]
    public function barang_pengganti_beda_jenis_ditolak_saat_persetujuan(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $this->seed(self::SEEDERS);
        [$goods, $service] = $this->purchaseLines();

        try {
            $this->receive([[...$service, 'attributes' => ['purchase_order_item_id' => null, 'replaces_purchase_order_item_id' => $goods['po_item']->id, 'replaced_quantity' => 5]]]);
            $this->fail('Jasa tidak boleh menggantikan barang stok.');
        } catch (ValidationException $e) {
            $this->assertSame([__('purchase/purchaseReceipt.validation.replaced_other_stock_kind', ['item' => $service['variant']->code])], $e->errors()['items']);
        }
        $this->assertSame(0.0, (float) $goods['po_item']->fresh()->received_quantity);
    }

    #[Test]
    public function retur_aset_tidak_membuat_aset_baru(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $this->seed(self::SEEDERS);
        $asset = $this->purchaseLines()[2];

        $receipt = $this->receive([$asset]);
        Event::assertDispatchedTimes(FixedAssetItemApproved::class, 1);
        $this->receive([[...$asset, 'quantity' => 1]], $receipt, $receipt->items()->sole()->id);
        Event::assertDispatchedTimes(FixedAssetItemApproved::class, 1);
    }

    #[Test]
    public function penerimaan_lama_yang_sudah_masuk_stok_tetap_membalik_stoknya_saat_batal(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $this->seed(self::SEEDERS);
        $service = $this->purchaseLines()[1];
        // Sebelum 24 Desember 2026 barang non-stok ikut masuk stok.
        $service['variant']->update(['is_stock_item' => true]);
        $receipt = $this->receive([$service]);
        $service['variant']->update(['is_stock_item' => false]);
        $this->assertEqualsWithDelta(5, (float) Stock::query()->sole()->quantity, 0.0001);

        app(PurchaseReceiptService::class)->cancel($receipt->fresh());

        $this->assertEqualsWithDelta(0, (float) Stock::query()->sole()->quantity, 0.0001);
        $this->assertEqualsWithDelta(0, (float) $service['po_item']->fresh()->received_quantity, 0.0001);
    }

    #[Test]
    public function tahun_buku_bukan_kalender_tidak_ditambahi(): void {
        $year = (int) now()->year;
        app(FiscalPeriodService::class)->createYear('Buku', now()->setDate($year - 2, 7, 1)->startOfDay(), now()->setDate($year - 1, 6, 30)->startOfDay());

        $this->seed(FiscalYearSeeder::class);

        $this->assertSame(['Buku'], FiscalYear::query()->pluck('name')->all());
    }

    /** @return list<array{variant: ItemVariant, unit: ItemUnit, po_item: PurchaseOrderItem, quantity: float, rate: float}> */
    private function purchaseLines(): array {
        $this->warehouse = WarehouseFactory::new()->create();
        $this->po        = BaseModel::withoutEvents(fn () => PurchaseOrder::create(['code' => 'PO-1', 'date' => now(), 'status' => [FormStatus::SUBMITTED], 'created_by_id' => $this->user->id]));
        $unit            = Unit::create(['code' => 'PCS', 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);

        $lines = [];
        foreach ([['inventory', true, false, 10, 10000], ['service', false, false, 5, 10000], ['inventory', false, true, 2, 1000000]] as [$type, $stock, $asset, $quantity, $rate]) {
            $item     = ItemFactory::new()->create(['type' => $type, 'is_stock_item' => $stock, 'is_fixed_asset' => $asset]);
            $variant  = ItemVariantFactory::new()->create(['item_id' => $item->id, 'type' => $type, 'is_stock_item' => $stock]);
            $itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
            $variant->update(['default_unit_id' => $unit->id]);
            $lines[] = [
                'variant'  => $variant,
                'unit'     => $itemUnit,
                'quantity' => $quantity,
                'rate'     => $rate,
                'po_item'  => PurchaseOrderItem::create([
                    'purchase_order_id'   => $this->po->id, 'item_id' => $variant->id, 'quantity' => $quantity, 'rate' => $rate,
                    'target_warehouse_id' => $this->warehouse->id, 'item_unit_id' => $itemUnit->id,
                ]),
            ];
        }

        return $lines;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function receive(array $lines, ?PurchaseReceipt $against = null, ?string $againstItemId = null): PurchaseReceipt {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'          => 'PR-' . fake()->unique()->randomNumber(8), 'date' => now(), 'purchase_order_id' => $this->po->id,
            'created_by_id' => $this->user->id, 'return_against_id' => $against?->id,
        ]));
        ModelConnection::create(['model_type' => PurchaseOrder::class, 'model_id' => $this->po->id, 'reference_type' => PurchaseReceipt::class, 'reference_id' => $receipt->id]);
        foreach ($lines as $line) {
            PurchaseReceiptItem::create([
                'purchase_receipt_id'    => $receipt->id, 'purchase_order_item_id' => $line['po_item']->id, 'item_id' => $line['variant']->id,
                'item_unit_id'           => $line['unit']->id, 'quantity' => $line['quantity'], 'target_warehouse_id' => $this->warehouse->id,
                'return_against_item_id' => $againstItemId,
                ...($line['attributes'] ?? []),
            ]);
        }
        app(PurchaseReceiptService::class)->onApproved($receipt);

        return $receipt->refresh();
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function bill(array $lines): void {
        $tax     = Tax::query()->where('name', TaxSeeder::NAME)->sole();
        $version = TaxRuleVersion::query()->where('tax_id', $tax->id)->sole();
        $invoice = BaseModel::withoutEvents(fn () => PurchaseInvoice::create(['code' => 'PI-1', 'date' => now(), 'purchase_order_id' => $this->po->id, 'created_by_id' => $this->user->id]));
        ModelConnection::create(['model_type' => PurchaseOrder::class, 'model_id' => $this->po->id, 'reference_type' => PurchaseInvoice::class, 'reference_id' => $invoice->id]);
        foreach ($lines as $line) {
            $basic = $line['quantity'] * $line['rate'];
            $row   = PurchaseInvoiceItem::create([
                'purchase_invoice_id' => $invoice->id, 'purchase_order_item_id' => $line['po_item']->id, 'item_id' => $line['variant']->id,
                'item_unit_id'        => $line['unit']->id, 'quantity' => $line['quantity'], 'rate' => $line['rate'],
                'tax_id'              => $tax->id, 'tax_rate' => 12, 'tax_amount' => $basic * 0.11, 'tax_rule_version_id' => $version->id,
            ]);
            $row->taxLines()->create([
                'tax_id'     => $tax->id, 'tax_rule_version_id' => $version->id, 'position' => 0, 'rate' => 12, 'behavior' => Tax::BEHAVIOR_ADDITIVE,
                'dpp_amount' => $basic * 11 / 12, 'tax_amount' => $basic * 0.11,
            ]);
        }
        app(PurchaseInvoiceService::class)->onApproved($invoice);
    }

    /** @return array<string, float> nomor akun => saldo (debit - kredit), tanpa yang nol */
    private function balances(): array {
        return DB::table('general_ledgers as gl')->join('accounts as a', 'a.id', '=', 'gl.account_id')
            ->whereNull('gl.deleted_at')
            ->groupBy('a.account_number')->selectRaw('a.account_number as number, SUM(gl.debit) - SUM(gl.credit) as balance')
            ->pluck('balance', 'number')->map(fn ($value): float => round((float) $value, 2))->filter()->all();
    }

    /** @return array<string, list<object>> */
    private function contents(): array {
        return array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), array_combine(self::TABLES, self::TABLES));
    }
}
