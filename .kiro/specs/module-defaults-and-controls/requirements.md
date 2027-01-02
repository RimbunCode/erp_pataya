# Requirements Document

## Introduction

Spec kedua program **Konfigurasi Modul** (lihat `docs/prd/module-settings-prd.md`). Saat ini pajak dan gudang hanya ada di baris item dokumen dan harus diisi manual. Spec ini menambahkan, di atas fondasi `module-settings-foundation`:

1. **Default transaksi**: pajak, gudang, dan termin pembayaran default yang mengisi dokumen/baris **baru** pada Purchase dan Sales (dan Inventory sebagai cadangan gudang).
2. **Toleransi** penerimaan, pengiriman, dan penagihan berlebih (%).
3. **Halaman setting** Purchase, Sales, dan Inventory dengan tab "Default" dan "Transaksi".

**Prinsip:** referensi default berawal kosong. Toleransi berawal **null** (bebas/tidak membatasi); nilai `0` berarti batas ketat tanpa kelebihan, dan nilai positif mengizinkan kelebihan sesuai persentase. Default **mengisi** form baru dan tetap dapat diubah user. Spec ini tidak menambah aturan wajib/larangan atas sumber atau urutan dokumen.

**Prasyarat:** `module-settings-foundation` selesai (model `ModuleSetting`, `SettingsService`, registry halaman, menu). Spec ini **tidak** bergantung pada Finance Engine; akun, diskon, dan selisih kurs bukan bagian spec ini.

**Di luar scope:**
- Akun default dan aturan akun (Finance P2).
- Default bersyarat pajak/gudang menurut tipe/kategori barang (spec `module-conditional-defaults`, bergantung spec ini).
- Kunci periode dan kontrol pembukuan (Finance P1/P6).
- Mengubah alur persetujuan (approval scheme).

## Glossary

- **Default transaksi**: nilai yang mengisi field kosong pada dokumen/baris baru.
- **Rantai dokumen**: urutan dokumen sumber → turunan (PR → PO → Receipt → Invoice; SO → DN → Invoice).
- **Alur dokumen fleksibel**: setting pada spec ini tidak mewajibkan atau melarang jenis dokumen sumber tertentu.
- **Toleransi**: persentase kelebihan yang diizinkan atas kuantitas/nilai dokumen sumber.
- **Baris di luar sumber**: baris Receipt/Invoice/DN tanpa baris sumber (fitur `*-off-po-items`, `*-off-source-items`).
- **Item stok**: item dengan `is_stock_item = true`.

## Requirements

### Requirement 1: Skema dan model setting

**User Story:** Sebagai developer, saya ingin kolom setting bertipe untuk default dan toleransi, so that nilainya tervalidasi dan referensinya terjaga.

#### Acceptance Criteria

1. THE sistem SHALL membuat tabel `purchase_settings` dan `inventory_settings`, dan menambah kolom pada `sales_settings` (dari spec fondasi), memakai `ModuleSetting` dan migrasi sendiri.
2. THE `purchase_settings` SHALL memuat: `default_tax_id` (FK `taxes`, `nullOnDelete`), `default_target_warehouse_id` (FK `warehouses`, `nullOnDelete`), `default_payment_term_template_id` (FK `payment_term_templates`, `nullOnDelete`; lihat Requirement 4), `over_receipt_tolerance_percent` dan `over_billing_tolerance_percent` (nullable decimal(5,2), default `null`).
3. THE `sales_settings` SHALL menambah: `default_source_warehouse_id` (FK `warehouses`, `nullOnDelete`), `default_payment_term_template_id`, `over_delivery_tolerance_percent` dan `over_billing_tolerance_percent` (nullable decimal(5,2), default `null`); `default_tax_id` sudah ada dari spec fondasi.
4. THE `inventory_settings` SHALL memuat `default_warehouse_id` (FK `warehouses`, `nullOnDelete`) sebagai cadangan gudang umum.
5. THE `rules()` tiap model SHALL menolak persentase di luar 0–100 dan referensi ke baris yang tidak ada atau berstatus nonaktif/terhapus.
6. THE nilai awal SHALL netral; toleransi null tidak membatasi transaksi, kecuali `over_receipt_tolerance_percent`: null berarti 0 (keputusan pemilik produk 29 Desember 2026).

### Requirement 2: Pajak default

**User Story:** Sebagai user Purchase/Sales, saya ingin pajak terisi otomatis pada baris baru, so that saya tidak perlu memilihnya berulang kali.

#### Acceptance Criteria

1. WHEN baris item baru ditambahkan pada dokumen **baru** (Purchase Order, Sales Order, Purchase Invoice, Sales Invoice, Quotation), THE form SHALL mengisi `tax_id` dengan pajak default modulnya bila field kosong; Purchase memakai `purchase_settings.default_tax_id`, Sales dan Quotation memakai `sales_settings.default_tax_id`.
2. THE default SHALL tidak menimpa nilai yang sudah ada: baris yang berasal dari dokumen sumber (konversi PR→PO, PO→Receipt/Invoice, SO→DN/Invoice, duplikasi) mempertahankan pajaknya.
3. THE user SHALL tetap dapat mengubah pajak pada baris. Pada Sales Order dan Sales Invoice, pajak SHALL tetap wajib seperti sebelum spec ini; baris boleh tanpa pajak hanya bila aturan default bersyarat eksplisit "tanpa pajak" (spec `module-conditional-defaults` Requirement 1.5) cocok untuk baris itu (PRD D-S13). Server menolak (422) simpan Sales Order/Invoice tanpa pajak dan tanpa aturan tersebut. Aturan "tanpa pajak" hanya sah untuk Sales Order/Invoice; pajak Quotation, Purchase Order, dan Purchase Invoice wajib mutlak (PRD D-S18, 2026-10-27).
4. IF pajak default dinonaktifkan atau dihapus, THEN THE default SHALL tidak mengisi apa pun dan halaman setting SHALL menampilkan peringatan.
5. THE `QuotationController` yang sudah memakai pajak default SHALL tetap berperilaku sama (sumber nilai kini `sales_settings.default_tax_id`).
6. THE dokumen yang sudah ada dan baris yang sudah tersimpan SHALL tidak diubah.

### Requirement 3: Gudang default

**User Story:** Sebagai user Purchase/Sales, saya ingin gudang terisi otomatis, so that tidak ada baris tanpa gudang karena lupa memilih.

#### Acceptance Criteria

1. WHEN baris **item stok** baru ditambahkan pada dokumen baru, THE form SHALL mengisi gudang bila field kosong: `target_warehouse_id` dari `purchase_settings.default_target_warehouse_id` (Purchase Order dan dokumen penerimaan), `source_warehouse_id` dari `sales_settings.default_source_warehouse_id` (Sales Order, Delivery Note).
2. IF setting modul kosong, THEN THE form SHALL memakai `inventory_settings.default_warehouse_id`; bila kosong juga, field dibiarkan kosong.
3. THE item non-stok SHALL tidak diberi gudang oleh default.
4. THE default SHALL tidak menimpa gudang pada baris yang berasal dari dokumen sumber, dan SHALL tetap dapat diubah user.
   Pada Sales Order dan Delivery Note, gudang default milik cabang lain dari cabang dokumen tidak diisikan (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; lihat "Cabang gudang pada dokumen" butir 3).
5. IF gudang default nonaktif atau terhapus, THEN THE default SHALL tidak mengisi apa pun dan halaman setting SHALL menampilkan peringatan.
6. THE form Stock Entry dan dokumen inventori lain SHALL memakai `inventory_settings.default_warehouse_id` hanya bila hasil verifikasi Task 1 menunjukkan field gudangnya wajib diisi manual saat ini; bila tidak, di luar scope.

### Requirement 4: Termin pembayaran default

**User Story:** Sebagai user, saya ingin termin pembayaran terisi otomatis, so that jadwal pembayaran konsisten.

#### Acceptance Criteria

1. WHEN dokumen **baru** Purchase Order, Sales Order, Purchase Invoice, atau Sales Invoice dibuat dan jadwal pembayarannya (`payment_schedules`) masih kosong, THE form SHALL mengisi jadwal dari `default_payment_term_template_id` memakai konversi templat → baris jadwal yang sama dengan pemilih templat pada komponen `PaymentSchedule` (item templat menjadi baris jadwal).
2. THE dokumen turunan dari dokumen sumber SHALL mempertahankan jadwalnya; default tidak menimpa jadwal yang sudah ada.
3. THE user SHALL tetap dapat mengubah atau mengosongkan jadwal, atau memilih templat lain.
4. THE sistem SHALL tidak menambah kolom penaut templat pada dokumen: templat hanya menjadi sumber salinan, sebagaimana pemilih templat saat ini.
5. IF templat default nonaktif atau terhapus, THEN THE default SHALL tidak mengisi apa pun dan halaman setting SHALL menampilkan peringatan.
6. THE Purchase Receipt, Delivery Note, dan Quotation yang tidak memiliki jadwal pembayaran SHALL tidak terkena requirement ini (diverifikasi Task 1.4).

### Requirement 5: Halaman setting Purchase, Sales, dan Inventory

**User Story:** Sebagai admin, saya ingin mengatur default dan kontrol dari satu halaman per modul, so that mudah ditemukan.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan halaman **Purchase Settings**, **Sales Settings** (melengkapi halaman dari spec fondasi), dan **Inventory Settings** memakai `ModuleSettingsPage`, terdaftar di registry dengan desk menurut pemetaan spec fondasi.
2. THE halaman Purchase dan Sales SHALL memiliki tab **Default** (pajak, gudang, termin) dan **Transaksi** (toleransi); halaman Inventory memiliki tab **Default**.
3. THE pemilih pajak, gudang, dan termin SHALL hanya menampilkan baris aktif. Karena setting bersifat global (PRD D-S2), pemilih gudang pada halaman setting SHALL mencakup gudang lintas cabang (tidak ber-scope cabang pengguna), dan halaman memuat gudang tersimpan tanpa scope cabang sehingga nilai milik cabang lain tidak tampak kosong atau memicu peringatan palsu.
4. THE halaman SHALL menampilkan peringatan bila referensi default nonaktif/terhapus dan keterangan singkat perilaku tiap toleransi.
5. THE izin halaman mengikuti model setting (`read`/`write`) dan perubahan tercatat audit (spec fondasi).
6. THE teks UI SHALL memakai kunci terjemahan `lang/id` dan `lang/en`; komponen baru memiliki test `.rtl.test.jsx`.

### Requirement 6: Fleksibilitas alur dokumen

**User Story:** Sebagai pemilik proses, saya ingin proses bisnis tetap fleksibel, so that pengaturan default dan toleransi tidak memaksakan satu urutan dokumen.

#### Acceptance Criteria

1. THE setting pada spec ini SHALL NOT mewajibkan atau melarang Purchase Order, Purchase Receipt, Sales Order, Delivery Note, Internal Order, retur, maupun baris di luar dokumen sumber. (Menggantikan FR-D4 "kontrol rantai dokumen" pada PRD; keputusan D-S11, 2026-10-26; Q-S6 dan R-S5 ditutup.)
2. THE fitur baris di luar sumber yang sudah ada SHALL mempertahankan perilaku dan izin saat ini.
3. THE perubahan default/toleransi SHALL tidak mengubah dokumen yang sudah dibuat atau memaksakan sumber dokumen baru.

### Requirement 7: Toleransi penerimaan, pengiriman, dan penagihan

**User Story:** Sebagai staf gudang dan keuangan, saya ingin toleransi kelebihan yang dapat diatur, so that selisih kecil tidak menghambat proses.

#### Acceptance Criteria

1. THE `over_receipt_tolerance_percent` SHALL mengizinkan kuantitas Purchase Receipt per baris sampai `sisa × (1 + persen/100)`; `over_delivery_tolerance_percent` serupa untuk Delivery Note, berlaku untuk baris yang bersumber dari Sales Order maupun Internal Order (berdasarkan `referenceable` item sumber; PRD D-S14). Batas keras kuantitas consumed item pada baris servis/part Internal Order tetap berjalan terpisah dan tidak dilonggarkan toleransi. Kuantitas diperbandingkan dalam satu satuan, yaitu satuan baris sumber (PO, SO, atau IO; diubah 29 Desember 2026, sebelumnya satuan stok), dan baris pengganti (`replaced_quantity`) dijumlahkan dengan kuantitas biasa per item PO dalam satu batas. `over_receipt_tolerance_percent` kosong berarti 0: tidak boleh menerima lebih dari sisa pesanan, sama dengan pengiriman (diubah 29 Desember 2026, disetujui pemilik produk; sebelumnya tanpa batas).
2. THE `over_billing_tolerance_percent` SHALL mengizinkan nilai/kuantitas tagihan Purchase/Sales Invoice sampai `dokumen sumber × (1 + persen/100)`. Nilai tagihan memakai basis neto (`basic_amount − discount_amount`) yang sama saat simpan dan approve, dan nilai yang sudah ditagih dihitung dari invoice approved (retur dikurangkan) pada baris sumber yang sama. Perbandingan dilakukan dalam mata uang dokumen bila mata uang sumber dan invoice sama; bila berbeda, dikonversi ke mata uang dasar (PRD D-S12). Selisih kurs bukan bagian spec ini. Pengecualian (26 Desember 2026, disetujui pemilik produk): pada Sales Order sewa, batas kuantitas berlaku per faktur dan batas nilai tidak diterapkan; periode dijaga `asset-rental-migration` Requirement 4.4. Faktur yang merujuk pesanan bermata uang lain ditolak saat disimpan dan diajukan (31 Desember 2026, QA W11C-14).
3. THE nilai `0` SHALL menegakkan batas ketat tanpa kelebihan; nilai null/undefined SHALL tidak membatasi transaksi. Pengecualian untuk `over_delivery_tolerance_percent` dan `over_receipt_tolerance_percent` (29 Desember 2026, disetujui pemilik produk; pengganti auto-cancel draft): null diperlakukan sebagai `0`. Pengiriman diperiksa saat simpan, ajukan, dan approve. Sisi penerimaan sudah diterapkan (PR #429), diperiksa saat simpan dan approve. Untuk baris sewa aset, yang dihitung adalah unit yang sedang di luar (bersih retur), bukan `delivered_quantity` (2 Januari 2027, perbaikan temuan review). Baris sewa aset dikecualikan selama nilainya null, karena retur sewa juga menaikkan `delivered_quantity`.
4. THE validasi SHALL dilakukan server-side saat simpan dan diulang di bawah lock saat approve, mengikuti pola validasi sisa yang ada (mis. `ReturnAgainstItemRules`, validasi `received_quantity`).
5. THE pesan galat SHALL menyebut batas yang berlaku (sisa dan toleransi).

### Requirement 8: Kontrol opsional (perlu konfirmasi sebelum dikerjakan)

**User Story:** Sebagai pemilik produk, saya ingin kontrol tambahan ala ERPNext bila perlu, so that harga dan stok terjaga.

#### Acceptance Criteria

1. THE `rate_change_action` SHALL menyediakan `none`/`warn`/`stop` pada Purchase dan Sales untuk membandingkan Purchase Invoice dengan tarif Purchase Order sumber dan Sales Invoice dengan tarif Sales Order sumber; retur dan baris tanpa tarif PO sumber SHALL dikecualikan. Perbandingan tarif dilakukan dalam mata uang dokumen bila mata uang sumber dan invoice sama (selisih kurs tidak dianggap perubahan tarif); bila berbeda, dikonversi ke mata uang dasar.
2. THE `below_cost_action` SHALL menyediakan `none`/`warn`/`stop` pada Sales untuk membandingkan Sales Invoice stok terhadap valuation rate terkini di gudang sumber ketika posting; diskon, mata uang dasar, dan conversion factor SHALL diperhitungkan.
3. THE aksi `warn` SHALL mengizinkan transaksi dan menampilkan warning kepada pengguna; aksi `stop` SHALL memblokir perubahan yang melanggar kontrol.
4. THE kontrol harga SHALL berawal `none`; retur, non-stok/aset, baris tanpa gudang sumber, dan baris tanpa valuation rate SHALL dikecualikan dari kontrol di bawah biaya.
5. THE kontrol stok negatif SHALL tetap tidak diaktifkan karena jalur saat ini tidak aman dikonfigurasi tanpa desain valuasi baru.
6. THE pesan peringatan di bawah biaya SHALL menampilkan angka biaya (valuation rate) hanya kepada pengguna yang berhak melihat valuation rate (izin write/create StockEntry); pengguna lain menerima pesan tanpa angka biaya, dan aksi `warn`/`stop` tetap berfungsi sama.

**Persetujuan pemilik produk**: cakupan Task 7.1 dan 7.2 disetujui pada 2026-10-20 (dicatat implementer) dan **dikonfirmasi langsung oleh pemilik produk pada 2026-10-26** (PRD D-S12); perbandingan harga di bawah biaya menggunakan valuation rate gudang saat posting dan aksi `none/warn/stop`.

### Requirement 9: Non-fungsional

#### Acceptance Criteria

1. THE perubahan default SHALL mempertahankan transaksi lama saat setting toleransi null (kecuali penerimaan, null = 0 sejak 29 Desember 2026); nilai toleransi `0` secara sengaja mengaktifkan batas ketat.
2. THE pembacaan default SHALL memakai `SettingsService` (satu query per tabel per request) dan tidak melakukan query per baris.
3. THE seluruh migrasi SHALL aditif dengan `down()`.
4. THE kunci terjemahan baru tersedia di `lang/id` dan `lang/en` (`LocaleKeysTest`).
5. THE nama berkas mengikuti `{Domain}/{Feature}`; test backend PHPUnit, frontend Vitest.

## Pertanyaan yang Menunggu Konfirmasi

| ID | Pertanyaan | Dampak |
|---|---|---|
| Q-S7 | ~~Perlukah default bersyarat?~~ Dijawab 2026-10-18: dibutuhkan; ditangani spec `module-conditional-defaults` | — |
| Q-D2 | ~~Apakah stok negatif sudah dikontrol di kode saat ini?~~ Dijawab 2026-10-20: Delivery Note menolak kuantitas melebihi `actual_quantity`; valuasi mengambil batch dari `stock_queue`, sehingga izin stok negatif tidak aman tanpa desain valuasi tersendiri. Task opsional 7.3 dievaluasi dan tidak diaktifkan. | — |

## Cabang gudang pada dokumen

Keputusan pemilik produk 31 Desember 2026 (disetujui pemilik produk).

1. Gudang pada Stock Entry, Sales Order, Internal Order, Delivery Note, Purchase Order, dan Purchase Receipt SHALL berada di cabang yang boleh dipakai pengguna; pengguna cabang utama tidak dibatasi. Diperiksa saat simpan dan ajukan.
2. Gudang sumber pada Stock Entry, Sales Order, Internal Order, dan Delivery Note SHALL sama dengan cabang dokumen, untuk semua pengguna termasuk cabang utama. Cabang dokumen: Stock Entry, Sales Order, dan Internal Order = cabang aktif saat dibuat dan tidak berubah saat diubah; Delivery Note = cabang dokumen asalnya, tanpa itu cabang aktif. Penerimaan (`item_receipt`) tidak punya gudang sumber. Alasan: barang hanya keluar dari gudang cabang yang mencatatnya, dan Delivery Note dari Internal Order memakai cabang pesanannya.
3. Pilihan gudang sumber pada form SHALL hanya menampilkan gudang cabang dokumen. Gudang bawaan (setting atau aturan default) milik cabang lain SHALL NOT diisikan pada Sales Order dan Delivery Note; isiannya dibiarkan kosong tanpa beralih ke default lain. Alasan: nilai itu pasti ditolak saat simpan.
4. Dokumen yang sudah menunggu persetujuan tidak diperiksa ulang.
5. Pada Stock Entry jenis `item_transfer`, pilihan gudang tujuan SHALL juga menampilkan gudang cabang lain yang boleh dipakai pengguna, tidak lebih dari yang diterima saat simpan; pilihan gudang lain tidak berubah.
6. Rincian dan cetakan Stock Entry (pratinjau, PDF, surel) SHALL menampilkan gudang tujuan cabang lain, sebatas identitas gudang (kode, nama, cabang) tanpa data cabang lainnya (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: dokumen transfer harus menyebut tujuannya).
