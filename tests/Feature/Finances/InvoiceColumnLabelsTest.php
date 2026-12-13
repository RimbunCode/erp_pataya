<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * Dialog Pilih Kolom menerjemahkan `titleTrans` tiap kolom; kunci yang tidak ada tampil sebagai kunci mentah.
 */
class InvoiceColumnLabelsTest extends TestCase {
    use RefreshDatabase;

    /**
     * @return array<string, array{class-string}>
     */
    public static function invoiceModels(): array {
        return [
            'sales invoice'    => [SalesInvoice::class],
            'purchase invoice' => [PurchaseInvoice::class],
        ];
    }

    /**
     * @dataProvider invoiceModels
     */
    public function test_every_selectable_datatable_column_has_a_label_in_both_locales(string $model): void {
        $missing = [];

        foreach ($model::getColumns(1) as $column) {
            // Sama dengan penyaring ColumnsFilter.jsx: kolom ini tidak muncul di dialog Pilih Kolom.
            if (\in_array($column['type'] ?? null, ['relations', 'mixed', 'json'], true) || ! empty($column['hidden']) || ! empty($column['ignore']) || ($column['name'] ?? null) === ($column['primaryKey'] ?? null)) {
                continue;
            }
            $titleTrans = $column['titleTrans'] ?? null;
            if ($titleTrans === null) {
                continue;
            }
            // Sama dengan META_APPEND_COLUMN_NAMES di resources/js/lib/utils.js (metadata framework, bukan kolom data).
            if (in_array($column['name'], ['route', 'canDelete', 'canCancel', 'canUpdate', 'keyModel', 'appendStatus', 'thisModel', 'templateLink', 'disabledOn'], true)) {
                continue;
            }
            // `finances.salesInvoice.columns.x` => berkas lang/{locale}/finances/salesInvoice.php, kunci `columns.x`.
            [$folder, $file, $rest] = explode('.', $titleTrans, 3);
            foreach (['id', 'en'] as $locale) {
                if (! Lang::has("{$folder}/{$file}.{$rest}", $locale, false)) {
                    $missing[] = "{$locale}:{$titleTrans}";
                }
            }
        }

        $this->assertSame([], $missing);
    }
}
