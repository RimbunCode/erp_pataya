<?php

use App\Models\Core\Branch;
use App\Models\Core\Log;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bawaan dashboard Core: kartu total cabang ikut menghitung alamat pelanggan/pemasok, dan daftar log terbaru ikut memuat
 * komentar. Hanya baris yang masih tanpa filter yang diubah. Database baru diisi DeskSeeder.
 */
return new class extends Migration
{
    public function up(): void {
        DB::table('number_cards')
            ->where('label', 'Total Branch')
            ->where('model_class', Branch::class)
            ->where(fn ($q) => $q->whereNull('filters')->orWhereIn('filters', ['', 'null', '[]']))
            ->update(['filters' => $this->tree('is_company', 1), 'updated_at' => now()]);

        foreach (DB::table('dashboard_widgets')->where('type', 'quick_list')->get(['id', 'config']) as $widget) {
            $config = json_decode((string) $widget->config, true);
            if (($config['label'] ?? null) !== 'Log Terbaru' || ($config['model_class'] ?? null) !== Log::class || ! empty($config['filters'])) {
                continue;
            }
            $config['filters'] = json_decode($this->tree('type', 'log'), true);
            DB::table('dashboard_widgets')->where('id', $widget->id)->update(['config' => json_encode($config), 'updated_at' => now()]);
        }
    }

    /** Tidak dikembalikan: isi lama keliru. */
    public function down(): void {}

    private function tree(string $column, mixed $value): string {
        return (string) json_encode(['root' => ['k' => 'and', 'c' => ['f0' => ['k' => $column, 'o' => '=', 'v' => $value]]]]);
    }
};
