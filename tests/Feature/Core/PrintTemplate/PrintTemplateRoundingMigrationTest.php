<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Models\Asset\AssetService;
use App\Models\Core\PrintTemplate;
use App\Models\CRM\Quotation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseOrderItemTax;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Services\Core\PrintTemplate\PrintTemplateProjectBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrintTemplateRoundingMigrationTest extends TestCase {
    use RefreshDatabase;

    private const string SALES = '<table><tbody><tr><td>{{formatNumber this.quantity 0}}</td></tr>'
        . "\n" . '      <tr class="summary-row"><td colspan="4" class="summary-label">Potongan</td><td class="summary-value">{{doc.discount_amount}}</td></tr>'
        . "\n" . '      {{#if doc.printed_dpp_amount}}<tr class="summary-row"><td colspan="4" class="summary-label">DPP</td><td class="summary-value">{{doc.printed_dpp_amount}}</td></tr>{{/if}}'
        . '</tbody></table>';
    private const string PURCHASE = '<table><tbody>'
        . '<tr class="summary-row"><td colspan="8" class="summary-label">Potongan</td><td class="summary-value">{{formatCurrency doc.discount_amount doc.currency.code}}</td></tr>'
        . '</tbody></table>';
    private const string PURCHASE_ORDER = '<table><thead><tr><th class="col-number">Harga Barang</th><th class="col-number">Discount</th><th class="col-number">Pajak</th><th class="col-number">Jumlah</th></tr></thead><tbody>'
        . "\n" . '      <tr class="summary-row"><td colspan="7" class="summary-label">Potongan</td><td class="summary-value">{{formatCurrency doc.discount_amount doc.currency_code}}</td></tr>'
        . "\n" . '      <tr class="summary-row summary-grand-total"><td colspan="7" class="summary-label">Grand Total</td><td class="summary-value">{{formatCurrency doc.amount doc.currency_code}}</td></tr>'
        . '</tbody></table>';

    public function test_untouched_invoices_get_totals_and_edited_ones_only_the_quantity_fix(): void {
        $builder = app(PrintTemplateProjectBuilder::class);
        $sales   = $this->template('sales', SalesInvoice::class, self::SALES, $builder->build(self::SALES, ''));
        $buy     = $this->template('purchase', PurchaseInvoice::class, self::PURCHASE, $builder->build(self::PURCHASE, ''));
        $edited  = $this->template('edited', SalesInvoice::class, self::SALES, ['pages' => [], 'note' => '{{formatNumber this.quantity 0}}']);
        $bare    = $this->template('tanpa-items', SalesInvoice::class, self::SALES, ['pages' => []], []);

        $migration = require database_path('migrations/2026_12_31_200005_fix_rounding_and_totals_in_stored_print_templates.php');
        $migration->up();
        $after = DB::table('print_templates')->orderBy('id')->pluck('html', 'id')->all();
        $migration->up();
        $this->assertSame($after, DB::table('print_templates')->orderBy('id')->pluck('html', 'id')->all());

        $html = $after[$sales];
        $this->assertStringContainsString('{{this.quantity}}', $html);
        $this->assertLessThan(strpos($html, '>Potongan<'), strpos($html, '>Subtotal<'));
        $this->assertLessThan(strpos($html, '>PPN<'), strpos($html, '>DPP<'));
        $this->assertSame(1, substr_count($html, '>DPP<'));
        $this->assertStringContainsString('{{formatCurrency doc.printed_tax_amount doc.currency.code}}', $after[$buy]);
        $this->assertStringContainsString('>DPP<', $after[$buy]);

        $this->assertStringContainsString('{{this.quantity}}', $after[$edited]);
        $this->assertStringNotContainsString('printed_tax_amount', $after[$edited]);
        $this->assertStringContainsString('{{doc.printed_discount_amount}}', $html);
        $this->assertStringContainsString('{{doc.printed_discount_amount}}', $after[$edited]);
        $this->assertStringContainsString('{{doc.discount_amount}}', $after[$bare]);
        $this->assertStringNotContainsString('{{doc.discount_amount}}', $html);
        $this->assertStringContainsString('this.quantity}}', (string) DB::table('print_templates')->where('id', $edited)->value('template'));
    }

    public function test_stored_quotation_templates_keep_price_decimals(): void {
        $html = '<td>{{formatNumber this.quantity 0}}</td><td>{{formatNumber this.price 0}}</td><td>{{formatNumber doc.amount 0}}</td>';
        $id   = $this->template('penawaran', Quotation::class, $html, ['pages' => []]);

        (require database_path('migrations/2027_01_01_000002_fix_rounding_in_stored_quotation_templates.php'))->up();

        $this->assertSame(
            '<td>{{this.quantity}}</td><td>{{formatNumber this.price 2}}</td><td>{{formatNumber doc.amount 2}}</td>',
            DB::table('print_templates')->where('id', $id)->value('html'),
        );
    }

    /** Diskon `grand_total` dengan pajak potong: potongan cetak adalah potongan sebelum pajak, bukan angka yang diketik. */
    public function test_printed_totals_add_up_to_the_grand_total(): void {
        $invoice = (new SalesInvoice)->forceFill(['discount_amount' => 100])->setRelation('items', collect([
            (object) ['basic_amount' => 50000000, 'discount_amount' => 81.97, 'tax_amount' => 10083316.8, 'withholding_amount' => 1000],
        ]));

        $total = $invoice->printed_subtotal_amount - $invoice->printed_discount_amount + $invoice->printed_tax_amount - $invoice->withholding_amount;

        $this->assertEqualsWithDelta(60082234.83, $total, 0.001);
        $this->assertNull((new SalesInvoice)->printed_subtotal_amount);
    }

    public function test_untouched_purchase_order_templates_get_uniform_labels_and_totals_while_edited_ones_stay_intact(): void {
        $builder  = app(PrintTemplateProjectBuilder::class);
        $pristine = $this->template('po-standar', PurchaseOrder::class, self::PURCHASE_ORDER, $builder->build(self::PURCHASE_ORDER, ''));
        $edited   = $this->template('po-edited', PurchaseOrder::class, self::PURCHASE_ORDER, ['pages' => [], 'custom' => true]);

        $migration = require database_path('migrations/2027_01_03_400001_fix_purchase_order_stored_print_templates.php');
        $migration->up();
        $after = DB::table('print_templates')->orderBy('id')->pluck('html', 'id')->all();
        // Idempoten bila dijalankan ulang.
        $migration->up();
        $this->assertSame($after, DB::table('print_templates')->orderBy('id')->pluck('html', 'id')->all());

        $html = $after[$pristine];
        $this->assertStringContainsString('<th class="col-number">Unit Price</th>', $html);
        $this->assertStringContainsString('<th class="col-number">Tax</th>', $html);
        $this->assertStringContainsString('<th class="col-number">Amount</th>', $html);
        $this->assertStringNotContainsString('Harga Barang', $html);
        $this->assertStringNotContainsString('>Potongan<', $html);
        $this->assertStringContainsString('{{formatCurrency doc.printed_subtotal_amount doc.currency_code}}', $html);
        $this->assertStringContainsString('{{formatCurrency doc.printed_discount_amount doc.currency_code}}', $html);
        $this->assertStringContainsString('{{formatCurrency doc.printed_tax_amount doc.currency_code}}', $html);
        $this->assertStringContainsString('>Withholding Tax (Info)</td><td class="summary-value">{{formatCurrency doc.withholding_amount doc.currency_code}}', $html);
        $this->assertSame(
            $builder->build($html, ''),
            json_decode((string) DB::table('print_templates')->where('id', $pristine)->value('template'), true),
        );

        // Templat yang sudah diubah pengguna tidak disentuh sama sekali.
        $this->assertSame(self::PURCHASE_ORDER, $after[$edited]);
        $this->assertSame(
            ['pages' => [], 'custom' => true],
            json_decode((string) DB::table('print_templates')->where('id', $edited)->value('template'), true),
        );
    }

    public function test_untouched_templates_say_item_code_instead_of_part_no(): void {
        $builder  = app(PrintTemplateProjectBuilder::class);
        $html     = '<table><thead><tr><th>Part No</th><th class="x">Part No</th></tr></thead></table>';
        $project  = $builder->build($html, '');
        $pristine = array_map(
            fn (string $model): string => $this->template(class_basename($model), $model, $html, $project),
            [
                SalesOrder::class, InternalOrder::class, DeliveryNote::class,
                PurchaseOrder::class, PurchaseReceipt::class, PurchaseInvoice::class, AssetService::class,
            ],
        );
        $untouched = [
            $this->template('disunting', SalesOrder::class, $html, ['pages' => [], 'custom' => true]),
            $this->template('penawaran-suku-cadang', Quotation::class, $html, $project),
        ];

        $migration = require database_path('migrations/2027_01_03_400002_rename_part_no_in_stored_print_templates.php');
        $migration->up();
        $migration->up();

        $expected = str_replace('Part No', 'Item Code', $html);
        foreach ($pristine as $id) {
            $row = DB::table('print_templates')->where('id', $id)->first();
            $this->assertSame($expected, $row->html);
            $this->assertSame($builder->build($expected, ''), json_decode((string) $row->template, true));
        }
        foreach ($untouched as $id) {
            $this->assertSame($html, DB::table('print_templates')->where('id', $id)->value('html'));
        }
    }

    public function test_purchase_order_printed_totals_match_stored_items_and_withholding_tax_lines(): void {
        $item = (new PurchaseOrderItem)->forceFill([
            'basic_amount'    => 1000000,
            'discount_amount' => 100000,
            'tax_amount'      => 99000,
        ]);
        $item->setRelation('taxLines', collect([
            (new PurchaseOrderItemTax)->forceFill(['withholding_amount' => 18000]),
        ]));
        $po = (new PurchaseOrder)->forceFill(['amount' => 999000])->setRelation('items', collect([$item]));

        $this->assertSame(1000000.0, $po->printed_subtotal_amount);
        $this->assertSame(100000.0, $po->printed_discount_amount);
        $this->assertSame(99000.0, $po->printed_tax_amount);
        $this->assertSame(18000.0, $po->withholding_amount);
        $this->assertEqualsWithDelta(
            $po->amount,
            $po->printed_subtotal_amount - $po->printed_discount_amount + $po->printed_tax_amount,
            0.001,
        );
        $this->assertNull((new PurchaseOrder)->printed_subtotal_amount);
        $this->assertNull((new PurchaseOrder)->withholding_amount);

        // Tanpa potongan: null, supaya barisnya tidak tercetak sebagai "Rp 0".
        $item->setRelation('taxLines', collect());
        $this->assertNull($po->withholding_amount);
        $this->assertNull((new SalesInvoice)->setRelation('items', collect([(object) ['withholding_amount' => 0]]))->withholding_amount);
    }

    /**
     * @param  array<string, mixed>  $project
     * @param  list<string>  $relations
     */
    private function template(string $name, string $model, string $html, array $project, array $relations = ['items', 'items.item']): string {
        $template = new PrintTemplate;
        $template->forceFill(['name' => $name, 'model' => $model, 'html' => $html, 'css' => '', 'template' => $project, 'used_relations' => $relations])->save();

        return (string) $template->id;
    }

    public function test_untouched_sales_order_and_quotation_templates_get_totals_that_add_up(): void {
        $builder = app(PrintTemplateProjectBuilder::class);
        $order   = '<table><tbody><tr class="so-summary">
        <td colspan="7" class="so-summary-label">Potongan</td>
        <td class="so-num">{{formatCurrency doc.discount_amount doc.currency_code}}</td>
      </tr></tbody></table>';
        $quote = '<table><tr>
        <td class="totals-label">{{#each doc.items}}{{#if @first}}{{#if this.tax.name}}{{this.tax.name}}{{else}}PPN{{/if}}{{/if}}{{/each}}</td>
        <td class="totals-value">{{formatNumber doc.tax_amount 2}}</td>
      </tr></table>';
        $orderId = $this->template('so-standar', SalesOrder::class, $order, $builder->build($order, ''));
        $quoteId = $this->template('penawaran-sp', Quotation::class, $quote, $builder->build($quote, ''));

        $migration = require database_path('migrations/2027_01_04_100002_fix_sales_order_and_quotation_stored_print_totals.php');
        $migration->up();
        $after = DB::table('print_templates')->pluck('html', 'id')->all();
        $migration->up();
        $this->assertSame($after, DB::table('print_templates')->pluck('html', 'id')->all());

        foreach (['printed_subtotal_amount', 'printed_discount_amount', 'printed_tax_amount', 'withholding_amount'] as $field) {
            $this->assertStringContainsString("{{formatCurrency doc.{$field} doc.currency_code}}", $after[$orderId]);
        }
        $this->assertStringContainsString('<td class="totals-label">Tax</td>', $after[$quoteId]);
        $this->assertStringContainsString('{{formatNumber doc.withholding_amount 2}}', $after[$quoteId]);
    }
}
