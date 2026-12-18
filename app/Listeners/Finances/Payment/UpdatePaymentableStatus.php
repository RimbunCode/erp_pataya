<?php

namespace App\Listeners\Finances\Payment;

use App\Enums\FormStatus;
use App\Events\Finances\PaymentApplied;
use App\Services\Finances\Settlement\PaymentStatusResolver;
use App\Utils;

class UpdatePaymentableStatus {
    public function handle(PaymentApplied $event): void {
        $paymentable = $event->paymentable;

        // Dibandingkan pada skala alokasi (4 desimal, Finance Fase 4): `paid_amount` adalah jumlah alokasi, sehingga
        // invoice dengan desimal lebih banyak tetap lunas saat seluruh sisanya dialokasikan. Bagian yang diselesaikan
        // nota kredit (`credited_amount`) ikut dihitung.
        $settled = PaymentStatusResolver::settled($event->newPaidAmount, $paymentable->credited_amount);
        $status  = match (PaymentStatusResolver::resolve($settled, $paymentable->amount)) {
            FormStatus::PAID => Utils::replaceStatus(
                $paymentable->status,
                [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID],
                FormStatus::PAID,
            ),
            FormStatus::PARTIALLY_PAID => Utils::replaceStatus(
                $paymentable->status,
                [FormStatus::UNPAID, FormStatus::PAID],
                FormStatus::PARTIALLY_PAID,
            ),
            // Total terbayar nol tetap ditandai `PARTIALLY_PAID` seperti sebelumnya (tidak terjadi pada penerapan alokasi).
            default => Utils::replaceStatus(
                $paymentable->status,
                [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID],
                FormStatus::PARTIALLY_PAID,
            ),
        };

        $paymentable->paid_amount = $event->newPaidAmount;
        $paymentable->status      = $status;
        $paymentable->save();
    }
}
