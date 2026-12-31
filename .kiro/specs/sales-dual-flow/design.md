# Design: Sales Dual Flow

## 1. Ringkasan

Module Sales saat ini mendukung satu alur utama: **SalesOrder → DeliveryNote → SalesInvoice**.
Requirement baru: **ALUR-2: SO → SalesInvoice → DeliveryNote**, di mana Invoice bisa dibuat lebih dulu.

Kedua alur harus bisa hidup berdampingan. DeliveryNote dan SalesInvoice bisa dibuat >1 per SO.
Over/under deliver/bill diizinkan — ada tombol Sync untuk rekonsiliasi dan tombol Mark Done untuk finalisasi.

**Yang DIPERTAHANKAN:** Pencatatan SLE & GL pada `DeliveryNoteService.onApproved()` (FIFO COGS) dan `SalesInvoiceService.onApproved()` (AR/income) **tidak diubah**. Fitur baru murni layer administratif dual-flow.

## 2. Status Saat Ini

| Komponen                              | Status                                                          |
| ------------------------------------- | --------------------------------------------------------------- |
| `SalesOrder` + Items                  | ✅ Lengkap (field: delivered/billed qty sudah ada)             |
| `DeliveryNote` + Items                | ✅ Lengkap, ada `valuation_rates` untuk FIFO cost              |
| `DeliveryNoteService.onApproved()`    | ✅ **TIDAK DIUBAH** — SLE FIFO (`is_valuated`/valuasi final) + GL COGS |
| `SalesInvoice` + Items (Finances)     | ✅ Lengkap, ada rate/basic_amount/tax                          |
| `SalesInvoiceService.onApproved()`    | ✅ **TIDAK DIUBAH** — GL Receivable→Income + update billed_qty; tidak menyentuh SLE |
| `ModelConnection`                     | ✅ utk koneksi SO→DeliveryNote, SO→SalesInvoice                |
| `SalesOrderService` (sync/mark done)  | ❌ Belum ada — perlu `syncItems()`, `markDone()`, `updateSalesOrderStatus()` |
| Sync over/under deliver/bill          | ❌ Belum ada                                                    |
| GeneralLedger                         | ✅ Double-entry, polymorphic referenceable                      |
| StockLedgerEntry                      | ✅ Polymorphic, FIFO queue, `is_valuated`                       |

## 3. Prinsip Desain

1. **No breaking changes** — alur lama tetap berjalan
2. **Konsisten pattern Submitable** — `onApproved()` titik utama
3. **SLE/GL existing dipertahankan** — DeliveryNote tetap sumber cost (FIFO), Invoice tetap soal AR/income
4. **Invoice tidak menyentuh SLE** — beda dari Purchase; cost sudah final di Delivery
5. **Flexible qty** — mismatch deliver/bill diizinkan
6. **Sync manual** — tombol action di halaman show SO

## 4. Arsitektur

### 4a. Alur Accounting

**Poin kunci dari user:**

- **ALUR-1** (SO→DeliveryNote→SalesInvoice): SLE + GL COGS dibuat saat DeliveryNote approve (existing). GL AR/income dibuat saat SalesInvoice approve (existing).
- **ALUR-2** (SO→SalesInvoice→DeliveryNote): GL AR/income dibuat saat SalesInvoice approve (existing). SLE + GL COGS dibuat saat DeliveryNote approve (existing).
- **Di kedua alur, mekanisme SLE/GL existing TIDAK berubah.** Yang ditambah hanya tracking qty & status dua dimensi.

```
ALUR-1: SO → DeliveryNote → SalesInvoice

  [1] DeliveryNote approve:  (existing, TIDAK diubah)
      • update delivered_quantity (+) di SO item
      • FIFO picking → simpan valuation_rates di DeliveryNoteItem
      • Buat SLE: qty_change = -qty, is_valuated = true, change_in_stock_value = -amountPicked
      • Buat GL:  Credit Stock Asset / Debit COGS  (amountPicked)

  [2] SalesInvoice approve:  (existing, TIDAK diubah)
      • update billed_quantity (+) di SO item
      • Buat GL:  Debit Receivable (debit_account) / Credit Income (income_account)
      • TIDAK menyentuh SLE


ALUR-2: SO → SalesInvoice → DeliveryNote

  [1] SalesInvoice approve:  (existing, TIDAK diubah)
      • update billed_quantity (+) di SO item
      • Buat GL:  Debit Receivable / Credit Income
      • TIDAK membuat SLE (barang belum keluar)

  [2] DeliveryNote approve:  (existing, TIDAK diubah)
      • update delivered_quantity (+) di SO item
      • FIFO picking → SLE is_valuated = true + GL COGS
```

> **Catatan**: Tidak ada fase "pending SLE" dan tidak ada valuasi ulang dari sisi Invoice. Inilah perbedaan fundamental dengan Purchase Dual Flow.

### 4b. Deteksi Alur — Logika di Service

Tidak perlu branching valuasi (seperti Purchase). Service existing (`DeliveryNoteService`, `SalesInvoiceService`) sudah meng-increment `delivered_quantity`/`billed_quantity` di SO item. Yang ditambahkan: panggilan `SalesOrderService.updateSalesOrderStatus()` setelah qty terupdate, agar status dua dimensi (deliver & bill) tersinkron.

```
DeliveryNoteService.onApproved():  (existing + 1 baris tambahan opsional)
    ... logika SLE/GL existing TIDAK diubah ...
    increment delivered_quantity (existing)
    → updateSalesOrderStatus(salesOrder)   // sinkron status deliver dim

SalesInvoiceService.onApproved():  (existing + 1 baris tambahan opsional)
    ... logika GL AR/income existing TIDAK diubah ...
    increment billed_quantity (existing)
    → updateSalesOrderStatus(salesOrder)   // sinkron status bill dim
```

> Jika status sudah disinkron di service existing, langkah ini hanya memastikan dimensi `OVER_DELIVERED`/`OVER_BILLED` ikut diperhitungkan.

### 4c. Tracking Quantity — Over/Under

**SalesOrderItem** (existing):

- `quantity` — qty SO asli
- `delivered_quantity` — sum dari semua delivery note items
- `billed_quantity` — sum dari semua sales invoice items
- `undelivered_quantity` = quantity - delivered_quantity (computed, stored)
- `unbilled_quantity` = quantity - billed_quantity (computed, stored)

**Field baru:** `parent_item_id` (nullable ULID FK self-referencing ke `sales_order_items.id`, `nullOnDelete()`) — tidak lagi diisi sejak 30 Desember 2026.

**Aturan**: Boleh mismatch. Over/under deliver/bill bukan error — indikator visual saja.

### 4d. Sync SO Items (Tombol Manual)

Sinkron tidak memecah baris dan tidak mengubah qty atau harga pesanan (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim). Menggantikan rancangan pecah per sumber: rancangan itu menghitung pengiriman dan faktur atas barang yang sama sebagai dua grup (qty dobel) dan menghilangkan sisa pesanan. Perilaku lengkap di `requirements.md` FR5.

### 4e. Mark Done — Finalisasi SO

**Tombol "Mark Done"** di halaman Show SO. Fungsinya: validasi delivery==invoice + sync + update status COMPLETED.

**Logika:**
```
markDone(SalesOrder):

1. Kumpulkan semua DeliveryNote & SalesInvoice terkait
2. Untuk setiap SalesOrderItem:
   - total_delivered_qty = SUM qty dari DeliveryNoteItem
   - total_billed_qty = SUM qty dari SalesInvoiceItem
   - Jika total_delivered_qty ≠ total_billed_qty → VALIDASI GAGAL
     (baris jasa: hanya bila delivered > billed; 31 Desember 2026)
     → kumpulkan ke mismatches[]
   Barang di luar SO (`offOrderMismatches`, keputusan pemilik produk 31 Desember 2026): baris bebas
   DeliveryNote dan SalesInvoice yang headernya menunjuk SO, per barang/aset dalam satuan dasar.
   Barang stok dan aset harus sama; jasa hanya tidak boleh dikirim melebihi difaktur.
3. Jika mismatches tidak kosong → throw ValidationException(['mismatches' => ...])
4. VALIDASI LULUS → jalankan syncItems()
5. Update status SO: ganti [TO_DELIVER, PARTIALLY_DELIVERED, DELIVERED,
   OVER_DELIVERED, TO_BILL, PARTIALLY_BILLED, BILLED, OVER_BILLED] → COMPLETED
6. ModelConnection log {type:"mark_done"}
```

**Response jika gagal (ValidationException `mismatches`):**
```json
{
  "mismatches": [
    { "item_name": "Item A", "delivered_qty": 55, "billed_qty": 30 },
    { "item_name": "Item B", "delivered_qty": 10, "billed_qty": 10 }
  ]
}
```

**Validasi khusus (edge case):**
- Item A delivery=55, invoice=30 → ❌ gagal (tidak match)
- Item A delivery=55, invoice=55 → ✅ sukses
- Over-deliver (delivery=55, SO qty=50): wajib ada invoice dengan qty yg sama (55)
- Over-bill (invoice=60, SO qty=50): wajib ada delivery dengan qty yg sama (60)
- Under (delivery=30, invoice=30): ✅ valid, status tetap COMPLETED

### 4f. updateSalesOrderStatus() — Dua Dimensi Independen

Status disimpan sebagai array JSON (Submitable). Update dimensi deliver & bill secara independen via `Utils::replaceStatus()`.

```
updateSalesOrderStatus(SalesOrder):
  totalQty       = SUM item.quantity
  totalBilled    = SUM item.billed_quantity

  // Dimensi DELIVER: dinilai per baris barang stok dan aset (baris jasa dilewati), supaya kelebihan satu baris tidak
  // menutup kekurangan baris lain. Tanpa baris seperti itu tidak ada status kirim (31 Desember 2026)
  rows  = baris yang bisa dikirim
  any   = ada baris dengan dikirim > 0
  short = ada baris dengan dikirim < quantity
  over  = ada baris dengan dikirim > quantity
  if rows kosong:    status kirim dibuang
  elif not any:      status → TO_DELIVER
  elif short:        status → PARTIALLY_DELIVERED
  elif over:         status → OVER_DELIVERED
  else:              status → DELIVERED
  // dikirim = delivered_quantity; baris aset SO sewa: min(quantity, delivered_quantity - returned_quantity)

  // Dimensi BILL (pola sama)
  if totalBilled == 0:               status → TO_BILL
  elif totalBilled > totalQty:       status → OVER_BILLED
  elif totalBilled < totalQty:       status → PARTIALLY_BILLED
  else:                              status → BILLED
```

## 5. Perubahan File

### Migration

Field baru digabung langsung ke migration `create_*` (tidak ada `add_*` terpisah) — sistem belum production, akan `migrate:fresh`.

| Tabel (migration create)              | Field yang ditambah                                                                                              |
| ------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| `create_sales_order_items_table`      | `parent_item_id` nullable ULID FK self-referencing + `nullOnDelete()` — tidak lagi diisi sejak 30 Desember 2026 |

### Enum

| File               | Perubahan                                              |
| ------------------ | ------------------------------------------------------ |
| `app/FormStatus.php` | Tambah case `OVER_DELIVERED = 'over_delivered'` (enum-only, bukan migration) |

### Backend Services

| File                                              | Perubahan                                                                                                       |
| ------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| `app/Services/Sales/SalesOrderService.php`        | Method baru `syncItems()` (sinkron pajak dan gudang), `markDone()` (validasi + sync + COMPLETED), `updateSalesOrderStatus()` (deliver & bill dim) |
| `app/Models/Sales/SalesOrderItem.php`             | Tambah relasi `parentItem()` (belongsTo self) dan `childItems()` (hasMany self)                                |

### Controllers & Routes

| File                                               | Perubahan                                   |
| -------------------------------------------------- | ------------------------------------------- |
| `app/Http/Controllers/Sales/SalesOrderController.php` | Action baru `syncItems(SalesOrder)`, `markDone(SalesOrder)` |
| `routes/web.php`                                   | Route baru `POST sales-orders/{id}/sync-items`, `POST sales-orders/{id}/mark-done` |

### Frontend

| File                                              | Perubahan                                                       |
| ------------------------------------------------- | --------------------------------------------------------------- |
| `resources/js/Pages/Sales/SalesOrders/Show.jsx`   | Tambah kolom tracking qty (Qty SO \| Delivered \| Billed \| Δ Deliver \| Δ Bill) + indikator over/under + chip status + tombol Sync Items & Mark Done + modal konfirmasi dengan tabel mismatch |

### Tidak berubah (DIPERTAHANKAN)

- `DeliveryNoteService.onApproved()` — SLE FIFO + GL COGS **tidak diubah**
- `SalesInvoiceService.onApproved()` — GL AR/income **tidak diubah**, tidak menyentuh SLE
- `SalesInvoice` + `SalesInvoiceItem` — **tidak ditambah** `allocated_qty`
- `StockLedgerEntry` — tidak ditambah/diubah field (DeliveryNote SLE sudah `is_valuated=true`)
- `stocks.stock_queue` — tidak ada koreksi dari sisi Sales Invoice
- GeneralLedger model tidak berubah

## 6. Detail Service Logic

### SalesOrderService.syncItems()

Per baris SO: baca faktur dan pengiriman berlaku (`EffectiveLines`), lalu ubah hanya pajak dan `source_warehouse_id` bila semua dokumennya sama (`requirements.md` FR5). Perubahan pajak dihitung ulang lewat `OrderTaxApplier`; status SO diperbarui; audit `items_sync` disimpan.

### SalesOrderService.markDone() — Validasi + Sync + Finalisasi

```php
public function markDone(SalesOrder $salesOrder): array
{
    return DB::transaction(function () use ($salesOrder) {
        $salesOrder->items()->lockForUpdate()->get();

        $deliveryIds = ModelConnection::where('model_type', SalesOrder::class)
            ->where('model_id', $salesOrder->id)
            ->where('reference_type', DeliveryNote::class)->pluck('reference_id');
        $invoiceIds = ModelConnection::where('model_type', SalesOrder::class)
            ->where('model_id', $salesOrder->id)
            ->where('reference_type', SalesInvoice::class)->pluck('reference_id');

        $mismatches = [];
        foreach ($salesOrder->items as $soItem) {
            $deliveredQty = DeliveryNoteItem::whereIn('delivery_note_id', $deliveryIds)
                ->where('referenceable_type', SalesOrderItem::class)
                ->where('referenceable_id', $soItem->id)->sum('quantity');
            $billedQty = SalesInvoiceItem::whereIn('sales_invoice_id', $invoiceIds)
                ->where('sales_order_item_id', $soItem->id)->sum('quantity');

            if ((float) $deliveredQty !== (float) $billedQty) {
                $mismatches[] = [
                    'item_name'     => $soItem->item?->name,
                    'delivered_qty' => $deliveredQty,
                    'billed_qty'    => $billedQty,
                ];
            }
        }

        if (! empty($mismatches)) {
            throw ValidationException::withMessages(['mismatches' => $mismatches]);
        }

        $syncLog = $this->syncItems($salesOrder);

        $salesOrder->update([
            'status' => Utils::replaceStatus($salesOrder->status, [
                FormStatus::TO_DELIVER, FormStatus::PARTIALLY_DELIVERED, FormStatus::DELIVERED, FormStatus::OVER_DELIVERED,
                FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED, FormStatus::OVER_BILLED,
            ], FormStatus::COMPLETED),
        ]);

        ModelConnection::create([
            'model_type' => SalesOrder::class, 'model_id' => $salesOrder->id,
            'reference_type' => 'mark_done', 'reference_id' => (string) Str::ulid(),
            'data' => ['type' => 'mark_done', 'timestamp' => now()->toISOString(), 'sync_log' => $syncLog],
        ]);

        return ['success' => true, 'sync_log' => $syncLog];
    });
}
```

## 7. Keputusan Desain Final

| #   | Issue                                     | Keputusan                                                                                                       |
| --- | ----------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| 1   | SLE saat SalesInvoice approve             | **Tidak menyentuh SLE** — cost sudah final di DeliveryNote (FIFO). Beda dari Purchase.                          |
| 2   | `is_valuated` di DeliveryNote SLE         | Selalu `true` sejak dibuat — tidak ada fase pending. SLE existing tidak diubah.                                |
| 3   | `allocated_qty` di SalesInvoiceItem       | **Tidak ditambah** — tidak relevan karena Invoice tak memvaluasi SLE.                                          |
| 4   | Status SO over-deliver/bill               | Tambah `OVER_DELIVERED` ke `FormStatus` enum; `OVER_BILLED` sudah ada.                                         |
| 5   | Validasi Mark Done                        | `delivered_quantity === billed_quantity` per item (baris jasa: delivered tidak melebihi billed); mismatch → `ValidationException(['mismatches'])`           |
| 6   | FK InvoiceItem/DeliveryItem setelah sync  | Tidak diubah; baris pesanan tidak dipecah |
| 7   | Migration strategy                        | Gabung `parent_item_id` ke `create_sales_order_items_table` (bukan `add_*`); status baru enum-only            |
| 8   | Workflow spec                             | design-first (mirror purchase-dual-flow)                                                                       |

## 8. Risiko & Mitigasi

| Risiko | Mitigasi |
|---|---|
| Sync race condition | DB transaction + lockForUpdate |
| **Sync mengubah pajak item** | GL tetap memakai nilai saat approval; harga dan qty pesanan tidak diubah |
| **Sumber berbeda-beda** | Pajak atau gudang tidak diubah |
| **Tidak sengaja menyentuh SLE/GL existing** | Constraint eksplisit: DeliveryNoteService & SalesInvoiceService `onApproved()` TIDAK diubah; hanya tambah panggilan `updateSalesOrderStatus()` jika perlu |
