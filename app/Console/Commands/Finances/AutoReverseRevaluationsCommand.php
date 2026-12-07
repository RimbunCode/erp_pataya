<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Closing\FxRevaluationService;
use Illuminate\Console\Command;

/**
 * Membalik otomatis revaluasi unrealized FX yang tanggal pembaliknya (`reverse_on`, hari pertama periode berikutnya)
 * sudah tiba (Finance Fase 6, Task 6.3, Requirement 4.6). Dijadwalkan harian; idempoten. Revaluasi yang periode
 * tujuannya belum `open` dibiarkan (muncul pada pemeriksaan penutupan `revaluation_reversal_pending` dan dibalik
 * manual di halaman Revaluasi Kurs): perintah ini keluar non-nol bila masih ada yang tertinggal.
 */
class AutoReverseRevaluationsCommand extends Command {
    protected $signature   = 'finance:auto-reverse-revaluations';
    protected $description = 'Membalik otomatis revaluasi kurs belum terealisasi yang tanggal pembaliknya sudah tiba';

    public function handle(FxRevaluationService $service): int {
        $reversed  = $service->autoReverseDue(now());
        $remaining = $service->dueCount(now());

        $this->line(__('finances/fxRevaluation.command.done', ['reversed' => $reversed, 'remaining' => $remaining]));

        return $remaining === 0 ? self::SUCCESS : self::FAILURE;
    }
}
