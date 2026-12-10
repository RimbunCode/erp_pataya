<?php

namespace App\Services\Finances\Ledger\Branch;

use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;

/**
 * Jenis sumber yang sengaja tanpa cabang pada penentu satu-cabang: jurnal penutup tahun (U-G1b-9; neraca per cabang tetap
 * seimbang lewat laba ditahan virtual) dan revaluasi selisih kurs (cabang per baris dari `FxRevaluationService`, U-G1b-8;
 * revaluasi lama tidak diisi pada backfill, U-G1b-12). Sumber kosong (jurnal manual tanpa voucher) ditangani registry.
 */
final class NoBranchSource implements SourceBranchSource {
    public function sourceTypes(): array {
        return [(new FiscalYear)->getMorphClass(), (new FxRevaluation)->getMorphClass()];
    }

    public function preload(array $subjects): void {}

    public function resolve(BranchSubject $subject): BranchResolution {
        return $subject->sourceType === (new FiscalYear)->getMorphClass()
            ? BranchResolution::none(BranchResolution::CLOSING)
            : BranchResolution::none(BranchResolution::REVALUATION);
    }

    public function flush(): void {}
}
