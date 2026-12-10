<?php

namespace App\Services\Finances\Ledger\Branch;

/**
 * Hasil penentuan cabang: id cabang perusahaan, atau tanpa cabang dengan alasannya ("cabang tak tentu"). `notes`
 * membawa catatan yang tidak menghalangi pengisian (`disposal_branch_differs`, `warehouse_fallback`) untuk laporan
 * backfill.
 */
final readonly class BranchResolution {
    public const DOCUMENT_MISSING             = 'document_missing';
    public const DOCUMENT_WITHOUT_BRANCH      = 'document_without_branch';
    public const NOT_COMPANY_BRANCH           = 'not_company_branch';
    public const ASSET_WITHOUT_LOCATION       = 'asset_without_location';
    public const ASSET_HISTORY_UNCLEAR        = 'asset_history_unclear';
    public const MIXED_WAREHOUSES             = 'mixed_warehouses';
    public const MANUAL_WITHOUT_SOURCE        = 'manual_without_source';
    public const CLOSING                      = 'closing';
    public const REVALUATION                  = 'revaluation';
    public const UNKNOWN_SOURCE               = 'unknown_source';
    public const NOTE_DISPOSAL_BRANCH_DIFFERS = 'disposal_branch_differs';
    public const NOTE_WAREHOUSE_FALLBACK      = 'warehouse_fallback';

    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public ?string $branchId,
        public ?string $reason = null,
        public array $notes = [],
    ) {}

    /**
     * @param  list<string>  $notes
     */
    public static function resolved(string $branchId, array $notes = []): self {
        return new self($branchId, null, $notes);
    }

    /**
     * @param  list<string>  $notes
     */
    public static function none(string $reason, array $notes = []): self {
        return new self(null, $reason, $notes);
    }

    public function isResolved(): bool {
        return $this->branchId !== null;
    }

    public function withNote(string $note): self {
        return new self($this->branchId, $this->reason, array_values(array_unique([...$this->notes, $note])));
    }
}
