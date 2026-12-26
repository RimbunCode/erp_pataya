<?php

namespace Tests\Unit\Finances\Posting;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Exceptions\Finances\UnknownPostingDocumentTypeException;
use App\Models\Finances\PostingProfileRule;
use App\Services\Finances\Posting\AccountRuleMatcher;
use App\Services\Finances\Posting\Contexts\LineAttributes;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\PostingRuleRegistry;
use App\Services\Finances\Posting\RoleJournalDraft;
use App\Services\Finances\Posting\RoleLine;
use App\Services\Finances\Posting\Rules\PostingRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Finance Fase 2, Task 4.1-4.3: rule murni tanpa DB (P-2). Setiap rule menghasilkan jumlah jurnal, sisi, peran, dan
 * `purpose` identik dengan jalur Fase 1 (peta rule di design.md), termasuk retur, jumlah nol, dan baris peka-barang.
 * P-11 bagian "sisi ditukar": retur tanpa aturan khusus memakai akun normal (matcher) dengan sisi ditukar (rule).
 */
class PostingRulesTest extends TestCase {
    private PostingRuleRegistry $registry;

    protected function setUp(): void {
        parent::setUp();

        // P-2: setiap query ke DB selama pengujian rule menggagalkan test dengan cepat (tanpa bergantung pada host).
        DB::listen(static function (): void {
            throw new LogicException('PostingRule menyentuh DB (melanggar P-2).');
        });

        $this->registry = new PostingRuleRegistry;
    }

    /**
     * @param  array<string, float|int>  $amounts
     * @param  array<string, mixed>  $flags
     * @param  list<LineAttributes>  $lines
     */
    private function ctx(PostingDocumentType $type, array $amounts = [], array $flags = [], array $lines = []): PostingContext {
        return new PostingContext($type, 'App\\Models\\Doc', '01DOC', CarbonImmutable::parse('2026-11-12'), null, $amounts, $flags, [], $lines);
    }

    /**
     * @return list<RoleJournalDraft>
     */
    private function build(PostingContext $ctx): array {
        return $this->registry->for($ctx->documentType)->build($ctx);
    }

    /**
     * Bentuk jurnal sebagai daftar `side:role:amount`, terurut urutan baris.
     *
     * @return list<string>
     */
    private function shape(RoleJournalDraft $draft): array {
        return array_map(fn (RoleLine $line): string => "{$line->side}:{$line->roleValue()}:{$line->amount}", $draft->lines);
    }

    public function test_the_db_guard_itself_fails_fast_on_any_query(): void {
        $this->expectException(LogicException::class);
        DB::select('select 1');
    }

    public function test_registry_has_a_rule_for_every_document_type_and_rejects_unknown(): void {
        foreach (PostingDocumentType::cases() as $type) {
            $this->assertInstanceOf(PostingRule::class, $this->registry->for($type));
            $this->assertSame($type, $this->registry->for($type)->documentType());
        }

        $this->expectException(UnknownPostingDocumentTypeException::class);
        (new PostingRuleRegistry([]))->for(PostingDocumentType::SalesInvoice);
    }

    public function test_sales_invoice_normal_return_and_zero(): void {
        $normal = $this->build($this->ctx(PostingDocumentType::SalesInvoice, ['total' => 1500]));
        $this->assertCount(1, $normal);
        $this->assertSame('default', $normal[0]->purpose);
        $this->assertSame(['debit:receivable:1500', 'credit:revenue:1500'], $this->shape($normal[0]));

        $return = $this->build($this->ctx(PostingDocumentType::SalesInvoice, ['total' => 1500], ['is_return' => true]));
        $this->assertSame(['credit:receivable:1500', 'debit:revenue:1500'], $this->shape($return[0]));

        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::SalesInvoice, ['total' => 0])));
    }

    public function test_sales_invoice_line_sensitive_revenue_lines_carry_item_attributes(): void {
        $stock    = new LineAttributes(['amount' => 600], isStockItem: true);
        $service  = new LineAttributes(['amount' => 400], isStockItem: false);
        $drafts   = $this->build($this->ctx(PostingDocumentType::SalesInvoice, ['total' => 1000], lines: [$stock, $service]));
        $revenues = array_values(array_filter($drafts[0]->lines, fn (RoleLine $line): bool => $line->roleValue() === 'revenue'));

        $this->assertCount(2, $revenues);
        $this->assertSame($stock, $revenues[0]->line);
        $this->assertSame($service, $revenues[1]->line);
        $this->assertSame(1000.0, array_sum(array_map(fn (RoleLine $l): float => (float) $l->amount, $revenues)), 'P-12: jumlah baris = total');
    }

    public function test_purchase_invoice_stock_and_expense_journals(): void {
        $drafts = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 1000, 'stock_total' => 600]));
        $this->assertSame(['stock', 'expense'], array_map(fn (RoleJournalDraft $d): string => $d->purpose, $drafts));
        $this->assertSame(['debit:stock:600', 'credit:stock_received_but_not_billed:600'], $this->shape($drafts[0]));
        $this->assertSame(['debit:expense:1000', 'credit:payable:1000'], $this->shape($drafts[1]));

        // stock_total 0 -> hanya jurnal expense.
        $onlyExpense = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 1000, 'stock_total' => 0]));
        $this->assertSame(['expense'], array_map(fn (RoleJournalDraft $d): string => $d->purpose, $onlyExpense));
    }

    public function test_purchase_invoice_return_has_no_stock_journal_and_swaps_expense(): void {
        $drafts = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 1000, 'stock_total' => 600], ['is_return' => true]));

        $this->assertCount(1, $drafts);
        $this->assertSame('expense', $drafts[0]->purpose);
        $this->assertSame(['credit:expense:1000', 'debit:payable:1000'], $this->shape($drafts[0]));
    }

    public function test_purchase_invoice_expense_lines_split_per_line_and_zero_total_yields_nothing(): void {
        $lines  = [new LineAttributes(['amount' => 700], isStockItem: true), new LineAttributes(['amount' => 300], isStockItem: false)];
        $drafts = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 1000], lines: $lines));

        $this->assertSame(['debit:expense:700', 'debit:expense:300', 'credit:payable:1000'], $this->shape($drafts[0]));
        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 0, 'stock_total' => 0])));
    }

    /**
     * @return array{0: list<LineAttributes>, 1: array<string, float|int>}
     */
    private function salesSplitFixture(): array {
        // Net 999.000 + 499.500 = 1.498.500; kotor 1.099.000 + 549.500; diskon 100.000 + 50.000.
        $a = new LineAttributes(['amount' => 999000, 'gross_amount' => 1099000, 'discount_amount' => 100000], isStockItem: true);
        $b = new LineAttributes(['amount' => 499500, 'gross_amount' => 549500, 'discount_amount' => 50000], isStockItem: false);

        return [[$a, $b], ['total' => 1498500, 'gross_amount' => 1648500, 'discount_amount' => 150000]];
    }

    public function test_sales_invoice_discount_split_posts_gross_revenue_and_discount_debit(): void {
        [$lines, $amounts] = $this->salesSplitFixture();
        $drafts            = $this->build($this->ctx(PostingDocumentType::SalesInvoice, $amounts, ['discount_split' => true], $lines));

        $this->assertCount(1, $drafts);
        $this->assertSame(
            ['debit:receivable:1498500', 'debit:discount:150000', 'credit:revenue:1099000', 'credit:revenue:549500'],
            $this->shape($drafts[0]),
        );
        $this->assertSame($lines[0], $drafts[0]->lines[2]->line, 'revenue tetap peka-barang');
        $this->assertNull($drafts[0]->lines[1]->line, 'discount tingkat dokumen, bukan peka-barang');
    }

    public function test_sales_invoice_discount_split_return_swaps_every_side(): void {
        [$lines, $amounts] = $this->salesSplitFixture();
        $drafts            = $this->build($this->ctx(PostingDocumentType::SalesInvoice, $amounts, ['discount_split' => true, 'is_return' => true], $lines));

        $this->assertSame(
            ['credit:receivable:1498500', 'credit:discount:150000', 'debit:revenue:1099000', 'debit:revenue:549500'],
            $this->shape($drafts[0]),
        );
    }

    public function test_sales_invoice_keeps_the_net_shape_without_flag_zero_discount_or_lines(): void {
        [$lines, $amounts] = $this->salesSplitFixture();

        $noFlag = $this->build($this->ctx(PostingDocumentType::SalesInvoice, $amounts, [], $lines));
        $this->assertSame(['debit:receivable:1498500', 'credit:revenue:999000', 'credit:revenue:499500'], $this->shape($noFlag[0]));

        $flagFalse = $this->build($this->ctx(PostingDocumentType::SalesInvoice, $amounts, ['discount_split' => false], $lines));
        $this->assertSame($this->shape($noFlag[0]), $this->shape($flagFalse[0]));

        $zeroDiscount = $this->build($this->ctx(PostingDocumentType::SalesInvoice, ['total' => 1000, 'gross_amount' => 1000, 'discount_amount' => 0], ['discount_split' => true], [new LineAttributes(['amount' => 1000, 'gross_amount' => 1000, 'discount_amount' => 0])]));
        $this->assertSame(['debit:receivable:1000', 'credit:revenue:1000'], $this->shape($zeroDiscount[0]));

        // Tanpa `lines` (fallback pabrik) tidak ada split walau flag menyala.
        $noLines = $this->build($this->ctx(PostingDocumentType::SalesInvoice, $amounts, ['discount_split' => true]));
        $this->assertSame(['debit:receivable:1498500', 'credit:revenue:1498500'], $this->shape($noLines[0]));
    }

    public function test_purchase_invoice_discount_split_only_touches_non_stock_lines(): void {
        // Baris non-stok: bersih 199.800, kotor 219.800, diskon 20.000. Baris stok bersih 999.000. Total 1.198.800.
        $nonStock = new LineAttributes(['amount' => 199800, 'gross_amount' => 219800, 'discount_amount' => 20000], isStockItem: false);
        $stock    = new LineAttributes(['amount' => 999000, 'gross_amount' => 1099000, 'discount_amount' => 100000], isStockItem: true);
        $amounts  = ['total' => 1198800, 'stock_total' => 1000000, 'gross_amount' => 219800, 'discount_amount' => 20000];

        $drafts = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, $amounts, ['discount_split' => true], [$nonStock, $stock]));

        $this->assertSame(['stock', 'expense'], array_map(fn (RoleJournalDraft $d): string => $d->purpose, $drafts));
        $this->assertSame(['debit:stock:1000000', 'credit:stock_received_but_not_billed:1000000'], $this->shape($drafts[0]), 'jurnal stock tidak berubah');
        $this->assertSame(
            ['debit:expense:219800', 'debit:expense:999000', 'credit:discount:20000', 'credit:payable:1198800'],
            $this->shape($drafts[1]),
        );

        $return = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, $amounts, ['discount_split' => true, 'is_return' => true], [$nonStock, $stock]));
        $this->assertSame(
            ['credit:expense:219800', 'credit:expense:999000', 'debit:discount:20000', 'debit:payable:1198800'],
            $this->shape($return[0]),
        );
    }

    public function test_purchase_invoice_without_non_stock_discount_keeps_net_shape_and_null_stock_attribute_stays_net(): void {
        $stock = new LineAttributes(['amount' => 900, 'gross_amount' => 1000, 'discount_amount' => 100], isStockItem: true);
        $asset = new LineAttributes(['amount' => 90, 'gross_amount' => 100, 'discount_amount' => 10], isStockItem: null);

        // Pabrik hanya menjumlah baris tegas non-stok: stok dan null tidak menghasilkan `discount_amount` dokumen.
        $drafts = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 990, 'stock_total' => 0, 'gross_amount' => 0, 'discount_amount' => 0], ['discount_split' => true], [$stock, $asset]));
        $this->assertSame(['debit:expense:900', 'debit:expense:90', 'credit:payable:990'], $this->shape($drafts[0]));

        // Bila ada diskon non-stok, baris null tetap bersih.
        $nonStock = new LineAttributes(['amount' => 90, 'gross_amount' => 100, 'discount_amount' => 10], isStockItem: false);
        $mixed    = $this->build($this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 1080, 'stock_total' => 0, 'gross_amount' => 100, 'discount_amount' => 10], ['discount_split' => true], [$asset, $nonStock, $stock]));
        $this->assertSame(['debit:expense:90', 'debit:expense:100', 'debit:expense:900', 'credit:discount:10', 'credit:payable:1080'], $this->shape($mixed[0]));
    }

    public function test_purchase_receipt_splits_stock_per_line_and_falls_back_to_document_level(): void {
        $lines = [new LineAttributes(['amount' => 500], lineId: 'L1'), new LineAttributes(['amount' => 300], lineId: 'L2'), new LineAttributes(['amount' => 0], lineId: 'L3')];

        $normal = $this->build($this->ctx(PostingDocumentType::PurchaseReceipt, ['total' => 800], [], $lines));
        $this->assertSame(['debit:stock:500', 'debit:stock:300', 'credit:stock_received_but_not_billed:800'], $this->shape($normal[0]));
        $this->assertSame(['L1', 'L2'], array_map(fn (RoleLine $line): ?string => $line->line?->lineId, array_slice($normal[0]->lines, 0, 2)));
        $this->assertNull($normal[0]->lines[2]->line, 'SRNB tetap tingkat dokumen.');

        $return = $this->build($this->ctx(PostingDocumentType::PurchaseReceipt, ['total' => 800], ['is_return' => true], $lines));
        $this->assertSame(['debit:stock_received_but_not_billed:800', 'credit:stock:500', 'credit:stock:300'], $this->shape($return[0]));

        $mismatch = $this->build($this->ctx(PostingDocumentType::PurchaseReceipt, ['total' => 900], [], $lines));
        $this->assertSame(['debit:stock:900', 'credit:stock_received_but_not_billed:900'], $this->shape($mismatch[0]));
        $this->assertNull($mismatch[0]->lines[0]->line);
    }

    public function test_purchase_receipt_and_delivery_note_normal_return_zero(): void {
        $receipt = $this->build($this->ctx(PostingDocumentType::PurchaseReceipt, ['total' => 800]));
        $this->assertSame(['debit:stock:800', 'credit:stock_received_but_not_billed:800'], $this->shape($receipt[0]));
        $receiptReturn = $this->build($this->ctx(PostingDocumentType::PurchaseReceipt, ['total' => 800], ['is_return' => true]));
        $this->assertSame(['debit:stock_received_but_not_billed:800', 'credit:stock:800'], $this->shape($receiptReturn[0]));
        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::PurchaseReceipt, ['total' => 0])));

        $delivery = $this->build($this->ctx(PostingDocumentType::DeliveryNote, ['total_picked' => 300]));
        $this->assertSame(['debit:cost_of_goods_sold:300', 'credit:stock:300'], $this->shape($delivery[0]));
        $deliveryReturn = $this->build($this->ctx(PostingDocumentType::DeliveryNote, ['total_picked' => 300], ['is_return' => true]));
        $this->assertSame(['debit:stock:300', 'credit:cost_of_goods_sold:300'], $this->shape($deliveryReturn[0]));
        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::DeliveryNote, ['total_picked' => 0])));
    }

    public function test_payment_entry_direction_follows_payment_type_and_paymentable_kind(): void {
        $cases = [
            ['receive', 'sales_invoice', ['debit:cash_or_bank:250', 'credit:receivable:250']],
            ['pay', 'purchase_invoice', ['debit:payable:250', 'credit:cash_or_bank:250']],
            ['pay', 'sales_invoice', ['debit:receivable:250', 'credit:cash_or_bank:250']],
            ['receive', 'purchase_invoice', ['debit:cash_or_bank:250', 'credit:payable:250']],
        ];

        foreach ($cases as [$paymentType, $kind, $expected]) {
            $drafts = $this->build($this->ctx(PostingDocumentType::PaymentEntry, ['paid_amount' => 250], ['payment_type' => $paymentType, 'paymentable_kind' => $kind]));
            $this->assertSame('default', $drafts[0]->purpose);
            $this->assertSame($expected, $this->shape($drafts[0]), "{$paymentType}/{$kind}");
        }

        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::PaymentEntry, ['paid_amount' => 0], ['payment_type' => 'receive', 'paymentable_kind' => 'sales_invoice'])));
    }

    public function test_payment_entry_internal_transfer_debits_the_destination_and_credits_the_source(): void {
        $drafts = $this->build($this->ctx(PostingDocumentType::PaymentEntry, ['transfer_base' => '250'], ['payment_type' => 'internal_transfer']));

        $this->assertCount(1, $drafts);
        $this->assertSame('default', $drafts[0]->purpose);
        $this->assertSame(['debit:transfer_destination:250', 'credit:transfer_source:250'], $this->shape($drafts[0]));
    }

    public function test_payment_entry_internal_transfer_without_an_amount_posts_nothing(): void {
        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::PaymentEntry, ['transfer_base' => '0'], ['payment_type' => 'internal_transfer'])));
        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::PaymentEntry, [], ['payment_type' => 'internal_transfer'])));
    }

    public function test_asset_depreciation_only_when_positive(): void {
        $drafts = $this->build($this->ctx(PostingDocumentType::AssetDepreciation, ['depreciation_amount' => 120]));
        $this->assertSame('depreciation', $drafts[0]->purpose);
        $this->assertSame(['debit:depreciation_expense:120', 'credit:accumulated_depreciation:120'], $this->shape($drafts[0]));

        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::AssetDepreciation, ['depreciation_amount' => 0])));
    }

    public function test_asset_scrap_removes_the_asset_and_charges_the_book_value_as_a_loss(): void {
        $scrap  = fn (float $accumulated, bool $depreciable = true) => $this->build($this->ctx(PostingDocumentType::AssetScrap, ['cost' => 1000, 'accumulated_depreciation' => $accumulated], ['is_depreciable' => $depreciable]));
        $drafts = $scrap(400);
        $this->assertSame('write_off', $drafts[0]->purpose);
        $this->assertSame(['debit:accumulated_depreciation:400', 'debit:gain_loss_disposal:600', 'credit:fixed_asset:1000'], $this->shape($drafts[0]));

        $this->assertSame(['debit:gain_loss_disposal:1000', 'credit:fixed_asset:1000'], $this->shape($scrap(0)[0]), 'Belum pernah disusutkan.');
        $this->assertSame([], $scrap(1000), 'Nilai buku nol: tanpa jurnal (Requirement 4.4).');
        $this->assertSame([], $scrap(400, false));
    }

    public function test_asset_value_adjustment_swaps_sides_on_decrease(): void {
        $up = $this->build($this->ctx(PostingDocumentType::AssetValueAdjustment, ['difference_amount' => 500]));
        $this->assertSame('value_adjustment', $up[0]->purpose);
        $this->assertSame(['debit:fixed_asset:500', 'credit:asset_revaluation:500'], $this->shape($up[0]));

        $down = $this->build($this->ctx(PostingDocumentType::AssetValueAdjustment, ['difference_amount' => -500]));
        $this->assertSame(['debit:asset_revaluation:500', 'credit:fixed_asset:500'], $this->shape($down[0]));

        $this->assertSame([], $this->build($this->ctx(PostingDocumentType::AssetValueAdjustment, ['difference_amount' => 0])));
    }

    /**
     * @param  array<string, float|int>  $amounts
     * @param  array<string, mixed>  $flags
     * @return list<RoleJournalDraft>
     */
    private function disposal(array $amounts, array $flags = []): array {
        return $this->build($this->ctx(PostingDocumentType::AssetDisposal, $amounts, ['sales_invoice_item_id' => 'L1', ...$flags], [new LineAttributes(lineId: 'L1')]));
    }

    public function test_asset_disposal_gain_has_standard_shape_with_gain_on_credit_and_per_line_key(): void {
        // Perolehan 10.000.000, akumulasi 4.000.000 (nilai buku 6.000.000), jual 7.000.000: untung 1.000.000.
        $gain = $this->disposal(['proceeds' => 7000000, 'cost' => 10000000, 'accumulated_depreciation' => 4000000, 'gain_loss' => 1000000]);

        $this->assertCount(1, $gain);
        $this->assertSame('disposal:L1', $gain[0]->purpose);
        $this->assertSame([
            'debit:revenue:7000000', 'debit:accumulated_depreciation:4000000', 'credit:fixed_asset:10000000', 'credit:gain_loss_disposal:1000000',
        ], $this->shape($gain[0]));
        $this->assertSame('L1', $gain[0]->lines[0]->line?->lineId, 'Baris pendapatan peka-barang membawa atribut baris aset.');
    }

    public function test_asset_disposal_loss_debits_gain_loss_account(): void {
        $loss = $this->disposal(['proceeds' => 5000000, 'cost' => 10000000, 'accumulated_depreciation' => 4000000]);

        $this->assertSame([
            'debit:revenue:5000000', 'debit:accumulated_depreciation:4000000', 'credit:fixed_asset:10000000', 'debit:gain_loss_disposal:1000000',
        ], $this->shape($loss[0]));
    }

    public function test_asset_disposal_break_even_still_posts_without_a_gain_loss_line(): void {
        $even = $this->disposal(['proceeds' => 6000000, 'cost' => 10000000, 'accumulated_depreciation' => 4000000]);

        $this->assertCount(1, $even);
        $this->assertSame(['debit:revenue:6000000', 'debit:accumulated_depreciation:4000000', 'credit:fixed_asset:10000000'], $this->shape($even[0]));
    }

    public function test_asset_disposal_omits_zero_lines_and_is_always_balanced(): void {
        // Aset tanpa penyusutan dijual gratis: Dr rugi = Cr aset tetap.
        $free = $this->disposal(['proceeds' => 0, 'cost' => 800, 'accumulated_depreciation' => 0]);
        $this->assertSame(['credit:fixed_asset:800', 'debit:gain_loss_disposal:800'], $this->shape($free[0]));

        foreach ([[7000000, 10000000, 4000000], [5000000, 10000000, 4000000], [6000000, 10000000, 4000000], [0, 800, 0], [333.33, 1000 / 3, 111.11]] as [$proceeds, $cost, $accumulated]) {
            $draft  = $this->disposal(['proceeds' => $proceeds, 'cost' => $cost, 'accumulated_depreciation' => $accumulated])[0];
            $debit  = array_sum(array_map(fn (RoleLine $l): float => $l->side === RoleLine::DEBIT ? (float) $l->amount : 0.0, $draft->lines));
            $credit = array_sum(array_map(fn (RoleLine $l): float => $l->side === RoleLine::CREDIT ? (float) $l->amount : 0.0, $draft->lines));
            $this->assertEqualsWithDelta($debit, $credit, 1e-6);
        }
    }

    public function test_asset_disposal_reverses_gross_revenue_and_credits_discount_when_discount_split_is_active(): void {
        // Jual 7.000.000 diskon 500.000 (hasil bersih 6.500.000): SI mengkredit revenue kotor dan mendebit discount.
        $split = $this->disposal(
            ['proceeds' => 6500000, 'cost' => 10000000, 'accumulated_depreciation' => 4000000, 'discount_amount' => 500000],
            ['discount_split' => true],
        );
        $this->assertSame([
            'debit:revenue:7000000', 'credit:discount:500000', 'debit:accumulated_depreciation:4000000', 'credit:fixed_asset:10000000', 'credit:gain_loss_disposal:500000',
        ], $this->shape($split[0]));

        $net = $this->disposal(['proceeds' => 6500000, 'cost' => 10000000, 'accumulated_depreciation' => 4000000, 'discount_amount' => 500000]);
        $this->assertSame([
            'debit:revenue:6500000', 'debit:accumulated_depreciation:4000000', 'credit:fixed_asset:10000000', 'credit:gain_loss_disposal:500000',
        ], $this->shape($net[0]));
    }

    public function test_asset_disposal_is_skipped_for_zero_cost_and_requires_the_line_key(): void {
        $this->assertSame([], $this->disposal(['proceeds' => 7000000, 'cost' => 0, 'accumulated_depreciation' => 0]));

        $this->expectException(LogicException::class);
        $this->build($this->ctx(PostingDocumentType::AssetDisposal, ['proceeds' => 1, 'cost' => 1]));
    }

    public function test_stock_entry_receipt_issue_and_additional_costs(): void {
        $receipt = $this->build($this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 1000], ['entry_type' => 'item_receipt']));
        $this->assertSame('default', $receipt[0]->purpose);
        $this->assertSame(['debit:stock:1000', 'credit:stock_adjustment:1000'], $this->shape($receipt[0]));

        $issue = $this->build($this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 1000], ['entry_type' => 'item_issue']));
        $this->assertSame(['credit:stock:1000', 'debit:stock_adjustment:1000'], $this->shape($issue[0]));

        $costs     = [['id' => 'C1', 'amount' => 50], ['id' => 'C2', 'amount' => 0], ['id' => 'C3', 'amount' => 25]];
        $withCosts = $this->build($this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 1000], ['entry_type' => 'item_receipt', 'additional_costs' => $costs]));
        $this->assertSame(['default', 'additional_cost:C1', 'additional_cost:C3'], array_map(fn (RoleJournalDraft $d): string => $d->purpose, $withCosts));
        $this->assertSame(['debit:stock:50', 'credit:expense_included_in_valuation:50'], $this->shape($withCosts[1]));
    }

    public function test_stock_entry_transfer_and_consumption_have_no_main_journal_but_additional_costs_still_post(): void {
        foreach (['item_transfer', 'item_consumption'] as $type) {
            $this->assertSame([], $this->build($this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 1000], ['entry_type' => $type])), $type);

            $drafts = $this->build($this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 1000], ['entry_type' => $type, 'additional_costs' => [['id' => 'C1', 'amount' => 30]]]));
            $this->assertSame(['additional_cost:C1'], array_map(fn (RoleJournalDraft $d): string => $d->purpose, $drafts), $type);
        }
    }

    public function test_stock_entry_adjustment_lines_split_per_line_while_stock_side_stays_document_level(): void {
        $lines  = [new LineAttributes(['amount' => 400], isStockItem: true), new LineAttributes(['amount' => 600], isStockItem: true)];
        $drafts = $this->build($this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 1000], ['entry_type' => 'item_receipt'], $lines));

        $this->assertSame(['debit:stock:1000', 'credit:stock_adjustment:400', 'credit:stock_adjustment:600'], $this->shape($drafts[0]));
    }

    public function test_every_draft_is_balanced_for_all_rules(): void {
        $contexts = [
            $this->ctx(PostingDocumentType::SalesInvoice, ['total' => 99.5], ['is_return' => true], [new LineAttributes(['amount' => 50]), new LineAttributes(['amount' => 49.5])]),
            $this->ctx(PostingDocumentType::PurchaseInvoice, ['total' => 80, 'stock_total' => 30]),
            $this->ctx(PostingDocumentType::StockEntry, ['basic_total' => 70], ['entry_type' => 'item_issue', 'additional_costs' => [['id' => 'X', 'amount' => 5]]]),
        ];

        foreach ($contexts as $ctx) {
            foreach ($this->build($ctx) as $draft) {
                $debit  = array_sum(array_map(fn (RoleLine $l): float => $l->side === 'debit' ? (float) $l->amount : 0.0, $draft->lines));
                $credit = array_sum(array_map(fn (RoleLine $l): float => $l->side === 'credit' ? (float) $l->amount : 0.0, $draft->lines));
                $this->assertEqualsWithDelta($debit, $credit, 1e-9, "{$ctx->documentType->value}/{$draft->purpose}");
            }
        }
    }

    public function test_return_without_a_return_rule_uses_the_normal_account_and_swapped_sides(): void {
        // P-11: aturan normal (variant null) menang untuk konteks retur bila tidak ada aturan `return`...
        $normalRule = (new PostingProfileRule)->forceFill(['role' => 'revenue', 'account_id' => 'ACC-SALES', 'priority' => 0, 'document_type' => 'sales_invoice']);
        $matcher    = new AccountRuleMatcher;

        $returnCtx = $this->ctx(PostingDocumentType::SalesInvoice, ['total' => 100], ['is_return' => true]);
        $normalCtx = $this->ctx(PostingDocumentType::SalesInvoice, ['total' => 100]);
        $this->assertSame('ACC-SALES', $matcher->match([$normalRule], AccountRole::Revenue, $returnCtx)->account_id);
        $this->assertSame('ACC-SALES', $matcher->match([$normalRule], AccountRole::Revenue, $normalCtx)->account_id);

        // ...dan rule menukar sisi, bukan peran.
        $normal = $this->build($normalCtx)[0];
        $return = $this->build($returnCtx)[0];
        $this->assertSame(['debit:receivable:100', 'credit:revenue:100'], $this->shape($normal));
        $this->assertSame(['credit:receivable:100', 'debit:revenue:100'], $this->shape($return));
    }
}
