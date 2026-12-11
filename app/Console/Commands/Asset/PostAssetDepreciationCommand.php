<?php

namespace App\Console\Commands\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\AssetDepreciationDue;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Core\GlPostingStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PostAssetDepreciationCommand extends Command {
    protected $signature   = 'assets:post-depreciation';
    protected $description = 'Posting baris AssetDepreciationSchedule yang jatuh tempo dan belum diproses ke GeneralLedger via queued Job';

    public function handle(): int {
        $count   = 0;
        $failed  = 0;
        $skipped = 0;
        $periods = app(FiscalPeriodService::class);

        AssetDepreciationSchedule::where('schedule_date', '<=', now())
            ->whereDoesntHave('glPostingStatus')
            ->whereHas('asset', fn ($q) => $q->whereColumn('sold_quantity', '<', 'asset_quantity'))
            ->with('asset.assetCategory.accounts')
            ->orderBy('asset_id')->orderBy('schedule_date')
            ->chunkById(100, function ($schedules) use (&$count, &$failed, &$skipped, $periods) {
                foreach ($schedules as $schedule) {
                    // Aset yang jurnal pelepasan seluruh qty-nya sudah terposting (tanpa DN) juga tidak disusutkan lagi.
                    if ($schedule->asset->isFullySold()) {
                        continue;
                    }

                    // Task 11.2 (12 Desember 2026): jurnal penyusutan bertanggal `schedule_date` (bukan saat perintah
                    // dijalankan), jadi masuk ke periode jadwalnya. Jadwal pada periode tertutup (atau tak terdefinisi) dilewati
                    // dengan pesan, tanpa baris antrean: ia diproses lagi pada jalan berikutnya setelah periodenya dibuka
                    // kembali, dan `DepreciationPostedCheck` menahan penutupan periode yang masih memuat jadwal belum diproses.
                    // Perintah berjalan tanpa pengguna, jadi periode soft close pun menolak.
                    $bookingDate = $periods->bookingDate($schedule->schedule_date);

                    try {
                        $periods->assertDocumentDateCanBePosted($bookingDate, null);
                    } catch (ValidationException $e) {
                        $this->warn("Jadwal {$schedule->id} (" . $schedule->schedule_date->toDateString() . ') dilewati: ' . implode(' ', $e->errors()['date'] ?? [$e->getMessage()]));
                        $skipped++;

                        continue;
                    }

                    try {
                        DB::transaction(function () use ($schedule, $bookingDate) {
                            GlPostingStatus::create([
                                'referenceable_type' => AssetDepreciationSchedule::class,
                                'referenceable_id'   => $schedule->id,
                                'status'             => 'pending',
                            ]);
                            event(new AssetDepreciationDue($schedule, $bookingDate));
                        });
                    } catch (Throwable $e) {
                        // Eksekusi inline (D-1 opsi C): kegagalan satu baris menggulung transaksinya, lalu dicatat sebagai
                        // `failed` (sama dengan `failed()` listener berantrean) agar baris lain tetap diproses.
                        report($e);
                        GlPostingStatus::create([
                            'referenceable_type' => AssetDepreciationSchedule::class,
                            'referenceable_id'   => $schedule->id,
                            'status'             => FormStatus::FAILED->value,
                            'retry_count'        => 1,
                            'last_error'         => $e->getMessage(),
                        ]);
                        $failed++;

                        continue;
                    }
                    $count++;
                }
            });

        $this->info("assets:post-depreciation: {$count} baris jadwal diproses" . ($failed > 0 ? ", {$failed} gagal (lihat Status Posting GL)" : '') . ($skipped > 0 ? ", {$skipped} dilewati (periode tertutup)" : '') . '.');

        return self::SUCCESS;
    }
}
