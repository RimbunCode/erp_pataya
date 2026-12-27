<?php

namespace App\Console\Commands\Asset;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Models\Asset\AssetService;
use App\Services\Asset\AssetServiceService;
use Illuminate\Console\Command;
use Throwable;

class ActivateDueMaintenanceCommand extends Command {
    protected $signature   = 'assets:activate-maintenance';
    protected $description = 'Ajukan AssetService perawatan berstatus draft yang tugasnya sudah jatuh tempo';

    public function handle(AssetServiceService $service): int {
        $today = now(config('app.schedule_timezone'))->toDateString();
        $due   = AssetService::withoutGlobalScope('branch')
            ->where('type', AssetServiceType::MAINTENANCE_TASK)
            ->whereJsonContains('status', FormStatus::DRAFT->value)
            // Draft buatan pengguna diajukan pengguna sendiri; perintah ini hanya untuk siklus buatan jadwal.
            ->where('generated_by_schedule', true)
            ->whereHas('assetMaintenanceTask', fn ($task) => $task->whereDate('next_due_date', '<=', $today))
            ->get();

        $count = 0;
        foreach ($due as $assetService) {
            try {
                $service->submit($assetService);
                $count++;
            } catch (Throwable $e) {
                // Mis. aset sudah dijual atau dibuang: dilaporkan, baris lain tetap diproses, dicoba lagi besok.
                report($e);
                $this->warn("Servis {$assetService->id} dilewati: {$e->getMessage()}");
            }
        }

        $this->info("assets:activate-maintenance: {$count} servis diajukan.");

        return self::SUCCESS;
    }
}
