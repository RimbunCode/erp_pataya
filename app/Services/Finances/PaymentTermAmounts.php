<?php

namespace App\Services\Finances;

use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Illuminate\Database\Eloquent\Model;

/** Jumlah termin = total dokumen x porsi, dibulatkan ke satuan terkecil mata uang. */
final class PaymentTermAmounts {
    /** Bila porsinya genap 100%, sisa pembulatan masuk ke termin terakhir supaya jumlahnya sama dengan total dokumen. */
    public static function sync(Model $document): void {
        $schedules = $document->paymentSchedules()->get()->sortBy([['due_date', 'asc'], ['id', 'asc']])->values();
        if ($schedules->isEmpty()) {
            return;
        }

        $minorUnit = DocumentTaxSnapshot::minorUnitFor($document->currency_code);
        $total     = round((float) $document->amount, $minorUnit);
        $complete  = abs($schedules->sum(fn (Model $schedule): float => (float) $schedule->invoice_portion) - 100.0) < 0.00001;
        $used      = 0.0;

        foreach ($schedules as $index => $schedule) {
            $amount = $complete && $index === $schedules->count() - 1
                ? round($total - $used, $minorUnit)
                : round($total * (float) $schedule->invoice_portion / 100, $minorUnit);
            $used += $amount;

            if (abs((float) $schedule->payment_amount - $amount) > 0.0000001) {
                $schedule->update(['payment_amount' => $amount]);
            }
        }
    }
}
