# Laporan QA e2e browser, 21 Desember 2026

Kode: `origin/feat/finance-engine` (`64a6c629`, sesudah PR #424). Database lokal `erp` di-reset (`migrate:fresh --drop-views --seed`), build produksi, server `php artisan serve`. Penguji: agent Haiku per area. Penilai akhir: sesi utama. Skala Nielsen 0 (bukan masalah) sampai 4 (memblokir atau kehilangan data).

## 1. Temuan yang diverifikasi pengawas (database, log, kode, atau browser)

| No | Temuan | Heuristik | Sev | Bukti |
|---|---|---|---|---|
| V-01 | Purchase Invoice yang dibuat dari PO tidak menutup akun 2214. Nilai barang tercatat di Persediaan (dari posting penerimaan yang ditunda) dan sekali lagi di akun beban (1.665.000), sehingga 2214 dan Utang Usaha sama-sama terbuka untuk barang yang sama. Saldo Persediaan sendiri cocok dengan ledger stok. | Data/hitung | 3 | `general_ledgers`; baris PI tanpa `purchase_receipt_item_id`. Perlu dinilai akuntan: apakah PI dari PO memang didukung untuk barang stok. |
| V-02 | Satu baris ledger stok salah saldo nilainya: sesudah penerimaan kedua qty 10 bernilai 900.000, seharusnya 1.500.000. Baris sesudahnya kembali benar. | Data/hitung | 3 | `stock_ledger_entries` PN-KB-001. |
| V-03 | Over-receipt diterima: PO 10, diterima 11. | H5 | 3 | `purchase_order_items.received_quantity = 11`. |
| V-04 | Tambah Negara dan tambah Mata Uang selalu 500: `Unknown column 'branch'`. `BaseFormRequest` menyisipkan `branch` dan `branch_id`. | H9 | 4 | Log. |
| V-05 | Simpan Role tanpa izin apa pun 500: `Undefined array key "rules"` (`RoleController.php:57`). Dengan minimal satu izin berhasil. | H9 | 3 | Log. |
| V-06 | Isi (Konten) tiket selalu hilang saat tiket dibuat: `TicketService.php:48-49` menyimpan `null` walau payload berisi teks. | Data | 3 | Browser, payload, database. |
| V-07 | Kategori Aset yang masih dipakai aset aktif bisa dihapus. | H5 | 3 | `asset_categories.deleted_at` terisi, aset 0001 masih merujuk. |
| V-08 | Ajukan Penyesuaian Nilai Aset 500: `AssetCategoryAccount tidak ditemukan`; akun per cabang tidak punya UI. | H9, H6 | 4 | Log. |
| V-09 | Ajukan Stock Entry Transfer tanpa gudang tujuan 500 (`warehouse_id cannot be null`). | H5 | 3 | Log, `error_logs`. |
| V-10 | Lokasi Aset dengan nama ganda 500, bukan pesan validasi. | H9 | 3 | Log. |
| V-11 | Kode cabang ganda diterima (`CBU` dua kali). | H5 | 3 | Tabel `branches`. |
| V-12 | `/logs` halaman putih kosong. | H1 | 3 | Browser. |
| V-13 | Rate limit login tidak menghitung username yang tidak ada, dan kunci login lewat username hanya berbasis IP. | Keamanan | 2 | `LoginRequest.php`. Percobaan pada akun yang ada tetap dibatasi. |
| V-14 | Lupa password membedakan email terdaftar dan tidak; route tanpa throttle. | Keamanan | 2 | `PasswordResetLinkController.php`. |
| V-15 | Field wajib kosong hanya ditandai gelembung bawaan browser berbahasa Inggris. Tidak ada pesan dalam form, dan field bisa berada di luar layar. Ini sumber klaim "Simpan tidak merespons". | H1, H9 | 2 | Browser. |
| V-16 | Diskon PO tidak terbawa ke Purchase Invoice: PO-0002 diskon 10% (1.498.500), PI-0002 1.665.000. | Data/hitung | 3 | Tabel `purchase_orders` dan `purchase_invoices`. |
| V-17 | Kurs transaksi valas terisi otomatis dari Frankfurter API (18.418), bukan dari tabel kurs perusahaan (16.500,50). | H4, data | 3 | Browser; `NumberInput/fetchExchangeRate.js`. Perlu keputusan sumber kurs. |
| V-18 | Sakelar alokasi pembayaran (`payment_allocation_enabled`) tidak punya UI. | H6, H7 | 2 | Tidak ada di `resources/js`; saya aktifkan lewat DB lokal. |
| V-19 | Sesudah Simpan, halaman rincian diminta 5 sampai 6 kali berturut-turut. | Kinerja | 2 | Rekaman XHR pada SO dan Quotation. |
| V-20 | Pesan error validasi bisa hilang: request web lain yang menyelip sebelum `GET` pengalihan menghabiskan flash session, lalu antarmuka menampilkan "Success" padahal tidak tersimpan. | H1, H9 | 3 | Uji terkendali: 4 error tanpa sisipan, 0 dengan `/notifications` menyelip. |
| V-21 | Pembayaran boleh ditanggali sebelum revaluasi yang sudah diposting tanpa peringatan. Faktur USD yang lunas menyisakan piutang -50.449,50 sampai revaluasi dibalik otomatis pada hari pertama periode berikutnya (perilaku `FxRevaluationService`), dan sementara itu pemeriksaan revaluasi memblokir Hard Close. Pelunasan memakai nilai awal dan itu wajar. | H5 | 2 | `general_ledgers` akun 1231; kode service. Perlu penilaian akuntan. |
| V-22 | Tombol Balik pada jurnal bertanggal masa depan (jurnal revaluasi) tidak bisa disimpan: tanggal minimum 31 Des lebih besar daripada maksimum hari ini, tanpa pesan. | H5, H9 | 2 | Pemeriksa kedua di browser. |
| V-23 | Kurs transaksi USD menuntut kurs tipe Transaction; kurs Spot yang ada diabaikan, sementara form sudah mengisi angka Frankfurter. | H2, H5 | 2 | Log `ValidationException`. |

| V-24 | Master yang baru disimpan langsung bertanda `have_transactions` (Customer, Gudang, Kategori, Satuan, Atribut, Metode Bayar, dan lainnya), sehingga tombol Hapus dan checkbox hilang dan server menolak penghapusan. Penyebab: baris `commands` milik record itu sendiri dihitung sebagai referensi (`config/have_transactions.php` tidak mengecualikan tabel `commands`). | H3, data | 3 | Database: satu-satunya rujukan adalah baris `commands` self (dan cabang alamat untuk Customer). |
| V-25 | Format varian yang diketik sebagai teks `{Item Code}-{Atribut}` (bukan lewat saran) lolos validasi dan menghasilkan dua varian berkode identik. | H5, data | 3 | Tabel `item_variants`. |
| V-26 | Journal Voucher menerima tanggal `31-02-2026` lalu menyimpannya sebagai 3 Maret (lewat payload server). | H5, data | 2 | `JournalVoucherRequest.php:72` (`CarbonImmutable::parse`). |
| V-27 | Nilai ekstrem atau dua Simpan paralel memberi 500: nilai di luar rentang, tanggal 1900, deadlock, dan bentrok `formating_series`. | H9 | 3 | `storage/logs/laravel.log`. Pesan SQL tampil ke klien karena `APP_DEBUG=true` di lokal. |

## 2. Klaim agent yang dibatalkan atau diturunkan

| Klaim | Penilaian |
|---|---|
| Quotation, Sales Order, atau Purchase Order "Berhasil" tetapi tidak tersimpan (S-6, S-10, S-11, PURCHASE, FINANCE3-1, FINANCE3-2) | **Tidak dapat saya reproduksi.** Saya menyimpan SO IDR, SO USD, dua PO, dan satu Quotation; semuanya tersimpan. Quotation pertama ditolak dengan pesan jelas karena `attn` dan `introduction` wajib. Tetapi agent gagal berulang, termasuk saat berjalan sendirian, jadi **penyebabnya belum diketahui** dan tidak boleh dianggap selesai. Akarnya kemudian ditemukan: V-20. |
| Lookup `/model` membocorkan pengguna, pemasok, cabang ke `kasirb` | Guard `select` pada lookup generik memang opt-in (keputusan Q-P2-17). Bukan bug; perlu keputusan bila model Pengguna dan Pemasok ingin ikut dijaga. |
| Stack trace dan path server pada 404/405 | `APP_DEBUG=true` di lingkungan lokal. Pastikan `false` di server. |
| `/tags` halaman kosong | `/tags` hanya endpoint JSON, tanpa halaman. Sev 1. |
| Selisih PPN | "12% (DPP Nilai Lain 11/12)" adalah tarif efektif 11%. Benar. |
| PPN masuk ke beban atau Penjualan; beban dokumen masuk "Beban Penyusutan" | Konfigurasi Posting Profile uji (akun pajak tidak dipetakan, akun beban dipilih sembarang). |

## 3. Yang lulus

Tambahan gelombang lanjutan: setujui, tolak, dan klik ganda persetujuan; `kasirb` menyetujui sendiri ditolak (403); penyusutan terjadwal 5 x 1.800.000 benar; amend menyalin data; FX revaluation dan selisih kurs terealisasi cocok hitungan manual; Soft Close, Hard Close, penolakan posting ke periode tertutup, dan buka kembali periode Januari.

Hitungan SO, PO, diskon, pajak, dan Trial Balance cocok dengan hitungan manual; jurnal seimbang; Quotation tersimpan; SO mata uang USD tersimpan dengan konversi benar; Purchase Invoice dan pembayaran penuh maupun sebagian; alokasi satu pembayaran ke dua invoice, alokasi melebihi sisa ditolak, batal pembayaran mengembalikan sisa; transfer kas; admin cabang utama bisa mengubah dokumen cabang lain; rantai PO sampai pembayaran keluar dan SO sampai pembayaran masuk berjalan; unggahan berbahaya dan kosong ditolak; XSS tampil sebagai teks; tanda minus ditolak; nama Pajak dan Kategori Aset ganda ditolak; login tidak membocorkan akun; open redirect tidak bisa; `kasirb` mendapat 404/403 untuk dokumen dan halaman terlarang, mass assignment `branch_id`/`status` diabaikan, header cabang basi 409.

## 4. Temuan lain dari agent

Severity dari agent. "Belum diverifikasi" berarti ulangi dulu sebelum diperbaiki; sebagian bisa berasal dari keterbatasan otomasi. Temuan sev 0 dan 1 ada di catatan mentah scratchpad.

### ASSET

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-ASSET-11 | 3 | Dialog Penyesuaian Nilai Baru terlalu sempit (proporsi) | Belum diverifikasi |
| T-ASSET-16 | 3 | Movement tampak langsung berlaku setelah Ajukan (dugaan) | Terbukti (pemeriksa kedua): Movement 0002 (/assetMovements/01mac7wgbpcw5h70tmt6aa2qgz) status "Submitted", baris: Mesi |
| T-ASSET-19 | 3 | Form Maintenance: baris tugas tidak bisa diisi lewat otomasi browser (belum jelas dari sisi manusia) | Belum diverifikasi |
| T-ASSET-7 | 3 | Jadwal penyusutan tidak tampil di UI (tidak bisa diverifikasi dari browser) | Terbukti (pemeriksa kedua): /assets/01mac7rec2svyp54cd0mkf3fzj (Mesin Uji 01, 0002), tab Purchase & Depreciation: fiel |
| T-ASSET-1 | 2 | Kategori Aset: nama duplikat ditolak, tetapi pesan memakai kunci mentah Inggris | Dibantah: Duplikat "Mesin Uji" ditolak dengan pesan "The category name has already been taken." Itu  |
| T-ASSET-10 | 2 | Nilai Aset Saat Ini tampil 0,00 di dialog Baru (sebelum simpan) | Belum diverifikasi |
| T-ASSET-13 | 2 | Header kolom mentah "asset.movement.columns.asset_id" di tabel item Perpindahan Aset | Terbukti (pemeriksa kedua): /assetMovements/create: header tabel tampil "asset.movement.columns.asset_id". |
| T-ASSET-14 | 2 | Input lokasi sumber/tujuan di tabel Perpindahan terlalu sempit | Belum diverifikasi |
| T-ASSET-17 | 2 | Pesan dan kunci teks Inggris di Asset Settings | Dibantah: /settings/modules/asset tidak memuat kunci mentah (regex `a.b.c` kosong). Teks Inggris kar |
| T-ASSET-18 | 2 | Daftar Work Orders dan Maintenance: tombol buat hanya ada di satu layar | Terbukti (pemeriksa kedua): /assetServices (Work Orders) punya tombol "Add Work Order". /assetMaintenances tidak punya |
| T-ASSET-8 | 2 | Aset: pilih Tanggal lewat picker hanya tersimpan setelah Enter | Belum diverifikasi |
| T-ASSET-20 | ? | Work Order (Servis) repair: pilihan tanggal kerusakan tidak bisa diisi lewat otomasi | Belum diverifikasi |

### AUTH

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-AUTH-6 | 3 | Tombol Back setelah logout menampilkan halaman lama (DATA, severity 3, TERVERIFIKASI tampilan) | Terbukti (pemeriksa kedua): Keluar dari menu avatar (/dashboard-view) → /login. Tombol Back (history.back) menampilkan |
| T-AUTH-10 | 2 | Tidak ada toggle show/hide password (H7/H6, severity 2, TERVERIFIKASI) | Terbukti (pemeriksa kedua): resources/js/Pages/Auth/Login.jsx:110 memakai `<input type="password">` polos; komponen Pa |
| T-AUTH-2 | 2 | Kunci throttle memakai IP saja untuk login username (KEAMANAN, severity 2, DUGAAN) | Dibantah: app/Http/Requests/Auth/LoginRequest.php:96: throttle key = `email |
| T-AUTH-3 | 2 | Header keamanan tidak ada; X-Powered-By bocor (KEAMANAN, severity 2, TERVERIFIKASI) | Terbukti (pemeriksa kedua): fetch /dashboard-view (200): header "x-powered-by: PHP/8.4.23"; tidak ada Content-Security |
| T-AUTH-7 | 2 | Legacy SSO: token kosong memicu 500 (BUG, severity 2, TERVERIFIKASI) | Dibantah: Kode: app/Http/Controllers/Auth/LegacySsoController.php. Token kosong: `str_contains('', ' |
| T-AUTH-8 | 2 | Halaman error memuat jejak dan path server (KEAMANAN, severity 2, TERVERIFIKASI di lingkungan dev) | Lokal saja (APP_DEBUG) |
| T-AUTH-9 | 2 | Tamu harus memilih bahasa dulu; semua halaman terlindung masuk ke /lang (H1/H3, severity 2, TERVERIFIKASI) | Terbukti (pemeriksa kedua): Tamu (incognito, belum pilih bahasa) buka /login → diarahkan ke /lang "Please select the l |

### FINANCE

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-FIN-1 | 3 | Tanggal JV: "Sekarang" di date picker tidak mengisi nilai (terverifikasi 3x, ulang 1x) | Dibantah: /journalVouchers/create (locale en): kosongkan field tanggal, klik "Now" lewat popup picke |
| T-FIN-13 | 3 | JV dengan tanggal 1 Juni 2025 (tahun fiskal 2025 tidak ada) diterima Simpan dan Ajukan | Dibantah: /settings/fiscalPeriods: "Enforce Fiscal Periods" OFF (aria-checked=false). Deskripsi UI:  |
| T-FIN-8 | 3 | Combobox Pelanggan di Pembayaran Masuk tidak menemukan pelanggan (BLOKIR uji, terverifikasi 3x) | Dibantah: pembayaran masuk berhasil di CHAIN |
| T-FIN-12 | 2 | Periode dan tahun bisa dipakai tanpa penegakan periode (sesuai status, perlu keputusan) | Dibantah: /settings/fiscalPeriods: Enforce Fiscal Periods OFF; teks UI "Off by default so historical |
| T-FIN-2 | 2 | Pesan validasi JV mentah bahasa Inggris dan tanpa format | Belum diverifikasi |
| T-FIN-6 | 2 | Batal jurnal (JVC-0001/26) berhasil, GL baris jurnal hilang tanpa jejak reversal (perlu konfirmasi spek) | Belum diverifikasi |
| T-FIN-10 | ? | Dialog form dengan perubahan belum tersimpan: pilihan "Simpan sebagai Draf" dan "Tinggalkan" jelas (positif). | Belum diverifikasi |
| T-FIN-14 | ? | Jurnal tidak punya periode tercatat saat dibuat (dugaan, belum diuji) | Belum diverifikasi |
| T-FIN-15 | ? | Jurnal stok (PSN/StockEntry) memakai tanggal 21 Des 2026 pukul 05.00 (catatan) | Belum diverifikasi |
| T-FIN-17 | ? | Log Parity Posting kosong ("0 catatan"). Filter lengkap tampil (jenis dokumen, status, rentang tanggal). Positif, tidak  | Belum diverifikasi |
| T-FIN-18 | ? | Posting Profile: daftar kolom "Nama" di urutan pertama (sesuai perbaikan B). Profil Uji Utama versi 1 Aktif, "13 peran t | Belum diverifikasi |
| T-FIN-19 | ? | Pajak: Nama di urutan pertama (sesuai perbaikan B). Daftar: "PPN 12% Uji" dan "PPN 12% (DPP Nilai Lain 11/12)". Positif. | Belum diverifikasi |
| T-FIN-9 | ? | Tipe Pihak "Pemasok" di Pembayaran Masuk tidak mengubah daftar: opsi tetap "Pencarian Lanjutan" (pengamatan) | Belum diverifikasi |

### INVENTORY

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-INV-1 | 3 | Draft form Barang lama ikut tersimpan ke barang baru (data tercampur) (DATA, severity 3, verifikasi 1x) | Dibantah: /items/create: isi Name "DRAFTUJI-BARANG-LAMA" (form jadi dirty: muncul dialog beforeunloa |
| T-INV-2 | 3 | Simpan form Barang dengan field wajib kosong tanpa umpan balik (H9, severity 3) | Terbukti (pemeriksa kedua): /items/create, klik Simpan saat kosong: hanya bubble bawaan browser "Please fill out this  |
| T-INV-5 | 3 | Ajukan kadang menampilkan toast "Berhasil" padahal dokumen tetap Draf (DATA/H1, severity 3, terverifikasi 2x dengan relo | Belum diverifikasi |
| T-INV-11 | 2 | Layar 375 px: daftar tanpa kode dan kategori (H8/H4, severity 2) dan Buku Besar kosong (dugaan) | Terbukti (pemeriksa kedua): /items di viewport 375 px: daftar hanya menampilkan nama. Kolom kode dan kategori tidak ta |
| T-INV-12 | 2 | Header Buku Besar Stok dalam bahasa Inggris (H4/H2, severity 2, terverifikasi) | Belum diverifikasi |
| T-INV-4 | 2 | Stok kurang: pesan Gagal Inggris campur Indonesia (H2, severity 2, terverifikasi) | Belum diverifikasi |
| T-INV-6 | 2 | Kuantitas 0 dan batas minimum 1 (VALIDASI, severity 2) | Belum diverifikasi |
| T-INV-9 | 2 | Halaman Pengaturan Persediaan memakai breadcrumb "Sales" (H4, severity 2, terverifikasi) | Dibantah: /settings/modules/inventory: breadcrumb "Core / Pengaturan Persediaan" (bukan "Sales"). |
| T-INV-8 | ? | Batal (cancel) dokumen selesai tidak memberi respons di browser uji (TIDAK DIUJI) | Belum diverifikasi |

### LANG

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-LANG-1 | 3 | Kunci mentah pada grafik Dashboard Helpdesk | Belum diverifikasi |
| T-LANG-11 | 3 | Ticket: tanggal format Amerika di UI Indonesia | Terbukti (pemeriksa kedua): Locale diganti ke Bahasa Indonesia (lalu dikembalikan di akhir). /tickets/01mac2q666x6mpyx |
| T-LANG-15 | 3 | Dashboard Sales: judul widget Indonesia pada English | Belum diverifikasi |
| T-LANG-17 | 3 | Halaman /files, /logs, /users/create tidak tampil (kosong / JSON mentah) | Terbukti (pemeriksa kedua): /files, /logs, /users/create: innerText halaman kosong (tidak ada konten, tidak ada JSON). |
| T-LANG-2 | 3 | Kunci mentah pada judul kolom Template Cetak dan Template Email | Terbukti (pemeriksa kedua): /settings/printTemplates (UI id): judul kolom "core.printTemplate.columns.name_model" tamp |
| T-LANG-3 | 3 | Kunci mentah `purchase.purchaseOrder.columns.net_total` pada Purchase Order | Terbukti (pemeriksa kedua): /purchaseOrders/01mac66rkx7me158bxqcm26j6g: teks "purchase.purchaseOrder.columns.net_total |
| T-LANG-5 | 3 | Daftar Sales Orders Inggris penuh (Indonesia aktif) | Tidak terulang (hasil awal terpengaruh pergantian bahasa antar agent) |
| T-LANG-6 | 3 | Daftar Warehouses Inggris penuh | Tidak terulang (idem) |
| T-LANG-7 | 3 | Daftar Item Alternatives, Asset Value Adjustment, Payment Term Templates, Roles: Inggris penuh | Tidak terulang (idem) |
| T-LANG-8 | 3 | Halaman Create Asset (Asset Baru) Inggris penuh | Dibantah: /assets/create (Indonesian): "Aset Baru", "Simpan", "Identitas & Lokasi", "Nama Aset *", " |
| T-LANG-9 | 3 | Rincian Sales Order: tombol, tab, dan tabel Inggris | Terbukti (pemeriksa kedua): /salesOrders/01macav4d2q170mb3eq028921a (CBU/SO-0013/26, UI id): tombol "Sync Items", "Mar |
| T-LANG-10 | 2 | Judul dan tombol campur pada daftar lain | Belum diverifikasi |
| T-LANG-12 | 2 | Toast/format waktu 12 jam Inggris pada UI Indonesia | Terbukti (pemeriksa kedua): Locale id: /tickets/01mac2q666x6mpyxjzzzwzzrd3 menampilkan "12/21/2026, 10:35:23 AM" (form |
| T-LANG-13 | 2 | Judul dan kolom campur di Seri Pemformatan dan Template Cetak | Belum diverifikasi |
| T-LANG-14 | 2 | Format angka tidak mengikuti bahasa (English) | Terbukti (pemeriksa kedua): Locale English (sebelum diganti): angka "100.000.000,00" dan "120.000.000,00" di /assetVal |

### MASTER

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-MASTER-7 | 3 | Form Barang: Simpan tanpa Kategori dan Satuan tidak menampilkan pesan | Terbukti (pemeriksa kedua): Akar sama dengan T-INV-2. Form Barang: Simpan kosong hanya memunculkan bubble bawaan brows |
| T-MASTER-1 | 2 | Kolom "Kode" di daftar cabang menampilkan Nama, bukan Kode | Terbukti sebagian: kolom daftar cabang tidak sejajar dengan tajuknya (dua pemeriksa, uraian berbeda) |
| T-MASTER-11 | 2 | Template syarat pembayaran: baris termin kosong ikut tersimpan | Belum diverifikasi |
| T-MASTER-3 | 2 | Pesan validasi server menampilkan kunci mentah (Inggris) | Belum diverifikasi |
| T-MASTER-4 | 2 | Isian Negara bisa diketik tanpa dipilih, lalu gagal di server | Belum diverifikasi |
| T-MASTER-5 | 2 | Tahun fiskal duplikat: "Berhasil" padahal tidak ada perubahan | Belum diverifikasi |
| T-MASTER-6 | 2 | Gudang duplikat kode: pesan campur Indonesia dan kunci Inggris | Belum diverifikasi |
| T-MASTER-8 | 2 | Pemasok: pesan "Isian banks wajib diisi" memakai kunci mentah | Terbukti (pemeriksa kedua): Kode: app/Http/Requests/Purchase/SupplierRequest.php:28 mewajibkan `banks`. Grep di lang/e |
| T-MASTER-12 | ? | Pajak duplikat ditolak dengan kunci mentah (catatan positif) | Belum diverifikasi |

### PURCHASE2

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-PURCHASE2-3 | 3 | Simpan pemasok dengan nama+email sama "Berhasil" tapi tidak tersimpan (dugaan kuat) | Belum diverifikasi |
| T-PURCHASE2-1 | 2 | Endpoint datatable PO bocorkan pesan internal dan jejak stack | Lokal saja (APP_DEBUG) |
| T-PURCHASE2-2 | 2 | Halaman langsung /suppliers/create dan /customers/create kosong (200, body 0 byte) | Terbukti (pemeriksa kedua): /suppliers/create dan /customers/create: body innerText 0 karakter setelah 3,5 dtk. |
| T-PURCHASE2-4 | ? | Isian bank pada form pemasok tidak terbaca sebagai terisi (dugaan, belum dipastikan) | Belum diverifikasi |

### RBAC

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-RBAC-2 | 3 | Simpan rincian pengguna gagal: "Isian roles minimal terdiri dari 1 item" walau peran dicentang | Belum diverifikasi |
| T-RBAC-1 | 2 | Form Pengguna: daftar Peran kosong saat "Tambah Pengguna" (tanpa pilihan peran) | Terbukti (pemeriksa kedua): (lihat bagian RBAC di atas). |
| T-RBAC-3 | 2 | Sumber kata sandi pengguna tidak jelas (H10/H6) | Belum diverifikasi |
| T-RBAC-5 | ? | Tautan 404 tidak uniform di sisi JSON (lihat T-RBAC-4) dan halaman edit dokumen menampilkan 405 dengan stack trace (suda | Lokal saja (APP_DEBUG) |

### RBAC2

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-RBAC2-6 | 2 | /files kosong 200 untuk URL daftar | Terbukti (pemeriksa kedua): /files: body innerText 0 karakter (setelah 4 dtk). |

### RESP

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-RESP-1 | 3 | Daftar Purchase Orders kosong di lebar 375 | Terbukti (pemeriksa kedua): /purchaseOrders lebar 375 (resize freeform): 0 tabel, teks halaman hanya judul + "Tambah P |
| T-RESP-2 | 2 | Kartu Payment Entries di 375 menampilkan timestamp mentah | Belum diverifikasi |
| T-RESP-3 | 2 | Tabel daftar: kolom akhir tersembunyi di balik scroll horizontal, header terpotong per kata (768 dan 1024) | Belum diverifikasi |
| T-RESP-5 | 2 | Form Sales Order Baru: tabel item tidak terbaca di 375 | Belum diverifikasi |

### SALES

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| S-1 | 3 | Status Lead "Baru" tampak terpilih tapi tidak terkirim (terverifikasi 1 kali) | Belum diverifikasi |
| S-7 | 3 | Mengubah "Gudang Asal" (header) setelah item diisi mengosongkan item, total tetap lama (HITUNG, sev 3) | Belum diverifikasi |
| S-8 | 3 | Template Syarat Pembayaran "Net 30 Uji" di SO: due date tidak dihitung dan baris kosong tambahan (H5/HITUNG, sev 2-3) | Belum diverifikasi |
| S-9 | 3 | Simpan SO/Quotation sering tidak merespons pada klik pertama dan gagal diam-diam bila ada isian wajib kosong (H1/H5, sev | Satu akar dengan V-15 |
| S-2 | 2 | Header lead terkonversi menampilkan kunci mentah "status.converted" | Terbukti (pemeriksa kedua): /leads: sel Status di daftar Lead berisi kunci mentah "status.converted" (di sel, bukan he |
| S-3 | 2 | Breadcrumb modul tidak konsisten antar halaman CRM | Belum diverifikasi |
| S-4 | 2 | Dropdown "Sumber Lead" hanya berisi "Pencarian Lanjutan" | Belum diverifikasi |
| S-5 | ? | Opportunity: Simpan berhasil, tetap di form lalu pindah ke rincian (OK) | Belum diverifikasi |

### SALES2

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| S-7 | 2 | Ganti Gudang Asal header mengosongkan item, total tetap lama: SEBAGIAN SALAH | Belum diverifikasi |

### SERVICE

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-SERVICE-1 | 3 | Item Perbaikan (Work Order) hanya menampilkan item berkategori tipe Kendaraan; data uji tidak punya item seperti itu | Belum diverifikasi |
| T-SERVICE-12 | 3 | Monitoring Work Order tidak memuat Work Order baru | Belum diverifikasi |
| T-SERVICE-13 | 3 | Laporan Penjualan menghitung Sales Order berkode DRAFT | Terbukti (pemeriksa kedua): /reports/sales: "Total Transaksi 18" = 15 SO berkode normal + 3 SO berkode "CBU/SO-(DRAFT/ |
| T-SERVICE-9 | 3 | Laporan Laba Rugi: Beban negatif, Laba Bersih positif. Penyebab dugaan: akun 5110 (Penyesuaian Stok) kredit | Akar terbukti (stok masuk dikredit ke akun beban 5110, saldo negatif); total laporan sudah positif sesudah data bertambah |
| T-SERVICE-10 | 2 | Kunci mentah dan label Inggris di laporan | Terbukti (pemeriksa kedua): /reports/income-statement (locale id): judul "Income Statement" Inggris, kolom "Nama Akun" |
| T-SERVICE-11 | 2 | Buku Besar Pelanggan dan Pemasok: daftar pihak kosong tanpa penjelasan, pesan Inggris | Belum diverifikasi |
| T-SERVICE-14 | 2 | Tanggal diketik di filter laporan tersimpan salah dan terbawa ke halaman lain | Belum diverifikasi |
| T-SERVICE-15 | 2 | Format tanggal dan angka tidak konsisten | Belum diverifikasi |
| T-SERVICE-2 | 2 | Pesan validasi Work Order memakai kunci mentah "items.0.quantity" | Belum diverifikasi |
| T-SERVICE-3 | 2 | Kosong pada field wajib Work Order: pesan bawaan browser berbahasa Inggris | Belum diverifikasi |
| T-SERVICE-4 | 2 | Campuran bahasa dan kunci mentah di form/halaman Work Order | Belum diverifikasi |
| T-SERVICE-7 | 2 | Pesan unggah berkas memakai kunci mentah "files.0" | Belum diverifikasi |
| T-SERVICE-8 | 2 | Format tanggal dan label Inggris di rincian tiket | Belum diverifikasi |

### SETTINGS

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-SETTINGS-13 | 3 | Template Email: kunci terjemahan mentah tampil sebagai judul kolom | Terbukti (pemeriksa kedua): /settings/emailTemplates: judul kolom mentah "core.emailTemplate.columns.name_model". |
| T-SETTINGS-14 | 3 | Pengaturan Purchase seluruhnya berbahasa Inggris | Dibantah: /settings/modules/purchase: judul "Pengaturan Pembelian", tombol "Simpan", label "Transaks |
| T-SETTINGS-19 | 3 | Dialog hapus ToDo menampilkan kunci terjemahan mentah | Belum diverifikasi |
| T-SETTINGS-24 | 3 | Upload tanda tangan pengguna: toast berisi kunci mentah | Belum diverifikasi |
| T-SETTINGS-26 | 3 | Dialog Upload logo seluruhnya berbahasa Inggris | Belum diverifikasi |
| T-SETTINGS-1 | 2 | Telepon perusahaan menerima huruf tanpa validasi format | Belum diverifikasi |
| T-SETTINGS-10 | 2 | Seri Pemformatan: pesan validasi campur bahasa dan kalimat berulang | Belum diverifikasi |
| T-SETTINGS-12 | 2 | Skema Persetujuan: simpan gagal dengan toast "Gagal" tanpa alasan | Belum diverifikasi |
| T-SETTINGS-15 | 2 | Judul halaman Filter Templates dan tombol campur bahasa | Belum diverifikasi |
| T-SETTINGS-17 | 2 | Validasi angka native berbahasa Inggris di Pengaturan Penjualan | Belum diverifikasi |
| T-SETTINGS-22 | 2 | /notifications: menampilkan JSON mentah ke pengguna | Terbukti (pemeriksa kedua): /notifications: body mentah `{"notifications":[{"id":...,"type":"App\\Notifications\\...`  |
| T-SETTINGS-23 | 2 | ToDo: submit gagal diam-diam (field "priority" tersembunyi, tidak bisa difokus) | Satu akar dengan V-15 |
| T-SETTINGS-25 | 2 | Upload logo perusahaan: pesan kosong memakai nama field "files.0" | Belum diverifikasi |
| T-SETTINGS-27 | 2 | File yang ditolak tetap ada di daftar unggah | Belum diverifikasi |
| T-SETTINGS-6 | 2 | Pesan validasi kosong campur bahasa: "Gagal Isian code wajib diisi." | Belum diverifikasi |
| T-SETTINGS-2 | ? | Form Pengaturan Email: nilai Alamat Pengirim tidak divalidasi format email di sisi klien (dugaan) | Belum diverifikasi |
| T-SETTINGS-8 | ? | Dialog Negara: label "Zona Waktu" dan tab "Detail Negara" dipisah tanpa pesan jelas | Belum diverifikasi |

### PURCHASE (gelombang 1)

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| P-1 | 3 | Klik ganda Simpan pada Purchase Request membuat dua draf identik (2 kali) | Terlihat di DB: beberapa draf PR. Temuan klik ganda 20 Des MASIH TERJADI |
| P-2 | 2 | Template syarat "Net 30" mengisi jatuh tempo dengan hari ini | Belum diverifikasi |

### CHAIN

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-CHAIN-D | 2 | Sesudah Simpan dokumen tetap "Belum Disimpan", tombol Ajukan muncul setelah muat ulang | Belum diverifikasi |
| T-CHAIN-K | 2 | Form Pembayaran Keluar berjudul "Pembayaran Masuk" | Belum diverifikasi |

### ALLOC

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-ALLOC-1 | 3 | Sales Invoice dari SO USD "Success" tanpa dokumen | Terkait O-01, belum diverifikasi |
| T-ALLOC-3 | 2 | Pesan validasi alokasi berbahasa Inggris | Belum diverifikasi |
| T-ALLOC-4 | 2 | Tanda minus pada alokasi hilang tanpa pesan | Sesuai keputusan menolak minus; pesannya yang kurang |
| T-ALLOC-8 | 2 | Baris item kosong kedua menjadi wajib | Belum diverifikasi |

### Gelombang lanjutan (alur yang belum teruji)

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-USD-2 | 2 | Kurs yang diketik di Payment Entry USD tampil di layar tetapi terkirim `null` | Kemungkinan sesuai rancangan: tanpa centang override kolom kurs read-only dan server memakai kurs master; perlu dicek manual |
| T-APPR-2 | 3 | Skema persetujuan tidak bisa diubah, dinonaktifkan, atau dihapus lewat UI | Terbukti (pemeriksa kedua): /settings/approvalSchemes: kolom Aksi kosong di baris "Sales Orders_bfjft" (Aktif). Tidak  |
| T-APPR-3 | 3 | Scrap aset tanpa konfirmasi, juga untuk aset yang sudah ditagihkan | Belum diverifikasi |
| T-LIFE-1 | 3 | "Jadwalkan Perawatan" mengubah status aset tanpa konfirmasi dan tanpa catatan perawatan | Belum diverifikasi |
| T-CLOSE-6 | 3 | Profil posting baru tidak bisa berlaku hari ini, jadi transaksi hari ini memakai profil lama | Perlu keputusan |
| T-CRUD-1 | 3 | Lima daftar master tanpa aksi edit atau hapus, rincian tanpa tombol hapus | Terbukti (pemeriksa kedua): /warehouses: kolom Aksi kosong di baris (tanpa tombol edit/hapus; kode jadi tautan). Perta |
| T-CRUD-2 | 3 | Nama Kategori ganda diterima | Belum diverifikasi |
| T-WIDE-1 | 3 | Lebar 768: tombol aksi rincian keluar layar | Terbukti (pemeriksa kedua): /salesOrders/01macav4d2q170mb3eq028921a di lebar 768: tombol "Buat Keputusan" berada di x= |
| T-WIDE-3 | 3 | Payment Entry di 1440 melebar, panel kanan terpotong | Belum diverifikasi |
| T-WIDE-7 | 3 | Kunci mentah `created_at` di sembilan laporan | Terbukti (pemeriksa kedua): /reports/work-order: header "created_at" mentah. Delapan laporan lain belum dicek. |
| T-WIDE-8 | 3 | Laporan Work Order campur bahasa dan nilai enum mentah | Terbukti (pemeriksa kedua): /reports/work-order (Bahasa Indonesia): header "Action, Code, Asset, Type, Damage Date, St |
| T-AMEND | 2 | Dokumen yang dibatalkan bisa di-amend dua kali (`-26-1` dan `-26-2`) | Terbukti di database |
| T-APPR3-6 | 2 | Alasan penolakan tidak tampil bagi pembuat dokumen | Belum diverifikasi |
| T-APPR3-8 | 2 | Tolak tanpa alasan diterima | Perlu keputusan |
| T-APPR3-12 | 2 | Pembuat tidak bisa membatalkan dokumen yang menunggu persetujuan | Perlu keputusan |
| T-USD-3 | 2 | Pesan galat kurs berbahasa Inggris | Terbukti di log |

## 5. Gelombang 3 dan cakupan yang belum selesai

### Diuji di gelombang 3

| Butir | Hasil |
|---|---|
| Tutup tahun 2025 | Lulus. Tahun dibuat lewat UI, Hard Close 12 periode, jurnal penutup memindahkan 9.001.000 ke Laba Ditahan, Reopen membalik persis. Butuh penyesuaian data lokal: posting profile berlaku sejak 2025 dengan peran `retained_earnings`, dan Desember dibuka ke Soft Close dulu. |
| Payment Entry USD dengan kurs override | Lulus untuk 16.600,5 (selisih kurs 1.665 cocok). Kurs 0 atau kosong diam-diam memakai kurs master; minus dibuang menjadi positif; 1 dan 999.999.999.999 diterima tanpa batas. |
| Konversi satuan | 2 Box = 24 pcs dan nilai per unit benar; stok kurang ditolak. Faktor 0 diterima; faktor negatif lewat server diterima pada item. |
| Unggah gambar | SVG berskrip, PHP bernama `.jpg`, dan file kosong ditolak. File 11 MB memberi toast sukses palsu tanpa berkas tersimpan (PHP lokal membatasi 2 MB). |
| Varian | Dibuat dan dipakai di PO (lihat V-25). |
| Repack | Tidak ada di aplikasi (Stock Entry hanya transfer, issue, consumption, receipt). |
| Hapus master | Lihat V-07 dan V-24. Lokasi Aset, Kategori Aset, dan User bisa dihapus tunggal dan massal. |
| Matriks isian | Customer, Tax, Warehouse, Supplier, Item, Branch, Account, Payment Term, PO, SO, JV, Stock Entry, SI, Payment Entry. Asset tidak teruji. Rincian per sel ada di catatan agent. |
| Ukuran layar | 52 halaman create pada 375, 768, 1024, 1440: tidak ada overflow horizontal dokumen. `/customers/create` dan `/suppliers/create` kosong bila dibuka langsung. |

### Klaim agent yang dibantah

- "PO menampilkan Success tetapi tidak tersimpan": direproduksi dua kali oleh pengawas, keduanya tersimpan. Penyebab klaim: field wajib kosong.
- "Tanggal di periode 2025 yang hard closed diterima": penegakan periode sedang OFF, jadi sesuai rancangan. Penolakan saat ON sudah terbukti.

### Klaim agent yang belum diverifikasi pengawas

- Kode cabang dan nama Supplier/Payment Term ganda diterima; nomor akun `0`, `-1`, `12.5` diterima; `credit` 12,5 dibulatkan menjadi 13.
- Draf Sales Invoice boleh melebihi sisa SO (perilaku saat Submit belum diuji); gudang baris palsu tersimpan NULL di draf Stock Entry.
- `/workOrders/create`, `/users/create`, `/settings/branches/create`, `/settings/printTemplates/create` kosong bila dibuka langsung.

### Belum diuji

- Bahasa pada semua form; show dan edit pada berbagai ukuran layar; matriks isian form Asset.
- 81 temuan agent lama di bagian 4 yang belum diverifikasi ulang.

### Perubahan data lokal tambahan

Master dan sekitar 70 draf berawalan QA3, QM, dan QM2; tahun fiskal 2025 (periode 2025 kembali terbuka sebagian setelah Reopen, Desember Soft Close); posting profile v1 berlaku sejak 1 Januari 2025 dengan peran `retained_earnings`; penegakan periode OFF.

## 6. Status per butir permintaan

| Butir | Status |
|---|---|
| Mulai dari `origin/feat/finance-engine`, data bersih, `DatabaseSeeder` | Dilakukan |
| Fungsional per modul | Semua modul disentuh; celah di bagian 5 |
| Berbagai ukuran layar | Daftar semua modul di 375 sampai 1440; form utama sebagian |
| Bahasa | Daftar sidebar dan sebagian form, Indonesia dan Inggris |
| Kesesuaian database dan perhitungan | Diverifikasi untuk rantai beli, jual, stok, jurnal |
| Keamanan | Tamu, login, RBAC `kasirb`, unggahan, XSS |
| Variasi isian | Per form oleh agent; tidak merata |
| Komponen standar | Tidak ditemukan `select`, input tanggal, atau input angka mentah pada form yang dicek (RESP) |
| 10 heuristik dan severity | Dipakai |
| Agent Haiku, penilai akhir sesi utama | Dipakai; tidak semua temuan diverifikasi ulang (bagian 4) |

Temuan 20 Desember: mata uang dasar kosong sesudah seed, urutan kolom tautan, label tab, dialog Pajak, dialog kurs, dan harga negatif sudah **selesai**. Posting Profile tanpa bawaan dan klik ganda Simpan **masih terjadi**. Kolom Aksi di kiri kolom tautan adalah konsep yang disengaja (keputusan 21 Desember), bukan temuan.

## 7. Keputusan pemilik produk (21 Desember 2026)

| Pertanyaan | Keputusan | Tindak lanjut |
|---|---|---|
| Izin lookup generik Pengguna, Pemasok, Cabang | Harus dijaga izin | Perbaikan menyusul setelah pengujian |
| Posisi kolom Aksi pada daftar | Memang konsepnya: Aksi selalu paling kiri | Bukan temuan |
| Sumber kurs | Tabel kurs perusahaan, dan bisa juga mengambil dari Frankfurter | Perbaikan menyusul (V-17) |
| Kata sandi pengguna | Undangan mengisi lewat tautan undangan; register mengisi sendiri; pengguna Google bisa mengisinya di halaman profil | Halaman `/setup` sudah mengizinkan pengguna tanpa kata sandi mengisinya (`SetupUserRequest`); dialog ganti kata sandi (`PasswordController`) menuntut kata sandi lama. Perlu dipastikan halaman mana yang dimaksud |

## 8. Rekomendasi urutan perbaikan

1. V-20, V-01, V-02, V-16, V-17 (buku besar, stok, harga, kurs).
2. V-04, V-06, V-08 (fitur tidak bisa dipakai atau kehilangan data).
3. V-03, V-05, V-07, V-09, V-10, V-11 (validasi server).
4. O-01, V-12 sampai V-15, V-18, V-19.
