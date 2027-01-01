<?php

use App\Models\Purchase\PurchaseOrder;
use App\Services\Core\PrintTemplate\PrintTemplateProjectBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Templat cetak Purchase Order tersimpan (PUR-19): menyeragamkan label campuran ke bahasa Inggris serta menambahkan
 * baris ringkasan Subtotal, Discount (sebelum pajak), Tax, dan Withholding Tax (Info) bila ada. Hanya templat bawaan yang
 * belum disunting pengguna (proyek editornya persis hasil susunan dari html-nya) yang diperbarui.
 */
return new class extends Migration
{
    public function up(): void {
        $builder = app(PrintTemplateProjectBuilder::class);

        foreach (DB::table('print_templates')
            ->where('model', PurchaseOrder::class)
            ->whereNotNull('html')
            ->orderBy('id')
            ->get(['id', 'html', 'css', 'template', 'used_relations']) as $row) {
            // Belum disunting = proyek editornya masih persis hasil susunan dari html-nya.
            $pristine = $row->template !== null && json_decode($row->template, true) == $builder->build($row->html, (string) $row->css);
            if (! $pristine) {
                continue;
            }

            $html       = $this->replaceHeaders($row->html);
            $loadsItems = preg_grep('/^items(\.|$)/', (array) json_decode((string) $row->used_relations, true)) !== [];
            if ($loadsItems) {
                $html = $this->replaceSummary($html);
            }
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

    /** Tidak dikembalikan: templat lama memakai label campuran dan tanpa Subtotal/Tax. */
    public function down(): void {}

    private function replaceHeaders(string $html): string {
        return str_replace(
            [
                '<th class="col-number">Harga Barang</th>',
                '<th class="col-number">Pajak</th>',
                '<th class="col-number">Jumlah</th>',
            ],
            [
                '<th class="col-number">Unit Price</th>',
                '<th class="col-number">Tax</th>',
                '<th class="col-number">Amount</th>',
            ],
            $html,
        );
    }

    private function replaceSummary(string $html): string {
        if (str_contains($html, 'printed_tax_amount')) {
            return $html;
        }

        $row = '<tr class="summary-row"><td colspan="%s" class="summary-label">%s</td><td class="summary-value">{{formatCurrency doc.%s doc.currency_code}}</td></tr>';
        $old = '~<tr class="summary-row"><td colspan="(\d+)" class="summary-label">Potongan</td><td class="summary-value">'
            . preg_quote('{{formatCurrency doc.discount_amount doc.currency_code}}', '~')
            . '</td></tr>~';

        return (string) preg_replace_callback($old, static function (array $match) use ($row): string {
            $colspan = $match[1];

            return sprintf($row, $colspan, 'Subtotal', 'printed_subtotal_amount')
                . "\n      " . sprintf($row, $colspan, 'Discount', 'printed_discount_amount')
                . "\n      " . sprintf($row, $colspan, 'Tax', 'printed_tax_amount')
                . "\n      {{#if doc.withholding_amount}}" . sprintf($row, $colspan, 'Withholding Tax (Info)', 'withholding_amount') . '{{/if}}';
        }, $html);
    }
};
