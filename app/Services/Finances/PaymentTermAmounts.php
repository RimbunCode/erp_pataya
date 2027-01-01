<?php

namespace App\Services\Finances;

use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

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

    /** Dibandingkan per hari perusahaan. Salah satunya kosong: tidak dinilai. */
    public static function isDueBefore(mixed $dueDate, mixed $documentDate): bool {
        $isDate = fn (mixed $value): bool => $value instanceof \DateTimeInterface || (\is_string($value) && $value !== '');
        if (! $isDate($dueDate) || ! $isDate($documentDate)) {
            return false;
        }
        $periods = app(FiscalPeriodService::class);

        return $periods->documentDay($dueDate) < $periods->documentDay($documentDate);
    }

    /** @throws ValidationException bila ada termin tersimpan yang jatuh tempo sebelum tanggal dokumen (SAL-U3) */
    public static function assertDueDates(Model $document): void {
        foreach ($document->paymentSchedules()->get() as $schedule) {
            if (self::isDueBefore($schedule->due_date, $document->date)) {
                throw ValidationException::withMessages(['payment_schedules' => __('core/errors.due_before_document')]);
            }
        }
    }
}
