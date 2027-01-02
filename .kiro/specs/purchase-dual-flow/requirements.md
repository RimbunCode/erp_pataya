# Requirements: Purchase Dual Flow

## 1. Ringkasan

Purchase Order memiliki 2 alur approval yang mungkin terjadi:

- **ALUR-1**: PO → PurchaseReceipt → PurchaseInvoice
- **ALUR-2**: PO → PurchaseInvoice → PurchaseReceipt

PurchaseReceipt dan PurchaseInvoice dapat dibuat >1 per PO.
PurchaseReceipt tidak perlu field harga — harga diambil dari Invoice/PO saat valuasi.
Over/under receipt/bill diizinkan tanpa error.

## 2. Functional Requirements

### FR1: PurchaseReceipt Tanpa Harga

PurchaseReceiptItem **tidak boleh** memiliki field rate/harga.
Harga ditentukan saat `onApproved()`:

| Kondisi | Sumber Rate |
|---------|-------------|
| Belum ada Invoice (ALUR-1) | Rate diperoleh dari PurchaseOrderItem (rate PO) |
| Sudah ada Invoice (ALUR-2) | Rate dari InvoiceItem (rate invoice), pecah per invoice |

**Acceptance:**
- Saat create receipt via UI/API, field rate tidak ada
- `onApproved()` tetap bisa menghitung nilai stock walau tanpa rate di input

### FR2: SLE Pending & Split Valuasi

Saat PurchaseReceipt di-approve, StockLedgerEntry (SLE) dibuat dengan aturan:

**ALUR-1 (Receipt duluan, belum ada Invoice):**
```
SLE: qty_change = +qty, change_in_stock_value = 0, is_valuated = false
GL: TIDAK dibuat saat Receipt approve
```
SLE menunggu valuasi. Saat Invoice approve nanti, SLE di-update.

**ALUR-2 (Invoice duluan, Receipt kemudian):**
```
SLE: qty_change = +qty, change_in_stock_value = rate_invoice × qty, is_valuated = true
GL: Debit Stock Asset / Credit SRNB (dengan rate invoice)
```

**SLE Split** — Jika ada >1 invoice dengan rate berbeda untuk 1 PO item:
```
Invoice #1: rate=4500, qty=30  → SLE#1: rate=4500, qty=30, valuated
Invoice #2: rate=6500, qty=20  → SLE#2: rate=6500, qty=20, valuated
Sisa receipt: qty=5            → SLE#3: qty=5, rate=PO, valuated (over)
```
Allokasi ke invoice tertua dulu (FIFO by date).

**Field baru di StockLedgerEntry:** `is_valuated` (boolean, default false)

### FR3: GL Accounting Dua Alur

**ALUR-1 (PO→Receipt→Invoice):**
```
[Receipt]  → SLE qty-only, NO GL
[Invoice]  → Debit Stock Asset / Credit SRNB  (rate invoice)
           → Debit SRNB / Credit AP            (rate invoice)
           → Update SLE: isi change_in_stock_value, valuation_rate
```

**ALUR-2 (PO→Invoice→Receipt):**
```
[Invoice]  → Debit SRNB / Credit AP  (rate invoice, seperti sekarang)
[Receipt]  → Debit Stock Asset / Credit SRNB  (rate invoice)
           → Buat SLE dengan valuasi penuh
```

**Return (credit note/debit note):**
- Reverse entry: Debit SRNB, Credit AP (untuk return invoice)
- Reverse SLE: quantity_change = -qty (untuk return receipt)

### FR4: Tracking Quantity

PurchaseOrderItem memiliki field yang diupdate otomatis:
- `received_quantity` → ditambah saat setiap Receipt approve, dalam satuan baris PO (29 Desember 2026)
- `billed_quantity` → ditambah saat setiap Invoice approve
- `unreceived_quantity` = quantity - received_quantity (computed)
- `unbilled_quantity` = quantity - billed_quantity (computed)

Field computed BOLEH negatif (over-bill diizinkan; over-receipt hanya dalam `over_receipt_tolerance_percent`, kosong = 0, diubah 29 Desember 2026).
Penambahan kumulatif — jika receipt=55 di PO qty=50, received=55.

### FR5: Sync Items

Tombol **Sync** di halaman Show PO. Sinkron **tidak memecah baris** dan tidak mengubah qty atau harga pesanan (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim):

1. Yang dibaca hanya faktur dan penerimaan yang berlaku (lihat "Perbaikan temuan QA e2e")
2. Baris PO, `received_quantity`, dan `billed_quantity` tetap di baris itu; dokumen turunan tetap menunjuk baris yang sama
3. Harga faktur yang berbeda dari harga pesanan **tidak** menimpa harga pesanan, termasuk bila hanya ada satu harga; selisih harga ditampilkan di tabel qty halaman rincian (kolom "Harga Faktur Berbeda": harga faktur berlaku per satuan baris pesanan, sebelum diskon; faktur bermata uang lain tidak dibandingkan). Harga faktur hanya diisi bagi pengguna yang berizin baca Purchase Invoice (bila izinnya hanya milik sendiri, hanya faktur buatannya) dan hanya dari faktur yang lolos aturan cabang daftar faktur; selain itu kolomnya menampilkan `-`, sama seperti bila tidak ada selisih
4. Pajak (himpunan `tax_id` dan `tax_rate`) mengikuti faktur bila semua faktur baris itu sama; gudang (`target_warehouse_id`) mengikuti penerimaan bila semuanya sama. Bila berbeda-beda, tidak diubah. Keputusan pemilik produk 30 Desember 2026: sinkron tetap mengubah pajak dan gudang bila semua dokumennya sama. Saat gudang berubah, `incomings` pesanan untuk sisa qty ikut pindah ke gudang baru, dan pembatalan dokumen yang sudah ada mengembalikannya ke gudang baru
5. Total PO dan termin pembayaran dihitung ulang hanya bila pajak berubah

**AUDIT TRAIL:** ModelConnection dengan data `{type: "items_sync", items: [...]}`

Kolom `parent_item_id` tetap ada tetapi tidak lagi diisi.

### FR6: Mark Done

Tombol **Mark Done** di halaman Show PO. Fungsi:

1. **Validasi**: untuk setiap PO item, qty diterima == qty ditagih (keduanya dalam satuan baris PO, toleransi 0,0001); qty diterima mencakup barang pengganti (`replaced_quantity`). Barang di luar PO yang berdiri sendiri, per barang dalam satuan dasar: barang stok dan aset tetap harus sama qty diterima dan difaktur; non-stok lain (jasa, ongkir) hanya tidak boleh diterima melebihi yang difaktur (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim, dan data aset baru dibuat saat penerimaan disetujui)
2. Jika ada mismatch → **toast warning** daftar item yang tidak match:
   ```
   {item_name, received_qty, billed_qty}
   ```
   Dikirim sebagai satu string JSON pada `mismatches`, didahului pesan terbaca pada `status`, karena Inertia hanya meneruskan pesan pertama tiap key (30 Desember 2026)
3. Jika semua match → jalankan `syncItems()` → status PO = COMPLETED

**Syarat Mark Done** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk): ditolak selama masih ada penerimaan atau faktur berstatus draft atau menunggu persetujuan atas PO itu, dengan daftar dokumennya. Retur draft tidak menahan, karena retur tetap boleh sesudah Selesai (disetujui pemilik produk 30 Desember 2026). Barang di luar PO ikut dihitung per barang, dari penerimaan berdiri sendiri dan faktur tanpa baris PO yang headernya menunjuk PO itu (keduanya dikurangi retur). Barang stok dan aset tetap: diterima harus sama dengan difaktur, dua arah (alasan: pola ERP lazim, dan data aset baru dibuat saat penerimaan disetujui). Non-stok lain (jasa, ongkir): faktur tidak perlu penerimaan, tetapi yang diterima belum difaktur menolak Mark Done (disetujui pemilik produk 30 Desember 2026), dan barang pengganti (`replaces_purchase_order_item_id`) dihitung sebagai diterima pada baris PO yang digantikan sebesar `replaced_quantity` (dikurangi retur).

Mark Done dan Sinkronkan Item hanya untuk PO yang sudah diajukan dan masih berlaku: draft, menunggu persetujuan, ditolak, dan batal ditolak server dan tombolnya disembunyikan (temuan uji browser RT33-2, 30 Desember 2026). `submitted_at` diisi sekali, saat dokumen pertama kali bukan draft; simpan berikutnya tidak menggesernya.

**Buka kembali** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; pola Re-open ERPNext): PO berstatus COMPLETED punya tombol "Buka Kembali", memakai dialog konfirmasi dan pesan sukses yang sama dengan Mark Done (izin `write` dan aturan cabang sama dengan Mark Done). Header dikunci, status dua dimensi dihitung ulang dari qty baris, dan dicatat di ModelConnection (`reference_type` `reopen`). Pilihan implementasi (bukan butir keputusan pemilik produk): hasil sinkron Mark Done (pajak, gudang beserta reservasinya, total, termin) tidak dikembalikan, karena Mark Done tidak mengubah qty atau harga, nilai itu mengikuti dokumen yang berlaku, dan nilai lama tidak disimpan utuh.

**PO Selesai menolak dokumen baru** (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim "Closed" di ERPNext, sehingga "Selesai" tidak berubah diam-diam sesudah cocok): Purchase Receipt dan Purchase Invoice baru atas PO berstatus COMPLETED ditolak saat simpan, ajukan, dan setujui, dan PO itu tidak ditawarkan di pilihan, prefill, atau tombol buat. Retur dan pembatalan dokumen lama tetap boleh. Status COMPLETED pada PO hanya ditulis Mark Done.

**Edge case validasi:**
- Over-receipt (receipt=55, PO=50): Wajib ada invoice dengan qty=55 juga
- Over-bill (invoice=60, PO=50): Wajib ada receipt dengan qty=60 juga
- Under (receipt=30, invoice=30): ✅ valid, PO COMPLETED

### FR7: Over/Under Visual Indicators

Di halaman Show PO, untuk setiap item:
- `Δ receipt` = received_quantity - quantity → positif=hijau(over), negatif=merah(under)
- `Δ bill` = billed_quantity - quantity → positif=hijau(over), negatif=merah(under)
- **Chip status** per item: Over-receipt / Under-receipt / Over-bill / Under-bill / Match

Tombol Sync & Mark Done muncul di header.

### FR8: Status PO Baru

Tambah status untuk PurchaseOrder:

| Status | Kondisi |
|--------|---------|
| `TO_RECEIVE` | semua baris received_qty == 0 (existing) |
| `PARTIALLY_RECEIVED` | ada yang diterima dan ada baris dengan received_qty < quantity |
| `RECEIVED` | tiap baris received_qty == quantity (toleransi 0,0001) |
| `OVER_RECEIVED` | tidak ada baris kurang dan ada baris received_qty > quantity |
| `TO_BILL` | semua baris billed_qty == 0 (existing) |
| `PARTIALLY_BILLED` | ada yang ditagih dan ada baris dengan billed_qty < quantity |
| `BILLED` | tiap baris billed_qty == quantity (toleransi 0,0001) |
| `OVER_BILLED` | tidak ada baris kurang dan ada baris billed_qty > quantity |
| `COMPLETED` | via Mark Done, receipt==invoice, semua item match |

Status terima dan tagih dinilai per baris, bukan dari jumlah lintas baris (2 Januari 2027, perbaikan temuan review).

## 3. Non-functional Requirements

| NFR | Deskripsi |
|-----|-----------|
| NFR1 | Semua database operation di `DB::transaction` |
| NFR2 | Sync & Mark Done menggunakan `lockForUpdate` untuk cegah race condition |
| NFR3 | GL tidak berubah retroaktif — sync hanya update data PO |
| NFR4 | ModelConnection audit trail untuk semua sync & mark done |

## 4. Acceptance Criteria

| AC | Deskripsi |
|----|-----------|
| AC1 | Receipt approve tanpa invoice: SLE dibuat tanpa valuasi, GL tidak dibuat |
| AC2 | Invoice approve setelah receipt: SLE di-update, GL Stock+SRNB+AP dibuat |
| AC3 | Invoice approve tanpa receipt: GL SRNB+AP dibuat, SLE tidak dibuat |
| AC4 | Receipt approve setelah invoice: SLE+GL Stock/SRNB dibuat dengan rate invoice |
| AC5 | >1 invoice per PO item: SLE split per rate invoice |
| AC6 | >1 receipt per PO item: received_quantity akumulasi |
| AC7 | Sync: baris tidak dipecah; qty dan harga pesanan tetap (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: pola ERP lazim) |
| AC8 | Sync: pajak dan gudang mengikuti dokumen hanya bila semuanya sama (keputusan pemilik produk 30 Desember 2026); FK dokumen turunan tidak berubah |
| AC9 | Mark Done: validasi gagal → toast warning |
| AC10 | Mark Done: validasi sukses → sync + status COMPLETED |
| AC11 | Over-receipt hanya dalam toleransi (kosong = 0): status OVER_RECEIVED; di atas toleransi ditolak (diubah 29 Desember 2026, disetujui pemilik produk) |
| AC12 | Over-bill: status OVER_BILLED, tidak ada error |

## 5. Constraints

- PurchaseReceiptItem tidak boleh ditambah field harga
- Tidak mengubah struktur PurchaseInvoice yang sudah ada
- Status PO tetap backward-compatible (existing status tidak dihapus)
- SLE tetap polymorphic (referenceable ke PurchaseReceipt)
- Migration `add_*` tidak dibuat terpisah — field baru digabung ke `create_*` (sistem belum production)

## 6. stock_queue Enrichment

Setiap entry `stock_queue` di tabel `stocks` wajib menyimpan metadata:

```json
{
  "rate": 4500,
  "quantity": 30,
  "is_valuated": false,
  "sle_id": "01JXXXXX",
  "receipt_item_id": "01JYYYYY"
}
```

**Acceptance:**
- AC13: Saat Receipt approve, setiap queue entry mengandung `sle_id`, `is_valuated`, `receipt_item_id`
- AC14: Saat Invoice approve (ALUR-1), koreksi queue dilakukan via lookup `sle_id` — bukan heuristik by rate
- AC15: Entry yang sudah tervaluasi memiliki `is_valuated: true` di queue

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 30 | Barang diterima yang melebihi faktur dinilai dengan harga PO bersih sesudah diskon baris (diubah 26 Desember 2026, I-8). `requirements.md` FR2 dan `design.md` berlaku; `tasks.md` butir 11 diubah. Faktur susulan atas kelebihan itu tidak menulis kartu stok atau jurnal stok lagi; selisih harga faktur dan harga PO tetap di akun SRNB. Faktur yang disetujui sesudah barang datang menaikkan `allocated_qty` sebesar porsi atas barang yang sudah datang, sehingga penerimaan berikutnya hanya memakai harga faktur untuk porsi yang belum datang (29 Desember 2026, mengikuti keputusan ini). Kartu stok selalu bersatuan stok: qty faktur dan PO dikali faktor konversinya dan harganya dibagi faktor yang sama (temuan review, 26 Desember 2026). | Tiga dokumen saling bertentangan | catatan QA W10A | Selesai 26 Desember 2026 |
| I-8 | Kelebihan terima dinilai harga PO bersih (sesudah `discount_amount` baris PO), per satuan stok, sama dengan cara faktur menilai stok. Mempertegas keputusan 30. | Harga kotor membuat stok bernilai lebih tinggi daripada yang akan ditagih | temuan review | Selesai 26 Desember 2026 |

## Perbaikan temuan QA e2e, 29 Desember 2026

Kodenya sudah diubah. Data lama tidak dimigrasikan.

- PUR-1: `received_quantity` baris PO disimpan dalam satuan baris PO, sama dengan `quantity` (2 lusin diterima = 2, bukan 24). Stok, kartu stok, dan `incomings` tetap satuan stok. Status terima memakai toleransi 0,0001. Sinkron PO, Mark Done, dan `received_quantity` Purchase Request mengonversi satuan yang sama. PO lama bersatuan bukan dasar masih menyimpan angka satuan stok.
- W11B-3: Purchase Invoice hanya menilai kartu stok milik baris receipt dari PO Item yang ditagih (`receipt_item_id` pada snapshot antrean), bukan semua baris dengan barang yang sama.
- PUR-21: penerimaan susulan hanya dinilai dari faktur yang tidak dibatalkan dan bukan retur. Bila tidak ada faktur seperti itu, penerimaan mengikuti ALUR-1 walau `billed_quantity` masih lebih dari 0.
- PUR-22: retur Purchase Receipt hanya menjurnal nilai layer yang sudah dibukukan (`is_valuated`). Retur sebelum ditagih tidak berjurnal. Faktur sesudahnya tidak menilai kuantitas yang sudah diretur; selisihnya tetap di akun SRNB sampai ada retur faktur.

### Keputusan pemilik produk 29 Desember 2026

Disetujui pemilik produk.

1. `billed_quantity` baris PO disimpan dalam satuan baris PO, sama dengan qty terima. Alasan: status dan sisa tagih membandingkannya dengan `quantity`. Cek toleransi (simpan dan approve) membandingkan dalam satuan yang sama. Data lama tidak dimigrasikan.
2. Pembatalan Purchase Invoice mengembalikan kartu stok yang dinilainya ke harga penerimaan (`is_valuated` false), jadi sisa stoknya kembali ke harga itu; barang yang sudah keluar tidak diubah saat faktur dibatalkan (bila pengeluarannya kemudian dibatalkan atau diretur, lihat keputusan 30 Desember 2026 butir 5). Berlaku untuk penerimaan yang mendahului faktur. Jejaknya di `stock_return_applications`; faktur yang disetujui sebelum 29 Desember 2026 tidak dibalik. Penerimaan yang datang sesudah faktur: lihat butir 4.
3. Retur Purchase Receipt atas stok yang layer asalnya sudah habis dibiarkan seperti sekarang (dinilai harga PO dan dijurnal).
4. Penerimaan yang datang sesudah faktur (ALUR-2): pembatalan faktur menilai ulang sisa stok penerimaan itu dari harga faktur ke harga pesanan (neto diskon baris, mata uang dasar). Barang yang sudah keluar tidak diubah saat faktur dibatalkan (lihat keputusan 30 Desember 2026 butir 5). Barang pengganti dan barang bebas tidak punya harga pesanan, jadi tidak diubah.
5. Koreksi nilai dijurnal otomatis lewat Posting Engine (aturan Purchase Receipt), akun peran `stock`, `cost_of_goods_sold`, dan `stock_received_but_not_billed`, bersumber penerimaannya, `posting_key` berakhiran `price_correction:{id faktur}`, bertanggal hari pembatalan; periode tertutup menolak pembatalan. Selisih harga atas barang yang sudah terpakai/terjual masuk HPP, tidak tertinggal di persediaan atau SRNB; barang yang diretur ke pemasok atau dipindah gudang tidak dihitung terpakai.
   - ALUR-2: stok sebesar selisih sisa, HPP sebesar selisih barang terpakai, lawan SRNB. Nilai ulang dicatat sebagai baris kartu stok baru tanpa kuantitas.
   - ALUR-1: porsi yang sudah keluar tetap kartu stok bernilai harga faktur (baris dipecah); stok didebit lagi sebesar itu karena void jurnal faktur menghapus debitnya, SRNB dikredit pada harga pesanan, selisih ke HPP. Barang bebas dan barang pengganti tidak dikoreksi HPP-nya (tidak punya harga pesanan sendiri). Porsi yang tersisa kembali belum dinilai dan dinilai faktur pengganti.

Pola ERP yang diikuti: SAP MR8M (pembalikan hanya menyentuh stok sebesar yang masih tersedia; nilai barang yang sudah keluar tidak masuk persediaan) dan ERPNext (nilai ulang lewat entri baru). Barang yang sudah keluar tetap di HPP selama dokumen pengeluarannya berlaku. Berbeda dari pola itu: jurnal faktur yang dibatalkan tetap di-void, bukan dibalik (D-13), dan kartu stok ALUR-1 diubah di tempat.

6. Pembatalan Purchase Invoice (bukan retur) mengembalikan `billed_quantity` baris PO dan baris receipt sebanyak yang dicatat saat approve (`return_billing_applications`, termasuk yang ditambah penerimaan susulan untuk item bebas), dikurangi bagian yang sudah dibalik retur aktif. Faktur yang disetujui sebelum 29 Desember 2026 tidak punya jejak.
7. Retur dan transfer yang sudah ada saat faktur menilai stok tidak dihitung lagi saat faktur itu dibatalkan.
8. `received`/`billed`/`delivered`/`returned_quantity` ditulis dengan 6 desimal dan dirapatkan ke 0 atau `quantity` bila selisihnya di bawah 0,0001.
9. `items.*.unit.id` pada Purchase Invoice, Purchase Receipt, dan Delivery Note harus satuan milik barang barisnya.

Batasan yang diterima (keputusan pemilik produk 29 Desember 2026, disetujui pemilik produk): PO lama bersatuan bukan dasar masih menyimpan qty terima dalam satuan stok dan tidak dimigrasikan, karena data produksi belum ada.

Batasan lain: bila harga faktur pengganti berbeda dari harga pesanan, selisihnya tertinggal di SRNB; barang yang dipindah gudang tetap pada harga faktur; taksiran ALUR-1 memakai harga PO kotor, sehingga selisih HPP memuat diskon baris faktur.

Perbaikan mengikuti keputusan 30 dan butir 6 (29 Desember 2026, temuan teknis, bukan keputusan pemilik produk baru):

10. Faktur yang disetujui sesudah penerimaan menaikkan `allocated_qty` baris faktur (satuan faktur) sebesar porsi atas barang yang sudah datang, termasuk yang sudah dinilai harga PO (keputusan 30). Alasan: porsi itu tidak boleh menilai penerimaan berikutnya pada harga faktur. Revisi (amend) mulai dari 0.
11. Sinkron dan Mark Done PO dan SO hanya menghitung faktur, penerimaan, dan pengiriman yang berlaku (sudah disetujui: `unpaid`/`partially_paid`/`paid`/`overdue`, `received`, `delivered`, atau `returned`; draft, menunggu persetujuan, ditolak, dan batal tidak), dikurangi retur yang berlaku atas baris itu (`EffectiveLines`). Pola ERP lazim: hanya dokumen yang sudah diposting membentuk qty tertagih/diterima/terkirim.
12. Penilaian dan pembatalan faktur menghitung semua entri antrean milik kartu stok itu di semua gudang, termasuk yang terpisah atau pindah gudang karena retur Delivery Note (30 Desember 2026, perbaikan bug). Stok sisa di gudang lain dinilai ulang dan tidak dihitung terpakai. Transfer gudang tidak membawa layer itu (butir 5).
13. Saldo kartu stok (`balance_stock_value`) ikut bergeser pada setiap putaran batal faktur lalu faktur pengganti (30 Desember 2026, perbaikan bug). Batas yang diketahui: snapshot yang memuat entri belum dinilai dan sudah dinilai sekaligus untuk satu kartu stok (mis. pengeluaran atas barang belum dinilai yang dibatalkan sesudah faktur) tidak dijamin; antrean dan jurnal tidak terpengaruh.

Batas butir 10: barang yang diretur sesudah ditagih lalu diterima lagi dinilai harga PO.

### Keputusan pemilik produk 30 Desember 2026

Disetujui pemilik produk, alasan: pola ERP lazim.

1. Sinkron PO dan SO tidak memecah baris pesanan. Qty dan harga pesanan tetap; qty terima, kirim, dan tagih tetap di baris itu. Selisih harga hanya ditampilkan.
2. Harga pesanan juga tidak ditimpa bila hanya ada satu harga faktur yang berbeda.
3. Sinkron tetap mengubah pajak dan gudang pesanan bila semua dokumennya sama (FR5 langkah 4).
4. Sinkron SO tetap memindahkan reservasi walau stok bebas gudang tujuan tidak cukup. Sengaja berbeda dari cek stok saat pengajuan SO (spek `sales-dual-flow` FR5 langkah 4).
5. Pembatalan Delivery Note atau Stock Entry keluar (`item_issue`, `item_consumption`), dan retur Delivery Note (juga pembatalan retur itu), ikut membalik porsi koreksi HPP (`price_correction`) miliknya, sehingga urutan batal (faktur dulu atau pengeluaran dulu) tidak mengubah HPP dan nilai kartu stok. Retur hanya membalik porsi qty yang diretur. Berlaku hanya bila faktur yang menilai barang itu sudah dibatalkan sesudah barangnya keluar.
   - Layer yang kembali memakai harga hasil koreksi (harga pesanan), bukan harga faktur yang batal.
   - Jurnal: stok dikredit dan HPP didebit sebesar (harga faktur - harga pesanan) x qty yang kembali; SRNB tidak berubah. Bersumber penerimaannya, `posting_key` berakhiran `price_correction:{id faktur}:{id dokumen keluar}`, bertanggal hari pembatalan; periode tertutup menolak pembatalan. Kartu stok mendapat baris nilai ulang tanpa kuantitas.
   - `item_transfer` tidak termasuk: barang yang dipindah tidak pernah dihitung terpakai.
   - ALUR-1, faktur dibatalkan lebih dulu: unit yang kembali tercatat bernilai harga pesanan (lawan SRNB), bukan belum dinilai, karena faktur pengganti bisa sudah disetujui. Bila pengeluaran dibatalkan lebih dulu, unit itu kembali belum dinilai. HPP sama pada kedua urutan.
   - Retur tidak membuat jurnal `price_correction` atau baris nilai ulang: layer kembali pada harga pesanan, dan jurnal retur memakai harga layer itu. Pembatalan retur membalik jurnal itu.
   - Retur yang dibuat sebelum faktur dibatalkan memakai harga faktur; pembatalan faktur memperlakukannya sebagai sisa stok (ALUR-2: dinilai ulang ke harga pesanan; ALUR-1: kembali belum dinilai).
   - Membatalkan retur seperti itu sesudah faktur dibatalkan tetap bisa: unitnya keluar lagi dengan koreksi `price_correction:{id faktur}:{id retur}` (ALUR-2: stok lawan HPP sebesar selisih; ALUR-1: porsi itu pindah dari kartu stok belum dinilai ke kartu stok harga faktur, SRNB pada harga pesanan). Hasilnya sama dengan membatalkan retur lebih dulu.
   - Pengecualian (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk): membatalkan retur tetap ditolak untuk (a) barang bebas dan barang pengganti ALUR-1, karena tidak punya harga pesanan, dan (b) unit yang sudah dinilai faktur pengganti; batalkan faktur pengganti lebih dulu.
6. `received_quantity` baris Purchase Request dihitung sesudah penerimaan (atau pembatalannya) commit, dalam transaksi sendiri yang mengunci header PR, sehingga penerimaan bersamaan dari PO berbeda tidak saling menimpa dan baris PO lain tidak ikut dikunci (keputusan pemilik produk 30 Desember 2026, disetujui pemilik produk; alasan: menutup risiko temuan review). Bila hitungan itu gagal sesudah dicoba ulang, penerimaan tetap tersimpan, kegagalannya dicatat di log, dan angka di Purchase Request basi sampai penerimaan atau pembatalan berikutnya untuk PO itu. Aturan yang sama berlaku pada penanda `order` sumber Sales Order (30 Desember 2026).
7. `ordered_quantity` baris Purchase Request dihitung dengan cara yang sama (sesudah commit, header PR dikunci) saat PO disetujui, ditolak, atau dibatalkan, dari PO yang masih berlaku saja (keputusan pemilik produk 31 Desember 2026; alasan: pola ERP lazim). Bila hitungan gagal, aksinya tetap tersimpan dan angkanya basi sampai peristiwa PO berikutnya.

## Perbaikan temuan QA e2e, 31 Desember 2026

- W10A-2: `incomings` PO dipegang gudang baris PO. Penerimaan ke gudang lain melepasnya di gudang baris PO; retur dan pembatalannya memulihkan di gudang yang sama. `incoming_released` disimpan dalam satuan stok gudang itu. Data lama diperbaiki migrasi `2026_12_31_200001` (boleh dijalankan ulang): `incomings` PO terdampak disetel ke sisa barisnya per gudang.
- W5B-4: baris PO pada Purchase Invoice harus milik PO faktur dan pemasok yang sama; diperiksa saat simpan, ajukan, dan setujui. Pemasok baris PO tetap diperiksa pada faktur tanpa PO di header.
- W5B-5: sumber baris Purchase Order hanya baris Purchase Request, Work Order, suku cadang servis aset, Sales Order, atau Internal Order yang ada dan barangnya sama; sumber baris Purchase Request sama, tanpa baris Purchase Request. Dokumen induk sumber, jenis apa pun, harus di cabang yang boleh dipakai pengguna (`BranchAccess::canSwitchTo`; pengguna cabang utama bebas), dijawab sama dengan baris yang tidak ada (mengikuti pola ERP lazim dan Aturan Cabang, 31 Desember 2026; diperluas 2 Januari 2027, perbaikan temuan review). Persetujuan Purchase Request dengan sumber yang tidak sah ditolak.
- W5B-36: cakupan Item Request dicatat satu kali per baris Purchase Request/Order, saat simpan dan diulang saat ajukan, sehingga revisi hasil amend ikut terhitung. Dokumen draft, ditolak, atau batal tidak dihitung.
- W5C-A15: PO yang bersumber dari suku cadang servis aset bisa disetujui.
- GAPC-S5: menyimpan Purchase Request atau Purchase Order berisi suku cadang servis mengubah status servis `need_confirmation` menjadi `waiting_parts` (`asset-service-progress-workflow` Requirement 4.3).

## Perbaikan 1 Januari 2027 (QA sev 2/1)

- Satuan baris harus satuan milik barangnya; nama barang Purchase Request diambil dari master (CRM-14, PUR-8).
- Tautan buat Purchase Receipt atau Delivery Note dari dokumen sumber cabang lain yang boleh dipakai menampilkan konfirmasi pindah cabang (W11C-13, W11C-15).

## Keputusan 1 Januari 2027 (disetujui pemilik produk)

- SAL-U3: termin yang jatuh temponya sebelum tanggal Purchase Order ditolak saat simpan (termasuk draft massal dari Purchase Request) dan saat ajukan.
- GAPB-11: saat tanggal Purchase Order atau Purchase Invoice diubah, semua jatuh tempo termin digeser sebesar selisih hari.

## Perbaikan temuan review (2 Januari 2027)

- Tandai Selesai melepas sisa `incomings` PO dan Buka Kembali memegangnya lagi sebesar sisa belum diterima (pola Closed ERPNext, sama dengan SAL-25). Retur dan pembatalan penerimaan lama atas PO Selesai tidak menambah `incomings`. Tidak ada migrasi untuk PO yang Selesai sebelum aturan ini, karena belum ada data production; angkanya lurus lewat Buka Kembali lalu Tandai Selesai.
- Retur Purchase Receipt terikat pada Purchase Order, pemasok, dan baris PO penerimaan asal (diperiksa saat simpan dan setujui). Baris PO dan gudang yang tidak dikirim diambil dari baris asal; isian substitusi dari klien diabaikan. Barang aset tetap berkuantitas bulat, kecuali retur atas baris lama berkuantitas pecahan. Penerimaan biasa yang mengirim baris asal retur ditolak.
- Baris PO pada retur Purchase Invoice diambil dari baris faktur asal bila tidak dikirim, juga baris penerimaannya; baris PO yang berbeda ditolak saat ajukan dan setujui.
- Gudang tujuan yang kosong pada baris PO di Purchase Receipt diambil dari baris PO.
- Status terima dan tagih PO dinilai per baris (FR8).
