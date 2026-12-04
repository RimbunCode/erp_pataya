<?php

namespace App\Services\Finances\Settlement;

/**
 * Syarat aktivasi sakelar `finance_payment_allocation_enabled` (Finance Fase 4, Requirement 12.2). Gagal-tertutup:
 * implementasi hanya boleh mengembalikan daftar kosong bila rekonsiliasi sub-ledger awal TERBUKTI hijau, backfill
 * alokasi TERBUKTI selesai, tidak ada pembayaran lama tanpa baris alokasi, dan sesudah itu tidak ada invoice beriwayat
 * campuran menurut `MixedSettlementHistory`, termasuk yang sudah lunas.
 */
interface SettlementReadiness {
    /**
     * @return list<string> alasan terjemahan yang menghalangi aktivasi; kosong = semua syarat terbukti terpenuhi
     */
    public function blockers(): array;
}
