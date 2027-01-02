# Requirements: Sales Dual Flow

## 1. Ringkasan

Sales Order memiliki 2 alur approval yang mungkin terjadi:

- **ALUR-1**: SO → DeliveryNote → SalesInvoice
- **ALUR-2**: SO → SalesInvoice → DeliveryNote

DeliveryNote dan SalesInvoice dapat dibuat >1 per SO.
Over/under deliver/bill diizinkan tanpa error.

**Yang DIPERTAHANKAN (tidak diubah):**

- `DeliveryNoteService.onApproved()` — pencatatan SLE (FIFO picking, `valuation_rates`) + GL COGS (Stock ↔ COGS) tetap seperti saat ini.
- `SalesInvoiceService.onApproved()` — pencatatan GL AR/income (Receivable ↔ Income) tetap seperti saat ini.

**Perbedaan kunci dari Purchase Dual Flow:**

- **SalesInvoice TIDAK menyentuh SLE.** Di Sales, cost/COGS sudah final (FIFO) saat DeliveryNote approve. Invoice hanya mencatat AR/income.
- **DeliveryNote SLE `is_valuated = true`** sejak dibuat — tidak ada fase pending seperti Purchase, karena valuasi cost sudah final di titik delivery.
- Karena itu **tidak ada** `allocated_qty` di SalesInvoiceItem dan **tidak ada** mekanisme split/valuasi SLE dari sisi Invoice.

Fitur baru yang ditambahkan murni layer administratif dual-flow: tracking qty deliver/bill, status array dua dimensi, `syncItems()` (sinkron pajak dan gudang, tanpa memecah baris), dan tombol Mark Done.

## 2. Functional Requirements

### FR1: Dua Alur Dokumen

SalesOrder mendukung dua urutan dokumen secara berdampingan:

| Kondisi | Perilaku |
|---------|----------|
| DeliveryNote approve duluan (ALUR-1) | SLE + GL COGS dibuat oleh DeliveryNoteService (existing). `delivered_quantity` SO item bertambah. |
| SalesInvoice approve duluan (ALUR-2) | GL AR/income dibuat oleh SalesInvoiceService (existing). `billed_quantity` SO item bertambah. SLE belum dibuat. |

**Acceptance:**
- Kedua urutan bisa terjadi tanpa error
- DeliveryNote & SalesInvoice boleh dibuat >1 per SO

### FR2: SLE & GL Dipertahankan

**DeliveryNote (existing, TIDAK diubah):**
```
[DeliveryNote approve]
  • update delivered_quantity (+) di SO item
  • FIFO picking dari stock_queue → simpan valuation_rates di DeliveryNoteItem
  • Buat SLE: is_valuated = true, change_in_stock_value = -amountPicked
  • Buat GL: Credit Stock Asset / Debit COGS (jika ada cost picked)
```

**SalesInvoice (existing, TIDAK diubah, TIDAK menyentuh SLE):**
```
[SalesInvoice approve]
  • update billed_quantity (+) di SO item
  • Buat GL: Debit Receivable (debit_account) / Credit Income (income_account)
  • TIDAK membuat / mengubah SLE apapun
```

**Acceptance:**
- AC: DeliveryNote SLE memiliki `is_valuated = true`
- AC: SalesInvoice approve tidak membuat / mengubah StockLedgerEntry apapun

### FR3: Tracking Quantity

SalesOrderItem memiliki field yang diupdate otomatis (sudah ada di tabel):
- `delivered_quantity` → ditambah saat setiap DeliveryNote approve, dalam satuan baris SO (29 Desember 2026)
- `billed_quantity` → ditambah saat setiap SalesInvoice approve (masih dalam satuan baris faktur; lihat keputusan 29 Desember 2026); pembatalan Sales Invoice yang sudah disetujui menguranginya lagi (dikurangi bagian yang sudah diretur) dan status tagihan SO dihitung ulang (30 Desember 2026)
- `undelivered_quantity` = quantity - delivered_quantity (computed); form Delivery Note dari SO/Internal Order hanya memuat baris yang nilainya di atas 0 (30 Desember 2026). Baris aset SO sewa memakai sisa kirim sendiri (qty pesanan dikurangi yang sedang di luar, yaitu pengiriman berlaku bersih dari retur), karena retur sewa juga menaikkan `delivered_quantity`
- `unbilled_quantity` = quantity - billed_quantity (computed)

Field computed BOLEH negatif (over-deliver/over-bill diizinkan).
Penambahan kumulatif — jika delivery=55 di SO qty=50, delivered=55.

**Field baru:** `parent_item_id` (nullable ULID FK self-referencing) di `sales_order_items` — tidak lagi diisi sejak 30 Desember 2026 (sinkron tidak memecah baris).

### FR4: Over/Under Deliver & Bill

Over/under deliver/bill diizinkan tanpa error — hanya indikator visual.

- Over-deliver (delivery=55, SO=50): status `OVER_DELIVERED`, tidak ada error
- Over-bill (invoice=60, SO=50): status `OVER_BILLED`, tidak ada error
- Under (delivery=30, invoice=30): valid

### FR5: Sync Items

Tombol **Sync Items** di halaman Show SO. Sinkron **tidak memecah baris** dan tidak mengubah qty atau harga pesanan (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim):

1. Yang dibaca hanya faktur dan pengiriman yang berlaku (lihat "Perbaikan temuan QA e2e")
2. Baris SO, `delivered_quantity`, dan `billed_quantity` tetap di baris itu; dokumen turunan tetap menunjuk baris yang sama
3. Harga faktur yang berbeda dari harga pesanan **tidak** menimpa harga pesanan, termasuk bila hanya ada satu harga; selisih harga ditampilkan di tabel qty halaman rincian (kolom "Harga Faktur Berbeda": harga faktur berlaku per satuan baris pesanan, sebelum diskon; faktur bermata uang lain tidak dibandingkan). Harga faktur hanya diisi bagi pengguna yang berizin baca Sales Invoice (bila izinnya hanya milik sendiri, hanya faktur buatannya) dan hanya dari faktur yang lolos aturan cabang daftar faktur; selain itu kolomnya menampilkan `-`, sama seperti bila tidak ada selisih
4. Pajak (himpunan `tax_id` dan `tax_rate`) mengikuti faktur bila semua faktur baris itu sama; gudang (`source_warehouse_id`) mengikuti pengiriman bila semuanya sama. Bila berbeda-beda, tidak diubah. Keputusan pemilik produk 30 Desember 2026: sinkron tetap mengubah pajak dan gudang bila semua dokumennya sama. Saat gudang berubah, `reservations` pesanan untuk sisa qty ikut pindah ke gudang baru, dan pembatalan dokumen yang sudah ada mengembalikannya ke gudang baru. Pemindahan ini **tetap dilakukan walau stok bebas gudang tujuan tidak cukup** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk). Ini sengaja berbeda dari pengajuan SO, yang menolak bila stok siap kurang: sinkron tidak memeriksa kecukupan stok, sehingga reservasi di gudang tujuan boleh melebihi stoknya
5. Total SO dan termin pembayaran dihitung ulang hanya bila pajak berubah

**AUDIT TRAIL:** ModelConnection dengan data `{type: "items_sync", items: [...]}`

Kolom `parent_item_id` tetap ada tetapi tidak lagi diisi.

### FR6: Mark Done

Tombol **Mark Done** di halaman Show SO. Fungsi:

1. **Validasi**: untuk setiap SO item barang stok dan aset, `delivered_quantity == billed_quantity` (keduanya dalam satuan baris SO, toleransi 0,0001). Baris jasa hanya tidak boleh dikirim melebihi yang difaktur (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: jasa tidak pernah punya Delivery Note). Barang di luar SO, per barang dalam satuan dasar: barang stok dan aset harus sama qty dikirim dan difaktur; non-stok lain (jasa, ongkir) hanya tidak boleh dikirim melebihi yang difaktur (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: aturan yang sama dengan PO, supaya barang yang keluar tidak luput ditagih)
2. Jika ada mismatch → **ValidationException** (`mismatches`) daftar item yang tidak match:
   ```
   {item_name, delivered_qty, billed_qty}
   ```
   Dikirim sebagai satu string JSON pada `mismatches`, didahului pesan terbaca pada `status`, karena Inertia hanya meneruskan pesan pertama tiap key (30 Desember 2026)
3. Jika semua match → jalankan `syncItems()` → status SO = COMPLETED

**Syarat Mark Done** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk): ditolak selama masih ada pengiriman atau faktur berstatus draft atau menunggu persetujuan atas SO itu, dengan daftar dokumennya. Retur draft tidak menahan, karena retur tetap boleh sesudah Selesai (disetujui pemilik produk 30 Desember 2026).

**Barang di luar SO** (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; menggantikan batas "tidak ikut syarat Mark Done" dari 30 Desember 2026): dihitung per barang atau per aset dari baris bebas Delivery Note dan Sales Invoice yang headernya menunjuk SO itu, keduanya dikurangi retur. Tidak perlu tautan antara baris pengiriman dan baris faktur. Faktur tanpa header SO tidak ikut dihitung.

Mark Done dan Sinkronkan Item hanya untuk SO yang sudah diajukan dan masih berlaku: draft, menunggu persetujuan, ditolak, dan batal ditolak server dan tombolnya disembunyikan (temuan uji browser RT33-2, 30 Desember 2026). `submitted_at` diisi sekali, saat dokumen pertama kali bukan draft; simpan berikutnya tidak menggesernya.

**Buka kembali** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; pola Re-open ERPNext): SO berstatus COMPLETED punya tombol "Buka Kembali", memakai dialog konfirmasi dan pesan sukses yang sama dengan Mark Done (izin `write` dan aturan cabang sama dengan Mark Done). Header dikunci, status dua dimensi dihitung ulang dari qty baris, dan dicatat di ModelConnection (`reference_type` `reopen`). Pilihan implementasi (bukan butir keputusan pemilik produk): hasil sinkron Mark Done (pajak, gudang beserta reservasinya, total, termin) tidak dikembalikan, karena Mark Done tidak mengubah qty atau harga, nilai itu mengikuti dokumen yang berlaku, dan nilai lama tidak disimpan utuh.

**SO Selesai menolak dokumen baru** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim "Closed" di ERPNext, sehingga "Selesai" tidak berubah diam-diam sesudah cocok): Delivery Note dan Sales Invoice baru atas SO berstatus COMPLETED, termasuk tagihan periode sewa, ditolak saat simpan, ajukan, dan setujui, dan SO itu tidak ditawarkan di pilihan, prefill, atau tombol buat. Retur dan pembatalan dokumen lama tetap boleh. Status COMPLETED pada SO hanya ditulis Mark Done (tidak ada jalur otomatis, juga untuk SO sewa), sehingga SO sewa yang masih terbuka tetap dapat ditagih per periode (dikonfirmasi pemilik produk 30 Desember 2026).

**Edge case validasi:**
- Over-deliver (delivery=55, SO=50): Wajib ada invoice dengan qty=55 juga
- Over-bill (invoice=60, SO=50): Wajib ada delivery dengan qty=60 juga
- Under (delivery=30, invoice=30): valid, SO COMPLETED

### FR7: Over/Under Visual Indicators

Di halaman Show SO, untuk setiap item:
- `Δ deliver` = delivered_quantity - quantity → positif=hijau(over), negatif=merah(under)
- `Δ bill` = billed_quantity - quantity → positif=hijau(over), negatif=merah(under)
- **Chip status** per item: Over-deliver / Under-deliver / Over-bill / Under-bill / Match

Tombol Sync & Mark Done muncul di header.

### FR8: Status SO Baru

Status untuk SalesOrder (disimpan sebagai array JSON via Submitable). Status kirim (empat baris pertama) hanya ada pada SO yang punya barang stok atau aset; pesanan jasa saja hanya punya status tagihan (31 Desember 2026):

| Status | Kondisi |
|--------|---------|
| `TO_DELIVER` | delivered_qty == 0 (existing) |
| `PARTIALLY_DELIVERED` | 0 < delivered_qty < quantity (existing) |
| `DELIVERED` | delivered_qty >= quantity & delta==0 (existing) |
| `OVER_DELIVERED` | delivered_qty > quantity (**baru** di FormStatus enum) |
| `TO_BILL` | semua baris billed_qty == 0 (existing) |
| `PARTIALLY_BILLED` | ada yang ditagih dan ada baris dengan billed_qty < quantity |
| `BILLED` | tiap baris billed_qty == quantity (toleransi 0,0001) |
| `OVER_BILLED` | tidak ada baris kurang dan ada baris billed_qty > quantity |
| `COMPLETED` | via Mark Done, delivery==invoice, semua item match (existing) |

Status tagih dan kirim dinilai per baris, bukan dari jumlah lintas baris (2 Januari 2027, perbaikan temuan review).

## 3. Non-functional Requirements

| NFR | Deskripsi |
|-----|-----------|
| NFR1 | Semua database operation di `DB::transaction` |
| NFR2 | Sync & Mark Done menggunakan `lockForUpdate` untuk cegah race condition |
| NFR3 | GL & SLE tidak berubah retroaktif — sync hanya update data SO |
| NFR4 | ModelConnection audit trail untuk semua sync & mark done |
| NFR5 | **SalesInvoiceService tidak menyentuh SLE; DeliveryNoteService & SalesInvoiceService GL/SLE existing tidak diubah** |

## 4. Acceptance Criteria

| AC | Deskripsi |
|----|-----------|
| AC1 | DeliveryNote approve: SLE dibuat dengan `is_valuated=true`, GL COGS dibuat (existing, tidak berubah) |
| AC2 | SalesInvoice approve: GL AR/income dibuat (existing), SLE TIDAK dibuat/diubah |
| AC3 | ALUR-1 (DN→SI): delivered_quantity lalu billed_quantity terupdate; status dua dimensi |
| AC4 | ALUR-2 (SI→DN): billed_quantity lalu delivered_quantity terupdate; status dua dimensi |
| AC5 | >1 DeliveryNote per SO item: delivered_quantity akumulasi |
| AC6 | >1 SalesInvoice per SO item: billed_quantity akumulasi |
| AC7 | Sync: baris tidak dipecah; qty dan harga pesanan tetap (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim) |
| AC8 | Sync: pajak dan gudang mengikuti dokumen hanya bila semuanya sama (keputusan pemilik produk 30 Desember 2026); reservasi sisa qty pindah ke gudang baru tanpa cek stok bebas; FK dokumen turunan tidak berubah |
| AC9 | Mark Done: validasi gagal (delivered≠billed; baris jasa hanya bila delivered>billed) → ValidationException dengan mismatches |
| AC10 | Mark Done: validasi sukses → sync + status COMPLETED |
| AC11 | Over-deliver: status OVER_DELIVERED, tidak ada error |
| AC12 | Over-bill: status OVER_BILLED, tidak ada error |

## 5. Constraints

- **DeliveryNoteService.onApproved() tidak diubah** — SLE FIFO + GL COGS tetap
- **SalesInvoiceService.onApproved() tidak diubah** — GL AR/income tetap; tidak menyentuh SLE
- **SalesInvoiceItem tidak ditambah field `allocated_qty`** — tidak relevan di Sales
- **StockLedgerEntry tidak ditambah/diubah field** — DeliveryNote SLE sudah `is_valuated=true` (tidak ada fase pending)
- Status SO tetap backward-compatible (existing status tidak dihapus)
- `OVER_DELIVERED` ditambah ke `FormStatus` enum (bukan migration — status disimpan sebagai JSON string)
- Migration `add_*` tidak dibuat terpisah — field `parent_item_id` digabung ke `create_sales_order_items_table` (sistem belum production, akan `migrate:fresh`)

## 6. Catatan Domain — Asimetri vs Purchase

Purchase Dual Flow membutuhkan `is_valuated=false` (pending SLE) dan `allocated_qty` karena **cost barang baru diketahui dari Invoice (harga beli)**. Di Sales kebalikannya — **cost/COGS sudah dikunci FIFO saat DeliveryNote approve** (tersimpan di `valuation_rates`), sedangkan Invoice hanya soal harga jual (AR/income). Oleh karena itu:

- **AC13**: DeliveryNote SLE selalu langsung `is_valuated=true` (tidak pernah pending)
- **AC14**: SalesInvoice approve tidak pernah membuat, men-split, atau memvaluasi SLE
- **AC15**: Tidak ada `allocated_qty`, tidak ada `updatePendingSLEs`, tidak ada koreksi `stock_queue` dari sisi Sales Invoice

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 32 | Urutan baris barang hasil geser disimpan. Berlaku untuk semua dokumen yang memakai tabel barang, termasuk pembelian. | Geser jalan di layar tetapi urutannya hilang | V-04 | Selesai 26 Desember 2026. Kolom `position` diisi server pada Sales Order, Internal Order, Quotation, Sales Invoice, Delivery Note, Purchase Request, Purchase Order, Purchase Receipt, Purchase Invoice, Stock Entry, Work Order, dan suku cadang servis aset. |
| - | Sales Order sewa boleh ditagih berkali-kali per periode: `billed_quantity` tidak membatasi faktur sewa (lihat `asset-rental-migration` Requirement 4.3 dan 4.4). | Satu baris sewa ditagih per periode, bukan per kuantitas | laporan no. 24 | Selesai 26 Desember 2026 |

## Perbaikan temuan QA e2e, 29 Desember 2026

Kodenya sudah diubah. Data lama tidak dimigrasikan.

- SAL-2: `delivered_quantity` baris Sales Order dan Internal Order disimpan dalam satuan baris pesanan. Kuantitas Delivery Note dikonversi (qty x faktor baris DN / faktor baris pesanan) saat approve, batal, retur, cek toleransi, dan sinkron SO. Stok dan reservasi tetap satuan stok.

### Keputusan pemilik produk 29 Desember 2026

Disetujui pemilik produk: `billed_quantity` baris SO disimpan dalam satuan baris SO, sama dengan qty kirim. Diterapkan penuh 31 Desember 2026: approve dan batal Sales Invoice, cek toleransi tagihan, dan retur ikut mengonversi (`returned_quantity` tetap satuan baris faktur asal). Data lama tidak dihitung ulang.

Sinkron baris dan Mark Done SO (29 Desember 2026, temuan teknis): hanya faktur dan pengiriman yang sudah disetujui yang dihitung, dikurangi retur yang disetujui; Rincian di spek `purchase-dual-flow` butir 11. Sinkron tidak memecah baris (keputusan pemilik produk 30 Desember 2026, FR5).

## Perbaikan temuan QA e2e, 31 Desember 2026

Berlaku juga untuk Purchase Invoice. Data lama tidak dimigrasikan.

- W5B-11: faktur dengan retur aktif apa pun (menunggu persetujuan atau sudah disetujui, termasuk faktur overdue) tidak bisa dibatalkan, seperti Delivery Note (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim); retur atas faktur batal ditolak saat diajukan dan disetujui.
- SAL-3, PUR-11: retur memakai pelanggan/pemasok dan mata uang faktur asal; pajak baris sama dengan baris asal (tarif mengikuti tanggal retur); harga dan nilai bersih per baris tidak boleh melebihi baris asal (toleransi pembulatan 2 satuan terkecil mata uang). Harga retur boleh lebih rendah dari asal, tidak boleh lebih tinggi (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim).
- W11C-14: faktur yang merujuk pesanan bermata uang lain ditolak saat disimpan dan diajukan. Ini menggantikan konversi nilai lintas mata uang pada cek toleransi saat simpan; konversinya tetap ada untuk data lama saat approve. Penolakan beda mata uang disetujui, termasuk penggantian tiga test lama (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim).
- PUR-7, SAL-18: submit dan persetujuan otomatis satu transaksi; persetujuan yang gagal meninggalkan draft tanpa nomor resmi.

- Update Sales Invoice, Purchase Invoice, Sales Order, atau Purchase Order tanpa `payment_schedules` mempertahankan termin dan menghitung ulang jumlahnya dari `invoice_portion`.

## Perbaikan temuan QA e2e, 31 Desember 2026

- SAL-26, W5B-12: pengajuan Sales Order dan Internal Order menjumlah kebutuhan semua baris dengan barang dan gudang yang sama sebelum dibandingkan dengan stok siap. Baris jasa Internal Order tidak diperiksa dan tidak dicadangkan.
- SAL-1: status kirim SO dinilai per baris barang stok dan aset; baris jasa tidak dihitung, dan kelebihan satu baris tidak menutup kekurangan baris lain. SO yang tidak punya baris stok atau aset tidak punya status kirim (butir berikut).
- Pesanan jasa saja (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: pola ERPNext, jasa tidak pernah punya Delivery Note): Sales Order yang seluruh barisnya jasa (tanpa barang stok dan tanpa aset) hanya punya status tagihan, sejak disetujui. Status kirim lama dibuang saat status dihitung ulang. SO itu tetap bisa difaktur, ditandai Selesai, dan dibuka lagi. Pada Tandai Selesai, baris jasa (juga di SO campuran) boleh ditagih tanpa dikirim; yang dikirim melebihi ditagih tetap menahan. Baris jasa di luar SO tidak mengubah aturan ini. Internal Order yang seluruh barisnya jasa juga tidak punya status kirim; statusnya `approved` (pilihan implementasi, karena Internal Order tidak punya status tagihan).
- GAPB-21 (mengikuti pola ERP lazim, 31 Desember 2026; alasan: retur sewa bukan kelebihan kirim): sesudah sewa diretur, status SO sewa kembali Delivered, bukan Over Delivered. `delivered_quantity` tidak diubah.
- SAL-25 (mengikuti pola ERP lazim, 31 Desember 2026; alasan: pola "Closed" ERPNext): Tandai Selesai melepas sisa reservasi SO; SO yang belum dikirim dan belum difaktur tetap boleh ditandai Selesai. Buka Kembali mencadangkan lagi sisa kirimnya. Retur dan pembatalan dokumen lama atas SO Selesai tidak membuat reservasi baru.
- W5B-10: baris retur Delivery Note harus menunjuk baris pesanan yang sama dengan baris Delivery Note asalnya.
- W11A-7: baris Sales Order hasil impor dari Work Order menyimpan rujukan ke baris Work Order itu. Barangnya harus sama dan Work Order-nya masih berlaku; jumlahnya ikut batas kuantitas Work Order saat ajukan dan setujui, bersama Sales Order yang dibuat langsung dari Work Order.
- Rujukan Work Order pada baris Sales Order mengikuti sumber header (31 Desember 2026): rujukan baru harus terlihat pengguna (Aturan Cabang), dan status Work Order diperiksa lagi saat ajukan dan setujui.

## Aturan tambahan, 31 Desember 2026

- Stok tersedia pada form Sales Order (`itemVariants.info`) hanya untuk pengguna berizin lihat Item Variant atau berizin buat/ubah Sales Order (403), dan hanya untuk gudang di cabang yang boleh dipakai pengguna (404).

## Perbaikan 1 Januari 2027 (QA sev 2/1)

- Cabang pelanggan pada Sales Order dan Sales Invoice harus milik pelanggan itu; cabang nonaktif hanya ditolak sebagai pilihan baru, sedangkan cabang yang sudah tersimpan pada dokumen itu, faktur yang diretur, atau pesanan sumbernya tetap boleh (W5A-18).
- Termin Sales Order yang diisi harus genap 100% saat diajukan (SAL-U3).
- Satuan baris harus satuan milik barangnya (CRM-14).

## Keputusan 1 Januari 2027 (disetujui pemilik produk)

- SAL-U3: termin yang jatuh temponya sebelum tanggal Sales Order ditolak saat simpan dan saat ajukan (dibandingkan per hari perusahaan).
- GAPB-11: saat tanggal dokumen diubah di form SO, PO, Sales Invoice, atau Purchase Invoice, semua jatuh tempo termin (termasuk tanggal diskonnya) digeser sebesar selisih hari; yang kosong tetap kosong. Tanggal yang dikosongkan lalu diisi lagi dihitung dari tanggal terakhir yang terisi.
- K-b5: Delivery Note dari Internal Order dan Work Order internal hanya menerima cabang tujuan yang merupakan cabang perusahaan aktif; cabang yang sudah tersimpan pada dokumen atau Delivery Note yang diretur tetap boleh.
- W10A-10: centang "Using Transit" di Stock Entry disembunyikan dan nilai kiriman diabaikan sampai alur transit ada.

## Perbaikan temuan review (2 Januari 2027)

- Retur Delivery Note boleh masuk gudang lain; reservasi pesanan dipulihkan di gudang baris pesanan (sejalan W10A-2), paling banyak sebesar sisa pesanan yang belum dicadangkan. Jumlahnya dicatat di baris retur (termasuk nol) dan pembatalan retur melepas persis itu. Buka Kembali memegang lagi seluruh sisa kirim, termasuk barang yang sudah diretur, jadi catatan di baris retur disetel ulang sebesar bagian yang dipegang itu; pembatalan retur sesudahnya kembali menyisakan jumlah yang belum dikirim. Bila ada beberapa retur, pelepasannya paling banyak sebesar kelebihan reservasi atas sisa kirim pesanan, retur mana pun yang dibatalkan lebih dulu. Retur lama tanpa catatan dilepas dari gudang retur, tempat reservasinya dulu dipulihkan.
- Baris jasa Asset Service tidak bisa diretur: ditolak saat simpan dan setujui, dan tidak diisikan saat retur dibuat dari Delivery Note asal. Pilihan "Return Against" di form masih memuat barisnya; pengguna menghapusnya sebelum simpan.
- Status tagih SO dinilai per baris, sama dengan status kirim (SAL-1): kelebihan tagih satu baris tidak menutup kekurangan baris lain (FR8).
- Baris retur Sales Invoice mewarisi tautan baris Sales Order dari baris faktur asal bila tidak dikirim; tautan yang berbeda ditolak, juga saat ajukan dan setujui.
- Satuan baris Sales Invoice dari Sales Order dicocokkan dengan barang baris pesanan, juga pada retur (CRM-14).
- Ringkasan cetak Sales Order memuat Subtotal, Potongan (sebelum pajak), Pajak, Pajak Dipotong (bila ada, sebagai informasi), dan Grand Total. Cetak Quotation spare part memakai label "Tax" untuk pajak penambah dan baris "Withholding Tax (Info)" bila ada pajak potong. Templat tersimpan hanya diubah bila belum diubah pengguna.
