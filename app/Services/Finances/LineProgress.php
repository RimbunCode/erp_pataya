<?php

namespace App\Services\Finances;

use App\Enums\FormStatus;

/**
 * Status tagih atau terima pesanan dinilai per baris (sama dengan status kirim SO): kelebihan satu baris tidak menutup
 * kekurangan baris lain.
 */
final class LineProgress {
    /**
     * @param  iterable<object>  $rows  baris pesanan
     * @param  string  $doneColumn  `billed_quantity` atau `received_quantity`
     */
    public static function status(iterable $rows, string $doneColumn, FormStatus $none, FormStatus $partial, FormStatus $done, FormStatus $over): FormStatus {
        $any      = false;
        $short    = false;
        $exceeded = false;
        foreach ($rows as $row) {
            $quantity = (float) $row->{$doneColumn};
            // Hasil konversi satuan (mis. 12 x 1/12) tidak persis sama dengan kuantitas pesanan.
            $difference = $quantity - (float) $row->quantity;
            $any        = $any || $quantity >= 0.0001;
            $short      = $short || $difference <= -0.0001;
            $exceeded   = $exceeded || $difference >= 0.0001;
        }

        return match (true) {
            ! $any    => $none,
            $short    => $partial,
            $exceeded => $over,
            default   => $done,
        };
    }
}
