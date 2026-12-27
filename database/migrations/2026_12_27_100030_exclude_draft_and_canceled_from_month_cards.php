<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kartu "... Bulan Ini" bawaan yang sudah tersimpan ikut mengecualikan dokumen draf dan batal (keputusan pemilik produk
 * 26 Desember 2026, butir 5). Kartu yang filter atau modelnya sudah diubah tidak disentuh. Database baru diisi DeskSeeder.
 */
return new class extends Migration
{
    /** @var array<string, array{0: class-string, 1: string}> label => [model, kolom tanggal] */
    private const array CARDS = [
        'Total SO Bulan Ini'         => [\App\Models\Sales\SalesOrder::class, 'date'],
        'Total PO Bulan Ini'         => [\App\Models\Purchase\PurchaseOrder::class, 'date'],
        'Value Adjustment Bulan Ini' => [\App\Models\Asset\AssetValueAdjustment::class, 'date'],
        'Work Order Bulan Ini'       => [\App\Models\Asset\AssetService::class, 'failure_date'],
        'Sales Invoice Bulan Ini'    => [\App\Models\Finances\SalesInvoice::class, 'date'],
        'Purchase Invoice Bulan Ini' => [\App\Models\Finances\PurchaseInvoice::class, 'date'],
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

            $filters['root']['c']['f1'] = ['k' => 'status', 'o' => '!has', 'v' => ['draft', 'canceled']];
            DB::table('number_cards')->where('id', $card->id)->update(['filters' => json_encode($filters), 'updated_at' => now()]);
        }
    }

    /** Tidak dikembalikan: kartu yang diubah admin sesudahnya tidak bisa dibedakan. */
    public function down(): void {}
};
