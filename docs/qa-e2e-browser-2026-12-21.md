# Laporan QA e2e browser, 21 Desember 2026

Kode: `origin/feat/finance-engine` (`64a6c629`, sesudah PR #424). Database lokal `erp` di-reset (`migrate:fresh --drop-views --seed`), build produksi, server `php artisan serve`. Penguji: agent Haiku per area. Penilai akhir: sesi utama. Skala Nielsen 0 (bukan masalah) sampai 4 (memblokir atau kehilangan data).

## 1. Temuan yang diverifikasi pengawas (database, log, kode, atau browser)

| No | Temuan | Heuristik | Sev | Bukti |
|---|---|---|---|---|
| V-01 | Purchase Invoice yang dibuat dari PO mendebit Persediaan 1241 (1.500.000) **dan** beban (1.665.000) untuk barang yang sama; 2214 dikredit, tidak pernah didebit. | Data/hitung | 4 | `general_ledgers`. Akar belum ditelusuri; baris PI tidak tertaut ke baris Receipt. |
| V-02 | Saldo nilai stok salah setelah penerimaan kedua: qty 10 bernilai 900.000, seharusnya 1.500.000. | Data/hitung | 4 | `stock_ledger_entries` PN-KB-001. |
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

## 2. Klaim agent yang dibatalkan atau diturunkan

| Klaim | Penilaian |
|---|---|
| Sales Order, Purchase Order tidak bisa disimpan / "Berhasil" tetapi tidak tersimpan (S-10, S-11, PURCHASE) | **Tidak dapat direproduksi.** Saya membuat SO dan PO (termasuk diskon tambahan 10%) dan keduanya tersimpan dengan angka benar; validasi server juga tampil normal. Dugaan: agent paralel berbagi satu sesi login sehingga pesan error flash diambil tab lain. Belum terbukti. |
| Quotation hilang (S-6) | Belum saya uji ulang. Kemungkinan akar yang sama. Tidak ada satu pun Quotation di database, jadi alur Quotation **belum terverifikasi**. |
| Lookup `/model` membocorkan pengguna, pemasok, cabang ke `kasirb` | Guard `select` pada lookup generik memang opt-in (keputusan Q-P2-17). Bukan bug; perlu keputusan bila model Pengguna dan Pemasok ingin ikut dijaga. |
| Stack trace dan path server pada 404/405 | `APP_DEBUG=true` di lingkungan lokal. Pastikan `false` di server. |
| `/tags` halaman kosong | `/tags` hanya endpoint JSON, tanpa halaman. Sev 1. |
| Selisih PPN | "12% (DPP Nilai Lain 11/12)" adalah tarif efektif 11%. Benar. |
| PPN masuk ke beban atau Penjualan; beban dokumen masuk "Beban Penyusutan" | Konfigurasi Posting Profile uji (akun pajak tidak dipetakan, akun beban dipilih sembarang). |

## 3. Yang lulus

Hitungan SO, PO, diskon, pajak, dan Trial Balance cocok dengan hitungan manual; jurnal seimbang; rantai PO sampai pembayaran keluar dan SO sampai pembayaran masuk berjalan; unggahan berbahaya dan kosong ditolak; XSS tampil sebagai teks; tanda minus ditolak; nama Pajak dan Kategori Aset ganda ditolak; login tidak membocorkan akun; open redirect tidak bisa; `kasirb` mendapat 404/403 untuk dokumen dan halaman terlarang, mass assignment `branch_id`/`status` diabaikan, header cabang basi 409.

## 4. Temuan agent yang belum saya verifikasi sendiri

Severity diambil dari laporan agent. Sebagian bisa berasal dari keterbatasan otomasi browser, jadi ulangi dulu sebelum diperbaiki.

### ASSET

| ID | Sev | Temuan |
|---|---|---|
| T-ASSET-11 | 3 | Dialog Penyesuaian Nilai Baru terlalu sempit (proporsi) |
| T-ASSET-16 | 3 | Movement tampak langsung berlaku setelah Ajukan (dugaan) |
| T-ASSET-19 | 3 | Form Maintenance: baris tugas tidak bisa diisi lewat otomasi browser (belum jelas dari sisi manusia) |
| T-ASSET-7 | 3 | Jadwal penyusutan tidak tampil di UI (tidak bisa diverifikasi dari browser) |
| T-ASSET-1 | 2 | Kategori Aset: nama duplikat ditolak, tetapi pesan memakai kunci mentah Inggris |
| T-ASSET-10 | 2 | Nilai Aset Saat Ini tampil 0,00 di dialog Baru (sebelum simpan) |
| T-ASSET-13 | 2 | Header kolom mentah "asset.movement.columns.asset_id" di tabel item Perpindahan Aset |
| T-ASSET-14 | 2 | Input lokasi sumber/tujuan di tabel Perpindahan terlalu sempit |
| T-ASSET-17 | 2 | Pesan dan kunci teks Inggris di Asset Settings |
| T-ASSET-18 | 2 | Daftar Work Orders dan Maintenance: tombol buat hanya ada di satu layar |
| T-ASSET-8 | 2 | Aset: pilih Tanggal lewat picker hanya tersimpan setelah Enter |

### AUTH

| ID | Sev | Temuan |
|---|---|---|
| T-AUTH-6 | 3 | Tombol Back setelah logout menampilkan halaman lama (DATA, severity 3, TERVERIFIKASI tampilan) |
| T-AUTH-10 | 2 | Tidak ada toggle show/hide password (H7/H6, severity 2, TERVERIFIKASI) |
| T-AUTH-2 | 2 | Kunci throttle memakai IP saja untuk login username (KEAMANAN, severity 2, DUGAAN) |
| T-AUTH-3 | 2 | Header keamanan tidak ada; X-Powered-By bocor (KEAMANAN, severity 2, TERVERIFIKASI) |
| T-AUTH-7 | 2 | Legacy SSO: token kosong memicu 500 (BUG, severity 2, TERVERIFIKASI) |
| T-AUTH-9 | 2 | Tamu harus memilih bahasa dulu; semua halaman terlindung masuk ke /lang (H1/H3, severity 2, TERVERIFIKASI) |

### FINANCE

| ID | Sev | Temuan |
|---|---|---|
| T-FIN-1 | 3 | Tanggal JV: "Sekarang" di date picker tidak mengisi nilai (terverifikasi 3x, ulang 1x) |
| T-FIN-13 | 3 | JV dengan tanggal 1 Juni 2025 (tahun fiskal 2025 tidak ada) diterima Simpan dan Ajukan |
| T-FIN-8 | 3 | Combobox Pelanggan di Pembayaran Masuk tidak menemukan pelanggan (BLOKIR uji, terverifikasi 3x) |
| T-FIN-12 | 2 | Periode dan tahun bisa dipakai tanpa penegakan periode (sesuai status, perlu keputusan) |
| T-FIN-2 | 2 | Pesan validasi JV mentah bahasa Inggris dan tanpa format |
| T-FIN-6 | 2 | Batal jurnal (JVC-0001/26) berhasil, GL baris jurnal hilang tanpa jejak reversal (perlu konfirmasi spek) |

### INVENTORY

| ID | Sev | Temuan |
|---|---|---|
| T-INV-1 | 3 | Draft form Barang lama ikut tersimpan ke barang baru (data tercampur) (DATA, severity 3, verifikasi 1x) |
| T-INV-2 | 3 | Simpan form Barang dengan field wajib kosong tanpa umpan balik (H9, severity 3) |
| T-INV-5 | 3 | Ajukan kadang menampilkan toast "Berhasil" padahal dokumen tetap Draf (DATA/H1, severity 3, terverifikasi 2x dengan reload) |
| T-INV-11 | 2 | Layar 375 px: daftar tanpa kode dan kategori (H8/H4, severity 2) dan Buku Besar kosong (dugaan) |
| T-INV-12 | 2 | Header Buku Besar Stok dalam bahasa Inggris (H4/H2, severity 2, terverifikasi) |
| T-INV-4 | 2 | Stok kurang: pesan Gagal Inggris campur Indonesia (H2, severity 2, terverifikasi) |
| T-INV-6 | 2 | Kuantitas 0 dan batas minimum 1 (VALIDASI, severity 2) |
| T-INV-9 | 2 | Halaman Pengaturan Persediaan memakai breadcrumb "Sales" (H4, severity 2, terverifikasi) |

### LANG

| ID | Sev | Temuan |
|---|---|---|
| T-LANG-1 | 3 | Kunci mentah pada grafik Dashboard Helpdesk |
| T-LANG-11 | 3 | Ticket: tanggal format Amerika di UI Indonesia |
| T-LANG-15 | 3 | Dashboard Sales: judul widget Indonesia pada English |
| T-LANG-17 | 3 | Halaman /files, /logs, /users/create tidak tampil (kosong / JSON mentah) |
| T-LANG-2 | 3 | Kunci mentah pada judul kolom Template Cetak dan Template Email |
| T-LANG-3 | 3 | Kunci mentah `purchase.purchaseOrder.columns.net_total` pada Purchase Order |
| T-LANG-5 | 3 | Daftar Sales Orders Inggris penuh (Indonesia aktif) |
| T-LANG-6 | 3 | Daftar Warehouses Inggris penuh |
| T-LANG-7 | 3 | Daftar Item Alternatives, Asset Value Adjustment, Payment Term Templates, Roles: Inggris penuh |
| T-LANG-8 | 3 | Halaman Create Asset (Asset Baru) Inggris penuh |
| T-LANG-9 | 3 | Rincian Sales Order: tombol, tab, dan tabel Inggris |
| T-LANG-10 | 2 | Judul dan tombol campur pada daftar lain |
| T-LANG-12 | 2 | Toast/format waktu 12 jam Inggris pada UI Indonesia |
| T-LANG-13 | 2 | Judul dan kolom campur di Seri Pemformatan dan Template Cetak |
| T-LANG-14 | 2 | Format angka tidak mengikuti bahasa (English) |

### MASTER

| ID | Sev | Temuan |
|---|---|---|
| T-MASTER-7 | 3 | Form Barang: Simpan tanpa Kategori dan Satuan tidak menampilkan pesan |
| T-MASTER-1 | 2 | Kolom "Kode" di daftar cabang menampilkan Nama, bukan Kode |
| T-MASTER-11 | 2 | Template syarat pembayaran: baris termin kosong ikut tersimpan |
| T-MASTER-3 | 2 | Pesan validasi server menampilkan kunci mentah (Inggris) |
| T-MASTER-4 | 2 | Isian Negara bisa diketik tanpa dipilih, lalu gagal di server |
| T-MASTER-5 | 2 | Tahun fiskal duplikat: "Berhasil" padahal tidak ada perubahan |
| T-MASTER-6 | 2 | Gudang duplikat kode: pesan campur Indonesia dan kunci Inggris |
| T-MASTER-8 | 2 | Pemasok: pesan "Isian banks wajib diisi" memakai kunci mentah |

### PURCHASE2

| ID | Sev | Temuan |
|---|---|---|
| T-PURCHASE2-3 | 3 | Simpan pemasok dengan nama+email sama "Berhasil" tapi tidak tersimpan (dugaan kuat) |
| T-PURCHASE2-1 | 2 | Endpoint datatable PO bocorkan pesan internal dan jejak stack |
| T-PURCHASE2-2 | 2 | Halaman langsung /suppliers/create dan /customers/create kosong (200, body 0 byte) |

### RBAC

| ID | Sev | Temuan |
|---|---|---|
| T-RBAC-2 | 3 | Simpan rincian pengguna gagal: "Isian roles minimal terdiri dari 1 item" walau peran dicentang |
| T-RBAC-1 | 2 | Form Pengguna: daftar Peran kosong saat "Tambah Pengguna" (tanpa pilihan peran) |
| T-RBAC-3 | 2 | Sumber kata sandi pengguna tidak jelas (H10/H6) |

### RBAC2

| ID | Sev | Temuan |
|---|---|---|
| T-RBAC2-6 | 2 | /files kosong 200 untuk URL daftar |

### RESP

| ID | Sev | Temuan |
|---|---|---|
| T-RESP-1 | 3 | Daftar Purchase Orders kosong di lebar 375 |
| T-RESP-2 | 2 | Kartu Payment Entries di 375 menampilkan timestamp mentah |
| T-RESP-3 | 2 | Tabel daftar: kolom akhir tersembunyi di balik scroll horizontal, header terpotong per kata (768 dan 1024) |
| T-RESP-5 | 2 | Form Sales Order Baru: tabel item tidak terbaca di 375 |

### SALES

| ID | Sev | Temuan |
|---|---|---|
| S-1 | 3 | Status Lead "Baru" tampak terpilih tapi tidak terkirim (terverifikasi 1 kali) |
| S-7 | 3 | Mengubah "Gudang Asal" (header) setelah item diisi mengosongkan item, total tetap lama (HITUNG, sev 3) |
| S-8 | 3 | Template Syarat Pembayaran "Net 30 Uji" di SO: due date tidak dihitung dan baris kosong tambahan (H5/HITUNG, sev 2-3) |
| S-9 | 3 | Simpan SO/Quotation sering tidak merespons pada klik pertama dan gagal diam-diam bila ada isian wajib kosong (H1/H5, sev 3) |
| S-2 | 2 | Header lead terkonversi menampilkan kunci mentah "status.converted" |
| S-3 | 2 | Breadcrumb modul tidak konsisten antar halaman CRM |
| S-4 | 2 | Dropdown "Sumber Lead" hanya berisi "Pencarian Lanjutan" |

### SALES2

| ID | Sev | Temuan |
|---|---|---|
| S-7 | 2 | Ganti Gudang Asal header mengosongkan item, total tetap lama: SEBAGIAN SALAH |

### SERVICE

| ID | Sev | Temuan |
|---|---|---|
| T-SERVICE-1 | 3 | Item Perbaikan (Work Order) hanya menampilkan item berkategori tipe Kendaraan; data uji tidak punya item seperti itu |
| T-SERVICE-12 | 3 | Monitoring Work Order tidak memuat Work Order baru |
| T-SERVICE-13 | 3 | Laporan Penjualan menghitung Sales Order berkode DRAFT |
| T-SERVICE-9 | 3 | Laporan Laba Rugi: Beban negatif, Laba Bersih positif. Penyebab dugaan: akun 5110 (Penyesuaian Stok) kredit |
| T-SERVICE-10 | 2 | Kunci mentah dan label Inggris di laporan |
| T-SERVICE-11 | 2 | Buku Besar Pelanggan dan Pemasok: daftar pihak kosong tanpa penjelasan, pesan Inggris |
| T-SERVICE-14 | 2 | Tanggal diketik di filter laporan tersimpan salah dan terbawa ke halaman lain |
| T-SERVICE-15 | 2 | Format tanggal dan angka tidak konsisten |
| T-SERVICE-2 | 2 | Pesan validasi Work Order memakai kunci mentah "items.0.quantity" |
| T-SERVICE-3 | 2 | Kosong pada field wajib Work Order: pesan bawaan browser berbahasa Inggris |
| T-SERVICE-4 | 2 | Campuran bahasa dan kunci mentah di form/halaman Work Order |
| T-SERVICE-7 | 2 | Pesan unggah berkas memakai kunci mentah "files.0" |
| T-SERVICE-8 | 2 | Format tanggal dan label Inggris di rincian tiket |

### SETTINGS

| ID | Sev | Temuan |
|---|---|---|
| T-SETTINGS-13 | 3 | Template Email: kunci terjemahan mentah tampil sebagai judul kolom |
| T-SETTINGS-14 | 3 | Pengaturan Purchase seluruhnya berbahasa Inggris |
| T-SETTINGS-19 | 3 | Dialog hapus ToDo menampilkan kunci terjemahan mentah |
| T-SETTINGS-24 | 3 | Upload tanda tangan pengguna: toast berisi kunci mentah |
| T-SETTINGS-26 | 3 | Dialog Upload logo seluruhnya berbahasa Inggris |
| T-SETTINGS-1 | 2 | Telepon perusahaan menerima huruf tanpa validasi format |
| T-SETTINGS-10 | 2 | Seri Pemformatan: pesan validasi campur bahasa dan kalimat berulang |
| T-SETTINGS-12 | 2 | Skema Persetujuan: simpan gagal dengan toast "Gagal" tanpa alasan |
| T-SETTINGS-15 | 2 | Judul halaman Filter Templates dan tombol campur bahasa |
| T-SETTINGS-17 | 2 | Validasi angka native berbahasa Inggris di Pengaturan Penjualan |
| T-SETTINGS-22 | 2 | /notifications: menampilkan JSON mentah ke pengguna |
| T-SETTINGS-23 | 2 | ToDo: submit gagal diam-diam (field "priority" tersembunyi, tidak bisa difokus) |
| T-SETTINGS-25 | 2 | Upload logo perusahaan: pesan kosong memakai nama field "files.0" |
| T-SETTINGS-27 | 2 | File yang ditolak tetap ada di daftar unggah |
| T-SETTINGS-6 | 2 | Pesan validasi kosong campur bahasa: "Gagal Isian code wajib diisi." |

## 5. Cakupan yang belum selesai

- Quotation, Delivery Note/Invoice mata uang USD, Payment Entry kurs asing, transfer kas, alokasi pembayaran, FX revaluation, tutup periode dan tutup tahun (hanya pratinjau).
- Alur persetujuan (approval), amend, penyusutan terjadwal, scrap/jual/sewa aset.
- Edit dan hapus di banyak master; repack; varian barang; unggah gambar barang.
- Lebar 768 sampai 1440 untuk sebagian besar halaman rincian dan dialog; bahasa untuk halaman di luar sidebar dan laporan.
- Keterbatasan metode: agent Haiku terbatas pada combobox dan picker; satu sesi login dipakai bersama sehingga hasil bahasa dan pesan flash bisa terpengaruh.
- Cara set kata sandi pengguna hanya lewat undangan surel; akun uji `kasirb` diaktifkan lewat database lokal.

## 6. Rekomendasi urutan perbaikan

1. V-01 dan V-02 (buku besar dan nilai stok).
2. V-04, V-06, V-08 (fitur tidak bisa dipakai atau kehilangan data).
3. V-03, V-07, V-09, V-10, V-11, V-05 (validasi server).
4. V-12 sampai V-15, lalu tinjau bagian 4.
