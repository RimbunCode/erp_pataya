<?php

namespace App\Services\Finances\Settlement;

use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cabang dokumen turunan (keputusan pemilik produk 11 Desember 2026): Purchase Receipt (dari PO), Delivery Note (dari
 * SO atau Internal Order), Sales Invoice (dari SO), dan Purchase Invoice (dari PO dan Purchase Receipt) yang dibuat dari
 * dokumen referensi memakai cabang dokumen referensi itu, BUKAN cabang sesi pengguna. Dengan begitu cabang jurnal turunan
 * (G1b, mengikuti `branch_id` dokumen) sama dengan cabang dokumen asalnya. Dokumen tanpa referensi tetap memakai
 * cabang sesi (perilaku lama, urusan pemanggil); `customer_branch_id` adalah alamat pelanggan dan tidak dipakai di sini.
 *
 * Referensi yang dihitung: referensi tingkat dokumen (PO, SO, Internal Order, dokumen yang diretur) dan referensi tingkat
 * baris (baris PO/SO/Internal Order/Purchase Receipt/dokumen yang diretur), yang dinilai lewat induk barisnya. Aturannya:
 *
 * - semua referensi yang punya cabang harus satu cabang; bila berbeda, galat validasi dengan pesan jelas (422);
 * - pengguna berbatas cabang yang merujuk dokumen di cabang yang tidak boleh ia akses, atau dokumen tanpa cabang,
 *   ditolak dengan pesan yang sama dengan id yang tidak ada (keberadaan dokumen cabang lain tidak bocor), dinilai sebelum
 *   pemeriksaan "cabang berbeda" supaya pesan tidak membocorkan cabang lain;
 * - pengguna cabang utama (tanpa batas) mengikuti cabang referensi; yang memilih cabang biasa di sesi mengikuti batas
 *   `FinanceBranchAccess` yang sama dengan faktur dan Payment Entry (P3);
 * - tanpa referensi yang bercabang, hasilnya null dan pemanggil memakai cabang sesi seperti dulu.
 *
 * Cabang dibaca langsung dari tabel (`DocumentBranchReader`, tanpa global scope, toleran kolom runtime yang belum ada).
 * Cabang dokumen yang sudah dibuat tidak diturunkan ulang saat draft diubah (cabang dokumen tetap sejak dibuat).
 *
 * Satu referensi = `['field' => nama isian untuk galat, 'table' => tabel, 'ids' => list id, 'parent' => [kolom induk, tabel induk]?]`;
 * `parent` ada pada referensi tingkat baris (tabel baris, kolom kunci ke induk, tabel induk).
 *
 * @phpstan-type Reference array{field: string, table: string, ids: list<string>, parent?: array{0: string, 1: string}}
 */
final class DerivedDocumentBranch {
    public function __construct(
        private readonly FinanceBranchAccess $access,
        private readonly DocumentBranchReader $reader,
    ) {}

    /**
     * @param  array<string, mixed>  $data  hasil `validated()` Purchase Receipt
     */
    public function forPurchaseReceipt(array $data): ?string {
        return $this->resolve([
            ...$this->document('purchase_order.id', 'purchase_orders', data_get($data, 'purchase_order.id')),
            ...$this->document('return_against.id', 'purchase_receipts', data_get($data, 'return_against.id')),
            ...$this->lines($data, 'purchase_order_item_id', 'purchase_order_items', 'purchase_order_id', 'purchase_orders'),
            ...$this->lines($data, 'replaces_purchase_order_item_id', 'purchase_order_items', 'purchase_order_id', 'purchase_orders'),
            ...$this->lines($data, 'return_against_item_id', 'purchase_receipt_items', 'purchase_receipt_id', 'purchase_receipts'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  hasil `validated()` Delivery Note
     */
    public function forDeliveryNote(array $data): ?string {
        $headerTable = $this->orderTable(data_get($data, 'referenceable_type'));
        $refs        = [
            ...($headerTable === null ? [] : $this->document('referenceable_id', $headerTable, data_get($data, 'referenceable_id'))),
            ...$this->document('return_against.id', 'delivery_notes', data_get($data, 'return_against.id')),
            ...$this->lines($data, 'return_against_item.id', 'delivery_note_items', 'delivery_note_id', 'delivery_notes'),
        ];
        foreach ([SalesOrderItem::class => ['sales_order_items', 'sales_order_id', 'sales_orders'], InternalOrderItem::class => ['internal_order_items', 'internal_order_id', 'internal_orders']] as $type => [$table, $key, $parent]) {
            $ids = $this->rowValues($data, 'referenceable_id', fn (array $row): bool => ($row['referenceable_type'] ?? null) === $type);
            if ($ids !== []) {
                $refs[] = ['field' => 'items.*.referenceable_id', 'table' => $table, 'ids' => $ids, 'parent' => [$key, $parent]];
            }
        }

        return $this->resolve($refs);
    }

    /**
     * @param  array<string, mixed>  $data  hasil `validated()` Sales Invoice
     */
    public function forSalesInvoice(array $data): ?string {
        return $this->resolve([
            ...$this->document('sales_order.id', 'sales_orders', data_get($data, 'sales_order.id')),
            ...$this->document('return_against.id', 'sales_invoices', data_get($data, 'return_against.id')),
            ...$this->lines($data, 'sales_order_item.id', 'sales_order_items', 'sales_order_id', 'sales_orders'),
            ...$this->lines($data, 'return_against_item_id', 'sales_invoice_items', 'sales_invoice_id', 'sales_invoices'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  hasil `validated()` Purchase Invoice
     */
    public function forPurchaseInvoice(array $data): ?string {
        return $this->resolve([
            ...$this->document('purchase_order.id', 'purchase_orders', data_get($data, 'purchase_order.id')),
            ...$this->document('return_against.id', 'purchase_invoices', data_get($data, 'return_against.id')),
            ...$this->lines($data, 'purchase_order_item.id', 'purchase_order_items', 'purchase_order_id', 'purchase_orders'),
            ...$this->lines($data, 'purchase_receipt_item.id', 'purchase_receipt_items', 'purchase_receipt_id', 'purchase_receipts'),
            ...$this->lines($data, 'return_against_item_id', 'purchase_invoice_items', 'purchase_invoice_id', 'purchase_invoices'),
        ]);
    }

    /**
     * Cabang dari kumpulan referensi, atau null bila tak satu pun referensi punya cabang.
     *
     * @param  list<array{field: string, table: string, ids: list<string>, parent?: array{0: string, 1: string}}>  $references
     *
     * @throws ValidationException
     */
    public function resolve(array $references): ?string {
        $this->reader->flush();
        $allowed = $this->access->allowedBranchIds();

        /** @var array<string, string> $branches cabang => isian rujukan pertamanya */
        $branches = [];
        foreach ($this->documents($references) as [$field, $table, $id]) {
            $read = $this->reader->read($table, $id);
            if (! $read['exists']) {
                continue;
            }

            $branch = $read['branch'];
            if ($allowed !== null && ($branch === null || ! \in_array($branch, $allowed, true))) {
                throw ValidationException::withMessages([$field => __('validation.exists', ['attribute' => $field])]);
            }
            if ($branch !== null) {
                $branches[$branch] ??= $field;
            }
        }

        if (\count($branches) > 1) {
            throw ValidationException::withMessages([array_values($branches)[1] => __('core/form.branchConflict')]);
        }

        return array_key_first($branches);
    }

    /**
     * Dokumen unik yang dirujuk: referensi tingkat baris diganti induk barisnya.
     *
     * @param  list<array{field: string, table: string, ids: list<string>, parent?: array{0: string, 1: string}}>  $references
     * @return list<array{0: string, 1: string, 2: string}> [isian, tabel, id]
     */
    private function documents(array $references): array {
        $found = [];
        foreach ($references as $reference) {
            if (isset($reference['parent'])) {
                [$key, $parentTable] = $reference['parent'];
                $parents             = DB::table($reference['table'])->whereIn('id', $reference['ids'])->pluck($key)->filter()->unique()->all();
                foreach ($parents as $parentId) {
                    $found["{$parentTable}|{$parentId}"] ??= [$reference['field'], $parentTable, (string) $parentId];
                }

                continue;
            }
            foreach ($reference['ids'] as $id) {
                $found["{$reference['table']}|{$id}"] ??= [$reference['field'], $reference['table'], $id];
            }
        }

        return array_values($found);
    }

    /**
     * @return list<array{field: string, table: string, ids: list<string>}>
     */
    private function document(string $field, string $table, mixed $id): array {
        return \is_string($id) && $id !== '' ? [['field' => $field, 'table' => $table, 'ids' => [$id]]] : [];
    }

    /**
     * Referensi tingkat baris: nilai `$column` (dot-notation) pada tiap `items[]`.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{field: string, table: string, ids: list<string>, parent: array{0: string, 1: string}}>
     */
    private function lines(array $data, string $column, string $table, string $parentKey, string $parentTable): array {
        $ids = $this->rowValues($data, $column);

        return $ids === [] ? [] : [['field' => "items.*.{$column}", 'table' => $table, 'ids' => $ids, 'parent' => [$parentKey, $parentTable]]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  (callable(array<string, mixed>): bool)|null  $only
     * @return list<string>
     */
    private function rowValues(array $data, string $column, ?callable $only = null): array {
        $values = [];
        foreach ((array) ($data['items'] ?? []) as $row) {
            if (! \is_array($row) || ($only !== null && ! $only($row))) {
                continue;
            }
            $value = data_get($row, $column);
            if (\is_string($value) && $value !== '') {
                $values[$value] = true;
            }
        }

        return array_map('strval', array_keys($values));
    }

    /**
     * Tabel dokumen sumber Delivery Note menurut `referenceable_type` (hanya Sales Order dan Internal Order yang sah).
     */
    private function orderTable(mixed $type): ?string {
        return match ($type) {
            SalesOrder::class    => (new SalesOrder)->getTable(),
            InternalOrder::class => (new InternalOrder)->getTable(),
            default              => null,
        };
    }
}
