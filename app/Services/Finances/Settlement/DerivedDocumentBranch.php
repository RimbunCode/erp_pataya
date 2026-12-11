<?php

namespace App\Services\Finances\Settlement;

use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\Core\BranchAccess;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Cabang dokumen turunan (keputusan pemilik produk 11 Desember 2026): Purchase Receipt (dari PO), Delivery Note (dari
 * SO atau Internal Order), Sales Invoice (dari SO), Purchase Invoice (dari PO dan Purchase Receipt), dan Payment Entry
 * (dari faktur yang dibayar) SELALU memakai cabang dokumen referensinya, BUKAN cabang aktif pembuat. SO/PO dibuat
 * menurut cabang aktif penggunanya; dokumen turunannya mengikuti SO/PO itu. Dengan begitu cabang jurnal turunan (G1b,
 * mengikuti `branch_id` dokumen) sama dengan cabang dokumen asalnya. Dokumen tanpa referensi tetap memakai cabang aktif
 * (perilaku lama, urusan pemanggil); `customer_branch_id` adalah alamat pelanggan dan tidak dipakai di sini.
 *
 * Referensi yang dihitung: referensi tingkat dokumen (PO, SO, Internal Order, dokumen yang diretur) dan referensi tingkat
 * baris (baris PO/SO/Internal Order/Purchase Receipt/dokumen yang diretur), yang dinilai lewat induk barisnya. Aturannya:
 *
 * - semua referensi yang punya cabang harus satu cabang; bila berbeda, galat validasi dengan pesan jelas (422);
 * - akses: pengguna boleh membuat dokumen turunan bila ia dapat MENJANGKAU cabang referensi (cabang miliknya yang aktif),
 *   walau cabang aktifnya bukan cabang referensi; pengguna cabang utama boleh dari cabang mana pun (`FinanceBranchAccess::canReach`).
 *   Cabang aktif TIDAK harus sama dengan cabang referensi;
 * - pengguna yang tidak boleh menjangkau cabang referensi (termasuk dokumen lama tanpa cabang), dan referensi yang tidak
 *   ada, ditolak dengan galat `exists` yang sama persis dengan aturan validasi (kunci dan teks yang sama, memakai Validator
 *   Laravel), sehingga keberadaan dokumen cabang lain tidak bocor. Dinilai sebelum pemeriksaan "cabang berbeda";
 * - tanpa referensi yang bercabang, hasilnya null dan pemanggil memakai cabang aktif seperti dulu.
 *
 * Saat draft diubah dan referensinya berganti, pemanggil menurunkan ulang cabang dengan penentu yang sama (cabang tidak
 * pernah berasal dari input klien).
 *
 * Cabang dibaca langsung dari tabel (`DocumentBranchReader`, tanpa global scope, toleran kolom runtime yang belum ada).
 *
 * Satu referensi = `['field' => kunci isian galat (dengan indeks baris yang nyata), 'table' => tabel, 'id' => id,
 * 'parent' => [kolom induk, tabel induk]?]`; `parent` ada pada referensi tingkat baris.
 *
 * @phpstan-type Reference array{field: string, table: string, id: string, parent?: array{0: string, 1: string}}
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
            $refs = [...$refs, ...$this->lines($data, 'referenceable_id', $table, $key, $parent, fn (array $row): bool => ($row['referenceable_type'] ?? null) === $type)];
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
     * Payment Entry mengikuti cabang faktur yang dibayar (keputusan pemilik produk 11 Desember 2026): faktur `paymentable`
     * dan faktur pada baris alokasi harus satu cabang. Pembayaran tanpa faktur (uang muka murni) dan transfer internal
     * menghasilkan null, jadi cabang aktif tetap dipakai.
     *
     * @param  array<string, mixed>  $data  hasil `validated()` Payment Entry
     */
    public function forPaymentEntry(array $data): ?string {
        if (($data['payment_type'] ?? null) === 'internal_transfer') {
            return null;
        }
        $paymentableTable = ($data['party_type'] ?? null) === 'supplier' ? 'purchase_invoices' : 'sales_invoices';
        $allocationTable  = ($data['payment_type'] ?? null) === 'pay' ? 'purchase_invoices' : 'sales_invoices';

        $refs = $this->document('paymentable.id', $paymentableTable, data_get($data, 'paymentable.id'));
        foreach (array_values((array) ($data['allocations'] ?? [])) as $index => $row) {
            $refs = [...$refs, ...$this->document("allocations.{$index}.id", $allocationTable, data_get($row, 'id'))];
        }

        return $this->resolve($refs);
    }

    /**
     * Cabang dari kumpulan referensi, atau null bila tak satu pun referensi punya cabang.
     *
     * @param  list<array{field: string, table: string, id: string, parent?: array{0: string, 1: string}}>  $references
     *
     * @throws ValidationException
     */
    public function resolve(array $references): ?string {
        if ($references === []) {
            return null;
        }
        $this->reader->flush();
        $unrestricted = $this->access->isUnrestricted();
        $parents      = $this->parentMap($references);
        /** @var array<string, array{0: bool, 1: bool}> $verdicts cabang => [dapat dijangkau, nonaktif dan boleh diberitahu] (satu penilaian per cabang) */
        $verdicts = [];

        /** @var array<string, string> $branches cabang => isian rujukan pertamanya */
        $branches = [];
        foreach ($references as $reference) {
            if (isset($reference['parent'])) {
                $table = $reference['parent'][1];
                $id    = $parents[$reference['table']][$reference['id']] ?? null;
            } else {
                $table = $reference['table'];
                $id    = $reference['id'];
            }
            $read = $id === null ? ['exists' => false, 'branch' => null] : $this->reader->read($table, (string) $id);

            if (! $read['exists']) {
                // Dokumen yang tidak ada dijawab sama dengan yang di luar akses; pengguna tanpa batas dibiarkan lewat
                // (galat `exists` diurus aturan validasi, perilaku lama).
                if (! $unrestricted) {
                    $this->reject($reference['field']);
                }

                continue;
            }

            $branch = $read['branch'];
            if ($branch === null) {
                if (! $unrestricted) {
                    $this->reject($reference['field']);
                }

                continue;
            }
            $verdicts[$branch] ??= [$this->access->canReach($branch), ! BranchAccess::isEnabled($branch) && $this->access->ownsOrUnrestricted($branch)];
            // Cabang nonaktif ditolak untuk semua pengguna yang boleh mengetahuinya, termasuk cabang utama (SEC-19); yang
            // bukan miliknya tetap mendapat galat `exists` yang seragam.
            if ($verdicts[$branch][1]) {
                throw ValidationException::withMessages([$reference['field'] => __('core/form.branchDisabled')]);
            }
            if (! $verdicts[$branch][0]) {
                $this->reject($reference['field']);
            }
            $branches[$branch] ??= $reference['field'];
        }

        if (\count($branches) > 1) {
            throw ValidationException::withMessages([array_values($branches)[1] => __('core/form.branchConflict')]);
        }

        return array_key_first($branches);
    }

    /**
     * Galat `exists` persis seperti aturan validasi (kunci dan teks atribut dari Validator Laravel).
     *
     * @throws ValidationException
     */
    private function reject(string $field): never {
        throw self::rejection($field);
    }

    /**
     * Galat `exists` seragam untuk referensi yang tidak boleh dijangkau atau tidak ada.
     */
    public static function rejection(string $field): ValidationException {
        return new UnreachableReferenceException($field);
    }

    /**
     * Pemeriksaan yang sama dari dalam FormRequest (`after`), memakai masukan mentah, supaya galat referensi keluar bersama
     * galat isian lain dan tidak membedakan id yang ada di cabang lain dari id yang tidak ada. Galat pada isian yang sudah
     * punya galat validator (mis. `exists` untuk id yang tidak ada) tidak digandakan.
     *
     * @param  array<string, mixed>  $input
     * @param  callable(array<string, mixed>): ?string  $resolver  salah satu `forXxx` penentu ini
     */
    public function addErrorsTo(\Illuminate\Contracts\Validation\Validator $validator, array $input, callable $resolver): void {
        try {
            $resolver($input);
        } catch (UnreachableReferenceException $e) {
            // Pesan dibuat validator request sendiri, jadi identik dengan aturan `exists` yang gagal pada id yang tidak ada.
            if (! $validator->errors()->has($e->field)) {
                $validator->addFailure($e->field, 'exists');
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                if (! $validator->errors()->has($key)) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($key, $message);
                    }
                }
            }
        }
    }

    /**
     * Induk tiap baris yang dirujuk, satu query per tabel baris.
     *
     * @param  list<array{field: string, table: string, id: string, parent?: array{0: string, 1: string}}>  $references
     * @return array<string, array<string, string|null>> tabel baris => [id baris => id induk]
     */
    private function parentMap(array $references): array {
        $byTable = [];
        foreach ($references as $reference) {
            if (isset($reference['parent'])) {
                $byTable[$reference['table']]['key']   = $reference['parent'][0];
                $byTable[$reference['table']]['ids'][] = $reference['id'];
            }
        }

        $map = [];
        foreach ($byTable as $table => $info) {
            $map[$table] = DB::table($table)->whereIn('id', array_unique($info['ids']))->pluck($info['key'], 'id')->all();
        }

        return $map;
    }

    /**
     * @return list<array{field: string, table: string, id: string}>
     */
    private function document(string $field, string $table, mixed $id): array {
        return \is_string($id) && $id !== '' ? [['field' => $field, 'table' => $table, 'id' => $id]] : [];
    }

    /**
     * Referensi tingkat baris: nilai `$column` (dot-notation) pada tiap `items[]`, dengan indeks baris yang nyata pada
     * kunci galat (sama dengan kunci aturan validasi, mis. `items.2.sales_order_item.id`).
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(array<string, mixed>): bool)|null  $only
     * @return list<array{field: string, table: string, id: string, parent: array{0: string, 1: string}}>
     */
    private function lines(array $data, string $column, string $table, string $parentKey, string $parentTable, ?callable $only = null): array {
        $found = [];
        foreach ((array) ($data['items'] ?? []) as $index => $row) {
            if (! \is_array($row) || ($only !== null && ! $only($row))) {
                continue;
            }
            $value = data_get($row, $column);
            if (\is_string($value) && $value !== '') {
                $found[] = ['field' => "items.{$index}.{$column}", 'table' => $table, 'id' => $value, 'parent' => [$parentKey, $parentTable]];
            }
        }

        return $found;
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
