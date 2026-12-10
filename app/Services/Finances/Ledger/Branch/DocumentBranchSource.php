<?php

namespace App\Services\Finances\Ledger\Branch;

use App\Models\Finances\JournalVoucher;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Database\Eloquent\Model;

/**
 * Cabang jurnal dari kolom `branch_id` dokumen sumber (U-G1b-1): Sales Invoice, Purchase Invoice (termasuk retur, yang
 * memakai dokumen retur itu sendiri, U-G1b-4), Payment Entry (seluruh jurnal pelunasan dan reklasifikasi, termasuk baris
 * akun kontrol faktur cabang lain, U-G1b-3), dan Journal Voucher (sama dengan `JournalVoucherService`). `customer_branch_id`
 * tidak pernah dibaca.
 */
final class DocumentBranchSource implements SourceBranchSource {
    /** @var array<string, string> morph class => nama tabel */
    private array $tables = [];

    public function __construct(
        private readonly DocumentBranchReader $documents,
        private readonly CompanyBranchCheck $companyBranches,
    ) {
        foreach ([SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, JournalVoucher::class] as $class) {
            /** @var Model $model */
            $model                                 = new $class;
            $this->tables[$model->getMorphClass()] = $model->getTable();
        }
    }

    public function sourceTypes(): array {
        return array_keys($this->tables);
    }

    public function preload(array $subjects): void {
        $ids = [];
        foreach ($subjects as $subject) {
            if ($subject->sourceType !== null && $subject->sourceId !== null && isset($this->tables[$subject->sourceType])) {
                $ids[$this->tables[$subject->sourceType]][] = $subject->sourceId;
            }
        }
        foreach ($ids as $table => $list) {
            $this->documents->preload($table, $list);
        }
    }

    public function resolve(BranchSubject $subject): BranchResolution {
        $table = $subject->sourceType === null ? null : ($this->tables[$subject->sourceType] ?? null);
        if ($table === null) {
            return BranchResolution::none(BranchResolution::UNKNOWN_SOURCE);
        }
        if ($subject->sourceId === null || $subject->sourceId === '') {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        $document = $this->documents->read($table, $subject->sourceId);
        if (! $document['exists']) {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        return $this->companyBranches->resolve($document['branch']);
    }

    public function flush(): void {
        $this->documents->flush();
    }
}
