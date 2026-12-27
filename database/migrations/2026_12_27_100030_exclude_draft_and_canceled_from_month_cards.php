<?php

use App\Models\Asset\AssetService;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kartu "... Bulan Ini" bawaan yang sudah tersimpan ikut mengecualikan dokumen draf, menunggu persetujuan, ditolak, dan
 * batal, sama dengan laporan (keputusan pemilik produk 26 Desember 2026, butir 5, diperluas 27 Desember 2026). Kartu yang filter atau modelnya sudah diubah tidak disentuh. Database baru diisi DeskSeeder.
 */
return new class extends Migration
{
    /** @var array<string, array{0: class-string, 1: string}> label => [model, kolom tanggal] */
    private const array CARDS = [
        'Total SO Bulan Ini'         => [SalesOrder::class, 'date'],
        'Total PO Bulan Ini'         => [PurchaseOrder::class, 'date'],
        'Value Adjustment Bulan Ini' => [AssetValueAdjustment::class, 'date'],
        'Work Order Bulan Ini'       => [AssetService::class, 'failure_date'],
        'Sales Invoice Bulan Ini'    => [SalesInvoice::class, 'date'],
        'Purchase Invoice Bulan Ini' => [PurchaseInvoice::class, 'date'],
    ];

    public function up(): void {
        foreach (DB::table('number_cards')->whereIn('label', array_keys(self::CARDS))->get(['id', 'label', 'model_class', 'filters']) as $card) {
            [$model, $field] = self::CARDS[$card->label];
            $filters         = json_decode((string) $card->filters, true);
            $conditions      = $filters['root']['c'] ?? [];
            $month           = $conditions['f0'] ?? [];
            if ($card->model_class !== $model || count($conditions) !== 1 || ($month['k'] ?? null) !== $field || ($month['v']['relative'] ?? null) !== 'this_month') {
                continue;
            }

            $filters['root']['c']['f1'] = ['k' => 'status', 'o' => '!has', 'v' => ['draft', 'need_approval', 'rejected', 'canceled']];
            DB::table('number_cards')->where('id', $card->id)->update(['filters' => json_encode($filters), 'updated_at' => now()]);
        }
    }

    /** Tidak dikembalikan: kartu yang diubah admin sesudahnya tidak bisa dibedakan. */
    public function down(): void {}
};
