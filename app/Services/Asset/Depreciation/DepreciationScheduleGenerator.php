<?php

namespace App\Services\Asset\Depreciation;

use App\Enums\FormStatus;
use App\Exceptions\Core\BusinessRuleException;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class DepreciationScheduleGenerator {
    use SplitsDepreciationPeriods;

    public function generate(Asset $asset): void {
        if ($asset->is_depreciable === false) {
            return;
        }
        if (empty($asset->total_number_of_depreciations)) {
            throw new BusinessRuleException(__('asset/asset.total_number_of_depreciations_required'));
        }
        if ((int) $asset->frequency_of_depreciation < 1) {
            throw new BusinessRuleException(__('asset/asset.frequency_of_depreciation_required'));
        }

        $strategy = DepreciationMethodFactory::make($asset->depreciation_method);
        // Baris bernilai 0 tidak dibuat (keputusan pemilik produk 1 Januari 2027): tidak ada jurnal yang bisa diposting.
        $rows = array_filter($strategy->calculate($asset), fn (array $row) => round((float) $row['depreciation_amount'], 2) > 0);

        AssetDepreciationSchedule::insert(array_values(array_map(fn (array $row) => $this->row($asset, $row['schedule_date'], $row['depreciation_amount'], $row['accumulated_depreciation_amount']), $rows)));
        if ($rows === []) {
            $asset->syncFullyDepreciated();
        }
    }

    /**
     * Hitung ulang jadwal yang belum diposting sesudah biaya, nilai, atau umur aset berubah (keputusan pemilik produk
     * 26 Desember 2026, no. 23 dan 29). Baris terposting tidak disentuh; baris lama diperbarui di tempat dan tidak pernah
     * di-soft delete, karena alur batal penjualan memulihkan semua baris terhapus: baris yang menjadi bernilai 0 dihapus
     * permanen (1 Januari 2027). Periode asli yang tidak punya baris dan tanggalnya sudah lewat dianggap selesai.
     * Pemanggil berada dalam transaksi dan memegang kunci aset.
     */
    public function recalculate(Asset $asset): void {
        // Aset yang belum disetujui belum punya jadwal: jadwalnya dibuat `generate()` saat disetujui.
        if (array_intersect([FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value, FormStatus::REJECTED->value], array_map(fn (FormStatus $status) => $status->value, $asset->status ?? [])) !== []) {
            return;
        }
        if (! $asset->calculate_depreciation || $asset->is_depreciable === false || \in_array(FormStatus::SCRAPPED, $asset->status ?? [], true) || $asset->isCanceled() || $asset->isFullySold()) {
            return;
        }

        $all      = $asset->depreciationSchedules()->orderBy('schedule_date')->orderBy('id')->lockForUpdate()->get();
        $unposted = $asset->depreciationSchedules()->orderBy('schedule_date')->orderBy('id')
            ->whereDoesntHave('glPostingStatus', fn ($query) => $query->where('status', FormStatus::POSTED->value))
            ->lockForUpdate()
            ->get();

        $frequency = max(1, (int) $asset->frequency_of_depreciation);
        // `increase_in_asset_life` dalam bulan (kumulatif di aset); sisa bulan yang tidak genap satu periode diabaikan.
        $life   = (int) $asset->total_number_of_depreciations + intdiv(max(0, (int) $asset->increase_in_asset_life), $frequency);
        $booked = max(0, (int) $asset->opening_number_of_booked_depreciations);
        // Periode yang sudah dibukukan di saldo awal tidak punya baris jadwal.
        $target = max(0, $life - $booked);
        // Jadwal asli yang lengkap dan sudah terposting semua tidak diubah.
        if ($unposted->isEmpty() && $all->count() >= (int) $asset->total_number_of_depreciations - $booked) {
            return;
        }
        $posted  = $all->count() - $unposted->count();
        $skipped = 0;

        $lastStored = $all->last() ? Carbon::parse($all->last()->schedule_date) : null;
        $lastDate   = $lastStored?->copy() ?? now();
        for ($i = $all->count(); $i < $target; $i++) {
            $lastDate = ($asset->depreciation_start_date ?? $asset->available_for_use_date) ? $this->periodDate($asset, $booked + $i + 1) : $lastDate->copy()->addMonthsNoOverflow($frequency);
            // Periode yang sudah ada barisnya, dan periode umur asli yang tidak dibuat (bernilai 0) dan sudah lewat, tidak dibuat.
            if (($lastStored && $lastDate->lte($lastStored))
                || ($i < (int) $asset->total_number_of_depreciations - $booked && $lastDate->lt(today()))) {
                $skipped++;

                continue;
            }
            // Manual: periode umur asli yang dibuat lagi memakai nominal per periode; periode tambahan tetap 0.
            $initial = $asset->depreciation_method === 'manual' && $i < (int) $asset->total_number_of_depreciations - $booked
                ? (float) $asset->manual_depreciation_amount
                : 0.0;
            $unposted->push(new AssetDepreciationSchedule(Arr::except($this->row($asset, $lastDate, $initial, 0.0), ['id'])));
        }
        $left = max(0, $target - $posted - $skipped);

        $manual = $asset->depreciation_method === 'manual';
        // Belum ada yang dibukukan: kalkulator metodenya sendiri, supaya prorata periode pertama tetap benar.
        $fresh = null;
        if (! $manual && $posted === 0 && $skipped === 0 && (float) $asset->opening_accumulated_depreciation <= 0) {
            $copy                                = clone $asset;
            $copy->total_number_of_depreciations = $life;
            $fresh                               = DepreciationMethodFactory::make($asset->depreciation_method)->calculate($copy);
        }

        $accumulated = $asset->accumulatedDepreciation();
        $book        = (float) $asset->total_asset_cost - $accumulated;
        $rest        = max(0.0, $book - (float) $asset->expected_value_after_useful_life);
        $perPeriod   = $left > 0 ? round($rest / $left, 2) : 0.0;

        foreach ($unposted->values() as $index => $schedule) {
            $amount = match (true) {
                // Nominal manual dibatasi sisa; baris tersimpan yang pernah terpotong kembali ke nominal per periode aset.
                $manual         => min(round($rest, 2), max((float) $schedule->depreciation_amount, $schedule->exists ? (float) $asset->manual_depreciation_amount : 0.0)),
                $fresh !== null => (float) ($fresh[$index]['depreciation_amount'] ?? 0),
                $index >= $left => 0.0,
                default         => min(round($rest, 2), match ($asset->depreciation_method) {
                    // Tarif dari umur total, bukan dari sisa periode, supaya tidak melonjak di akhir umur; baris terakhir
                    // menyapu sisa yang belum tersusutkan (keputusan 27 Desember 2026).
                    'double_declining_balance' => $index === $left - 1 ? round($rest, 2) : $this->bookValueShare($book, 2 / $life),
                    'written_down_value'       => $this->bookValueShare($book, $this->periodRate($asset)),
                    default                    => $index === $left - 1 ? round($rest, 2) : $perPeriod,
                }),
            };
            // Jalur kalkulator: sisa pembulatan (garis lurus) atau sisa saldo (saldo menurun ganda) masuk baris terakhir.
            if ($fresh !== null && $index === $left - 1 && ($asset->depreciation_method === 'double_declining_balance'
                || ($asset->depreciation_method === 'straight_line' && abs($rest - $amount) < 0.01 * $target))) {
                $amount = round($rest, 2);
            }
            $book -= $amount;
            $rest = max(0.0, $rest - $amount);
            $accumulated += $amount;

            if (round($amount, 2) > 0) {
                $schedule->fill([
                    'depreciation_amount'             => $amount,
                    'accumulated_depreciation_amount' => round($accumulated, 2),
                ])->save();
            } elseif ($schedule->exists) {
                $schedule->glPostingStatus()->delete();
                $schedule->forceDelete();
            }
        }

        $asset->syncFullyDepreciated();
    }

    /** @return array<string, mixed> */
    private function row(Asset $asset, CarbonInterface $date, float $amount, float $accumulated): array {
        return [
            'id'                              => (string) Str::ulid(),
            'asset_id'                        => $asset->id,
            'schedule_date'                   => $date->toDateString(),
            'depreciation_amount'             => $amount,
            'accumulated_depreciation_amount' => $accumulated,
            'is_example'                      => $asset->is_example ?? false,
            'created_at'                      => now(),
            'updated_at'                      => now(),
        ];
    }
}
