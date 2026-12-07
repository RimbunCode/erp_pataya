<?php

namespace App\Console\Commands\Finances;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\PeriodCloseRun;
use App\Services\Finances\Closing\PeriodCloseService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Menjalankan pemeriksaan pra-penutupan sebuah periode dan menyimpan putarannya (Finance Fase 6, Task 4.6,
 * Requirement 8.3). `{period}` = id periode atau namanya (mis. 2026-03). Hanya membaca selain menyimpan putaran
 * dan itemnya. Keluar non-nol bila ada pemeriksaan blocking yang gagal; `--json` mencetak hasil terstruktur
 * (id putaran, status, dan tiap item dengan hitungan dan id contoh, tanpa kode atau jumlah).
 */
class RunPeriodCloseChecksCommand extends Command {
    protected $signature   = 'finance:run-close-checks {period : Id atau nama periode fiskal} {--json : Cetak hasil sebagai JSON}';
    protected $description = 'Menjalankan pemeriksaan pra-penutupan sebuah periode fiskal dan menyimpan hasilnya';

    public function handle(PeriodCloseService $service): int {
        $name    = (string) $this->argument('period');
        $matches = FiscalPeriod::query()->whereKey($name)->orWhere('name', $name)->get();

        if ($matches->isEmpty()) {
            $this->error(__('finances/periodClose.command.period_not_found', ['period' => $name]));

            return self::FAILURE;
        }
        if ($matches->count() > 1) {
            $this->error(__('finances/periodClose.command.period_ambiguous', ['period' => $name]));

            return self::FAILURE;
        }

        /** @var FiscalPeriod $period */
        $period = $matches->first();
        if (! $this->option('json')) {
            $this->line(__('finances/periodClose.command.running', ['period' => $period->name]));
        }

        try {
            $run = $service->runChecks($period);
        } catch (ValidationException $e) {
            // Periode hard_closed: hasilnya terkunci sampai dibuka kembali; tanpa putaran dan tanpa jejak panggilan.
            $this->error(collect($e->errors())->flatten()->first() ?? $e->getMessage());

            return self::FAILURE;
        }
        $items = $service->orderedItems($run);

        if ($this->option('json')) {
            try {
                $this->line(json_encode([
                    'run_id' => $run->getKey(),
                    'period' => ['id' => $period->getKey(), 'name' => $period->name],
                    'status' => $run->status,
                    'items'  => $items->map(fn ($item): array => [
                        'check'    => $item->check_key,
                        'severity' => $item->severity,
                        'status'   => $item->status,
                        'message'  => $item->message,
                        'details'  => $item->details,
                    ])->all(),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            } catch (JsonException) {
                // Putaran sudah tersimpan; keluaran tidak boleh kosong dengan kode sukses.
                $this->error(__('finances/periodClose.command.json_failed'));

                return self::FAILURE;
            }
        } else {
            $this->table(['Pemeriksaan', 'Bobot', 'Status', 'Pesan'], $items->map(fn ($item): array => [
                __("finances/periodClose.checks.{$item->check_key}.name"), $item->severity, $item->status, $item->message,
            ])->all());
            $this->line(__('finances/periodClose.command.result', ['status' => $run->status]));
        }

        if ($run->status === PeriodCloseRun::STATUS_FAIL) {
            if (! $this->option('json')) {
                $this->error(__('finances/periodClose.command.blocking_failed'));
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
