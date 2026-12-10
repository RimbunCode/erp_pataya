<?php

namespace App\Services\Inventory\Accounting;

use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Finances\Ledger\Branch\BranchResolution;
use App\Services\Finances\Ledger\Branch\BranchSubject;
use App\Services\Finances\Ledger\Branch\CompanyBranchCheck;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use App\Services\Finances\Ledger\Branch\SourceBranchSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Cabang jurnal dokumen stok: Delivery Note, Purchase Receipt (termasuk retur), dan Stock Entry (U-G1b-7). Cabang dokumen
 * dipakai lebih dulu, bukan cabang gudang. Hanya bila dokumen tidak punya cabang, dipakai cabang gudang dengan syarat
 * ketat: setiap baris bergudang dan semua gudangnya satu cabang perusahaan; selain itu `MIXED_WAREHOUSES`.
 *
 * Satu definisi "baris bernilai" untuk posting dan backfill (sumber ini membaca baris dokumen sendiri, bukan baris
 * konteks): baris item yang tidak di-soft-delete dan berjumlah (`quantity`) bukan nol. Gudang yang dibaca: Delivery Note
 * `source_warehouse_id`, Purchase Receipt `target_warehouse_id`, Stock Entry keduanya (sumber dan tujuan; baris
 * `item_transfer` yang menyeberang cabang menjadi gudang campuran).
 */
final class StockDocumentBranchSource implements SourceBranchSource {
    /**
     * @var array<string, array{table: string, items: string, key: string, warehouses: list<string>}> morph class => tabel
     */
    private array $types = [];

    public function __construct(
        private readonly DocumentBranchReader $documents,
        private readonly CompanyBranchCheck $companyBranches,
    ) {
        $this->type(DeliveryNote::class, 'delivery_note_items', 'delivery_note_id', ['source_warehouse_id']);
        $this->type(PurchaseReceipt::class, 'purchase_receipt_items', 'purchase_receipt_id', ['target_warehouse_id']);
        $this->type(StockEntry::class, 'stock_entry_items', 'stock_entry_id', ['source_warehouse_id', 'target_warehouse_id']);
    }

    public function sourceTypes(): array {
        return array_keys($this->types);
    }

    public function preload(array $subjects): void {
        $ids = [];
        foreach ($subjects as $subject) {
            if ($subject->sourceType !== null && $subject->sourceId !== null && isset($this->types[$subject->sourceType])) {
                $ids[$this->types[$subject->sourceType]['table']][] = $subject->sourceId;
            }
        }
        foreach ($ids as $table => $list) {
            $this->documents->preload($table, $list);
        }
    }

    public function resolve(BranchSubject $subject): BranchResolution {
        $type = $subject->sourceType === null ? null : ($this->types[$subject->sourceType] ?? null);
        if ($type === null) {
            return BranchResolution::none(BranchResolution::UNKNOWN_SOURCE);
        }
        if ($subject->sourceId === null || $subject->sourceId === '') {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        $document = $this->documents->read($type['table'], $subject->sourceId);
        if (! $document['exists']) {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }
        if ($document['branch'] !== null) {
            return $this->companyBranches->resolve($document['branch']);
        }

        return $this->fromWarehouses($type, $subject->sourceId);
    }

    public function flush(): void {
        $this->documents->flush();
    }

    /**
     * @param  array{table: string, items: string, key: string, warehouses: list<string>}  $type
     */
    private function fromWarehouses(array $type, string $documentId): BranchResolution {
        $rows = DB::table($type['items'])
            ->where($type['key'], $documentId)
            ->whereNull('deleted_at')
            ->where('quantity', '!=', 0)
            ->get($type['warehouses']);

        if ($rows->isEmpty()) {
            return BranchResolution::none(BranchResolution::DOCUMENT_WITHOUT_BRANCH);
        }

        $warehouseIds = [];
        foreach ($rows as $row) {
            $lineHasWarehouse = false;
            foreach ($type['warehouses'] as $column) {
                if ($row->{$column} !== null && $row->{$column} !== '') {
                    $warehouseIds[(string) $row->{$column}] = true;
                    $lineHasWarehouse                       = true;
                }
            }
            if (! $lineHasWarehouse) {
                return BranchResolution::none(BranchResolution::MIXED_WAREHOUSES);
            }
        }

        $branches = DB::table('warehouses')->whereIn('id', array_keys($warehouseIds))->pluck('branch_id', 'id');
        $distinct = [];
        foreach (array_keys($warehouseIds) as $warehouseId) {
            $branchId = $branches[$warehouseId] ?? null;
            if ($branchId === null) {
                return BranchResolution::none(BranchResolution::MIXED_WAREHOUSES);
            }
            $distinct[(string) $branchId] = true;
        }
        if (\count($distinct) !== 1) {
            return BranchResolution::none(BranchResolution::MIXED_WAREHOUSES);
        }

        return $this->companyBranches->resolve((string) array_key_first($distinct), [BranchResolution::NOTE_WAREHOUSE_FALLBACK]);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<string>  $warehouses
     */
    private function type(string $class, string $items, string $key, array $warehouses): void {
        $model                                = new $class;
        $this->types[$model->getMorphClass()] = ['table' => $model->getTable(), 'items' => $items, 'key' => $key, 'warehouses' => $warehouses];
    }
}
