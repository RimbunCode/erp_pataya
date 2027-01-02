<?php

use App\Models\CRM\Quotation;
use App\Models\Sales\SalesOrder;
use App\Services\Core\PrintTemplate\PrintTemplateProjectBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Templat cetak tersimpan (2 Januari 2027, perbaikan temuan review). Sales Order: ringkasan memuat Subtotal, Potongan
 * sebelum pajak, Pajak, dan Pajak Dipotong supaya barisnya menjumlah ke Grand Total. Quotation: label pajak tidak lagi
 * diambil dari pajak pertama baris, dan pajak potong tampil terpisah. Hanya templat yang belum disunting pengguna
 * (proyek editornya persis hasil susunan dari html-nya) yang diperbarui. Database baru diisi seeder.
 */
return new class extends Migration
{
    public function up(): void {
        $builder = app(PrintTemplateProjectBuilder::class);

        foreach (DB::table('print_templates')
            ->whereIn('model', [SalesOrder::class, Quotation::class])
            ->whereNotNull('html')
            ->orderBy('id')
            ->get(['id', 'model', 'html', 'css', 'template', 'used_relations']) as $row) {
            $pristine = $row->template !== null && json_decode($row->template, true) == $builder->build($row->html, (string) $row->css);
            // Angka ringkasan kosong bila `items` tidak dimuat: templat begitu tetap memakai angka header.
            $loadsItems = preg_grep('/^items(\.|$)/', (array) json_decode((string) $row->used_relations, true)) !== [];
            if (! $pristine || ! $loadsItems) {
                continue;
            }

            $html = $row->model === SalesOrder::class ? $this->salesOrder($row->html) : $this->quotation($row->html);
            if ($html === $row->html) {
                continue;
            }

            DB::table('print_templates')->where('id', $row->id)->update([
                'html'       => $html,
                'template'   => json_encode($builder->build($html, (string) $row->css)),
                'updated_at' => now(),
            ]);
        }
    }

    /** Tidak dikembalikan: ringkasan lama tidak menjumlah ke Grand Total. */
    public function down(): void {}

    private function salesOrder(string $html): string {
        if (str_contains($html, 'printed_tax_amount')) {
            return $html;
        }

        // Dua bentuk bawaan: ringkasan `so-summary` dan bentuk lama `summary-row`.
        $old = '~<tr class="(so-summary|summary-row)">\s*<td colspan="(\d+)" class="(so-summary-label|summary-label)">Potongan</td>'
            . '\s*<td class="(so-num|summary-value)">\{\{formatCurrency doc\.discount_amount doc\.(currency_code|currency\.code)\}\}</td>\s*</tr>~';

        return (string) preg_replace_callback($old, static function (array $match): string {
            [, $rowClass, $colspan, $labelClass, $valueClass, $currency] = $match;
            $row                                                         = static fn (string $label, string $field): string => <<<HTML
<tr class="{$rowClass}">
        <td colspan="{$colspan}" class="{$labelClass}">{$label}</td>
        <td class="{$valueClass}">{{formatCurrency doc.{$field} doc.{$currency}}}</td>
      </tr>
HTML;

            return implode("\n      ", [
                $row('Subtotal', 'printed_subtotal_amount'),
                $row('Potongan', 'printed_discount_amount'),
                $row('Pajak', 'printed_tax_amount'),
                '{{#if doc.withholding_amount}}',
                $row('Pajak Dipotong (Info)', 'withholding_amount'),
                '{{/if}}',
            ]);
        }, $html);
    }

    private function quotation(string $html): string {
        $old = '~<td class="totals-label">\{\{#each doc\.items\}\}\{\{#if @first\}\}\{\{#if this\.tax\.name\}\}\{\{this\.tax\.name\}\}\{\{else\}\}PPN\{\{/if\}\}\{\{/if\}\}\{\{/each\}\}</td>'
            . '(\s*<td class="totals-value">\{\{formatNumber doc\.tax_amount 2\}\}</td>\s*</tr>)~';

        return (string) preg_replace_callback($old, static fn (array $match): string => '<td class="totals-label">Tax</td>' . $match[1] . <<<'HTML'

      {{#if doc.withholding_amount}}
      <tr>
        <td class="totals-label">Withholding Tax (Info)</td>
        <td class="totals-value">{{formatNumber doc.withholding_amount 2}}</td>
      </tr>
      {{/if}}
HTML, $html);
    }
};
