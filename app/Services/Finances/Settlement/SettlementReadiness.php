<?php

namespace App\Services\Finances\Settlement;

/**
 * Syarat aktivasi sakelar `finance_payment_allocation_enabled` (Finance Fase 4, Requirement 12.2). Gagal-tertutup:
 * implementasi hanya boleh mengembalikan daftar penghalang kosong bila rekonsiliasi sub-ledger awal TERBUKTI hijau,
 * backfill TERBUKTI selesai, tidak ada pembayaran lama tanpa baris alokasi, tidak ada invoice beriwayat campuran menurut
 * `MixedSettlementHistory` (termasuk yang sudah lunas), dan tidak ada retur yang masih harus mengurangi faktur asalnya.
 */
interface SettlementReadiness {
    /**
     * @return list<string> alasan terjemahan yang menghalangi aktivasi; kosong = semua syarat terbukti terpenuhi
     */
    public function blockers(): array;

    /**
     * @return list<string> hal terjemahan yang perlu diketahui operator tetapi tidak menghalangi (keputusan 4 Desember
     *                      2026, J2: retur yang tidak mungkin mengurangi faktur asalnya)
     */
    public function notices(): array;
}
