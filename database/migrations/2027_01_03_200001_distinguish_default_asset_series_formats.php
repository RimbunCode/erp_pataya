<?php

use App\Models\Asset\Asset;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\FormatingSeries;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Tiga seri aset dulu berformat bawaan sama (`@[iiii]`), jadi nomornya tidak bisa dibedakan (GAPA-110). Format yang
     * sudah diganti pengguna tidak disentuh, dan nomor dokumen lama tetap.
     */
    private const FORMATS = [
        Asset::class                => 'AST-@[iiii]/@[yy]',
        AssetMovement::class        => 'AMV-@[iiii]/@[yy]',
        AssetValueAdjustment::class => 'AVA-@[iiii]/@[yy]',
    ];

    public function up(): void {
        foreach (self::FORMATS as $model => $format) {
            $series = FormatingSeries::withoutGlobalScopes()->where('model', $model)->where('format', '@[iiii]')->first();
            if ($series === null) {
                continue;
            }
            $key = FormatingSeries::generateKeyLogsForInit($model, $format);
            $series->forceFill(['format' => $format, 'logs' => (array) $series->logs + [$key => []]])->saveQuietly();
        }
    }

    public function down(): void {
        // Format lama sengaja tidak dikembalikan: nomor yang sama untuk tiga jenis dokumen.
    }
};
