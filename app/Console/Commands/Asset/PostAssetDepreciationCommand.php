<?php

namespace App\Console\Commands\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\AssetDepreciationDue;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Core\GlPostingStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PostAssetDepreciationCommand extends Command {
    protected $signature   = 'assets:post-depreciation';
    protected $description = 'Posting baris AssetDepreciationSchedule yang jatuh tempo dan belum diproses ke GeneralLedger via queued Job';

    /** Jumlah aset yang dimuat per putaran; jadwal tiap aset selalu diproses berurutan menurut `schedule_date`. */
    public static int $assetChunkSize = 100;

    /**
     * @return Builder<AssetDepreciationSchedule>
     */
    private function dueSchedules(): Builder {
        return AssetDepreciationSchedule::where('schedule_date', '<=', now())
            ->whereDoesntHave('glPostingStatus')
            ->whereHas('asset', fn ($q) => $q->whereColumn('sold_quantity', '<', 'asset_quantity'));
    }

    public function handle(): int {
        $count    = 0;
        $failed   = 0;
        $skipped  = 0;
        $caughtUp = 0;
        /** @var array<string, true> aset yang salah satu jadwalnya gagal pada run ini; sisa jadwalnya dilewati */
        $failedAssets = [];
        $periods      = app(FiscalPeriodService::class);

        // Per aset (bukan `chunkById` pada urutan `asset_id, schedule_date`, yang dapat melewatkan baris antar-chunk dan
        // memutus urutan): jadwal lebih lama diproses lebih dulu untuk setiap aset (review 12 Desember 2026).
        $assetIds = $this->dueSchedules()->distinct()->orderBy('asset_id')->pluck('asset_id');

        foreach ($assetIds->chunk(max(1, self::$assetChunkSize)) as $ids) {
            $schedules = $this->dueSchedules()
                ->whereIn('asset_id', $ids->all())
                ->with('asset.assetCategory.accounts')
                ->orderBy('asset_id')->orderBy('schedule_date')->orderBy('id')
                ->get();

            foreach ($schedules as $schedule) {
                // Aset yang jurnal pelepasan seluruh qty-nya sudah terposting (tanpa DN) juga tidak disusutkan lagi.
                if ($schedule->asset->isFullySold()) {
                    continue;
                }

                // Urutan per aset dijaga (Requirement 9.5): bila satu jadwal aset ini gagal, jadwal sesudahnya TIDAK
                // dijurnal lebih dulu (akan melompati yang gagal dan membalik urutan); ia menunggu retry/run berikutnya.
                if (isset($failedAssets[$schedule->asset_id])) {
                    continue;
                }

                // Task 11.2 (12 Desember 2026): jurnal penyusutan bertanggal `schedule_date` (bukan saat perintah
                // dijalankan), jadi masuk ke periode jadwalnya. Jadwal pada periode tertutup (atau tak terdefinisi) dikejar
                // (catch-up, keputusan pemilik produk 12 Desember 2026): dibukukan pada awal periode terbuka pertama
                // sesudahnya dengan penanda pada keterangan jurnal; `schedule_date` tetap asli. Tanpa periode terbuka,
                // dilewati dengan peringatan dan tanpa baris antrean. Perintah berjalan tanpa pengguna, jadi periode soft
                // close pun dianggap tertutup.
                try {
                    [$bookingDate, $isCaughtUp, $reason] = $periods->bookingDateWithCatchUp($schedule->schedule_date, null);
                } catch (ValidationException $e) {
                    $this->warn("Jadwal {$schedule->id} (" . $schedule->schedule_date->toDateString() . ') dilewati: ' . implode(' ', $e->errors()['date'] ?? [$e->getMessage()]));
                    $skipped++;

                    continue;
                }

                try {
                    DB::transaction(function () use ($schedule, $bookingDate, $isCaughtUp, $reason) {
                        GlPostingStatus::create([
                            'referenceable_type' => AssetDepreciationSchedule::class,
                            'referenceable_id'   => $schedule->id,
                            'status'             => 'pending',
                        ]);
                        event(new AssetDepreciationDue($schedule, $bookingDate, null, $isCaughtUp ? AssetDepreciationDue::catchUpNote($schedule, (string) $reason) : null));
                    });
                } catch (Throwable $e) {
                    // Eksekusi inline (D-1 opsi C): kegagalan satu baris menggulung transaksinya, lalu dicatat sebagai
                    // `failed` (sama dengan `failed()` listener berantrean) agar baris lain tetap diproses.
                    report($e);
                    // Run lain (mis. manual bersamaan dengan jadwal) bisa sudah menulis baris jadwal ini: tidak ditimpa.
                    $status = GlPostingStatus::firstOrCreate(
                        ['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $schedule->id],
                        ['status' => FormStatus::FAILED->value, 'retry_count' => 1, 'last_error' => GlPostingStatus::safeError($e)],
                    );
                    $failed += $status->wasRecentlyCreated ? 1 : 0;
                    $failedAssets[$schedule->asset_id] = true;

                    continue;
                }
                $count++;
                if ($isCaughtUp) {
                    $caughtUp++;
                }
            }
        }

        $this->info("assets:post-depreciation: {$count} baris jadwal diproses"
            . ($caughtUp > 0 ? " ({$caughtUp} dikejar ke periode terbuka)" : '')
            . ($failed > 0 ? ", {$failed} gagal (lihat Status Posting GL)" : '')
            . ($skipped > 0 ? ", {$skipped} dilewati (tanpa periode terbuka)" : '') . '.');

        return self::SUCCESS;
    }
}
