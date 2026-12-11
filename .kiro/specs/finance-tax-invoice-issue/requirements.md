# Requirements Document

## Introduction

Spek ini mengerjakan **Finance Fase 5 Task 16**: aksi penerbitan Faktur Pajak di antarmuka. **Keputusan pemilik produk 11 Desember 2026: "Buat sekarang".** Spek disusun 11 Desember 2026; isinya belum diputuskan selain keputusan untuk membuatnya. Semua pilihan yang tidak bisa dijawab dari spek lama atau kode ditulis sebagai pertanyaan terbuka **U-FP-1 sampai U-FP-17** (bagian "Pertanyaan terbuka"). Requirement di bawah ditulis menurut **rekomendasi** tiap pertanyaan; butir yang bergantung pada pertanyaan terbuka diberi tanda "(bergantung U-FP-n)" dan harus diubah bila pemilik produk memilih lain.

Masalah yang diselesaikan: Rekap Pajak (Fase 5 Requirement 8.2, U-5-44) membandingkan PPN keluaran di jurnal dengan `tax_invoice_ppn_amount` faktur penjualan. Kolom itu hanya terisi lewat `SalesInvoiceService::assignTaxInvoice`, yang tidak punya pemanggil di aplikasi. Akibatnya semua faktur penjualan tampil dengan sebab "Faktur Pajak belum diterbitkan". Hal yang sama berlaku untuk Faktur Pajak Masukan (`PurchaseInvoiceService::recordTaxInvoice`).

### Kondisi nyata (diverifikasi di kode, 11 Desember 2026)

1. **Penerbitan sudah ada di service, tetapi tanpa pemanggil.** Pencarian `assignTaxInvoice` dan `recordTaxInvoice` di `app/`, `routes/`, dan `resources/` hanya menemukan definisinya sendiri dan satu komentar. Pemanggilnya hanya tes (`tests/Feature/TaxInvoiceAssignmentTest.php`, `tests/Feature/Report/Finance/TaxSummaryPostingEngineTest.php`).
2. **`SalesInvoiceService::assignTaxInvoice($invoice, $transactionCode, $statusCode = '0')`**: memeriksa kode transaksi, mengambil nomor dari `TaxInvoiceSerialAllocator::nextSerial()`, lalu menulis `tax_invoice_transaction_code`, `tax_invoice_serial_number`, `tax_invoice_date = now()`, `tax_invoice_dpp_amount`, dan `tax_invoice_ppn_amount` lewat `$invoice->update([...])`. Nilai DPP/PPN dari `Tax/TaxInvoiceAmounts::fromBreakdown()` (Fase 3 Requirement 9, Q-P3-9): hanya komponen PPN bila `tax_breakdown` terklasifikasi; selain itu jumlah item (perilaku lama). PPnBM tetap 0. **Tidak ada** pemeriksaan status faktur, cabang, izin, nomor yang sudah ada, atau kunci baris faktur.
3. **`PurchaseInvoiceService::recordTaxInvoice($invoice, $transactionCode, $serialNumber, $taxInvoiceDate)`**: nomor dan tanggal diketik dari dokumen pemasok (tidak memakai alokator), DPP/PPN dihitung dari faktur pembelian dengan aturan yang sama. Tidak ada pemeriksaan status, format nomor, atau nomor ganda; nomor ganda akan menabrak indeks unik dan menjadi galat database, bukan pesan yang jelas.
4. **Alokator nomor seri** (`TaxInvoiceSerialAllocator`): kode transaksi yang diterima `01, 02, 03, 04, 07, 08, 09, 10`; nomor berikutnya `max(last_used + 1, range_start)`, ditolak bila rentang belum diatur atau habis (pesan `finances/setting.tax_invoice.range_not_configured` / `range_exhausted`); format hasil `<kode transaksi><kode status>.<13 digit>`. Pengaturan rentang ada di Finances Settings tab "Faktur Pajak" (`FinanceSetting::tax_invoice_serial_range_start/_end`, `_last_used` baca-saja; spek `module-settings-foundation` Requirement 2 dan 6). Penghitung dikunci lewat `SettingsService::lockedCurrent()` (`lockForUpdate`) di dalam `DB::transaction`. Kode status (`statusCode`) tidak diperiksa nilainya.
5. **Kolom** (`2026_08_16_140254_...sales_invoices`, `2026_08_16_140255_...purchase_invoices`): `tax_invoice_transaction_code`, `tax_invoice_serial_number` (nullable, **unik**), `tax_invoice_date` (timestamp), `tax_invoice_dpp_amount`, `tax_invoice_ppn_amount`, `tax_invoice_ppnbm_amount` (double, default 0). Nilai disimpan dalam **mata uang faktur**; Rekap Pajak mengalikannya dengan kurs dokumen.
6. **Kolom itu tidak bisa diisi lewat form.** `SalesInvoiceRequest` dan `PurchaseInvoiceRequest` tidak punya aturan untuk `tax_invoice_*`, jadi `validated()` tidak membawanya. Kolom itu hanya terdaftar sebagai kolom DataTable (judul id/en di `lang/*/finances/salesInvoice.php` dan `purchaseInvoice.php`, pilihan kode di `lang/*/finances/taxInvoice.php`). Halaman `Finances/SalesInvoice/Show.jsx` dan `Finances/PurchaseInvoice/Show.jsx` tidak menampilkannya.
7. **Menulis faktur yang sudah diajukan lewat model mengubah `submitted_at`.** Hook `saving` di `app/Traits/Submitable.php` mengisi `submitted_at = now()` setiap kali dokumen yang statusnya bukan draft disimpan. Jadi `assignTaxInvoice` yang sekarang, bila dipanggil pada faktur yang sudah disetujui, ikut menggeser `submitted_at`. Tes yang ada memakai faktur draft, jadi efek ini belum pernah teruji.
8. **Amend menyalin kolom Faktur Pajak.** `Submitable::amend()` menyalin semua kolom kecuali yang dikecualikan; `SalesInvoice::amendExcludedColumns()` dan `PurchaseInvoice::amendExcludedColumns()` hanya mengecualikan `tax_breakdown`, `credited_amount`, dan dua kolom override kurs. Begitu Faktur Pajak bisa diterbitkan, amend faktur yang dibatalkan dan sudah punya nomor akan **gagal** karena indeks unik `tax_invoice_serial_number`.
9. **Rekap Pajak** (`TaxSummaryBuilder`): Faktur Pajak dianggap terbit bila nomor seri terisi, status pasca-persetujuan (`unpaid`, `partially_paid`, `paid`, `overdue`, `returned`), dan tidak `canceled` (`isIssued()`); faktur dibatalkan diabaikan. Masa pajak memakai **tanggal faktur** (`date`), bukan `tax_invoice_date` (U-5-40). Laporan tidak menampilkan kode dokumen (U-5-38).
10. **Jurnal tidak membaca kolom Faktur Pajak.** Pencarian `tax_invoice_` di seluruh repo hanya menemukan model, kedua service, alokator, `TaxInvoiceAmounts`, `TaxSummaryBuilder`, kode pengaturan (`SettingsService`, `PreferenceMigrator`, `config/settings.php`), migration kolom dan view laporan faktur (`report_sales_invoice_view`, `report_purchase_invoice_view`), seeder, dan tes. Tidak ada berkas posting, buku besar, atau penutupan periode yang membacanya.
11. **Aturan izin dan cabang untuk aksi pada dokumen yang sudah ada.** Controller dasar memetakan aksi ke izin (`Controller::__construct`, `match ($method)`); aksi lain lewat `enforcePermission()` (contoh: `JournalController` memetakan `reverse` ke izin `reverse`). Izin tambahan per model lewat `extraPermissions()` (contoh: `SalesInvoice` punya `manage_off_source_items` dan `override_exchange_rate`). Cabang diperiksa `Controller::guardFinanceBranch()` (dokumen cabang lain dijawab 404, P3) **bila nama parameter rute persis `{salesInvoice}` / `{purchaseInvoice}`**, dan di service lewat `FinanceBranchAccess::assertCanActOn`. Keputusan pemilik produk 11 Desember 2026 (PR 385/386, decision log butir D dan G "Cabang dokumen turunan"): aturan "dapat menjangkau" berlaku untuk **membuat** dokumen turunan dan form Payment Entry, sedangkan "aksi lain (ajukan, setujui, batalkan) tetap menuntut cabang aktif" dan "membuka dokumen cabang lain yang sudah ada tetap lewat menu ganti cabang".

### Keputusan lama yang dipakai (tidak diulang)

- Fase 3 Requirement 9 dan Q-P3-9 (27 November 2026): sumber DPP/PPN Faktur Pajak dan perlakuan komponen `unclassified`. Tidak diubah.
- Fase 3 Requirement 9.5: penerbitan tidak mengubah nomor seri, kode transaksi, atau cara alokasi `TaxInvoiceSerialAllocator`.
- Spek `dpp-discount-and-tax-compliance` Requirement 7 dan Task 13.1 (16 Agustus 2026): data Faktur Pajak disimpan pada Sales/Purchase Invoice yang ada, bukan modul baru; daftar kode transaksi; nomor dari rentang yang diatur (PER-03/PJ/2022); Faktur Pajak Masukan dicatat apa adanya dari dokumen pemasok.
- Spek `module-settings-foundation`: tempat dan cara mengunci pengaturan rentang nomor.
- Fase 5 U-5-38 (izin Rekap Pajak, tanpa kode dokumen di laporan), U-5-40 (masa pajak menurut tanggal faktur), U-5-44 (sebab selisih; Faktur Pajak Masukan ditunda ke Task 15).
- PRD bagian lingkup: "e-Faktur API" di luar cakupan program Finance Engine; D-11: Rekap Pajak adalah rekap internal, bukan SPT atau e-Faktur.

### Di luar cakupan

- Kirim atau tarik data ke aplikasi DJP (e-Faktur/Coretax), cetak Faktur Pajak resmi, ekspor berkas impor DJP (U-FP-11).
- Nota Retur untuk faktur retur (U-FP-5).
- PPnBM (tetap 0, Fase 3 Requirement 4 belum dikerjakan).
- Kurs resmi pajak untuk faktur valas (U-FP-10).
- Rekonsiliasi Faktur Pajak Masukan pada Rekap Pajak (Fase 5 Task 15; rekomendasi U-FP-15: spek terpisah sesudah spek ini).
- Mengubah cara jurnal, buku besar, proyeksi saldo, atau penutupan periode bekerja.

## Glossary

- **Faktur Pajak Keluaran**: Faktur Pajak yang diterbitkan perusahaan atas penjualan; dicatat pada Sales Invoice.
- **Faktur Pajak Masukan**: Faktur Pajak dari pemasok atas pembelian; dicatat pada Purchase Invoice.
- **Menerbitkan**: memberi nomor seri, kode transaksi, tanggal, dan nilai DPP/PPN pada Sales Invoice.
- **Mencatat**: menyalin nomor, kode transaksi, dan tanggal dari Faktur Pajak pemasok ke Purchase Invoice.
- **Status pasca-persetujuan**: `unpaid`, `partially_paid`, `paid`, `overdue`, `returned` (sama dengan `TaxSummaryBuilder::POST_APPROVAL`).
- **Kolom Faktur Pajak**: keenam kolom `tax_invoice_*` pada faktur.

## Requirements

### Requirement 1: Menerbitkan Faktur Pajak Keluaran pada Sales Invoice

**User Story:** Sebagai staf pajak, saya ingin menerbitkan Faktur Pajak dari halaman Sales Invoice, supaya nomor dan nilai PPN-nya tercatat dan Rekap Pajak bisa mencocokkannya.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan aksi "Terbitkan Faktur Pajak" pada Sales Invoice yang berstatus pasca-persetujuan, bukan retur, belum dibatalkan, dan belum punya nomor Faktur Pajak (bergantung U-FP-4, U-FP-5).
2. WHEN aksi dijalankan, THE pengguna SHALL memilih kode transaksi dari daftar `TaxInvoiceSerialAllocator::TRANSACTION_CODES` (bawaan `01`, U-FP-17) dan tanggal Faktur Pajak (bawaan tanggal faktur; tidak sebelum tanggal faktur dan tidak sesudah hari ini menurut zona waktu perusahaan; bergantung U-FP-3).
3. THE nomor seri SHALL diambil dari `TaxInvoiceSerialAllocator` (rentang di Finances Settings), bukan diketik pengguna (bergantung U-FP-2). Rentang belum diatur atau habis SHALL ditolak dengan pesan yang sudah ada (`range_not_configured`, `range_exhausted`).
4. THE `tax_invoice_dpp_amount` dan `tax_invoice_ppn_amount` SHALL dihitung oleh `TaxInvoiceAmounts::fromBreakdown()` dengan jatuhan jumlah item, tanpa perubahan aturan (Fase 3 Requirement 9, Q-P3-9); pengguna tidak dapat mengetik nilainya. `tax_invoice_ppnbm_amount` tetap 0.
5. IF hasil PPN 0 dan kode transaksi bukan `07` atau `08`, THEN THE aksi SHALL ditolak dengan pesan bahwa faktur tidak memuat PPN (bergantung U-FP-6).
6. THE kode status pada nomor SHALL `0` (normal), kecuali faktur hasil amend dari faktur yang sudah punya Faktur Pajak, yang SHALL memakai `1` (pengganti) (bergantung U-FP-8).
7. THE penerbitan SHALL boleh dilakukan pada masa yang periodenya sudah ditutup (bergantung U-FP-16), karena tidak menulis jurnal (Requirement 7).

### Requirement 2: Keamanan, idempoten, dan kunci

**User Story:** Sebagai pemilik produk, saya ingin penerbitan hanya dilakukan orang yang berhak, tidak pernah memakai satu nomor dua kali, dan tidak membuang nomor bila tombol ditekan dua kali.

#### Acceptance Criteria

1. THE aksi SHALL memerlukan izin tambahan baru `issue_tax_invoice` pada Sales Invoice (lewat `extraPermissions()`), bukan izin `write` atau `submit` (bergantung U-FP-1). Izin "hanya milik sendiri" SHALL berlaku seperti aksi dokumen lain (dokumen buatan orang lain dijawab 403).
2. THE aksi SHALL mengikuti aturan cabang aksi dokumen yang sudah ada: faktur yang cabangnya tidak dapat diakses dari cabang aktif dijawab 404 (`guardFinanceBranch`, P3), dan service menolaknya lagi (`assertCanActOn`). Aturan "dapat menjangkau" (PR 385/386) tidak dipakai karena aksi hanya ada di halaman detail (bergantung U-FP-14).
3. THE service SHALL, dalam satu transaksi: mengunci baris faktur (`lockForUpdate`), memeriksa ulang syarat Requirement 1.1 dan 1.5 sesudah kunci, baru meminta nomor dari alokator (yang mengunci `finance_settings`). Urutan kunci SHALL selalu faktur lalu `finance_settings`.
4. IF faktur sudah punya nomor saat diperiksa di dalam kunci, THEN THE service SHALL tidak meminta nomor baru, tidak mengubah apa pun, dan menjawab dengan pesan "Faktur Pajak sudah diterbitkan" (permintaan kedua dari klik ganda tidak menghabiskan nomor).
5. IF penulisan faktur gagal sesudah nomor diambil, THEN THE seluruh transaksi SHALL dibatalkan sehingga `tax_invoice_serial_last_used` kembali (alokator berjalan di dalam transaksi yang sama), dan tidak ada nomor yang hilang.
6. THE penerbitan SHALL hanya menulis kolom Faktur Pajak (dan `updated_at`); `submitted_at`, `status`, `code`, dan kolom lain SHALL tidak berubah (Kondisi nyata 7).
7. THE request SHALL hanya menerima kode transaksi dan tanggal (dan nomor bila U-FP-2 memilih diketik); isian lain diabaikan. Request SHALL tidak memakai `BaseFormRequest` supaya `branch_id` dari sesi tidak disisipkan.
8. THE rute SHALL `POST`, bukan `PUT`, karena rute `PUT /salesInvoices/{salesInvoice}/{level?}` milik `update` akan menangkap `PUT` berakhiran lain.

### Requirement 3: Jejak audit

#### Acceptance Criteria

1. WHEN Faktur Pajak diterbitkan atau dicatat, THE sistem SHALL mengirim `AuditableModelSaved` dengan aksi `tax_invoice_issued` (Sales) atau `tax_invoice_recorded` (Purchase), berisi nilai kolom Faktur Pajak sebelum dan sesudah.
2. WHEN data Faktur Pajak Masukan diubah atau dikosongkan (Requirement 5.5, 5.6), THE sistem SHALL mencatat audit dengan nilai sebelum dan sesudah.

### Requirement 4: Pembatalan, amend, dan retur sesudah Faktur Pajak terbit

#### Acceptance Criteria

1. WHEN Sales Invoice yang sudah punya Faktur Pajak dibatalkan, THE pembatalan SHALL tetap diizinkan, data Faktur Pajak SHALL tetap tersimpan, dan nomornya SHALL tidak pernah dipakai lagi (bergantung U-FP-7). Dialog batal SHALL menampilkan peringatan bahwa Faktur Pajak juga perlu dibatalkan di aplikasi DJP.
2. THE `SalesInvoice::amendExcludedColumns()` dan `PurchaseInvoice::amendExcludedColumns()` SHALL mengecualikan keenam kolom Faktur Pajak, supaya amend tidak menabrak indeks unik dan revisi mulai tanpa Faktur Pajak. (Ini akibat langsung dari fitur, bukan pilihan.)
3. WHEN Faktur Pajak diterbitkan pada Sales Invoice hasil amend yang faktur asalnya (`amended_from_id`) punya nomor Faktur Pajak, THE nomor baru SHALL berkode status `1` dan dialog SHALL menampilkan nomor yang diganti (bergantung U-FP-8).
4. THE aksi SHALL tidak ditawarkan pada Sales Invoice retur (`is_return`); retur tetap tampil dengan sebab "retur" di Rekap Pajak (bergantung U-FP-5).
5. WHEN Sales Invoice yang sudah punya Faktur Pajak diretur (sebagian atau seluruhnya) lewat faktur retur, THE data Faktur Pajak faktur asal SHALL tidak berubah; pengurangan PPN tampil di Rekap Pajak sebagai sebab "retur" dari faktur retur (U-5-44); Nota Retur di luar cakupan (U-FP-5).
6. THE faktur berstatus `returned` (sudah diretur) yang belum punya Faktur Pajak SHALL tetap boleh diterbitkan, dengan nilai DPP/PPN dari faktur asal utuh (sama dengan aturan Fase 3; returnya tercatat terpisah) (bergantung U-FP-4, U-FP-5).
7. THE data Faktur Pajak yang sudah terbit SHALL tidak dapat diubah atau dihapus lewat antarmuka; koreksi lewat batal lalu amend dan terbit pengganti (bergantung U-FP-9).

### Requirement 5: Mencatat Faktur Pajak Masukan pada Purchase Invoice

**User Story:** Sebagai staf pajak, saya ingin mencatat nomor Faktur Pajak dari pemasok pada Purchase Invoice, supaya PPN masukan punya bukti dan kelak bisa direkonsiliasi (Task 15).

#### Acceptance Criteria

1. THE sistem SHALL menyediakan aksi "Catat Faktur Pajak Masukan" pada Purchase Invoice berstatus pasca-persetujuan, bukan retur, dan belum dibatalkan.
2. THE pengguna SHALL mengisi kode transaksi, nomor Faktur Pajak (diketik dari dokumen pemasok), dan tanggal Faktur Pajak (tidak sesudah hari ini). DPP/PPN SHALL dihitung dari faktur pembelian (Fase 3 Requirement 9), tidak diketik (bergantung U-FP-13).
3. THE nomor SHALL diperiksa formatnya (hanya angka, titik, dan tanda hubung; panjang terbatas) dan keunikannya; nomor yang sudah dipakai faktur pembelian lain SHALL ditolak dengan pesan 422 yang jelas, bukan galat database. Pesan SHALL tidak menyebut kode faktur lain bila pengguna tidak boleh membacanya.
4. THE aksi SHALL memerlukan izin tambahan baru `record_tax_invoice` pada Purchase Invoice, dengan aturan cabang, kunci baris, dan penulisan kolom yang sama dengan Requirement 2 (tanpa alokator).
5. WHERE data sudah tercatat, THE pemegang izin SHALL dapat mengubahnya (mis. salah ketik), dengan audit (bergantung U-FP-9).
6. WHEN Purchase Invoice yang punya data Faktur Pajak Masukan dibatalkan, THE data itu SHALL dikosongkan supaya nomor pemasok yang sama dapat dicatat pada faktur pengganti; nilai lamanya SHALL tetap ada di audit (bergantung U-FP-13).

### Requirement 6: Layar

#### Acceptance Criteria

1. THE halaman detail Sales Invoice SHALL menampilkan aksi "Terbitkan Faktur Pajak" pada menu Aksi bila Requirement 1.1 terpenuhi DAN pengguna punya izin; menu Aksi SHALL muncul juga untuk faktur `paid`/`overdue` yang sebelumnya tidak punya aksi lain.
2. THE aksi SHALL membuka dialog berisi: kode transaksi (pilihan dengan teks `finances/taxInvoice.transaction_code.options`), tanggal, perkiraan DPP dan PPN yang akan tercatat (mata uang faktur, dan perkiraan rupiah memakai kurs faktur bila valas; U-FP-10), dan nomor yang diganti bila pengganti. Galat 422 SHALL tampil pada isian yang bersangkutan.
3. THE halaman detail Sales Invoice dan Purchase Invoice SHALL menampilkan panel "Faktur Pajak" baca-saja (kode transaksi, nomor, tanggal, DPP, PPN) bila data ada.
4. THE daftar Sales Invoice dan Purchase Invoice SHALL dapat menampilkan dan menyaring status Faktur Pajak (sudah/belum), memakai kolom `tax_invoice_serial_number` yang sudah terdaftar.
5. THE semua teks baru SHALL tersedia dalam bahasa Indonesia dan Inggris.
6. THE Rekap Pajak SHALL tidak diberi aksi penerbitan (laporan tidak menampilkan kode dokumen, U-5-38). Penjelasan sebab "Faktur Pajak belum diterbitkan" SHALL menyebut bahwa Faktur Pajak diterbitkan dari halaman Sales Invoice (bergantung U-FP-14).

### Requirement 7: Hubungan dengan jurnal dan Rekap Pajak

#### Acceptance Criteria

1. THE penerbitan dan pencatatan Faktur Pajak SHALL tidak membuat, mengubah, membalik, atau menghapus jurnal, baris `general_ledgers`, atau `account_balances` (Kondisi nyata 10). Tes SHALL membuktikan jumlah dan isi jurnal faktur sama sebelum dan sesudah aksi.
2. THE perhitungan Rekap Pajak SHALL tidak berubah: faktur yang diterbitkan lewat aksi ini dihitung "terbit" oleh `isIssued()` yang ada; masa pajak tetap menurut tanggal faktur (U-5-40).
3. THE rekonsiliasi Faktur Pajak Masukan pada Rekap Pajak SHALL tetap di luar spek ini (Fase 5 Task 15; bergantung U-FP-15).

### Requirement 8: Tes

#### Acceptance Criteria

1. THE `TaxInvoiceAssignmentTest` dan `TaxSummaryPostingEngineTest` yang ada SHALL tetap hijau (Fase 3 Requirement 9.6).
2. THE tes fitur SHALL mencakup jalur HTTP sungguhan: berhasil; tanpa izin (403); izin hanya milik sendiri; cabang lain (404); status tidak memenuhi (draft, menunggu persetujuan, dibatalkan, retur); sudah terbit (tanpa nomor baru, `last_used` tidak naik); rentang belum diatur dan habis; PPN 0; `submitted_at` dan `status` tidak berubah; jurnal tidak berubah; audit tercatat; amend tidak membawa kolom; pengganti berkode status 1; faktur asal tidak berubah sesudah diretur dan faktur `returned` masih bisa diterbitkan; Rekap Pajak menghitung faktur itu terbit.
3. THE tes Purchase Invoice SHALL mencakup: berhasil; nomor ganda (422 tanpa galat database); format salah; ubah; batal mengosongkan data; izin dan cabang seperti Sales.
4. THE tes antarmuka SHALL memakai `.rtl.test.jsx` (dialog, panel, tampil/tidaknya aksi menurut status dan izin, galat isian).
5. THE tes SHALL dijalankan di SQLite saja; tidak ada perintah ke MySQL dev atau staging.

## Pertanyaan terbuka (menunggu pemilik produk)

Semua butir di bawah **belum diputuskan**. Rekomendasi adalah usulan penyusun spek. Butir bertanda "akuntan" sebaiknya ditanyakan ke akuntan/konsultan pajak lebih dulu.

| ID | Apa yang ditanyakan (bahasa awam) | Mengapa penting | Opsi | Rekomendasi | Dampak bila salah |
|---|---|---|---|---|---|
| U-FP-1 | **Siapa yang boleh menerbitkan Faktur Pajak?** | Faktur Pajak adalah dokumen pajak resmi; nomornya terbatas dan tidak bisa ditarik kembali | (A) izin baru khusus (`issue_tax_invoice` untuk penjualan, `record_tax_invoice` untuk pembelian); (B) siapa pun yang boleh mengubah faktur (`write`); (C) siapa pun yang boleh mengajukan (`submit`) | **A.** Bisa diberikan hanya ke staf pajak. Catatan deploy: izin baru perlu diberikan ke peran yang membutuhkannya | B/C: staf penjualan biasa bisa memakai nomor Faktur Pajak tanpa sengaja |
| U-FP-2 | **Nomor seri dibuat otomatis atau diketik?** (akuntan) | Aplikasi ini dibangun dengan anggapan perusahaan menerima rentang nomor dan sistem memakai nomor berurutan (alokator; spek `dpp-discount-and-tax-compliance` Req 7.3). Bila nomor kini diberikan aplikasi DJP saat Faktur Pajak dibuat di sana, nomor harus diketik dari aplikasi DJP | (A) otomatis dari rentang di Finances Settings (yang sudah ada); (B) diketik dari aplikasi DJP; (C) keduanya, dipilih lewat pengaturan | **A** bila akuntan mengonfirmasi perusahaan masih memakai rentang nomor; bila tidak, **B**. Hindari C (dua jalur untuk diuji dan dijaga). Lihat "Bila U-FP-2 = B" di design | Nomor di aplikasi tidak sama dengan nomor resmi; Rekap Pajak tampak benar padahal data salah |
| U-FP-3 | **Tanggal Faktur Pajak memakai tanggal apa?** (akuntan) | Sama dengan pertanyaan terbuka Fase 6 Task 11.3 dan PRD 18.5 butir 2. Sekarang `assignTaxInvoice` memakai waktu tombol ditekan. Rekap Pajak tidak terpengaruh karena memakai tanggal faktur (U-5-40) | (A) waktu tombol ditekan (perilaku sekarang); (B) tanggal faktur, tidak bisa diubah; (C) dipilih pengguna, bawaan tanggal faktur, tidak sebelum tanggal faktur dan tidak di masa depan | **C.** Bila diputuskan, Fase 6 Task 11.3 dan PRD 18.5 butir 2 ikut ditutup | Tanggal Faktur Pajak tidak sesuai aturan saat terutang; perlu pembetulan di aplikasi DJP |
| U-FP-4 | **Kapan Faktur Pajak boleh diterbitkan?** | Sebelum disetujui, faktur masih bisa ditolak; nomor yang sudah terpakai tidak bisa kembali | (A) hanya sesudah faktur disetujui, apa pun status pembayarannya (belum bayar, sebagian, lunas, jatuh tempo); (B) sesudah diajukan walau belum disetujui; (C) hanya sesudah lunas | **A.** Sama dengan arti "terbit" di Rekap Pajak | B: nomor terbuang bila faktur ditolak. C: Faktur Pajak terlambat untuk penjualan kredit |
| U-FP-5 | **Bagaimana dengan faktur retur?** (akuntan) | Retur penjualan dalam pajak memakai Nota Retur, bukan Faktur Pajak | (A) aksi tidak ditawarkan pada faktur retur; Nota Retur di luar cakupan; (B) catat nomor Nota Retur pada faktur retur | **A.** Nota Retur dibuat spek lain bila dibutuhkan | B tanpa aturan yang jelas bisa menghasilkan data retur yang salah arti |
| U-FP-6 | **Faktur tanpa PPN boleh diberi Faktur Pajak?** | Ada faktur yang hanya berisi PPh atau tanpa pajak | (A) tolak bila PPN 0, kecuali kode 07 (tidak dipungut) dan 08 (dibebaskan); (B) selalu boleh; (C) selalu tolak bila PPN 0 | **A** | B: Faktur Pajak bernilai nol untuk penyerahan biasa. C: kode 07/08 tidak bisa dipakai |
| U-FP-7 | **Bila Sales Invoice dibatalkan sesudah Faktur Pajak terbit?** | Nomor Faktur Pajak tidak boleh dipakai ulang; di aplikasi DJP Faktur Pajak juga perlu dibatalkan | (A) batal tetap boleh, data Faktur Pajak disimpan, muncul peringatan; (B) batal ditolak sampai Faktur Pajak "dibatalkan" lewat aksi tersendiri; (C) batal boleh dan data Faktur Pajak dikosongkan | **A.** Rekap Pajak sudah mengabaikan faktur batal; nomor tetap tercatat sebagai bukti | C: jejak nomor hilang dari aplikasi. B: butuh status dan aksi baru |
| U-FP-8 | **Faktur pengganti (amend) mendapat Faktur Pajak pengganti?** (akuntan) | Faktur yang dibatalkan lalu diperbaiki lewat amend biasanya butuh Faktur Pajak pengganti (kode status 1) | (A) otomatis kode status 1 bila faktur asal punya nomor, nomor lama ditampilkan; (B) pengguna memilih normal atau pengganti; (C) selalu normal | **A** | C: Faktur Pajak pengganti dilaporkan sebagai Faktur Pajak baru |
| U-FP-9 | **Bolehkah data Faktur Pajak diubah sesudah tercatat?** | Salah pilih kode transaksi atau salah ketik nomor | (A) Keluaran: tidak bisa diubah (koreksi lewat batal + amend + pengganti); Masukan: boleh diubah pemegang izin dengan audit; (B) keduanya boleh diubah; (C) keduanya tidak bisa | **A.** Nomor keluaran dari rentang tidak boleh diubah tangan; data masukan hanya salinan dokumen pemasok | B: nomor keluaran bisa diubah tanpa jejak pajak |
| U-FP-10 | **Faktur dalam mata uang asing?** (akuntan) | Faktur Pajak valas wajib menyebut rupiah dengan kurs resmi pajak (kurs Menteri Keuangan), yang bisa berbeda dengan kurs faktur | (A) simpan dalam mata uang faktur seperti sekarang, tampilkan perkiraan rupiah dengan kurs faktur, kurs pajak di luar cakupan; (B) tambah kolom kurs pajak dan nilai rupiah; (C) tolak penerbitan untuk faktur valas | **A** untuk versi ini; B sebagai spek lanjutan bila akuntan meminta | A: rupiah di aplikasi bisa beda dengan Faktur Pajak resmi (hanya tampilan, Rekap Pajak sudah memakai kurs dokumen) |
| U-FP-11 | **Integrasi dengan aplikasi DJP (e-Faktur/Coretax)?** | Banyak pekerjaan; PRD menaruh "e-Faktur API" di luar cakupan | (A) di luar cakupan, fitur ini hanya mencatat; (B) ekspor berkas impor DJP; (C) kirim langsung lewat API | **A** | Tanpa integrasi, data diketik dua kali (di aplikasi DJP dan di sini) |
| U-FP-12 | **Data lama (faktur yang sudah disetujui sebelum fitur ini)?** | Rekap Pajak menampilkannya "belum diterbitkan" | (A) terbitkan satu per satu dari halaman faktur, tanpa aksi massal; (B) aksi massal; (C) skrip isi data | **A.** Produksi belum punya data nyata (keputusan G1b 11 Desember 2026), jadi data lama hanya data uji di staging | B/C: nomor terpakai untuk faktur yang tidak perlu |
| U-FP-13 | **Aturan Faktur Pajak Masukan** | Nomor masukan unik di database; satu Faktur Pajak pemasok kadang mencakup beberapa faktur pembelian; faktur pembelian yang dibatalkan masih memegang nomornya | (a) Saat Purchase Invoice dibatalkan: (A1) kosongkan data Faktur Pajak Masukan (nilai lama di audit), (A2) biarkan; (b) satu Faktur Pajak untuk beberapa faktur: (B1) tidak didukung, ditolak dengan pesan jelas, (B2) didukung (indeks unik diubah, butuh migration); (c) nilai PPN: (C1) dihitung dari faktur pembelian, (C2) diketik dari Faktur Pajak pemasok | **A1, B1, C1.** C2 lebih berguna untuk rekonsiliasi Task 15; bila Task 15 dikerjakan, tinjau ulang | A2: faktur pengganti tidak bisa mencatat nomor yang sama. B2: perubahan skema. C1: selisih dengan Faktur Pajak pemasok tidak terlihat |
| U-FP-14 | **Di mana aksinya, dan aturan cabangnya?** | Rekap Pajak tidak menampilkan kode dokumen (U-5-38). Aturan "dapat menjangkau" hanya untuk membuat dokumen turunan dan form Payment Entry (PR 385/386) | (A) hanya di halaman detail faktur, aturan cabang aksi dokumen yang ada (cabang aktif); Rekap Pajak hanya diberi teks petunjuk; (B) A ditambah tautan dari Rekap Pajak ke daftar Sales Invoice yang tersaring "belum terbit" pada masa itu; (C) aksi di daftar atau Rekap Pajak lintas cabang (butuh aturan jangkauan) | **A.** B boleh ditambahkan bila pemilik produk ingin jalan pintas | C: perlu keputusan izin dan cabang baru |
| U-FP-15 | **Task 15 (rekonsiliasi Faktur Pajak Masukan) masuk spek ini?** | Task 15 butuh data masukan yang tercatat, dan aturan pengkreditan PPN masukan (masa kredit) perlu akuntan | (A) terpisah, dikerjakan sesudah spek ini; (B) digabung ke spek ini | **A.** Spek ini menyediakan datanya (Requirement 5); Task 15 tetap di Fase 5 dengan rujukan ke spek ini | B: review lebih besar dan menunggu jawaban akuntan |
| U-FP-16 | **Boleh menerbitkan bila periode akuntansi sudah ditutup?** | Penutupan periode hanya mengunci jurnal; penerbitan tidak menulis jurnal | (A) boleh; (B) ditolak bila tanggal faktur di periode tertutup | **A** | B: Faktur Pajak terlambat tidak bisa dicatat sesudah tutup buku |
| U-FP-17 | **Kode transaksi bawaan** | Kode menentukan jenis penyerahan (mis. 02/03 untuk pemungut PPN) | (A) bawaan 01, pengguna memilih; (B) bawaan per pelanggan (butuh kolom baru) | **A** | Salah kode bila pengguna lupa mengganti; dikoreksi lewat pengganti (U-FP-9) |

## Catatan deploy

- Izin baru (`issue_tax_invoice`, `record_tax_invoice`) muncul di pengaturan peran lewat `extraPermissions()`. Periksa saat implementasi apakah peran bawaan (seeder) mendapatkannya otomatis; bila tidak, peran yang membutuhkan perlu diberi manual.
- Rentang nomor Faktur Pajak di Finances Settings harus diisi sebelum aksi dipakai (bila U-FP-2 = A).
