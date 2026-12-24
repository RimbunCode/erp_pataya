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

| V-28 | Cabang (`CBU`), Supplier, dan template Payment Term dengan nama atau kode ganda tersimpan; nomor akun `0`, `-1`, `12.5`, dan `' OR 1=1 --` diterima. | H5, data | 3 | Query database. Kode cabang ganda sama dengan V-11. |
| V-29 | Picker Template Payment Term di SO dan PO mengosongkan pilihan; jatuh tempo tidak berubah. | H1, H5 | 3 | Agent pemeriksa di browser (belum diulang pengawas). |
| V-30 | Kurs override 0 atau kosong diam-diam memakai kurs master; nilai negatif menjadi positif. | H1, H5 | 3 | Agent di browser dan database (belum diulang pengawas). |
| V-31 | Faktor konversi satuan 0 diterima. | H5, data | 3 | Agent; master satuan menyimpan 0. |
| V-32 | Unggah file 11 MB menampilkan sukses padahal tidak tersimpan (PHP lokal membatasi 2 MB). | H1 | 2 | Agent; tabel `files`. Terkait V-20. |

| V-33 | Sales Invoice boleh melebihi qty Sales Order: SO qty 2, faktur qty 3 diajukan dan diterima, SO menjadi `over_billed`. | H5, hitung | 3 | Agent di browser dan database (belum diulang pengawas). |
| V-34 | Draf SO di `localStorage` membuat halaman create Sales Order kosong sampai draf itu dihapus. | H1, H9 | 3 | Agent di browser (belum diulang pengawas). |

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
| T-ASSET-11 | 3 | Dialog Penyesuaian Nilai Baru terlalu sempit (proporsi) | Dibantah (agent pemeriksa): Form Penyesuaian Nilai (/assetValueAdjustments/create, halaman penuh, bukan dialog) di 1280 px: input Tanggal  |
| T-ASSET-16 | 3 | Movement tampak langsung berlaku setelah Ajukan (dugaan) | Terbukti (pemeriksa kedua): Movement 0002 (/assetMovements/01mac7wgbpcw5h70tmt6aa2qgz) status "Submitted", baris: Mesi |
| T-ASSET-19 | 3 | Form Maintenance: baris tugas tidak bisa diisi lewat otomasi browser (belum jelas dari sisi manusia) | Terbukti (agent pemeriksa): /assetMaintenances/create, Aset 0002 Mesin Uji 01 dipilih. DOM: dua baris tugas, masing-masing `input[name=tas |
| T-ASSET-7 | 3 | Jadwal penyusutan tidak tampil di UI (tidak bisa diverifikasi dari browser) | Terbukti (pemeriksa kedua): /assets/01mac7rec2svyp54cd0mkf3fzj (Mesin Uji 01, 0002), tab Purchase & Depreciation: fiel |
| T-ASSET-1 | 2 | Kategori Aset: nama duplikat ditolak, tetapi pesan memakai kunci mentah Inggris | Dibantah: Duplikat "Mesin Uji" ditolak dengan pesan "The category name has already been taken." Itu  |
| T-ASSET-10 | 2 | Nilai Aset Saat Ini tampil 0,00 di dialog Baru (sebelum simpan) | Terbukti (agent pemeriksa): resources/js/Pages/Asset/ValueAdjustments/Form.jsx:45 membaca `data?.current_asset_value ?? 0`. Di frontend, ` |
| T-ASSET-13 | 2 | Header kolom mentah "asset.movement.columns.asset_id" di tabel item Perpindahan Aset | Terbukti (pemeriksa kedua): /assetMovements/create: header tabel tampil "asset.movement.columns.asset_id". |
| T-ASSET-14 | 2 | Input lokasi sumber/tujuan di tabel Perpindahan terlalu sempit | Terbukti (agent pemeriksa): /assetMovements/create, Purpose=Transfer. 1280 px: input Lokasi Sumber dan Tujuan 159 px (klaim awal 124 px);  |
| T-ASSET-17 | 2 | Pesan dan kunci teks Inggris di Asset Settings | Dibantah: /settings/modules/asset tidak memuat kunci mentah (regex `a.b.c` kosong). Teks Inggris kar |
| T-ASSET-18 | 2 | Daftar Work Orders dan Maintenance: tombol buat hanya ada di satu layar | Terbukti (pemeriksa kedua): /assetServices (Work Orders) punya tombol "Add Work Order". /assetMaintenances tidak punya |
| T-ASSET-8 | 2 | Aset: pilih Tanggal lewat picker hanya tersimpan setelah Enter | Terbukti (agent pemeriksa): /assets/create tab Pembelian & Penyusutan. Klik field Tanggal Pembelian (popover terbuka), ketik 2026-12-01, k |
| T-ASSET-20 | ? | Work Order (Servis) repair: pilihan tanggal kerusakan tidak bisa diisi lewat otomasi | Dibantah (agent pemeriksa): /assetServices, Add Work Order, Type=Repair. Field "Pick a date and time" diisi "20/12/2026 10:30" lalu Enter: |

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
| T-FIN-2 | 2 | Pesan validasi JV mentah bahasa Inggris dan tanpa format | Terbukti (agent pemeriksa): Pesan validasi JV ada di lang/id/validation.php:27, dan `attributes` kosong (lang/id/validation.php:162), jadi |
| T-FIN-6 | 2 | Batal jurnal (JVC-0001/26) berhasil, GL baris jurnal hilang tanpa jejak reversal (perlu konfirmasi spek) | Terbukti (agent pemeriksa): DB: GL-0003/26 dan GL-0004/26 (referenceable JournalVoucher 01mabw3wbptazy2c75462sgcym) `deleted_at` = 2026-12 |
| T-FIN-10 | ? | Dialog form dengan perubahan belum tersimpan: pilihan "Simpan sebagai Draf" dan "Tinggalkan" jelas (positif). | Terbukti (agent pemeriksa): /journalVouchers/create (form Voucher Jurnal Baru; /journals/create = 404, tidak ada form). Isi Deskripsi (tex |
| T-FIN-14 | ? | Jurnal tidak punya periode tercatat saat dibuat (dugaan, belum diuji) | Dibantah (agent pemeriksa): DB: JV-0006/26 (transaction_date 2025-06-01, posted 2026-12-21 08:51:04) memang `fiscal_period_id` NULL. Namun |
| T-FIN-15 | ? | Jurnal stok (PSN/StockEntry) memakai tanggal 21 Des 2026 pukul 05.00 (catatan) | Terbukti (agent pemeriksa): DB: semua jurnal sumber StockEntry bertanggal `transaction_date` = 2026-12-21 05:00:00 (mis. JV-0044/26, JV-00 |
| T-FIN-17 | ? | Log Parity Posting kosong ("0 catatan"). Filter lengkap tampil (jenis dokumen, status, rentang tanggal). Positif, tidak | Terbukti (agent pemeriksa): /settings/postingParityLogs (rute /postingParityLogs = 404, rute sebenarnya di bawah /settings). Filter ada: D |
| T-FIN-18 | ? | Posting Profile: daftar kolom "Nama" di urutan pertama (sesuai perbaikan B). Profil Uji Utama versi 1 Aktif, "13 peran t | Terbukti (agent pemeriksa): /settings/postingProfiles: kolom pertama "Name"; profil "Profil Uji Utama" v1 status Active. Catatan: v1 tertu |
| T-FIN-19 | ? | Pajak: Nama di urutan pertama (sesuai perbaikan B). Daftar: "PPN 12% Uji" dan "PPN 12% (DPP Nilai Lain 11/12)". Positif. | Terbukti (agent pemeriksa): /taxes, header tabel: Aksi, Nama, Perilaku, Kategori, Tarif (%). Kolom Nama (tautan) tepat setelah Aksi dan pa |
| T-FIN-9 | ? | Tipe Pihak "Pemasok" di Pembayaran Masuk tidak mengubah daftar: opsi tetap "Pencarian Lanjutan" (pengamatan) | Dibantah (agent pemeriksa): /paymentEntries/create: Payment Type=Pay, Party Type=Supplier, dropdown Supplier berisi 13 opsi (mis. "Pemasok |

### INVENTORY

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-INV-1 | 3 | Draft form Barang lama ikut tersimpan ke barang baru (data tercampur) (DATA, severity 3, verifikasi 1x) | Dibantah: /items/create: isi Name "DRAFTUJI-BARANG-LAMA" (form jadi dirty: muncul dialog beforeunloa |
| T-INV-2 | 3 | Simpan form Barang dengan field wajib kosong tanpa umpan balik (H9, severity 3) | Terbukti (pemeriksa kedua): /items/create, klik Simpan saat kosong: hanya bubble bawaan browser "Please fill out this  |
| T-INV-5 | 3 | Ajukan kadang menampilkan toast "Berhasil" padahal dokumen tetap Draf (DATA/H1, severity 3, terverifikasi 2x dengan relo | Dibantah (agent pemeriksa): Stock entry PSN/StockEntry-(DRAFT/0021)/26 (Item Issue, GU-01, PN-HD-001 qty 999; stok 20). Ajukan lalu Submit |
| T-INV-11 | 2 | Layar 375 px: daftar tanpa kode dan kategori (H8/H4, severity 2) dan Buku Besar kosong (dugaan) | Terbukti (pemeriksa kedua): /items di viewport 375 px: daftar hanya menampilkan nama. Kolom kode dan kategori tidak ta |
| T-INV-12 | 2 | Header Buku Besar Stok dalam bahasa Inggris (H4/H2, severity 2, terverifikasi) | Dibantah (agent pemeriksa): /stockLedgers, judul "Buku Besar Stok" dan header Indonesia: Kode, Item, Perubahan Kuantitas, Kuantitas Setela |
| T-INV-4 | 2 | Stok kurang: pesan Gagal Inggris campur Indonesia (H2, severity 2, terverifikasi) | Terbukti (agent pemeriksa): Pesan dibuat langsung dalam Inggris di app/Services/Inventory/StockEntryService.php:313: `"... stock is {$read |
| T-INV-6 | 2 | Kuantitas 0 dan batas minimum 1 (VALIDASI, severity 2) | Terbukti (agent pemeriksa): Aturan `items.*.quantity` => `required, numeric, min:1` (app/Http/Requests/Inventory/StockEntryRequest.php:35) |
| T-INV-9 | 2 | Halaman Pengaturan Persediaan memakai breadcrumb "Sales" (H4, severity 2, terverifikasi) | Dibantah: /settings/modules/inventory: breadcrumb "Core / Pengaturan Persediaan" (bukan "Sales"). |
| T-INV-8 | ? | Batal (cancel) dokumen selesai tidak memberi respons di browser uji (TIDAK DIUJI) | Terbukti (agent pemeriksa): /stockEntries/01mabw2kp76fywa8h9d8q30swr (PSN/StockEntry-0001/26, completed). Klik tombol Cancel di header 3x  |

### LANG

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-LANG-1 | 3 | Kunci mentah pada grafik Dashboard Helpdesk | Terbukti (agent pemeriksa): /dashboard-view (desk Helpdesk, locale id). Label pie "Ticket per Status" menampilkan kunci mentah `helpdesk.t |
| T-LANG-11 | 3 | Ticket: tanggal format Amerika di UI Indonesia | Terbukti (pemeriksa kedua): Locale diganti ke Bahasa Indonesia (lalu dikembalikan di akhir). /tickets/01mac2q666x6mpyx |
| T-LANG-15 | 3 | Dashboard Sales: judul widget Indonesia pada English | Terbukti (agent pemeriksa): Judul widget ditulis langsung dalam Indonesia di database/seeders/DeskSeeder.php:671 (`openingSection($dashboa |
| T-LANG-17 | 3 | Halaman /files, /logs, /users/create tidak tampil (kosong / JSON mentah) | Terbukti (pemeriksa kedua): /files, /logs, /users/create: innerText halaman kosong (tidak ada konten, tidak ada JSON). |
| T-LANG-2 | 3 | Kunci mentah pada judul kolom Template Cetak dan Template Email | Terbukti (pemeriksa kedua): /settings/printTemplates (UI id): judul kolom "core.printTemplate.columns.name_model" tamp |
| T-LANG-3 | 3 | Kunci mentah `purchase.purchaseOrder.columns.net_total` pada Purchase Order | Terbukti (pemeriksa kedua): /purchaseOrders/01mac66rkx7me158bxqcm26j6g: teks "purchase.purchaseOrder.columns.net_total |
| T-LANG-5 | 3 | Daftar Sales Orders Inggris penuh (Indonesia aktif) | Tidak terulang (hasil awal terpengaruh pergantian bahasa antar agent) |
| T-LANG-6 | 3 | Daftar Warehouses Inggris penuh | Tidak terulang (idem) |
| T-LANG-7 | 3 | Daftar Item Alternatives, Asset Value Adjustment, Payment Term Templates, Roles: Inggris penuh | Tidak terulang (idem) |
| T-LANG-8 | 3 | Halaman Create Asset (Asset Baru) Inggris penuh | Dibantah: /assets/create (Indonesian): "Aset Baru", "Simpan", "Identitas & Lokasi", "Nama Aset *", " |
| T-LANG-9 | 3 | Rincian Sales Order: tombol, tab, dan tabel Inggris | Terbukti (pemeriksa kedua): /salesOrders/01macav4d2q170mb3eq028921a (CBU/SO-0013/26, UI id): tombol "Sync Items", "Mar |
| T-LANG-10 | 2 | Judul dan tombol campur pada daftar lain | Terbukti (agent pemeriksa): File bahasa Indonesia sendiri berisi teks Inggris: lang/id/finances/salesInvoice.php:11 dan :14 ("Sales Invoic |
| T-LANG-12 | 2 | Toast/format waktu 12 jam Inggris pada UI Indonesia | Terbukti (pemeriksa kedua): Locale id: /tickets/01mac2q666x6mpyxjzzzwzzrd3 menampilkan "12/21/2026, 10:35:23 AM" (form |
| T-LANG-13 | 2 | Judul dan kolom campur di Seri Pemformatan dan Template Cetak | Terbukti (agent pemeriksa): Nama seri pemformatan di DB memang Inggris: tabel formating_series berisi "Asset Movement", "Journal Voucher", |
| T-LANG-14 | 2 | Format angka tidak mengikuti bahasa (English) | Terbukti (pemeriksa kedua): Locale English (sebelum diganti): angka "100.000.000,00" dan "120.000.000,00" di /assetVal |

### MASTER

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-MASTER-7 | 3 | Form Barang: Simpan tanpa Kategori dan Satuan tidak menampilkan pesan | Terbukti (pemeriksa kedua): Akar sama dengan T-INV-2. Form Barang: Simpan kosong hanya memunculkan bubble bawaan brows |
| T-MASTER-1 | 2 | Kolom "Kode" di daftar cabang menampilkan Nama, bukan Kode | Terbukti sebagian: kolom daftar cabang tidak sejajar dengan tajuknya (dua pemeriksa, uraian berbeda) |
| T-MASTER-11 | 2 | Template syarat pembayaran: baris termin kosong ikut tersimpan | Dibantah (agent pemeriksa): DB: template "Net 30 Uji" hanya punya satu item (invoice_portion 100, days_after_invoice_date, credit_period 3 |
| T-MASTER-3 | 2 | Pesan validasi server menampilkan kunci mentah (Inggris) | Terbukti (agent pemeriksa): Aturan `shipping_country.code` (app/Http/Requests/Core/BranchRequest.php:69) dan tidak ada pemetaan nama atrib |
| T-MASTER-4 | 2 | Isian Negara bisa diketik tanpa dipilih, lalu gagal di server | Dibantah (agent pemeriksa): /settings/branches > Add Branch. Negara diketik "Indonesia" tanpa memilih; opsi tunggal "Indonesia" muncul. Si |
| T-MASTER-5 | 2 | Tahun fiskal duplikat: "Berhasil" padahal tidak ada perubahan | Terbukti (agent pemeriksa): `generateYear()` idempoten: tahun yang sudah ada dikembalikan tanpa perubahan (app/Services/Finances/Ledger/Fi |
| T-MASTER-6 | 2 | Gudang duplikat kode: pesan campur Indonesia dan kunci Inggris | Terbukti (agent pemeriksa): Aturan unik `code` dan wajib `name` (app/Http/Requests/Inventory/WarehouseRequest.php:27). Pemetaan atribut ko |
| T-MASTER-8 | 2 | Pemasok: pesan "Isian banks wajib diisi" memakai kunci mentah | Terbukti (pemeriksa kedua): Kode: app/Http/Requests/Purchase/SupplierRequest.php:28 mewajibkan `banks`. Grep di lang/e |
| T-MASTER-12 | ? | Pajak duplikat ditolak dengan kunci mentah (catatan positif) | Terbukti (agent pemeriksa): Aturan `Rule::unique(Tax::class, 'name')` (app/Http/Requests/Finances/TaxRequest.php:33) dengan pemetaan atrib |

### PURCHASE2

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-PURCHASE2-3 | 3 | Simpan pemasok dengan nama+email sama "Berhasil" tapi tidak tersimpan (dugaan kuat) | Terbukti (agent pemeriksa): DB: `suppliers` hanya punya satu baris dengan email pemasok.x@example.com (Pemasok Uji X, dibuat 08:24:36), da |
| T-PURCHASE2-1 | 2 | Endpoint datatable PO bocorkan pesan internal dan jejak stack | Lokal saja (APP_DEBUG) |
| T-PURCHASE2-2 | 2 | Halaman langsung /suppliers/create dan /customers/create kosong (200, body 0 byte) | Terbukti (pemeriksa kedua): /suppliers/create dan /customers/create: body innerText 0 karakter setelah 3,5 dtk. |
| T-PURCHASE2-4 | ? | Isian bank pada form pemasok tidak terbaca sebagai terisi (dugaan, belum dipastikan) | Dibantah (agent pemeriksa): /suppliers (profil default, admin), tombol "Add Supplier" (1191,96) membuka form "New Supplier" sebagai dialog |

### RBAC

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-RBAC-2 | 3 | Simpan rincian pengguna gagal: "Isian roles minimal terdiri dari 1 item" walau peran dicentang | Tidak bisa diuji: /users/01mac16g3xjwfamjh09bff67cc (kasirb) > Roles & Permissions: centang berupa checkbox per peran (Approver, |
| T-RBAC-1 | 2 | Form Pengguna: daftar Peran kosong saat "Tambah Pengguna" (tanpa pilihan peran) | Terbukti (pemeriksa kedua): (lihat bagian RBAC di atas). |
| T-RBAC-3 | 2 | Sumber kata sandi pengguna tidak jelas (H10/H6) | Terbukti (agent pemeriksa): Pengguna berstatus Diundang hanya mendapat "Kirim Ulang Undangan" (resources/js/Pages/Users/ManageUsers/Show.j |
| T-RBAC-5 | ? | Tautan 404 tidak uniform di sisi JSON (lihat T-RBAC-4) dan halaman edit dokumen menampilkan 405 dengan stack trace (suda | Lokal saja (APP_DEBUG) |

### RBAC2

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-RBAC2-6 | 2 | /files kosong 200 untuk URL daftar | Terbukti (pemeriksa kedua): /files: body innerText 0 karakter (setelah 4 dtk). |

### RESP

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-RESP-1 | 3 | Daftar Purchase Orders kosong di lebar 375 | Terbukti (pemeriksa kedua): /purchaseOrders lebar 375 (resize freeform): 0 tabel, teks halaman hanya judul + "Tambah P |
| T-RESP-2 | 2 | Kartu Payment Entries di 375 menampilkan timestamp mentah | Terbukti (agent pemeriksa): /paymentEntries pada lebar 375: kartu menampilkan `2026-12-21T16:10:23.000000Z` mentah. Sumber: resources/js/P |
| T-RESP-3 | 2 | Tabel daftar: kolom akhir tersembunyi di balik scroll horizontal, header terpotong per kata (768 dan 1024) | Terbukti (agent pemeriksa): /salesOrders pada 768 px: tabel scrollWidth 1088 px dalam wadah 446 px dengan overflow hidden (tanpa scroll).  |
| T-RESP-5 | 2 | Form Sales Order Baru: tabel item tidak terbaca di 375 | Terbukti (agent pemeriksa): /salesOrders/create pada 375: halaman tidak overflow (scrollWidth 375), tetapi grid item 726 px di dalam wadah |

### SALES

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| S-1 | 3 | Status Lead "Baru" tampak terpilih tapi tidak terkirim (terverifikasi 1 kali) | Dibantah (agent pemeriksa): /leads > Add Lead. Isi Company Name "QA3 Lead S1", Status tidak disentuh (tampil "New"). Simpan: toast "Succes |
| S-7 | 3 | Mengubah "Gudang Asal" (header) setelah item diisi mengosongkan item, total tetap lama (HITUNG, sev 3) | Tidak bisa diuji: Di SO ALLOC-1, baris 1 terisi PN-HD-001 dengan gudang PSN/GU-01 (available 20,00), belum ada baris 2 yang dipa |
| S-8 | 3 | Template Syarat Pembayaran "Net 30 Uji" di SO: due date tidak dihitung dan baris kosong tambahan (H5/HITUNG, sev 2-3) | Dibantah (agent pemeriksa): /salesOrders/create, Customer "Pelanggan Uji A" terpilih. Tab Terms: klik field "Payment Term Template" (486,2 |
| S-9 | 3 | Simpan SO/Quotation sering tidak merespons pada klik pertama dan gagal diam-diam bila ada isian wajib kosong (H1/H5, sev | Satu akar dengan V-15 |
| S-2 | 2 | Header lead terkonversi menampilkan kunci mentah "status.converted" | Terbukti (pemeriksa kedua): /leads: sel Status di daftar Lead berisi kunci mentah "status.converted" (di sel, bukan he |
| S-3 | 2 | Breadcrumb modul tidak konsisten antar halaman CRM | Dibantah (agent pemeriksa): Breadcrumb: /leads "Sales \ / \ / Kelola Lead"; /leads/01macrw6e0fpr4parkvg6490sd "Sales \ / \ / Kelola Lead \ |
| S-4 | 2 | Dropdown "Sumber Lead" hanya berisi "Pencarian Lanjutan" | Terbukti (agent pemeriksa): DB: tabel `lead_sources` kosong (COUNT = 0). Dropdown Sumber Lead memang tidak punya pilihan selain tombol Pen |
| S-5 | ? | Opportunity: Simpan berhasil, tetap di form lalu pindah ke rincian (OK) | Terbukti (agent pemeriksa): DB: opportunities id 01mabw66tr53gf6yjpfqvs5kez, title "Peluang Uji Satu", expected_value 500000, probability  |

### SALES2

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| S-7 | 2 | Ganti Gudang Asal header mengosongkan item, total tetap lama: SEBAGIAN SALAH | Tidak bisa diuji: Di SO ALLOC-1, baris 1 terisi PN-HD-001 dengan gudang PSN/GU-01 (available 20,00), belum ada baris 2 yang dipa |

### SERVICE

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-SERVICE-1 | 3 | Item Perbaikan (Work Order) hanya menampilkan item berkategori tipe Kendaraan; data uji tidak punya item seperti itu | Terbukti (agent pemeriksa): resources/js/Pages/Services/WorkOrders/Form.jsx:319 `type: "vehicle"` membatasi pilihan Item Perbaikan ke kate |
| T-SERVICE-12 | 3 | Monitoring Work Order tidak memuat Work Order baru | Terbukti (agent pemeriksa): Migrasi database/migrations/2026_10_15_100600_create_report_work_order_view.php:31 membangun `report_work_orde |
| T-SERVICE-13 | 3 | Laporan Penjualan menghitung Sales Order berkode DRAFT | Terbukti (pemeriksa kedua): /reports/sales: "Total Transaksi 18" = 15 SO berkode normal + 3 SO berkode "CBU/SO-(DRAFT/ |
| T-SERVICE-9 | 3 | Laporan Laba Rugi: Beban negatif, Laba Bersih positif. Penyebab dugaan: akun 5110 (Penyesuaian Stok) kredit | Akar terbukti (stok masuk dikredit ke akun beban 5110, saldo negatif); total laporan sudah positif sesudah data bertambah |
| T-SERVICE-10 | 2 | Kunci mentah dan label Inggris di laporan | Terbukti (pemeriksa kedua): /reports/income-statement (locale id): judul "Income Statement" Inggris, kolom "Nama Akun" |
| T-SERVICE-11 | 2 | Buku Besar Pelanggan dan Pemasok: daftar pihak kosong tanpa penjelasan, pesan Inggris | Terbukti (agent pemeriksa): app/Services/Report/Finance/PartySearch.php:43 mengambil pihak dari `general_ledgers` (`$inLedger`), jadi pela |
| T-SERVICE-14 | 2 | Tanggal diketik di filter laporan tersimpan salah dan terbawa ke halaman lain | Tidak bisa diuji: /reports/trial-balance: input Tanggal = `input[type=date]` (native). Ketik "31/12/2026" dan "12/31/2026" lewat |
| T-SERVICE-15 | 2 | Format tanggal dan angka tidak konsisten | Terbukti (agent pemeriksa): Format tanggal berbeda antar halaman. /journals (daftar): "December 31st, 2026 at 5:00:00 AM" dan "December 22 |
| T-SERVICE-2 | 2 | Pesan validasi Work Order memakai kunci mentah "items.0.quantity" | Terbukti (agent pemeriksa): Aturan `items.*.quantity` => `required, numeric, min:1` (app/Http/Requests/Service/WorkOrderRequest.php:44). T |
| T-SERVICE-3 | 2 | Kosong pada field wajib Work Order: pesan bawaan browser berbahasa Inggris | Dibantah (agent pemeriksa): /workOrders > "Add Work Order" (1182,96) membuka dialog "New Work Orders" (Detail, Date, For Internal?, Custom |
| T-SERVICE-4 | 2 | Campuran bahasa dan kunci mentah di form/halaman Work Order | Terbukti (agent pemeriksa): Locale id di profil incognito (cookie `lang`, via /lang; profil default tidak disentuh). /workOrders: judul "W |
| T-SERVICE-7 | 2 | Pesan unggah berkas memakai kunci mentah "files.0" | Terbukti (agent pemeriksa): /tickets/01mac2q666x6mpyxjzzzwzzrd3 > Lampiran > unggah QA3-berbahaya.html (berisi `<script>`). Pesan di dialo |
| T-SERVICE-8 | 2 | Format tanggal dan label Inggris di rincian tiket | Terbukti (agent pemeriksa): /tickets/01mabyc162arprxa76thqz7x1r: tanggal tampil "12/21/2026", jam "9:19:23 AM" dan "9:19 AM". Sumber: reso |

### SETTINGS

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-SETTINGS-13 | 3 | Template Email: kunci terjemahan mentah tampil sebagai judul kolom | Terbukti (pemeriksa kedua): /settings/emailTemplates: judul kolom mentah "core.emailTemplate.columns.name_model". |
| T-SETTINGS-14 | 3 | Pengaturan Purchase seluruhnya berbahasa Inggris | Dibantah: /settings/modules/purchase: judul "Pengaturan Pembelian", tombol "Simpan", label "Transaks |
| T-SETTINGS-19 | 3 | Dialog hapus ToDo menampilkan kunci terjemahan mentah | Dibantah (agent pemeriksa): /todos > "New ToDo" (1199,96) membuka dialog New ToDo (Type, Priority, Status, Description, Save). Dibuat ToDo |
| T-SETTINGS-24 | 3 | Upload tanda tangan pengguna: toast berisi kunci mentah | Terbukti (agent pemeriksa): /users/01mabssgwh2n8drzhbrb9ypzee (Administrator) > Signature. Unggah lewat input file tersembunyi (accept ima |
| T-SETTINGS-26 | 3 | Dialog Upload logo seluruhnya berbahasa Inggris | Terbukti (agent pemeriksa): Dialog Upload di /settings/company (tombol di 1103,248): teks Inggris "Drag & Drop files here or upload from / |
| T-SETTINGS-1 | 2 | Telepon perusahaan menerima huruf tanpa validasi format | Terbukti (agent pemeriksa): /settings/company, field Telepon tipe text tanpa validasi klien. core_settings.phone = "asdas" (non-angka) sud |
| T-SETTINGS-10 | 2 | Seri Pemformatan: pesan validasi campur bahasa dan kalimat berulang | Terbukti (agent pemeriksa): /settings/formatingSeries/01mabss4g4dzqbspekzg0pt7by, Kode Format `<script>x</script> ` + 280 huruf A (panjang |
| T-SETTINGS-12 | 2 | Skema Persetujuan: simpan gagal dengan toast "Gagal" tanpa alasan | Dibantah (agent pemeriksa): /settings/approvalSchemes > Add Approval Scheme (1164,96). Klik Model (484,196) membuka opsi (Assets, Sales Or |
| T-SETTINGS-15 | 2 | Judul halaman Filter Templates dan tombol campur bahasa | Terbukti (agent pemeriksa): lang/id/core/filterTemplate.php:4 dan :6 berisi "Filter Templates" dalam file bahasa Indonesia, jadi judul tet |
| T-SETTINGS-17 | 2 | Validasi angka native berbahasa Inggris di Pengaturan Penjualan | Dibantah (agent pemeriksa): /settings/modules/sales, Masa Berlaku Quotation: tanda minus diketik "-5" dan field tetap "5" (minus ditolak s |
| T-SETTINGS-22 | 2 | /notifications: menampilkan JSON mentah ke pengguna | Terbukti (pemeriksa kedua): /notifications: body mentah `{"notifications":[{"id":...,"type":"App\\Notifications\\...`  |
| T-SETTINGS-23 | 2 | ToDo: submit gagal diam-diam (field "priority" tersembunyi, tidak bisa difokus) | Satu akar dengan V-15 |
| T-SETTINGS-25 | 2 | Upload logo perusahaan: pesan kosong memakai nama field "files.0" | Terbukti (agent pemeriksa): /settings/company > Company Details > logo (1120,359) > dialog Upload > file kosong empty-sig.png (0 B) > Atta |
| T-SETTINGS-27 | 2 | File yang ditolak tetap ada di daftar unggah | Terbukti (agent pemeriksa): Dialog Upload /settings/company, file shell.php (13 B). Setelah pilih file dan Attach: baris "PHP ● 13 B" teta |
| T-SETTINGS-6 | 2 | Pesan validasi kosong campur bahasa: "Gagal Isian code wajib diisi." | Terbukti (agent pemeriksa): Aturan `code` required (app/Http/Requests/Core/CountryRequest.php:18) dan pemetaan atribut kosong (lang/id/val |
| T-SETTINGS-2 | ? | Form Pengaturan Email: nilai Alamat Pengirim tidak divalidasi format email di sisi klien (dugaan) | Terbukti (agent pemeriksa): /settings/company > Email Setup. Sebelum: mail_* semua NULL, mail_from_address NULL. Native required (7 field: |
| T-SETTINGS-8 | ? | Dialog Negara: label "Zona Waktu" dan tab "Detail Negara" dipisah tanpa pesan jelas | Dibantah (agent pemeriksa): Laporan sendiri sudah mencabut temuan ini: docs/qa-e2e-browser-2026-12-21.md / scratchpad qa2/SETTINGS.md bari |

### PURCHASE (gelombang 1)

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| P-1 | 3 | Klik ganda Simpan pada Purchase Request membuat dua draf identik (2 kali) | Terlihat di DB: beberapa draf PR. Temuan klik ganda 20 Des MASIH TERJADI |
| P-2 | 2 | Template syarat "Net 30" mengisi jatuh tempo dengan hari ini | Terbukti (agent pemeriksa): /purchaseOrders > "Add Purchase Order" (1171,96) membuka dialog New Purchase Order (bukan halaman). Pemasok "P |

### CHAIN

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-CHAIN-D | 2 | Sesudah Simpan dokumen tetap "Belum Disimpan", tombol Ajukan muncul setelah muat ulang | Tidak bisa diuji: Perlu PO tersubmit lalu Purchase Receipt. Belum dibuat dalam sesi ini. Draf PO yang ada (PSN/PO-(DRAFT/0018..0 |
| T-CHAIN-K | 2 | Form Pembayaran Keluar berjudul "Pembayaran Masuk" | Terbukti (agent pemeriksa): Judul utama memakai kunci tunggal `finances.paymentEntry.title` = "Pembayaran Masuk" (lang/id/finances/payment |

### ALLOC

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-ALLOC-1 | 3 | Sales Invoice dari SO USD "Success" tanpa dokumen | Terkait O-01, belum diverifikasi |
| T-ALLOC-3 | 2 | Pesan validasi alokasi berbahasa Inggris | Tidak bisa diuji: Pesan alokasi hanya muncul saat Payment Entry dengan alokasi ke faktur tersubmit. Sesi ini tidak punya faktur  |
| T-ALLOC-4 | 2 | Tanda minus pada alokasi hilang tanpa pesan | Sesuai keputusan menolak minus; pesannya yang kurang |
| T-ALLOC-8 | 2 | Baris item kosong kedua menjadi wajib | Terbukti (agent pemeriksa): /salesOrders/create: baris 1 diisi PN-HD-001. Baris 2 otomatis muncul dengan Item, Source Warehouse, Quantity, |

### Gelombang lanjutan (alur yang belum teruji)

| ID | Sev | Temuan | Penilaian |
|---|---|---|---|
| T-USD-2 | 2 | Kurs yang diketik di Payment Entry USD tampil di layar tetapi terkirim `null` | Kemungkinan sesuai rancangan: tanpa centang override kolom kurs read-only dan server memakai kurs master; perlu dicek manual |
| T-APPR-2 | 3 | Skema persetujuan tidak bisa diubah, dinonaktifkan, atau dihapus lewat UI | Terbukti (pemeriksa kedua): /settings/approvalSchemes: kolom Aksi kosong di baris "Sales Orders_bfjft" (Aktif). Tidak  |
| T-APPR-3 | 3 | Scrap aset tanpa konfirmasi, juga untuk aset yang sudah ditagihkan | Terbukti (agent pemeriksa): `Asset::scrap()` (app/Models/Asset/Asset.php:323-330) hanya memeriksa status asal (ACTIVE, ISSUED, OUT_OF_ORDE |
| T-LIFE-1 | 3 | "Jadwalkan Perawatan" mengubah status aset tanpa konfirmasi dan tanpa catatan perawatan | Terbukti (agent pemeriksa): Aksi `setInMaintenance` (AssetController.php:88) memanggil `Asset::setInMaintenance()` (app/Models/Asset/Asset |
| T-CLOSE-6 | 3 | Profil posting baru tidak bisa berlaku hari ini, jadi transaksi hari ini memakai profil lama | Terbukti (agent pemeriksa): DB posting_profiles: "Profil Uji Utama" v1 aktif 2025-01-01 sampai 2026-12-21; "Profil Uji Utama v2 FX" v2 mul |
| T-CRUD-1 | 3 | Lima daftar master tanpa aksi edit atau hapus, rincian tanpa tombol hapus | Terbukti (pemeriksa kedua): /warehouses: kolom Aksi kosong di baris (tanpa tombol edit/hapus; kode jadi tautan). Perta |
| T-CRUD-2 | 3 | Nama Kategori ganda diterima | Terbukti (agent pemeriksa): DB: dua baris `categories` bernama "CRUD-Kategori Uji" dengan tipe inventory. Tidak ditemukan aturan unique un |
| T-WIDE-1 | 3 | Lebar 768: tombol aksi rincian keluar layar | Terbukti (pemeriksa kedua): /salesOrders/01macav4d2q170mb3eq028921a di lebar 768: tombol "Buat Keputusan" berada di x= |
| T-WIDE-3 | 3 | Payment Entry di 1440 melebar, panel kanan terpotong | Dibantah (agent pemeriksa): /paymentEntries/01mac5bb47zr7ngw6nftmrm3gz pada 1440: document.documentElement.scrollWidth = 1440 = innerWidth |
| T-WIDE-7 | 3 | Kunci mentah `created_at` di sembilan laporan | Terbukti (pemeriksa kedua): /reports/work-order: header "created_at" mentah. Delapan laporan lain belum dicek. |
| T-WIDE-8 | 3 | Laporan Work Order campur bahasa dan nilai enum mentah | Terbukti (pemeriksa kedua): /reports/work-order (Bahasa Indonesia): header "Action, Code, Asset, Type, Damage Date, St |
| T-AMEND | 2 | Dokumen yang dibatalkan bisa di-amend dua kali (`-26-1` dan `-26-2`) | Terbukti di database |
| T-APPR3-6 | 2 | Alasan penolakan tidak tampil bagi pembuat dokumen | Tidak bisa diuji: Alasan: pengujian memerlukan login sebagai pembuat SO (kasirb). Kredensial kasirb tidak tersedia, dan login se |
| T-APPR3-8 | 2 | Tolak tanpa alasan diterima | Terbukti (agent pemeriksa): `ApprovalDecisionRequest` memberi `notes` => `nullable` (app/Http/Requests/Core/ApprovalDecisionRequest.php:24 |
| T-APPR3-12 | 2 | Pembuat tidak bisa membatalkan dokumen yang menunggu persetujuan | Tidak bisa diuji: Perlu login akun kasirb (pembuat SO). Brief hanya memberi kredensial admin; sesi ini hanya profil incognito de |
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

### Diuji sesudahnya

- Show per modul (Indonesia) pada 375, 768, 1024, 1440: tidak ada overflow dokumen. Kunci mentah di `/assetMovements` dan `/purchaseOrders`; sidebar tetap Inggris; tombol aksi utama `salesOrders` tersembunyi di luar layar 375 (dalam wadah scroll).
- Matriks Asset: validasi server menolak dengan benar tetapi memakai nama atribut mentah; tanggal ekstrem dan paralel tidak diuji.
- `/x/create` dibuka langsung kosong (suppliers, customers, work orders, dan lain-lain), tetapi tombol di halaman daftar membuka dialog yang berfungsi: severity 1.
- Temuan baru dari agent (belum diulang pengawas): kunci mentah `core.todo.delete*` di dialog hapus ToDo; `user.signature.errors.unreadable_image` di unggah tanda tangan; halaman SO create kosong bila localStorage `formtable-columns_SalesOrderItems` berisi data (penyebab belum dipastikan).
- APPR3-12 (pembuat tidak bisa membatalkan SO yang menunggu persetujuan) sudah dijawab spek `cancel-workflow-improvements`: boleh bagi pengguna berizin `cancel` (lihat 9.2, T-APPR3-12).
- Draf Sales Invoice yang melebihi sisa SO: perilaku saat Submit belum diuji.

### Bahasa

| Temuan | Sev |
|---|---|
| Halaman create tetap berbahasa Inggris di UI Indonesia: `/items`, `/warehouses`, `/purchaseReceipts`, `/purchaseInvoices`, `/settings/filterTemplates` | 3 |
| Kunci mentah: `/assetMovements`, `/purchaseOrders`, `/settings/formatingSeries`, `/leads` (status) | 2 |
| Nama field mentah pada pesan validasi Indonesia (`lang/id/validation.php` bagian `attributes` kosong) | 2 |
| Teks campuran pada Number Card, Chart, Quotation, Asset Service | 2 |

Laporan agent pemeriksa, belum diulang pengawas. Cakupan: create 49 halaman (ID dan EN), show 41 halaman EN dan 13 halaman ID.

### Verifikasi bagian 4

Rekap 141 baris: 91 terbukti, 35 dibantah, 8 tidak bisa diuji, 6 lain, 1 belum diverifikasi. Putusan "agent pemeriksa" dibuat agent Haiku kedua dari kode, database, atau browser, dan tidak semuanya diulang pengawas.

### Rantai yang sebelumnya terblokir

Hasil agent, belum diulang pengawas: CHAIN-D terbukti (sesudah Simpan muncul "Not Saved" dan tombol Submit hilang), T-ALLOC-3 terbukti (pesan alokasi berlebih berbahasa Inggris), ALLOC-1 terbukti (alokasi tercatat), S-7 terbukti (ganti gudang header mengosongkan gudang baris tanpa pesan), RBAC-2 terbukti sebagian (tab Peran pada halaman User tidak punya jalur simpan).

### Form Asset: tanggal dan Simpan berulang

Hasil agent, dibuktikan agent dari database, belum diulang pengawas (Sev 2): tanggal 0001 dan 9999 diterima; tanggal siap pakai sebelum tanggal beli dan akhir asuransi sebelum awalnya tersimpan; dua POST paralel membuat dua aset (klik ganda lewat UI aman); pesan tanggal tidak valid memakai nama atribut mentah.

### Belum diuji

- Show berbahasa Inggris pada berbagai lebar, dan dialog validasi dua bahasa selain form Negara (pengujian dihentikan).
- Over-billing Purchase Invoice terhadap PO; V-29 sampai V-34 belum diulang pengawas.
- "Semua kemungkinan pengisian data" tidak dapat dibuktikan habis; yang dilakukan adalah matriks per kelas isian untuk form di bagian 5.

### Perubahan data lokal tambahan

Master dan sekitar 70 draf berawalan QA3, QM, dan QM2; tahun fiskal 2025 (periode 2025 kembali terbuka sebagian setelah Reopen, Desember Soft Close); posting profile v1 berlaku sejak 1 Januari 2025 dengan peran `retained_earnings`; penegakan periode OFF. `quotation_validity_days` sempat diubah agent menjadi 5 dan sudah dikembalikan ke `null`.

## 5a. Gelombang 4 (22 Desember 2026)

Show page bahasa Inggris pada lebar 375, 768, 1024, 1440 (8 halaman): tidak ada overflow dokumen. Raw key tetap ada di Purchase Order (`purchase.purchaseOrder.columns.net_total`) dan Asset Movement (`asset.movement.columns.asset_id`, `source_location_id`, `target_location_id`). Label terpotong: "PPN 12% (DPP Nilai Lain 11/12)" di SO, PO, SI, PI; judul Asset di lebar 375 sampai 1024. Quotation dan Journal Voucher belum diperiksa dalam.

Dialog validasi master (Tax, Payment Term, UOM, Country, Currency, Branch, id dan en): submit kosong hanya memunculkan pesan native browser ("Please fill out this field."), tetap berbahasa Inggris saat app berbahasa Indonesia. Validasi server tidak teruji. Country: "Timezones*" wajib tetapi tidak `:invalid`; belum dicek apakah server menolak.

Toleransi tagih, kirim, dan terima: kode ada untuk SI, PI, Delivery Note, Purchase Receipt (`over_billing_tolerance_percent`, `over_delivery_tolerance_percent`, `over_receipt_tolerance_percent`). Nilai kosong berarti tanpa batas (keputusan 8 Desember 2026), jadi V-33 (SI melebihi SO diterima) adalah perilaku bawaan, bukan bug; yang kurang hanya peringatan di UI. Retur ada untuk Purchase Receipt, Delivery Note, SI, PI (`return_against_id`) dan sewa aset (`ReturnAssetFromRent`). Belum diuji di browser dengan toleransi terisi.

PI over-billing terhadap PO: tidak teruji. Agent melaporkan POST /purchaseOrders balas 200 tanpa baris tersimpan; klaim serupa sudah dua kali dibantah supervisor (penyebabnya isian wajib kosong atau flash error hilang), jadi diperlakukan sebagai belum terbukti. Asset: Simpan sekali berhasil, tombol disabled saat proses (aset QA4 Aset Uji 01, DRAFT/0015). Tanggal 2099 dan sebelum 1900 belum teruji karena date picker menolak ketikan dan kalender macet di Maret 2063; kode `AssetRequest.php:54` hanya `nullable|date`.

Percobaan toleransi 5% dan retur (22 Desember 2026, dua agent Haiku): terblokir sebelum langkah Delivery Note, Receipt, Invoice, dan retur. Kedua agent melaporkan Save di `/salesOrders/create` dan `/purchaseOrders/create` memunculkan toast "Success" tetapi tidak ada baris tersimpan (SO tetap 38, PO tetap 21), dan log Laravel tidak mencatat error. Saya sendiri pernah menyimpan PO dengan sukses dua kali, jadi klaim ini belum terbukti. Satu temuan konkret saat saya membuka `/purchaseOrders/create` di profil default: dialog "Unfinished Form" (draft di localStorage dari uji sebelumnya) menutup form. Itu konsisten dengan V-34 dan dugaan utama penyebab Save yang tampak tidak bekerja (dialog draft atau baris item kosong), tetapi belum dibuktikan. Toleransi dikembalikan ke kosong (NULL) setelah percobaan. Stok INV-ITM-001 nol di semua gudang, jadi Delivery Note membutuhkan Stock Entry lebih dulu. Retur sewa aset tidak bisa dijangkau: tidak ada data sewa.

Gelombang toleransi dan retur (22 Desember 2026, dokumen yang sudah ada karena Save SO/PO baru tetap tidak menyimpan, dugaan V-20; empat agent melaporkan pola sama: POST 200, tanpa error, flash, atau log). Hasil diverifikasi ke DB:

| Alur | Hasil |
|---|---|
| Delivery Note 106% dari SO | Ditolak ("remaining 1.05"); 105% diterima, SO `over_delivered` |
| Sales Invoice 106% | Ditolak (qty dan nilai); harga 105% diterima, 105,001% ditolak |
| Retur DN: >asal, penuh, dua kali, batal | >asal ditolak; penuh diterima; kedua ditolak; batal membalik status SO |
| Retur SI: >asal, penuh, dua kali, batal | Sama; batal menurunkan `returned_quantity` ke 0 |
| Purchase Receipt 106% dari PO | Ditolak; 105% diterima, PO `over_received` |
| Purchase Invoice 106%/105% | Ditolak karena sisa tagih PO 0; uji "105% diterima" dan toleransi harga tidak bisa dijalankan |
| Retur PR: >asal, penuh, dua kali, batal | >asal ditolak; penuh diterima; kedua ditolak; batal berhasil |
| Debit Note: >asal, penuh, dua kali | >asal ditolak; penuh diterima (PO `to_bill`, billed 0); kedua ditolak |
| Batal Debit Note PSN/PurchaseINV-0005/26 | Ditolak: pemulihan nilai tagih melewati toleransi 5% |

Catatan untuk pemilik produk: Debit Note yang sudah `returned` tidak bisa dibatalkan bila itu membuat PO melewati toleransi (sesuai keputusan 8 Desember 2026, jalan keluarnya menaikkan toleransi sementara). Invoice asal berstatus `paid` setelah retur penuh, perlu dicek apakah sesuai aturan pelunasan. DN asal tetap `delivered` setelah retur penuh; DN retur lalu dibatalkan, jadi konsisten. Tombol Save kadang baru bereaksi pada klik kedua (invoice dan debit note). Belum teruji: retur sewa dan penjualan aset (tidak ada data sewa), toleransi harga PI (PO tanpa sisa tagih), retur melalui Delivery Note aset.

**V-35 (sev 3): Save SO/PO gagal tanpa pesan bila pajak tidak punya versi aturan.** Penyebab "Success tapi tidak tersimpan" yang dilaporkan empat agent akhirnya terbukti lewat log sementara (sudah dicabut): validasi `PurchaseOrderRequest` lolos, lalu `PurchaseOrderService::create` melempar `ValidationException` pada `items.0.taxes.0`: `No tax rule version is effective for "QM-Pajak-Nol" on 2026-12-22.` Pajak `QM-Pajak-Nol` punya 0 baris `tax_rule_versions`, tetapi masih bisa dipilih di form. Akibatnya: (a) pajak tanpa versi aturan tampil di pilihan dokumen; (b) galat service pada sel pajak di grid tidak tampil di UI; (c) toast "Success" palsu muncul (V-20), URL tetap `/create`. Ini menjelaskan klaim "PO/SO tidak tersimpan" pada gelombang 4, dan klaim PO lama bisa jadi sebagian benar bila memakai pajak tanpa versi. Usul: sembunyikan pajak tanpa versi efektif dari lookup, tampilkan galat `items.*.taxes.*` di sel, dan perbaiki V-20.

Verifikasi ulang pengawas (22 Desember 2026): V-31 terbukti dari kode (`ItemRequest.php:71`, `uoms.*.conversion_factor` hanya `nullable|numeric`, tanpa `min`, jadi 0 dan negatif lolos). V-32 didukung konfigurasi lokal (`upload_max_filesize` 2M, `post_max_size` 8M; berkas 11 MB melewati batas, penanganan galatnya perlu dicek di UI). V-33 diturunkan menjadi perilaku bawaan (toleransi kosong = tanpa batas). V-34 didukung temuan dialog "Unfinished Form" yang menutup form create. V-29 dan V-30 tetap berstatus "dilaporkan agent, belum diverifikasi pengawas".

Purchase Invoice terhadap PO dengan pajak valid (22 Desember 2026, diverifikasi ke DB): Save Sales Order dengan pajak PPN 12% DPP Nilai Lain tersimpan normal (SO draft 0037), jadi V-35 spesifik pajak tanpa versi aturan. PO PSN/PO-0005/26 qty 100 disubmit, Receipt penuh, lalu Purchase Invoice qty 106 ditolak ("remaining: 100", batas 5%), qty 105 diterima (PSN/PurchaseINV-0006/26) dan PO menjadi `received, over_billed`. Toleransi harga PI (1050 diterima, 1051 ditolak) belum teruji karena kuota qty PO habis setelah PI 105; butuh PO baru. Agent juga mencatat kolom pajak baris tampak kosong setelah dipilih di form PO dan PI walau jumlah terhitung dengan pajak (belum diselidiki).

Toleransi harga PI dan V-29 (22 Desember 2026, DB dicek): PO PSN/PO-0006/26 qty 100 harga 1000 dengan Receipt penuh. Purchase Invoice harga 1051 ditolak ("The line value exceeds the source item remaining value plus the 5% tolerance (remaining value: 100000)"), harga 1050 diterima (PSN/PurchaseINV-0007/26). Toleransi nilai PI terbukti. V-29 terkonfirmasi ulang di SO dan PO: setelah Payment Term Template `Net 30 Uji` dipilih, kolom template kembali kosong, jadwal terisi Due Date hari ini (bukan hari ini + 30 hari menurut `credit_period`) dengan Invoice Portion 100% dan satu baris kosong tambahan; belum dicek apakah terbawa saat Save. V-30 tidak teruji: field Exchange Rate tidak tersedia untuk valuta IDR, perlu valuta non-IDR.

Asset Movement dan V-30 (22 Desember 2026, kode dan DB dicek pengawas): `AssetMovementRequest.php:10` hanya menerima `purpose` `issue,receipt,transfer,transfer_and_issue`, jadi `rent_out`, `return_from_rent`, dan `sell` tidak bisa dibuat dari `/assetMovements` (jalur jual dan sewa ada di Delivery Note, `DeliveryNoteService.php:729-758`, belum diuji di browser). Retur sewa dan penjualan aset karena itu tetap tidak teruji; perlu keputusan pemilik produk apakah movement itu memang harus bisa dipilih dari UI. V-30 dikoreksi: field Exchange Rate di Sales Invoice `readOnly` (`SalesInvoice/Form.jsx:751-754`), jadi rate 0, kosong, dan negatif tidak bisa diketik. SI USD tanpa kurs ketikan tersimpan dengan kurs master (16500,5, draft DRAFT/0022) tanpa pesan; itu perilaku sesuai desain, bukan perubahan diam-diam. Jalur override kurs lewat izin `override_exchange_rate` belum diuji di UI.

**V-36 (sev 3): retur sewa aset bisa dilakukan dua kali atas DN rental yang sama.** Diverifikasi ke DB: DN rental `01maea0m1hrrss54zr0s6qdcxx` punya dua DN retur berstatus `returned` (PSN/DN-0009/26 dan PSN/DN-0010/26) dan dua movement `return_from_rent` berstatus `approved`. `DeliveryNoteRequest.php:120` menyebut retur sewa "tidak melacak `returned_quantity`", jadi tidak ada batas retur; ini celah yang diketahui di kode, bukan perilaku yang diputuskan pemilik produk (belum ada keputusan di log). Dampak: dokumen ganda dan jejak movement ganda untuk satu sewa. Usul: lacak `returned_quantity` pada retur sewa atau tolak retur bila aset sudah tidak `in_rent`.

Alur aset lewat Delivery Note (22 Desember 2026, DB dicek): jual aset dari SO penjualan berhasil (aset `sold`, movement `sell` approved); batal DN mengembalikan aset `active` dan movement `canceled`. Tidak ada jurnal laba/rugi terbentuk karena `posting_profile_rules` kosong (dari data, belum dicek di kode). Sewa: SO rental ke DN membuat aset `in_rent` dan movement `rent_out`; DN retur pertama mengembalikan aset `active` dan movement `return_from_rent`. Retur DN untuk aset bukan rental ditolak ("This asset is not rentable/transactable."). Pesan "free asset cannot be returned" tidak bisa diuji dari UI karena `reference_to` wajib, jadi baris Asset bebas tidak bisa dibuat.

**V-37 (sev 3): kurs ketikan Payment Entry tanpa batas dan salah baca desimal.** Diverifikasi ke DB (22 Desember 2026, Payment Entry USD, admin berizin override). Jalur kurs ketikan ada di Payment Entry (checkbox "Use a different exchange rate" lalu alasan wajib); di SI dan PI field kurs `readOnly` (dibaca dari kode, belum diuji di browser). Hasil: kurs 0 atau kosong dengan alasan terisi diganti diam-diam ke kurs master (16500,5) dan alasan dibuang, tanpa pesan; "-1" menjadi 1 (tanda minus dibuang); "1.5" menjadi 15 (titik dibaca pemisah ribuan); 99999999 diterima tanpa batas atas, dan 99999 dengan alasan juga diterima padahal master 16500,5 (selisih jauh). Dampak: kurs salah ketik masuk ke dokumen keuangan tanpa peringatan; ini memperbarui V-30. Penolakan server atas kurs tanpa alasan tidak teruji karena validasi native browser memblokir lebih dulu. Pengguna `kasirb` (tanpa izin) mendapat 403 pada `/paymentEntries/create` dan `/salesInvoices/create`, jadi penolakan `override_exchange_rate` oleh server tidak teruji. Usul: tolak kurs <= 0 dengan pesan, batasi rentang terhadap kurs master, dan tampilkan peringatan saat kurs ketikan menyimpang jauh.

Validasi server dialog master dan show Inggris lanjutan (22 Desember 2026, hasil agent; jumlah baris DB sebelum dan sesudah sama, jadi tidak ada data masuk): Country, Currency, Tax, Payment Term, UOM, Branch, Supplier, Customer, Warehouse ditolak server saat semua kosong (validasi native dilewati), tanpa error 500 atau Success palsu. Pesan masih memakai nama field mentah di id dan en ("Isian code wajib diisi.", "The code field is required.", "Isian country.code wajib diisi."); ini mengonfirmasi V sebelumnya tentang `lang/id/validation.php` `attributes` kosong, dan berlaku juga untuk en. Sebagian galat hanya muncul di toast dan tidak inline (UOM `group`, item Payment Term). Country: UI menandai Timezones wajib tetapi `CountryRequest` memakai `timezones => nullable`; server tidak menolak, UI dan server tidak sejalan. Show Quotation dan Journal Voucher bahasa Inggris pada 375, 768, 1440: tanpa raw key, tanpa teks Indonesia, tanpa overflow dokumen; pada 375 header (menu More, nomor dokumen, tombol Delete/Submit) melewati viewport 387 sampai 416 px, dan JV pada 768 punya 2 elemen header melewati viewport.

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

## 9. Status perbaikan (diperbarui 23 Desember 2026)

Dikerjakan di branch `qa/e2e-2026-12-21`. Tabel ini menggantikan versi sebelumnya dan mencakup semua ID di bagian 1 dan 4.

Kolom Bukti: **B** = diuji ulang sesudah perbaikan di browser, permintaan HTTP, atau database `erp` (MariaDB); **T** = dibuktikan tes otomatis saja; **K** = dibaca dari kode atau data.

### 9.1 Sudah diperbaiki

| ID | Perbaikan | Bukti |
|---|---|---|
| V-02 | Penilaian faktur menggeser saldo ledger stok sebesar selisih harga, bukan menimpanya. Saldo lama yang sudah salah di database `erp` tidak diperbaiki mundur. | T |
| V-04 | Country dan Currency tidak lagi disisipi `branch`; kode ganda ditolak dengan pesan. | B |
| V-05 | Peran tanpa izin bisa disimpan. | B |
| V-06 | Isi tiket tersimpan dan tampil di riwayat. | B |
| V-07 | Kategori Aset yang dipakai aset tidak bisa dihapus. | T |
| V-08, T-ASSET-7 | Akun Kategori Aset per cabang punya UI; akun yang belum lengkap ditolak dengan pesan, bukan 500; jadwal penyusutan tampil. | B |
| V-09, V-10, V-11, V-28 | Gudang wajib menurut tipe Stock Entry; nama lokasi, kode cabang, nama pemasok, dan nama template pembayaran unik; nomor akun hanya angka dan titik. | B |
| V-12, T-LANG-17, T-RBAC2-6, T-PURCHASE2-2, T-SETTINGS-22 | `/logs` tampil. Alamat yang dulu kosong atau JSON (`/files`, `/notifications`, `/x/create`) diarahkan ke halaman yang benar. | B |
| V-13, V-14 | Throttle login menghitung akun yang tidak ada (5 kali per akun dan IP, 30 per menit per IP). Lupa kata sandi dibatasi dan jawabannya sama untuk email terdaftar atau tidak. | B |
| V-15, S-9, T-INV-2, T-MASTER-7 | Field wajib yang kosong ditandai di dalam form dengan pesan sesuai bahasa, dan tab yang memuatnya dibuka. | B |
| V-16, V-17, V-23, T-USD-3 | Diskon dan kurs PO terbawa ke Purchase Invoice. Kurs diambil dari tabel perusahaan, Frankfurter cadangan. Pesan kurs yang tidak ditemukan menyebut tipe kursnya. | B |
| V-19 | Sesudah Simpan hanya ada satu POST, satu pengalihan, dan dua permintaan data tertunda. | B |
| V-20, V-32, V-35, T-ALLOC-1 | Pesan error tidak dihabiskan permintaan lain. Berkas yang melewati batas server ditolak sebelum dikirim. Pajak tanpa versi aturan tidak ditawarkan. | B |
| V-21 | Form pembayaran memberi peringatan bila tanggalnya pada atau sebelum revaluasi yang sudah diposting. Perhitungan revaluasi tidak berubah. | T |
| V-22 | Dialog Balik Jurnal menjelaskan tanggal paling awal pembalikan dan menonaktifkan tombolnya. | B |
| V-24 | Master baru tidak langsung bertanda terpakai dan bisa dihapus. | B |
| V-25 | Placeholder format varian yang tidak dikenal ditolak. | T |
| V-26 | Tanggal yang tidak ada di kalender ditolak. | B |
| V-27 | Nilai di luar rentang ditolak dengan pesan. Bentrok simpan bersamaan dijawab 409 dengan pesan, bukan 500. | B |
| V-29, P-2 | Template pembayaran mengisi jatuh tempo menurut masa kredit. | B |
| V-30, V-37 | Kurs ketikan 0, kosong, minus, atau bukan angka ditolak dengan pesan. Titik dan koma dibaca benar. Kurs yang jauh dari master diberi peringatan. | B |
| V-31 | Faktor konversi harus lebih dari 0. | B |
| V-34 | Draf atau pengaturan kolom yang rusak dibuang; halaman create tetap tampil. | B |
| V-36 | Retur sewa dilacak per baris Delivery Note asal, termasuk satuan berkonversi. Retur yang dibuat sebelum perbaikan tidak dihitung mundur. | T |
| P-1 | Klik ganda Simpan hanya membuat satu dokumen. | B |
| S-2, S-7 | Status Lead terbaca. Mengganti gudang header tidak mengosongkan gudang baris tanpa pesan. | B |
| T-ASSET-8, T-SERVICE-14 | Tanggal yang diketik tersimpan saat pindah field, tanpa Enter, dalam format hari/bulan/tahun. | B |
| T-ASSET-10, T-ASSET-14 | Nilai aset saat ini terisi sebelum simpan; kolom lokasi pada Perpindahan Aset diperlebar. | T |
| T-ASSET-13, T-LANG-2, T-LANG-3, T-SETTINGS-13 | Kunci terjemahan yang hilang ditambahkan. | B |
| T-ASSET-18 | Daftar Maintenance punya tombol tambah. | B |
| T-ASSET-19 | Baris tugas bisa diisi. Uji ulang menemukan akar yang lebih luas: pada form baru, tabel baris mengganti input sesudah huruf pertama sehingga fokus hilang. Diperbaiki di `FormTable`, jadi berlaku untuk semua tabel item. | B |
| T-APPR-2 | Skema persetujuan bisa diubah, dinonaktifkan, dan dihapus selama belum dipakai. | B |
| T-APPR-3, T-LIFE-1 | Scrap dan Jadwalkan Perawatan meminta konfirmasi. | B |
| T-APPR3-6 | Dokumen yang ditolak menampilkan alasan penolakan di atas form. | B |
| T-AMEND | Dokumen batal hanya punya satu revisi yang berlaku. | B |
| T-AUTH-3, T-AUTH-6, T-AUTH-10 | Header keamanan dasar dan `X-Powered-By` dihapus (CSP belum dipasang); tombol Back sesudah logout tidak menampilkan data; ada tombol lihat kata sandi. | B |
| T-CHAIN-K | Judul form pembayaran menjadi "Pembayaran" untuk semua arah. | B |
| T-ALLOC-3, T-ALLOC-4 | Pesan alokasi memakai nama isian; angka minus ditolak dengan pesan. | T |
| T-CRUD-1, T-CRUD-2 | Rincian master punya tombol Hapus; nama kategori unik per tipe. | B |
| T-INV-8 | Tombol Batal pada dokumen berstatus Selesai tidak bereaksi karena dialog konfirmasinya tidak ditampilkan. Sekarang mengikuti `canCancel` dari server. | B |
| T-INV-4, T-INV-11 | Pesan stok kurang berbahasa Indonesia; kartu mobile menampilkan kode dan kategori. | B |
| T-FIN-2, T-MASTER-3/6/8/12, T-SETTINGS-6/10/25, T-SERVICE-2/7 | Pesan validasi memakai label terbaca. Field bersarang tanpa label sendiri memakai label segmen terakhirnya (`LabelledValidator`), jadi field baru tidak kembali tampil mentah. | B |
| T-MASTER-1 | Kolom daftar cabang sejajar dengan tajuknya. | B |
| T-MASTER-5 | Membuat tahun fiskal yang sudah ada dijawab pesan, bukan "Berhasil". | B |
| T-LANG-1/5/6/7/8/9/10, T-SETTINGS-15/19 | Halaman menunggu berkas bahasa aktif sebelum tampil (penyebab halaman berbahasa Inggris). Teks Inggris dan kunci mentah diganti. | B |
| T-LANG-11, T-LANG-12, T-SERVICE-8/15 | Tanggal mengikuti bahasa aplikasi. Jam berbahasa Inggris pada toast disembunyikan. | B |
| Review: log data anak | Log persetujuan, posting GL, kartu stok, jadwal, dan alokasi pembayaran mengikuti cabang dokumen induknya, di daftar maupun rincian (1.637 log di MariaDB: daftar dan rincian sama). | T, K |
| Regresi: kunci terjemahan di server | 14 kunci pesan server tidak diterjemahkan karena folder ditulis dengan titik. Pesan validasi dan galat (mis. filter kosong, data tidak boleh dihapus) terdampak; flash `success` hapus massal dan surel memang tidak ditampilkan antarmuka. Semua diganti dan dijaga `LangKeysTest`. | T |
| Regresi: pilih baris Negara dan Mata Uang | Mencentang satu baris membuat semua baris tampak tercentang, dan hapus massal gagal tanpa pesan, karena kunci tabelnya `code`, bukan `id`. `DataTable2` kini menerima `primaryKey`. | B, T |
| Review: tombol Back | Setelah `/…/create` membuka dialog, Back tidak membuka dialog itu lagi. | B, T |
| T-LANG-15 (sebagian) | Teks Indonesia yang tertulis langsung di komponen dashboard, laporan, dan editor dipindah ke berkas bahasa. Label bawaan yang tersimpan di database: lihat 9.3. | T |
| T-RBAC-1, T-RBAC-2 | Daftar peran tampil di form pengguna, dan perubahan peran tersimpan. | B |
| T-RBAC-3 | Pengguna Google tanpa kata sandi bisa mengisinya di profil. | T |
| T-RESP-1/2/3/5, T-WIDE-1 | Daftar punya kartu di 375 px, tanggal kartu terformat, tabel bisa digeser, dan tombol aksi tetap di layar pada 375, 768, dan 1024. | B |
| T-SERVICE-4, T-SERVICE-10, T-SERVICE-11, T-WIDE-7, T-WIDE-8 | Label laporan dan Work Order diterjemahkan; buku besar pihak memberi petunjuk memilih pihak. | B |
| T-SETTINGS-1 | Telepon divalidasi formatnya. | B |
| T-SETTINGS-24/26/27 | Dialog unggah berbahasa Indonesia, memberi alasan penolakan, dan mengeluarkan berkas yang ditolak dari daftar. | B |
| Lookup Pengguna, Pemasok, Cabang | Dijaga izin (keputusan 21 Desember 2026). | B |

### 9.2 Tidak diubah karena sesuai rancangan atau tidak terbukti

| ID | Alasan |
|---|---|
| V-03, V-33 | Toleransi kosong berarti tanpa batas (keputusan 8 Desember 2026). |
| V-18 | Sakelar alokasi pembayaran sengaja belum dibuka sampai tahap 18.6 rencana finance. |
| T-FIN-6 | Pembatalan jurnal menghapus baris GL secara lunak, sesuai keputusan D-13. |
| T-ASSET-16 | Movement tanpa skema persetujuan memang langsung berlaku. |
| T-SERVICE-1 | Item Perbaikan memang dibatasi ke kategori kendaraan; form diberi petunjuk. |
| T-SERVICE-9 | Stock Entry penerimaan tanpa dokumen asal mengkredit akun penyesuaian stok 5110. |
| T-SERVICE-12 | Laporan memuat `AssetService` (menu Work Orders yang baru); `WorkOrder` lama sudah digantikan (spek `modul-laporan`). |
| T-APPR3-12 | Pembatalan saat menunggu persetujuan boleh bagi pengguna berizin `cancel` (spek `cancel-workflow-improvements`, Requirement 2 dan 3). |
| T-USD-2 | Tanpa centang kurs berbeda, kolom kurs baca-saja dan server memakai kurs master. |
| S-4 | Pilihan Sumber Lead kosong karena datanya belum diisi. |
| T-SETTINGS-2 | Format email divalidasi server; tidak ada data salah yang tersimpan. |
| T-AUTH-8, T-PURCHASE2-1, T-RBAC-5 | Jejak galat hanya tampil karena `APP_DEBUG=true` di lokal. |
| T-CHAIN-D, T-SETTINGS-23, T-ALLOC-8 | Tidak muncul lagi saat diulang. |
| S-6, S-10, S-11, T-PURCHASE2-3 | "Berhasil" padahal tidak tersimpan: akarnya V-20 dan V-35, keduanya sudah diperbaiki. Pemasok dengan nama dan email kembar memang boleh dan tersimpan. |
| T-FIN-15 | Pukul 05.00 UTC adalah pukul 12.00 WIB; tanggal jurnal stok benar. |
| Baris berstatus "Dibantah" atau catatan positif di bagian 4 | Tidak memerlukan perubahan. |

### 9.3 Diputuskan pemilik produk 24 Desember 2026 dan dikerjakan

| ID | Keputusan | Hasil |
|---|---|---|
| V-01 | Tolak aktivasi profil yang akun beban bawaannya bukan 2214. | `PostingProfileService::assertExpenseClearsStockReceived`; pembandingnya akun peran barang diterima pada profil itu. Profil yang akan memasukkan faktur jasa atau aset ke akun itu juga ditolak (`assertNonStockExpenseAvoidsStockReceived`). Profil yang sudah aktif tidak diperiksa ulang. Pemasangan tanpa profil mendapat profil yang benar dari `PostingProfileSeeder` (spec `finance-default-seeders`). |
| T-INV-6 | Kuantitas lebih dari 0. | Sembilan form dokumen menerima pecahan; baris aset tetap minimal 1. Barang aset di Purchase Request, PO, Purchase Receipt, dan PI wajib bilangan bulat, karena aset dicatat per unit (keputusan pemilik produk 24 Desember 2026; Purchase Receipt ditambahkan pada hari yang sama). Retur faktur dan retur penerimaan dikecualikan supaya dokumen lama tetap bisa diretur, dan kuantitas 0 pada Purchase Receipt tetap boleh untuk barang yang tidak datang. Pada PI dan Purchase Receipt, barangnya dibaca dari baris PO atau baris penerimaan bila ada, sama dengan saat disimpan. |
| T-APPR3-8 | Alasan penolakan wajib. | `ApprovalDecisionRequest`; kolom Catatan ditandai wajib saat memilih Tolak. |
| T-SERVICE-13 | Draf, menunggu persetujuan, ditolak, dan batal tidak dihitung. | Migrasi `2026_12_24_100001` untuk empat view laporan. |
| T-CLOSE-6 | Aturan tetap, tampilkan keterangan. | Dialog Buat Versi Baru menampilkan tanggal paling cepat. |
| T-LANG-13, T-LANG-15 | Terjemahkan label bawaan saat ditampilkan. | `defaultLabel` dan `core/default_label.php`; label ubahan pengguna tidak disentuh. |
| T-LANG-14 | Format angka mengikuti bahasa pengguna. | `LocaleNumberFormat`; jumlah desimal tetap dari perusahaan. |
| T-AUTH-9 | Pakai bahasa browser. | `LanguageMiddleware`; tombol ganti bahasa ada di halaman tamu. |
| Lanjutan T-REV-3 | Editor filter menampilkan "Bulan Ini"/"Hari Ini" dan mempertahankannya selama tanggalnya tidak diubah. | `DateSelector.jsx`. |


Hasil pada 9.3 diperiksa ulang di browser pada 24 Desember 2026 (tamu, admin, bahasa Indonesia dan Inggris).

### 9.4 Temuan tambahan saat pemeriksaan ulang 24 Desember 2026, sudah diperbaiki

| ID | Temuan | Perbaikan |
|---|---|---|
| T-REV-1 | Kolom status pembayaran, pengiriman, progres, durasi, dan jenis transaksi pada laporan tabel menampilkan nilai cadangan di semua baris ("Belum ada invoice", "Belum dikirim"). Akibat perbaikan T-SERVICE-11: `forceAppend` melewati kolom sumber di `dependsOn`. | `DataTableColumnSelector` mengambil kolom fisik di `dependsOn`. |
| T-REV-2 | Daftar cepat, kartu angka, dan grafik dashboard dengan model Log ikut membaca log dokumen cabang lain. | `DashboardController::quickList` dan `WidgetSourceAccess::constrainToViewer` memakai `CommandBranchScope::constrainMorphed`, sama dengan `/logs`; cache angka dipisah per pengguna dan cabang. |
| T-REV-3 | Kartu "Bulan Ini", "Aktivitas Hari Ini", dan daftar "PO Sudah Lewat Tanggal Dibutuhkan" memakai tanggal saat instalasi. | Periode `relative` di `FilterEvaluator` yang juga diterima `quickList`; widget lama diperbaiki migrasi `2026_12_24_100002`, kecuali yang tanggalnya sudah diganti pengguna. |
| T-REV-4 | Daftar "Log Terbaru" memakai kolom `event` yang tidak ada, sehingga kosong. | Kolom diganti Aksi, Pengguna, Dibuat Pada (seeder dan migrasi yang sama). |
| T-REV-5 | Tombol "Search ..." dan label tombol notifikasi tidak diterjemahkan. | `core.common.search` dan `core.common.notifications`. |
| T-REV-6 | Kartu bawaan tidak bisa disimpan dari formnya: statistik persentase menyala tanpa interval pembanding. | Pada instalasi baru, statistik persentase dimatikan kecuali pada "Aktivitas Hari Ini" (seeder), dan kartu baru dari form juga mulai dengan statistik mati. Kartu yang sudah tersimpan tidak kehilangan persentasenya: migrasi `2026_12_24_100002` mengisi interval `daily`, yaitu pembanding yang selama ini dipakai. |
| T-REV-7 | Form dengan editor teks kaya (mis. kartu angka) langsung berstatus "Belum Disimpan" saat dibuka. | `TiptapEditor`: `setEditable` tidak lagi mengirim perubahan saat dimuat. |
| T-REV-8 | ID yang dikirim sebagai array atau angka bisa lolos validasi (di MySQL angka 1 dianggap sama dengan ULID berawalan `01`), lalu penyimpanan bisa gagal dengan galat 500. | Aturan bersama `ExistsExcludingTrashed` menolak nilai array dan membandingkan ID sebagai teks; berlaku untuk semua form yang memakainya. |
| T-REV-9 | Aset tetap dan jasa yang dibeli ikut masuk stok dan akun Persediaan saat Purchase Receipt disetujui, padahal bukan barang stok. | Baris non-stok hanya memenuhi PO; faktur mencatatnya ke aset tetap atau beban. Tes `FinanceDefaultSeedersTest`. |
| T-REV-10 | Retur Purchase Receipt dan retur Purchase Invoice untuk barang aset ikut membuat aset baru. | Aset otomatis hanya dibuat dari penerimaan dan faktur biasa. |
