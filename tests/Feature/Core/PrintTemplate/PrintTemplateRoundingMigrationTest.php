<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Models\Core\PrintTemplate;
use App\Models\CRM\Quotation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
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

    /**
     * @param  array<string, mixed>  $project
     * @param  list<string>  $relations
     */
    private function template(string $name, string $model, string $html, array $project, array $relations = ['items', 'items.item']): string {
        $template = new PrintTemplate;
        $template->forceFill(['name' => $name, 'model' => $model, 'html' => $html, 'css' => '', 'template' => $project, 'used_relations' => $relations])->save();

        return (string) $template->id;
    }
}
