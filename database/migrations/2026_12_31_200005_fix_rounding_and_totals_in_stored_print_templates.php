<?php

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Sales\Quotation;
use App\Services\Core\PrintTemplate\PrintTemplateProjectBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Templat cetak tersimpan: qty tidak lagi dibulatkan ke bilangan bulat, harga Quotation memakai 2 desimal, dan invoice
 * memuat Subtotal serta PPN, Potongan memakai potongan
 * sebelum pajak, (spec invoice-dpp-adjustment 3.1). Hanya potongan bawaan yang persis yang diganti. Baris
 * total hanya ditambahkan ke templat yang belum disunting (html dan proyek editor disusun ulang bersama); templat yang
 * sudah disunting hanya diganti potongan angkanya, supaya editor tidak menimpa html dengan proyek lama.
 * Database baru diisi seeder.
 */
return new class extends Migration
{
    public function up(): void {
        $builder = app(PrintTemplateProjectBuilder::class);

        foreach (DB::table('print_templates')->whereNotNull('html')->orderBy('id')->get(['id', 'model', 'html', 'css', 'template', 'used_relations']) as $row) {
            // Belum disunting = proyek editornya masih persis hasil susunan dari html-nya.
            $pristine = $row->template !== null && json_decode($row->template, true) == $builder->build($row->html, (string) $row->css);
            $html     = $this->replaceSnippets($row->model, $row->html);
            if ($pristine) {
                $html = $this->addTotals($row->model, $html);
            }
            // `printed_discount_amount` kosong bila `items` tidak dimuat: templat begitu tetap memakai angka header.
            $loadsItems = preg_grep('/^items(\.|$)/', (array) json_decode((string) $row->used_relations, true)) !== [];
            if ($loadsItems) {
                $html = $this->swapDiscount($row->model, $html);
            }
            if ($html === $row->html) {
                continue;
            }

            DB::table('print_templates')->where('id', $row->id)->update([
                'html' => $html,
                // Proyek editor ikut diganti, supaya editor tidak menimpa html dengan isi lama.
                'template' => match (true) {
                    $pristine               => json_encode($builder->build($html, (string) $row->css)),
                    $row->template === null => null,
                    default                 => $loadsItems
                        ? $this->swapDiscount($row->model, $this->replaceSnippets($row->model, $row->template))
                        : $this->replaceSnippets($row->model, $row->template),
                },
                'updated_at' => now(),
            ]);
        }
    }

    /** Tidak dikembalikan: potongan lama mencetak angka yang salah. */
    public function down(): void {}

    private function replaceSnippets(?string $model, string $source): string {
        $source = str_replace('{{formatNumber this.quantity 0}}', '{{this.quantity}}', $source);
        if ($model !== Quotation::class) {
            return $source;
        }
        foreach (['this.price', 'this.basic_amount', 'doc.basic_amount', 'doc.tax_amount', 'doc.amount'] as $field) {
            $source = str_replace("{{formatNumber {$field} 0}}", "{{formatNumber {$field} 2}}", $source);
        }

        return $source;
    }

    /** Sesudah `addTotals`, yang mencari ekspresi lama. Hanya invoice: templat pesanan memakai `doc.discount_amount` juga. */
    private function swapDiscount(?string $model, string $source): string {
        if (! in_array($model, [SalesInvoice::class, PurchaseInvoice::class], true)) {
            return $source;
        }

        return str_replace(
            ['{{doc.discount_amount}}', '{{formatCurrency doc.discount_amount doc.currency.code}}'],
            ['{{doc.printed_discount_amount}}', '{{formatCurrency doc.printed_discount_amount doc.currency.code}}'],
            $source,
        );
    }

    private function addTotals(?string $model, string $html): string {
        if (! in_array($model, [SalesInvoice::class, PurchaseInvoice::class], true) || str_contains($html, 'printed_tax_amount')) {
            return $html;
        }

        $sales = $model === SalesInvoice::class;
        $money = fn (string $field): string => $sales ? "{{doc.{$field}}}" : "{{formatCurrency doc.{$field} doc.currency.code}}";
        $row   = '<tr class="summary-row"><td colspan="%s" class="summary-label">%s</td><td class="summary-value">%s</td></tr>';
        $old   = '~<tr class="summary-row"><td colspan="(\d+)" class="summary-label">Potongan</td><td class="summary-value">'
            . preg_quote($money('discount_amount'), '~') . '</td></tr>'
            // Baris DPP bawaan Sales Invoice, bila ada.
            . '(\s*\{\{#if doc\.printed_dpp_amount\}\}<tr [^\n]*?</tr>\{\{/if\}\})?~';

        return (string) preg_replace_callback($old, function (array $match) use ($money, $row): string {
            [$line, $colspan] = $match;
            $dpp              = isset($match[2]) ? ''
                : "\n      {{#if doc.printed_dpp_amount}}" . sprintf($row, $colspan, 'DPP', $money('printed_dpp_amount')) . '{{/if}}';

            return sprintf($row, $colspan, 'Subtotal', $money('printed_subtotal_amount'))
                . "\n      {$line}{$dpp}\n      " . sprintf($row, $colspan, 'PPN', $money('printed_tax_amount'));
        }, $html);
    }
};
