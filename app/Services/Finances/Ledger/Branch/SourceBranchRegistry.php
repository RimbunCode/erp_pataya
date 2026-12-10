<?php

namespace App\Services\Finances\Ledger\Branch;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Peta morph class sumber jurnal => penentu cabang (Finance G1b, Requirement 1.1). Satu registry dipakai posting baru
 * (pabrik konteks, listener, revaluasi) dan backfill, sehingga keduanya tidak pernah berbeda. Sumber yang hidup di domain
 * Inventory/Asset didaftarkan di service provider, bukan diimpor di sini; Posting Engine tidak mengenal registry ini
 * (P-8): ia hanya menerima `PostingContext::$branchId`.
 *
 * Tipe tak terdaftar menghasilkan `UNKNOWN_SOURCE`, sumber kosong menghasilkan `MANUAL_WITHOUT_SOURCE`; keduanya tidak
 * melempar.
 */
final class SourceBranchRegistry {
    /** @var array<string, SourceBranchSource> */
    private array $map = [];

    /**
     * @param  list<SourceBranchSource>  $sources
     */
    public function __construct(array $sources) {
        foreach ($sources as $source) {
            $this->register($source);
        }
    }

    public function register(SourceBranchSource $source): void {
        foreach ($source->sourceTypes() as $type) {
            $this->map[$type] = $source;
        }
    }

    public function resolve(BranchSubject $subject): BranchResolution {
        if ($subject->sourceType === null || $subject->sourceType === '') {
            return BranchResolution::none(BranchResolution::MANUAL_WITHOUT_SOURCE);
        }

        $source = $this->map[$subject->sourceType] ?? null;

        return $source === null ? BranchResolution::none(BranchResolution::UNKNOWN_SOURCE) : $source->resolve($subject);
    }

    /**
     * Cabang jurnal untuk dokumen yang dipegang pemanggil (pabrik konteks, listener, revaluasi); null bila cabang tak tentu.
     * Selalu dibaca dari database (bukan atribut model yang mungkin basi) lewat `resolve()`.
     */
    public function branchIdFor(Model $document, CarbonInterface $date, ?string $postingKey = null): ?string {
        return $this->resolve(BranchSubject::forDocument($document, $date, $postingKey))->branchId;
    }

    /**
     * @param  list<BranchSubject>  $subjects
     */
    public function preload(array $subjects): void {
        $byType = [];
        foreach ($subjects as $subject) {
            if ($subject->sourceType !== null && isset($this->map[$subject->sourceType])) {
                $byType[$subject->sourceType][] = $subject;
            }
        }
        foreach ($byType as $type => $list) {
            $this->map[$type]->preload($list);
        }
    }

    public function flush(): void {
        $unique = [];
        foreach ($this->map as $source) {
            $unique[spl_object_id($source)] = $source;
        }
        foreach ($unique as $source) {
            $source->flush();
        }
    }
}
