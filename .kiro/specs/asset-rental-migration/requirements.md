# Requirements Document

## Introduction

Sistem rental SalesOrder saat ini (`SalesOrder.is_rent`) berbasis `ItemVariant` — gate kelayakan hardcode `$item->item->type == 'vehicle'` di `DeliveryNoteService.php:185`, tracking pengembalian via `DeliveryNote.return_against_id`. Item tracked by kuantitas agregat, bukan unit fisik individual — tidak bisa lacak unit spesifik (kondisi, custodian, riwayat) dan tidak terhubung ke nilai buku/depresiasi Asset.

Modul Asset Management (Spec 1-5) sudah menyediakan `Asset` sebagai representasi unit fisik individual dengan `AssetCategory.is_rentable`, `Item.is_fixed_asset` (Spec 2, arah Purchase→Asset), status lifecycle (`FormStatus`), dan method transisi status dedicated (`setOutOfOrder()`, `setInMaintenance()`, dst). Ketiga field ini BELUM terhubung ke gate rental SO manapun — dua sistem rental (Item-based lama, Asset-based baru) saat ini terpisah total.

**Keputusan arsitektur kunci (hasil brainstorming, revisi dari draft awal)**: `SalesOrder`/`SalesOrderItem` TIDAK BERUBAH SAMA SEKALI — tetap murni `ItemVariant`-based seperti sekarang. SO hanya menyatakan "baris ini butuh N unit dari Item fixed-asset X" (kuantitas), BUKAN menunjuk unit `Asset` fisik tertentu — identik dengan cara SO menangani barang stok biasa (unit/serial spesifik resolve di level DeliveryNote, bukan di SO). Unit `Asset` spesifik dipilih user BELAKANGAN, di level `DeliveryNoteItem` (dan `SalesInvoiceItem` untuk kasus jual-putus) lewat child table baru — BUKAN kolom `asset_id` langsung di `SalesOrderItem` (draft awal spec ini sempat mengusulkan itu, DIBATALKAN setelah dianalisis dari sudut pandang developer/user/bisnis: tidak perlu UI toggle Item/Asset di SO, konsisten mental model SO existing, tidak perlu mekanisme reservasi/booking Asset baru di level SO — availability dicek natural saat DN).

**Keputusan arsitektur kunci 2 — quantity parsial**: Satu `Asset` bisa punya `asset_quantity > 1` (Asset "bulk", mis. 50 kursi kantor dalam 1 baris Asset — lihat Spec 1 "Field Asset Utama"), diizinkan HANYA kalau kategori Asset punya `AssetCategory.allow_bulk_quantity = true` (field baru — **SUDAH DIIMPLEMENTASI** di sesi brainstorming ini, lihat Requirement 0). Karena satu `DeliveryNoteItem`/`SalesInvoiceItem` (kuantitas > 1) tidak bisa direpresentasikan 1 FK `asset_id` tunggal, dibutuhkan child table (`DeliveryNoteItemAsset`, `SalesInvoiceItemAsset`) berisi daftar Asset + kuantitas parsial per Asset yang mengisi baris tsb. `Asset` sendiri dapat 2 kolom counter baru (`rental_quantity`, `sold_quantity`) untuk mencegah over-transaksi lintas dokumen, dan status Asset dapat 2 case baru (`PARTIALLY_RENTED`, `PARTIALLY_SOLD`) untuk merepresentasikan kondisi campuran (sebagian keluar, sebagian masih available) — selaras prinsip array-status yang sudah diputuskan sejak Spec 1.

Untuk Asset rental (SELALU `asset_quantity=1`, dipaksa validasi existing sejak Spec 1), child table ini secara natural collapse jadi 1 baris (`quantity=1`) — behavior binary lama (ACTIVE↔IN_RENT) tetap berlaku tanpa perubahan tambahan untuk kasus paling umum ini.

Selama brainstorming ditemukan gap terkait: `Asset::sell()` (Spec 1) masih stub (`throw LogicException`) — belum ada spec yang mengimplementasikan alur jual-putus Asset. Karena mekanisme child table Asset yang sama dipakai baik untuk rental (`SalesOrder.is_rent=true`) maupun jual-putus (`SalesOrder.is_rent=false`), spec ini SEKALIGUS mengimplementasikan `Asset::sell()`.

**Di luar scope (didefer ke Spec 7 — AssetService billing/procurement, lihat memory `project_asset_management_module_plan`):**
- Integrasi `AssetService` (repair/maintenance) ke SalesOrder/SalesInvoice/DeliveryNote/InternalOrder/PurchaseRequest/PurchaseOrder.
- Migrasi/penggantian `App\Models\Service\WorkOrder`.
- Backfill data historis — SO rental Item-based yang sudah ada TETAP apa adanya, tidak dikonversi ke Asset.
- Mekanisme reservasi/booking Asset bertanggal (mis. "booked mulai tanggal X") — masalah calendar/booking beda kelas, bukan bagian spec ini (lihat Requirement 3).

## Glossary

- **Item Fixed-Asset**: `ItemVariant` yang `Item.is_fixed_asset = true` (field existing sejak Spec 2) — SO tetap pilih ini seperti barang biasa, tapi baris DN/SI-nya nanti butuh child table Asset.
- **DeliveryNoteItemAsset / SalesInvoiceItemAsset**: Child table baru — daftar Asset spesifik + kuantitas parsial yang mengisi satu baris `DeliveryNoteItem`/`SalesInvoiceItem`. Sum kuantitas child harus sama dengan kuantitas baris induk.
- **Baris Rental**: Child row Asset pada DN/SI dari SO dengan `is_rent = true` — Asset diharapkan kembali (ada DN retur menyusul).
- **Baris Jual-Putus**: Child row Asset pada DN/SI dari SO dengan `is_rent = false` — Asset terjual permanen, tidak ada retur.
- **Available Quantity**: `Asset.asset_quantity - Asset.rental_quantity - Asset.sold_quantity` (accessor turunan, tidak disimpan) — sisa kuantitas Asset yang belum disewakan/dijual, dipakai sbg satu-satunya guard availability.
- **Serah-terima Fisik**: peran `DeliveryNote` untuk baris Asset (rental maupun jual-putus) — dokumen bukti kirim/kembali, TANPA logic Stock/StockLedgerEntry (beda dari baris barang biasa yang tetap decrement Stock).

## Requirements

### Requirement 0: AssetCategory.allow_bulk_quantity (SUDAH DIIMPLEMENTASI)

**User Story:** As an Asset manager, I want menandai kategori Asset mana yang boleh punya kuantitas lebih dari 1 per baris, so that aturan kuantitas eksplisit per kategori, bukan implisit dari flag lain.

#### Acceptance Criteria

1. THE AssetCategory SHALL memiliki kolom `allow_bulk_quantity` (boolean, default false).
2. THE Asset SHALL menolak (`LogicException`) `asset_quantity > 1` KECUALI kategorinya `allow_bulk_quantity = true` — validasi ini MENGGANTIKAN validasi lama yang mengizinkan kuantitas > 1 secara implisit untuk semua kategori non-rentable.
3. Status: SUDAH DIIMPLEMENTASI (migration, model cast, validasi `Asset::booted()`, `AssetCategoryRequest`, lang en/id, FE checkbox `Categories/Form.jsx`, test unit) — lihat commit terkait.

### Requirement 1: DeliveryNoteItem mendukung child table Asset (rental maupun jual-putus)

**User Story:** As a Warehouse/Sales staff, I want memilih Asset spesifik (bisa lebih dari satu, dengan kuantitas parsial) saat membuat DeliveryNote untuk baris Item fixed-asset, so that unit fisik yang disewakan/dijual tertelusur individual meski SO cuma menyatakan kuantitas.

#### Acceptance Criteria

1. THE DeliveryNoteItem SHALL memiliki relasi child table baru `DeliveryNoteItemAsset` (`asset_id`, `quantity`) — TIDAK ADA kolom `asset_id` langsung di `DeliveryNoteItem` maupun `SalesOrderItem`.
2. WHEN baris DeliveryNoteItem berasal dari Item fixed-asset (`Item.is_fixed_asset = true`), THE sistem SHALL memvalidasi `sum(DeliveryNoteItemAsset.quantity)` pada baris tsb SAMA DENGAN `DeliveryNoteItem.quantity` sebelum submit.
3. WHEN child row `asset_id` dipilih, THE sistem SHALL memvalidasi: (a) `Asset.assetCategory.is_rentable = true`, (b) `Asset.item_id` cocok dengan Item pada baris induk, (c) `quantity` yang diminta TIDAK melebihi `Asset` available quantity saat itu (lihat Glossary) — baris DITOLAK jika salah satu gagal.
4. THE gate rental lama (`$item->item->type == 'vehicle'` di `DeliveryNoteService.php:185`) SHALL dihapus total — validasi kelayakan sepenuhnya berpindah ke Acceptance Criteria 3(a).
5. WHEN DeliveryNoteItem memiliki child `DeliveryNoteItemAsset` (satu atau lebih), THE sistem SHALL TIDAK membuat/mengubah `StockLedgerEntry` untuk baris tersebut — logic Stock sepenuhnya di-skip.
6. THE sistem SHALL TIDAK mengubah logic Stock/StockLedgerEntry untuk `DeliveryNoteItem` dari Item bukan fixed-asset — perilaku existing dipertahankan penuh.
7. WHEN DeliveryNote retur dibuat (create-from-source dari DN pengiriman awal), THE sistem SHALL menyalin `DeliveryNoteItemAsset` (asset_id + quantity) dari DN asal — user TIDAK memilih ulang Asset, tapi BOLEH mengurangi `quantity` per baris (retur sebagian).

### Requirement 2: Transisi status & kuantitas Asset — rental

**User Story:** As an Asset manager, I want status dan kuantitas available Asset otomatis mencerminkan kondisi sedang disewakan atau sudah kembali, so that saya tidak perlu update manual dan availability Asset akurat termasuk untuk Asset kuantitas > 1.

#### Acceptance Criteria

1. THE Asset SHALL memiliki kolom `rental_quantity` (decimal, default 0) dan method `addRentedQuantity(float $quantity)` / `removeRentedQuantity(float $quantity)`.
2. WHEN DeliveryNote (bukan retur) untuk child row rental (SO `is_rent = true`) di-approve, THE sistem SHALL dispatch event per child row DAN listener sinkron SHALL memanggil `Asset::addRentedQuantity($row->quantity)`.
3. WHEN DeliveryNote retur untuk child row rental di-approve, THE sistem SHALL dispatch event per child row DAN listener sinkron SHALL memanggil `Asset::removeRentedQuantity($row->quantity)`.
4. THE status Asset SHALL mengandung `FormStatus::ACTIVE` SELAMA available quantity > 0, DITAMBAH `FormStatus::PARTIALLY_RENTED` (case baru) kalau `rental_quantity > 0` DAN available quantity masih > 0. WHEN available quantity mencapai 0 karena rental, THE status SHALL berisi `FormStatus::IN_RENT` (TANPA `ACTIVE`) — bukan case baru, status existing sejak sebelum modul Asset. Aset yang sedang `out_of_order` atau `in_maintenance` SHALL TIDAK mendapat `ACTIVE` walau unitnya kembali, sampai servisnya selesai (31 Desember 2026).
4a. THE sistem SHALL menolak (422) menyewakan atau menjual aset yang berstatus draft, need_approval, rejected, canceled, scrapped, out_of_order, atau in_maintenance, di semua jalur (Delivery Note, tombol Jual, pembatalan retur faktur), dan menolak tombol Jual bila tidak ada unit tersisa. Diperbaiki 31 Desember 2026 (temuan QA). Aset berstatus issued (dipegang karyawan) TETAP boleh disewakan atau dijual (31 Desember 2026, disetujui pemilik produk).
5. THE Asset::addRentedQuantity() SHALL menolak (`LogicException`) jika `quantity` yang diminta melebihi available quantity Asset saat itu — SATU-SATUNYA titik guard availability rental (tidak ada reservasi di level SO).

### Requirement 3: Implementasi Asset::sell() — jual putus dengan kuantitas parsial

**User Story:** As a Sales/Finance staff, I want menjual Asset (termasuk sebagian dari Asset berkuantitas > 1) lewat alur SalesOrder yang sudah dikenal, so that penjualan Asset konsisten dengan alur penjualan barang lain dan tercatat gain/loss on disposal-nya secara proporsional.

#### Acceptance Criteria

1. THE Asset SHALL memiliki kolom `sold_quantity` (decimal, default 0) dan method `addSoldQuantity(float $quantity)` — MENGGANTIKAN stub `Asset::sell()` lama (`throw LogicException`), signature method lama tetap dipertahankan sbg one-shot alias (jual seluruh sisa available quantity sekaligus).
2. WHEN DeliveryNote untuk child row jual-putus (SO `is_rent = false`) di-approve, THE sistem SHALL dispatch event per child row DAN listener sinkron SHALL memanggil `Asset::addSoldQuantity($row->quantity)` — HANYA mengubah `sold_quantity`/status Asset, TIDAK menghitung gain/loss atau posting GL pada titik ini.
3. THE SalesInvoiceItem SHALL memiliki child table `SalesInvoiceItemAsset` (`asset_id`, `quantity`), NULLABLE/boleh kosong saat SalesInvoice dibuat — SalesInvoice TETAP boleh disubmit dan di-approve walau child table masih kosong (billing tidak diblokir menunggu DeliveryNote/operasional gudang).
4. WHEN SalesInvoice di-approve DAN child row `SalesInvoiceItemAsset` sudah terisi saat itu, THE sistem SHALL dispatch event per child row untuk kalkulasi gain/loss (lihat Acceptance Criteria 6).
5. WHEN SalesInvoice SUDAH approved sebelumnya (child table kosong/sebagian) DAN child row baru ditambahkan kemudian (manual atau otomatis ter-link dari DeliveryNoteItemAsset yang match), THE sistem SHALL mendeteksi penambahan row baru pada SalesInvoice yang sudah approved DAN dispatch event yang sama seperti Acceptance Criteria 4 — TIDAK memerlukan re-approval SalesInvoice.
6. WHEN event dari Acceptance Criteria 4 atau 5 diterima, THE listener (queue) SHALL menghitung hasil penjualan, harga perolehan, dan akumulasi penyusutan secara PROPORSIONAL terhadap `quantity / Asset.asset_quantity` child row: hasil penjualan = `basic_amount - discount_amount` baris Sales Invoice (tanpa pajak), nilai buku = harga perolehan dikurangi akumulasi penyusutan (jadwal terposting + `opening_accumulated_depreciation`, lewat `Asset::accumulatedDepreciation()` dan `Asset::bookValue()`), untung/rugi = hasil penjualan - nilai buku (untung positif); lalu mengisi `GlPostingStatus` dan memposting jurnal pelepasan bentuk baku lewat Posting Engine (Dr `revenue` hasil penjualan, Dr akumulasi penyusutan, Cr aset tetap sebesar harga perolehan proporsional, untung Cr / rugi Dr akun untung/rugi pelepasan; Sales Invoice tidak diubah, opsi A). Baris retur memposting PEMBALIKAN pelepasan baris faktur asal (lihat bagian "Retur penjualan aset" di bawah; keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim). `Asset.disposal_date` SHALL diisi HANYA ketika available quantity Asset mencapai 0 (seluruh kuantitas sudah terjual). Rumus dan bentuk jurnal ini menggantikan rumus awal (harga satuan x qty dikurangi nilai buku tanpa saldo awal; jurnal selisih saja) atas keputusan pemilik produk 22 dan 23 November 2026 (Finance Fase 2, T-7); lihat `.kiro/specs/finance-p2-posting-engine/design.md`, T-7.
7. THE Asset::addSoldQuantity() SHALL menolak (`LogicException`) jika `quantity` yang diminta melebihi available quantity Asset saat itu.
8. THE status Asset SHALL mengandung `FormStatus::ACTIVE` selama available quantity > 0, ditambah `FormStatus::PARTIALLY_SOLD` (case baru) kalau `sold_quantity > 0` dan available quantity masih > 0 — sama pola dengan Requirement 2.4, dan BOLEH terjadi kombinasi `[ACTIVE, PARTIALLY_RENTED, PARTIALLY_SOLD]` sekaligus untuk Asset yang sebagiannya disewa DAN sebagiannya dijual.
9. IF proses dari titik manapun (DN, atau listener gain/loss SI) dipicu berulang untuk child row yang SAMA (retry/race), THEN THE sistem SHALL TIDAK memproses efek samping (increment counter, posting GL) lebih dari satu kali per child row — dijamin guard idempotency per-row (bukan per-Asset).

### Requirement 4: RentalDurationService dan SalesOrder tidak berubah

**User Story:** As a System Administrator, I want fitur durasi sewa aktual yang sudah live, dan struktur SalesOrder yang sudah ada, tidak terpengaruh migrasi ini, so that risiko regresi pada fitur billing dan alur SO yang sudah dipakai staff minimal.

#### Acceptance Criteria

1. THE `RentalDurationService::calculateDuration()` SHALL TIDAK dimodifikasi sama sekali — tetap membaca relasi `SalesOrderItem::deliveryNoteItems()` dan `DeliveryNote.delivery_date` apa adanya, tidak peduli ada/tidaknya child table Asset pada baris.
2. THE `SalesInvoiceController::create()` prefill amount rental (dari spec `rental-actual-duration`) SHALL menghitung periode kosong paling awal yang belum ditagih, termasuk celah, dengan nilai per segmen (diubah 27 Desember 2026, lihat bagian keputusan di bawah; sebelumnya diubah 26 Desember 2026, keputusan 24: periode yang sama bisa ditagih dua kali; disetujui pemilik produk). Baris Sales Invoice menyimpan `rental_billed_until` (tanggal cut-off yang ditagih); hitungan berikutnya mulai sehari sesudahnya. Faktur aktif (bukan draft, ditolak, dibatalkan, atau retur) yang dihitung; faktur tanpa kolom itu dianggap menagih sampai tanggal fakturnya.
3. THE sistem SHALL dapat menagih periode sewa kedua dan seterusnya (keputusan pemilik produk 26 Desember 2026: periode sewa kedua dan seterusnya harus bisa ditagih): tombol "Buat Sales Invoice" tampil pada SO sewa selama masih ada hari belum ditagih sampai hari ini (kecuali SO draft, diajukan, ditolak, batal, atau ditutup), dan batas over-billing kuantitas berlaku per faktur (batas nilai tidak diterapkan).
4. WHEN Sales Invoice sewa diajukan atau disetujui, THE sistem SHALL mengunci baris SO dan menolak periode (`rental_billed_from` sampai `rental_billed_until`) yang beririsan dengan baris faktur aktif lain, periode kosong, atau faktur tanpa satu pun periode tertagih bila baris sewanya sudah pernah ditagih. Faktur sewa bernilai 0 tanpa Delivery Note boleh diajukan bila baris sewanya belum pernah ditagih (29 Desember 2026, disetujui pemilik produk: mis. sewa gratis). Baris tanpa awal periode dianggap menagih sejak awal sewa; baris bernilai 0 tidak menagih periode. Pembatalan nota kredit diperiksa dengan cara yang sama. THE sistem SHALL juga menolak baris sewa bernilai lebih dari 0 yang jumlah harinya tidak sama dengan hitungan server untuk periodenya (diubah 27 Desember 2026, disetujui pemilik produk: angka dari klien tidak dipercaya). Baris bernilai lebih dari 0 yang hitungan server-nya 0 hari (mis. Delivery Note masih draft) ditolak sebagai periode kosong (diperjelas 28 Desember 2026). "Hari ini" pada hitungan periode sewa memakai zona waktu perusahaan (diperjelas 28 Desember 2026; aturan "Samakan semua" 27 Desember 2026).
3. THE `app/Models/Sales/SalesOrder.php`, `SalesOrderItem.php`, `SalesOrderRequest.php`, dan `resources/js/Pages/Sales/SalesOrders/Form.jsx` SHALL TIDAK mendapat perubahan kode apapun dari spec ini.

### Requirement 5: Tidak mengubah cakupan existing

**User Story:** As a System Administrator, I want migrasi ini tidak mempengaruhi flow SalesOrder/DeliveryNote/SalesInvoice untuk baris barang biasa (non-Asset), so that risiko regresi minimal pada fitur produksi yang sudah berjalan.

#### Acceptance Criteria

1. THE sistem SHALL TIDAK mengubah logic Stock/StockLedgerEntry untuk `DeliveryNoteItem` dari Item bukan fixed-asset.
2. THE sistem SHALL TIDAK mengubah `AssetMovement` (Spec 4) — tetap digunakan hanya untuk perpindahan internal (Issue/Receipt/Transfer), TIDAK dipakai untuk alur rental/jual Sales.
3. Data SalesOrder/DeliveryNote rental Item-based existing (dibuat sebelum spec ini) SHALL TIDAK di-backfill atau dikonversi — dibiarkan apa adanya, tetap bisa dibaca untuk laporan historis.
4. THE sistem TIDAK melakukan reservasi/booking Asset apapun di level SalesOrder — konflik availability antar-dokumen terdeteksi natural saat DeliveryNote submit (Requirement 1.3c, 2.5, 3.7), bukan mekanisme baru di SO (lihat Introduction, Non-Goals).

## Non-Goals (Di Luar Cakupan Spec 6)

1. **Integrasi AssetService (repair/maintenance) ke SO/SI/DN/InternalOrder/PR/PO** — didefer ke Spec 7.
2. **Migrasi/penggantian `App\Models\Service\WorkOrder`** — didefer ke Spec 7.
3. **Backfill data historis** rental Item-based ke Asset.
4. **Recurring billing otomatis** — sudah eksplisit di luar scope `rental-actual-duration`, tetap di luar scope di sini.
5. **AssetMovement untuk alur Sales** — rental/jual Asset TIDAK memakai `AssetMovement`, memakai `DeliveryNote` dengan child table Asset (lihat Requirement 1).
6. **Perubahan apapun pada `SalesOrder`/`SalesOrderItem`** — lihat Requirement 4.3.
7. **Mekanisme reservasi/booking Asset bertanggal** — lihat Requirement 5.4 dan Introduction.
8. **UI `AssetCategoryAccount` yang belum ada sejak Spec 1** (`fixed_asset_account`, dst, termasuk `gain_loss_disposal_account_id` baru) — tetap diisi manual via seeder/tinker untuk testing, spec terpisah kalau perlu UI lengkap.

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 24 | Isian awal Sales Invoice sewa hanya memuat sisa periode yang belum ditagih. | Periode yang sama bisa ditagih dua kali | W5B-35 | Selesai 26 Desember 2026 |
| - | Periode sewa kedua dan seterusnya harus bisa ditagih, tanpa tagihan ganda (Requirement 4.3 dan 4.4). | Periode berikutnya tertolak sebagai over-billing | laporan no. 24 | Selesai 26 Desember 2026 |

## Batasan data lama (dicatat 27 Desember 2026, disetujui pemilik produk)

Baris faktur sewa tanpa `rental_billed_from` dianggap menagih sejak awal sewa. Draft faktur sewa yang dibuat sebelum deploy, atau baris SO yang ditambahkan manual, akan ditolak `rental_period_billed` saat diajukan bila sudah ada faktur aktif sebelumnya. Draft lama tanpa `rental_duration_days` juga ditolak pemeriksaan jumlah hari; buat ulang baris faktur dari SO.

## Keputusan 27 Desember 2026: nilai per segmen dan celah periode (disetujui pemilik produk)

- Isian awal faktur sewa SHALL menghitung nilai baris sebagai jumlah (unit segmen x `calculateAmount(tarif, hari segmen)`); harga satuan = jumlah itu dibagi kuantitas baris SO. Alasan: jumlah hari semua segmen dikali seluruh kuantitas menagih berlebih pada pengiriman atau retur parsial. `rental_duration_days` tetap jumlah hari semua segmen. Pemeriksaan `rate_changed` dan hitung ulang di form saat cut-off diubah memakai cara hitung yang sama.
- Isian awal SHALL menawarkan periode kosong paling awal (termasuk celah akibat faktur dibatalkan), dibatasi sampai sehari sebelum periode faktur berikutnya; tombol Buat Sales Invoice tampil selama masih ada periode kosong. Ini menggantikan aturan "hanya sisa sesudah tagihan terakhir".

## Perbaikan temuan QA e2e, 31 Desember 2026

Data lama tidak diperbaiki.

- W5B-30: baris Sales Invoice dari Sales Order sewa tidak memposting pelepasan aset (juga lewat ulang posting).
- W5B-32: total qty aset pada Sales Invoice jual yang disetujui (bukan sewa, bukan retur, bukan batal) tidak boleh melebihi `asset_quantity`. Retur membuka kuota bila pembalikan pelepasannya sudah `posted`.


## Retur penjualan aset (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim; 31 Desember 2026)

- WHEN retur baris aset disetujui, THE sistem SHALL memposting jurnal `disposal:{baris retur}` dengan sisi terbalik dari jurnal pelepasan: hasil penjualan dari baris retur (boleh lebih rendah dari asal; selisihnya tinggal di untung/rugi pelepasan), harga perolehan dan akumulasi proporsional terhadap qty retur, akumulasi sampai tanggal faktur asal. Tanggal jurnal = tanggal retur, tunduk pada periode tertutup dan cabang seperti jurnal pelepasan.
- WHILE pelepasan baris asal belum terposting, posting pembalikan SHALL gagal dan dapat diulang dari halaman Status Posting. Retur lama (sebelum aturan ini) tidak dibalik dan tidak membuka kuota.
- IF unit sudah dikirim lewat Delivery Note, THE retur SHALL mengurangi `sold_quantity` dan memulihkan status aset (dicatat di `returned_quantity` baris kirim). Aset dapat difakturkan lagi sesudah pembalikannya terposting.
- WHEN retur dibatalkan, THE sistem SHALL men-void jurnal pembalikan dan memulihkan keadaan terjual; ditolak bila aset sudah difakturkan, dikirim, disewakan, atau dihapus lagi. IF jurnal balik penyusutan jatuh pada periode tertutup, THEN pembatalan retur SHALL ditolak dengan pesan validasi (422), tanpa perubahan data.
- Faktur dari Sales Order sewa tidak membuat aset dianggap "sudah dipakai" oleh pemeriksaan baris aset bebas (Delivery Note dan Sales Invoice); baris yang sudah diretur seluruhnya juga tidak.
- WHEN pembalikan pelepasan terposting dan aset tidak lagi terlepas penuh, THE sistem SHALL memulihkan jadwal penyusutan yang dihentikan; bulan yang terlewat ikut disusutkan oleh `assets:post-depreciation` (pola ERPNext; keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim). WHEN retur dibatalkan, penyusutan yang terposting sejak retur dibalik dengan jurnal balik dan jadwalnya kembali dihentikan.
- WHEN baris Sales Order yang aset terkirimnya sudah diretur ditagih ulang, THE sistem SHALL menandai aset terjual lagi saat faktur DISETUJUI (transaksi yang sama dengan pemeriksaan ketersediaan; `returned_quantity` baris Delivery Note berkurang). Qty jual ulang per baris faktur = clamp(tagihan bersih baris SO termasuk baris ini - (terkirim - diretur), 0, min(qty baris, diretur)); Tagihan bersih = `billed_quantity` baris SO; tagihan atas unit yang masih di pelanggan tidak menjual ulang apa pun. Qty itu disimpan di `sales_invoice_items.resold_quantity`; ditolak bila unitnya sudah tidak tersedia. Pembatalan faktur itu (juga sebelum job pelepasan jalan) melepas tepat sebesar `resold_quantity`, dan baris aset bebas yang seluruh qty-nya jual ulang tidak diperiksa terhadap Delivery Note (baris dari Sales Order memang tidak diperiksa, lihat butir pembatalan faktur di bawah) (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: mengikuti pola ERP lazim).
- IF baris SO beraset punya retur yang disetujui tetapi belum terposting (masih antre atau gagal), THEN persetujuan faktur jual atas baris itu SHALL ditolak dengan pesan yang mengarahkan ke Status Posting; sesudah retur terposting faktur dapat disetujui. Penahanan berlaku untuk seluruh baris Sales Order itu, juga unit aset bulk yang tidak diretur (disengaja, sementara sampai retur terposting). Retur yang dibatalkan atau berstatus posting `skipped` tidak menahan (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: unit yang belum tercatat kembali tidak bisa dicadangkan, sehingga job retur akan melepas unit yang sudah ditagih).
- WHEN Sales Invoice atas baris Sales Order beraset dibatalkan, THE sistem SHALL mengizinkannya walau Delivery Note-nya masih berlaku; baris aset bebas tetap ditolak (spec `asset-cancel-and-purchase-return`, Requirement 3; disetujui pemilik produk 31 Desember 2026; alasan: faktur dan pengiriman yang salah tidak boleh saling menahan).
- Retur faktur tidak mengubah `delivered_quantity` baris SO, jadi Delivery Note kedua atas baris itu hanya lolos dalam toleransi kelebihan kirim; unit kiriman kedua tidak dihitung jual ulang.
- WHEN faktur jual atau retur beraset disetujui, THE sistem SHALL membuat status posting `pending` per baris aset (bukan sewa) di transaksi persetujuan. Baris `pending` itu (bukan hanya `failed`) dapat diulang dari Status Posting, karena job antreannya bisa hilang (temuan review, 31 Desember 2026; alasan: tanpa itu retur menahan faktur selamanya). Tombol ulang juga muncul selagi job asli masih antre; dibiarkan karena aman (tidak ada jurnal ganda). Listener selalu menutup status: baris yang sudah diproses menjadi `posted`, baris faktur hilang atau terhapus menjadi `skipped`. `gl_posting_statuses` unik per dokumen sumber; migrasinya mempertahankan baris `posted` dan gagal bila masih ada status bertentangan.
- **Batas yang diketahui:** aset yang tertandai terjual sejak persetujuan, sementara jurnal pelepasannya masih menunggu di Status Posting; retur atas faktur itu menunggu jurnal asal terposting.
- **Risiko diterima (shortcut):** jurnal pembalik menghitung harga perolehan dan akumulasi penyusutan dari data aset saat ini, bukan dari jurnal asal. Angkanya bisa berbeda bila aset direvaluasi, atau ada penyusutan bertanggal sampai tanggal faktur asal yang baru terposting (termasuk hasil kejar bulan antara dua retur parsial atas faktur yang sama). Saat retur dibatalkan, yang dibalik adalah penyusutan yang terposting sejak retur itu (jurnal balik bertanggal hari pembatalan; ditolak bila periodenya tertutup); dengan beberapa retur parsial atau penjualan lain di antaranya, bulan yang dibalik bisa kurang atau lebih.
- Baris aset bebas (tanpa baris SO) tetap tidak dapat diretur.

- IF baris aset yang akan memposting pelepasan (bukan sewa, harga perolehan lebih dari 0; retur: asalnya punya jurnal pelepasan) tidak punya akun kategori aset yang diperlukan untuk cabang asetnya, THEN pengajuan dan persetujuan faktur jual SHALL ditolak 422 yang menyebut kategori dan cabangnya, tanpa jurnal (31 Desember 2026, temuan uji browser RT35A-2). Kolom akun yang kosong boleh diisi Posting Profile; ditolak hanya bila perannya tidak bisa di-resolve.
- Aset yang pindah cabang sesudah dipesan, dikirim, atau dijual tetap diproses dari cabang dokumennya: persetujuan kirim, retur sewa, dan faktur, jurnal pelepasan, serta pembatalan Delivery Note membaca aset tanpa batas cabang aktif (2 Januari 2027, perbaikan temuan review). Memilih aset di form tetap menurut cabang: saat simpan Sales Order, Delivery Note, dan Sales Invoice, aset yang dipilih harus ada di cabang aktif (pengguna cabang utama bebas), selain itu 422; aset yang sudah tersimpan di dokumen itu atau berasal dari baris pesanannya tetap diterima (`App\Rules\AssetInBranch`).
