<?php

use App\Models\Asset\AssetService;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Services\Core\PrintTemplate\PrintTemplateProjectBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Judul kolom "Part No" pada templat cetak tersimpan menjadi "Item Code" (`docs/istilah.md`, disetujui pemilik produk
 * 1 Januari 2027), kecuali Quotation yang dibaca pelanggan suku cadang. Hanya templat bawaan yang belum disunting
 * pengguna (proyek editornya persis hasil susunan dari html-nya) yang diperbarui.
 */
return new class extends Migration
{
    public function up(): void {
        $builder = app(PrintTemplateProjectBuilder::class);

        foreach (DB::table('print_templates')
            ->whereIn('model', [
                SalesOrder::class, InternalOrder::class, DeliveryNote::class,
                PurchaseOrder::class, PurchaseReceipt::class, PurchaseInvoice::class, AssetService::class,
            ])
            ->where('html', 'like', '%Part No</th>%')
            ->orderBy('id')
            ->get(['id', 'html', 'css', 'template']) as $row) {
            if ($row->template === null || json_decode($row->template, true) != $builder->build($row->html, (string) $row->css)) {
                continue;
            }

            $html = (string) preg_replace('~(<th\b[^>]*>)Part No</th>~', '$1Item Code</th>', $row->html);

            DB::table('print_templates')->where('id', $row->id)->update([
                'html'       => $html,
                'template'   => json_encode($builder->build($html, (string) $row->css)),
                'updated_at' => now(),
            ]);
        }
    }

    /** Tidak dikembalikan: hanya label. */
    public function down(): void {}
};
