<?php

namespace App\Services\Finances\Ledger\Branch;

use App\Models\Core\Branch;

/**
 * Pemeriksa tunggal "cabang jurnal harus cabang perusahaan" (SEC-11, Finance G1b Requirement 1.3): baris `branches`
 * yang ada dan tidak berkaitan dengan pelanggan/pemasok (`branchable_type`/`branchable_id` kosong). Cabang yang di-soft-delete
 * tetap sah, karena jurnal lama tetap milik cabang itu; karena itu pemeriksa ini sengaja berbeda dari
 * `BranchAccess::isCompanyBranch()` (yang menyaring cabang terhapus) hanya pada kasus tersebut.
 */
final class CompanyBranchCheck {
    /** @var array<string, bool> */
    private array $verdicts = [];

    /**
     * @param  list<string>  $notes
     */
    public function resolve(?string $branchId, array $notes = []): BranchResolution {
        if ($branchId === null || $branchId === '') {
            return BranchResolution::none(BranchResolution::DOCUMENT_WITHOUT_BRANCH, $notes);
        }

        return $this->isCompanyBranch($branchId)
            ? BranchResolution::resolved($branchId, $notes)
            : BranchResolution::none(BranchResolution::NOT_COMPANY_BRANCH, $notes);
    }

    public function isCompanyBranch(string $branchId): bool {
        return $this->verdicts[$branchId] ??= Branch::query()
            ->withoutGlobalScopes()
            ->whereKey($branchId)
            ->whereNull('branchable_type')
            ->whereNull('branchable_id')
            ->exists();
    }

    public function flush(): void {
        $this->verdicts = [];
    }
}
