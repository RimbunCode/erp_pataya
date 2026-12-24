<?php

namespace Database\Seeders;

use App\Models\Finances\FinanceSetting;
use App\Models\Finances\Tax;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Pajak Indonesia yang umum dipakai di samping PPN standar (`TaxSeeder`), sesuai aturan yang berlaku 24 Desember 2026:
 * PMK 131/2024 dan PMK 11/2025 (PPN 12% penuh hanya barang mewah), PPh 23 (2% jasa dan sewa selain tanah/bangunan, 15%
 * dividen, bunga, royalti, hadiah), PP 34/2017 (sewa tanah/bangunan 10% final).
 *
 * Tiap kelompok hanya dibuat bila belum ada pajak sejenis (termasuk yang terhapus lunak), sehingga pajak yang diganti nama
 * atau dihapus pengguna tidak dibuat ulang.
 */
class StandardTaxSeeder extends Seeder {
    public const NO_TAX = 'Tanpa PPN';

    public function run(): void {
        // Faktor DPP selain 11/12 ditolak selama perhitungan Tax Engine dimatikan.
        if (! app(SettingsService::class)->get(FinanceSetting::class)->tax_engine_calc_enabled) {
            $this->command?->warn('Pajak standar dilewati: perhitungan Tax Engine sedang dimatikan.');

            return;
        }

        $additive    = Tax::BEHAVIOR_ADDITIVE;
        $withholding = Tax::BEHAVIOR_WITHHOLDING;

        $this->createWhenMissing(Tax::CATEGORY_PPN_LUXURY, $additive, ['PPN 12% (Barang Mewah)' => 12], from: '2025-01-01');
        $this->createWhenMissing(Tax::CATEGORY_PPN_STANDARD, $additive, ['PPN 0% (Ekspor)' => 0], onlyZeroRate: true);
        // Setiap baris faktur wajib punya pajak, jadi barang yang tidak kena PPN memakai pajak 0% ini.
        $this->createWhenMissing(Tax::CATEGORY_OTHER, $additive, [self::NO_TAX => 0]);
        $this->createWhenMissing(Tax::CATEGORY_PPH_23, $withholding, [
            'PPh 23 2% (Jasa dan Sewa)'                => 2,
            'PPh 23 15% (Dividen, Bunga, dan Royalti)' => 15,
        ]);
        $this->createWhenMissing(Tax::CATEGORY_PPH_4_2, $withholding, ['PPh 4(2) 10% (Sewa Tanah dan Bangunan)' => 10]);
    }

    /** @param  array<string, int>  $taxes  nama => tarif */
    private function createWhenMissing(string $category, string $behavior, array $taxes, bool $onlyZeroRate = false, string $from = '1970-01-01'): void {
        $exists = Tax::query()->withTrashed()
            ->where('category', $category)
            ->when($onlyZeroRate, fn ($query) => $query->where('rate', 0))
            ->exists();
        if ($exists) {
            return;
        }

        $versions = app(TaxRuleVersionService::class);
        DB::transaction(function () use ($category, $behavior, $taxes, $versions, $from): void {
            foreach ($taxes as $name => $rate) {
                $tax = Tax::query()->create(['name' => $name, 'rate' => $rate, 'category' => $category, 'behavior' => $behavior]);
                $versions->activate($versions->createDraft($tax, ['effective_from' => $from, 'rate' => $rate]));
            }
        });
    }
}
