<?php

namespace App\Services\Finances\Ledger\Branch;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Bahan penentuan cabang satu jurnal otomatis (Finance G1b, Requirement 1): sumber jurnal, kunci posting, tanggal, dan
 * apakah lokasi aset harus direkonstruksi dari riwayat (`historical`, hanya backfill). Posting baru dan backfill
 * membangun subjek yang sama, supaya satu penentu cabang dipakai keduanya.
 */
final readonly class BranchSubject {
    public function __construct(
        public ?string $sourceType,
        public ?string $sourceId,
        public ?string $postingKey,
        public CarbonInterface $date,
        public bool $historical = false,
    ) {}

    /**
     * Subjek dari dokumen yang dipegang pemanggil (pabrik konteks, listener). `$postingKey` hanya dibutuhkan sumber yang
     * membedakan jenis jurnal menurut kuncinya (pelepasan aset).
     */
    public static function forDocument(Model $document, CarbonInterface $date, ?string $postingKey = null): self {
        return new self($document->getMorphClass(), (string) $document->getKey(), $postingKey, $date);
    }
}
