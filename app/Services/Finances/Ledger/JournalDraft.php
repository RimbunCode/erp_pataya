<?php

namespace App\Services\Finances\Ledger;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Draft jurnal yang diposting `JournalService::post()` (Requirement 2). `source` adalah dokumen sumber; bila null
 * (jurnal manual, Requirement 12), baris jurnal merujuk jurnal itu sendiri sebagai `referenceable`. `postingKey`
 * (`{source_type}:{source_id}:{purpose}`) membuat posting idempoten (Requirement 3).
 *
 * `sourceType`/`sourceId` adalah representasi mentah sumber untuk jalur yang tidak memegang modelnya (reversal yang
 * menyalin sumber jurnal asal, termasuk dokumen yang sudah di-soft-delete); `source` didahulukan bila keduanya diisi.
 *
 * `discountSplit` (Requirement 14.8): bentuk jurnal yang direkam ke `journals.discount_split` oleh `PostingService`
 * (true = memuat baris berperan `discount`); null = tidak direkam (jurnal manual, reversal, jalur non-engine).
 *
 * `allowSoftClosed` (Finance Fase 6, Requirement 1.5): izin eksplisit memposting pada periode `soft_closed` tanpa
 * pengguna ber-izin. Hanya diisi layanan penutupan dan revaluasi milik Fase 6 (revaluasi, jurnal penutup tahun,
 * pembalikan terjadwal); tidak pernah dari input pengguna. Periode `hard_closed` tetap menolak.
 *
 * `isRevaluation` (Finance Fase 6, Requirement 4.5): penanda `journals.is_revaluation` untuk jurnal revaluasi unrealized
 * FX dan pembaliknya. Hanya diisi `FxRevaluationService` dan `JournalReversalService` (yang menyalinnya dari jurnal asal);
 * tidak pernah dari input pengguna.
 *
 * `isClosing` (Finance Fase 6, Requirement 6.3): penanda `journals.is_closing` untuk jurnal penutup tahun buku dan
 * pembaliknya. Hanya diisi `YearEndClosingService` dan `JournalReversalService` (yang menyalinnya dari jurnal asal);
 * tidak pernah dari input pengguna.
 */
final readonly class JournalDraft {
    /**
     * @param  list<JournalLineDraft>  $lines
     */
    public function __construct(
        public CarbonInterface $transactionDate,
        public array $lines,
        public ?Model $source = null,
        public ?string $postingKey = null,
        public ?string $branchId = null,
        public ?string $description = null,
        public ?string $sourceType = null,
        public ?string $sourceId = null,
        public ?bool $discountSplit = null,
        public bool $allowSoftClosed = false,
        public bool $isRevaluation = false,
        public bool $isClosing = false,
    ) {}

    /**
     * Salinan draft dengan `transactionDate` lain; semua field lain dibawa apa adanya (field baru pada DTO ini
     * hanya perlu ditambahkan di sini, bukan di pemakai).
     */
    public function withTransactionDate(CarbonInterface $transactionDate): self {
        return new self(
            transactionDate: $transactionDate,
            lines: $this->lines,
            source: $this->source,
            postingKey: $this->postingKey,
            branchId: $this->branchId,
            description: $this->description,
            sourceType: $this->sourceType,
            sourceId: $this->sourceId,
            discountSplit: $this->discountSplit,
            allowSoftClosed: $this->allowSoftClosed,
            isRevaluation: $this->isRevaluation,
            isClosing: $this->isClosing,
        );
    }
}
