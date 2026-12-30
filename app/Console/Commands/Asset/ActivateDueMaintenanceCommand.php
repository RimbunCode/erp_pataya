<?php

namespace App\Console\Commands\Asset;

use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Services\Asset\AssetServiceService;
use Illuminate\Console\Command;
use Throwable;

class ActivateDueMaintenanceCommand extends Command {
    protected $signature   = 'assets:activate-maintenance';
    protected $description = 'Buat dan ajukan AssetService perawatan untuk tugas yang sudah jatuh tempo';

    public function handle(AssetServiceService $service): int {
        $today = now(config('app.schedule_timezone'))->toDateString();
        $due   = AssetMaintenanceTask::whereHas('assetMaintenance')->whereDate('next_due_date', '<=', $today)->get();

        $count = 0;
        foreach ($due as $task) {
            try {
                $count += $service->generateDueTask($task, $today) ? 1 : 0;
            } catch (Throwable $e) {
                // Dilaporkan, tugas lain tetap diproses, dicoba lagi besok.
                report($e);
                $this->warn("Tugas perawatan {$task->id} dilewati: {$e->getMessage()}");
            }
        }

        $this->info("assets:activate-maintenance: {$count} servis diajukan.");

        return self::SUCCESS;
    }
}
