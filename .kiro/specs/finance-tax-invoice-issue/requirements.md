# Requirements Document

## Introduction

Spek ini mengerjakan **Finance Fase 5 Task 16**: Faktur Pajak di antarmuka. **Keputusan pemilik produk 11 Desember 2026: "Buat sekarang".** Spek disusun 11 Desember 2026. Pada hari yang sama, pemilik produk menjawab pertanyaan terbuka U-FP-1 sampai U-FP-17 (jawaban langsung di chat; lihat "Keputusan pemilik produk"). **U-FP-18** (tanggal dan nomor Faktur Pajak pengganti) **DITUTUP 14 Desember 2026** oleh pemilik produk berdasarkan rujukan peraturan dan ERP lain (lihat "Keputusan U-FP-18"). U-FP-19 (masa pajak pengganti lintas amend) juga **DITUTUP 14 Desember 2026**: dibiarkan seperti sekarang.

Masalah yang diselesaikan: Rekap Pajak (Fase 5 Requirement 8.2, U-5-44) membandingkan PPN keluaran di jurnal dengan `tax_invoice_ppn_amount` faktur penjualan. Kolom itu hanya terisi lewat `SalesInvoiceService::assignTaxInvoice`, yang tidak punya pemanggil di aplikasi. Akibatnya semua faktur penjualan tampil dengan sebab "Faktur Pajak belum diterbitkan". Hal yang sama berlaku untuk Faktur Pajak Masukan (`PurchaseInvoiceService::recordTaxInvoice`).

**Prinsip yang diputuskan (11 Desember 2026, disetujui pemilik produk):** Faktur Pajak dibuat, diganti, dan dibatalkan di aplikasi DJP (Coretax). ERP **tidak mengendalikan** proses itu (integrasi di luar cakupan, U-FP-11) melainkan **mencatat hasilnya**: nomor dan tanggal diketik dari Coretax, pembatalan dan penggantian ditandai di ERP sesudah dilakukan di Coretax. Mekanisme koreksi mengikuti Coretax (lihat "Rujukan Coretax").

### Kondisi nyata (diverifikasi di kode, 11 Desember 2026)

1. **Penerbitan sudah ada di service, tetapi tanpa pemanggil.** Pencarian `assignTaxInvoice` dan `recordTaxInvoice` di `app/`, `routes/`, dan `resources/` hanya menemukan definisinya sendiri dan satu komentar. Pemanggilnya hanya tes (`tests/Feature/TaxInvoiceAssignmentTest.php`, `tests/Feature/Report/Finance/TaxSummaryPostingEngineTest.php`).
2. **`SalesInvoiceService::assignTaxInvoice($invoice, $transactionCode, $statusCode = '0')`**: memeriksa kode transaksi, mengambil nomor dari `TaxInvoiceSerialAllocator::nextSerial()`, lalu menulis `tax_invoice_transaction_code`, `tax_invoice_serial_number`, `tax_invoice_date = now()`, `tax_invoice_dpp_amount`, dan `tax_invoice_ppn_amount` lewat `$invoice->update([...])`. Nilai DPP/PPN dari `Tax/TaxInvoiceAmounts::fromBreakdown()` (Fase 3 Requirement 9, Q-P3-9). PPnBM tetap 0. Tidak ada pemeriksaan status faktur, cabang, izin, nomor yang sudah ada, atau kunci baris faktur.
3. **`PurchaseInvoiceService::recordTaxInvoice($invoice, $transactionCode, $serialNumber, $taxInvoiceDate)`**: nomor dan tanggal diketik dari dokumen pemasok, DPP/PPN dihitung dari faktur pembelian dengan aturan yang sama. Tidak ada pemeriksaan status, format nomor, atau nomor ganda; nomor ganda akan menabrak indeks unik dan menjadi galat database.
4. **Alokator nomor seri** (`TaxInvoiceSerialAllocator`) mengambil nomor berurutan dari rentang di Finances Settings (tab "Faktur Pajak" sudah disembunyikan dari UI sejak 18 Desember 2026; spek `module-settings-foundation`). Kode transaksi yang diterima `01, 02, 03, 04, 07, 08, 09, 10` (`TRANSACTION_CODES`). **Sesudah keputusan U-FP-2 (11 Desember 2026), alokator tidak dipakai aksi spek ini**; kode, pengaturan rentang, dan tesnya dibiarkan, tidak dihapus.
5. **Kolom** (`2026_08_16_140254_...sales_invoices`, `2026_08_16_140255_...purchase_invoices`): `tax_invoice_transaction_code`, `tax_invoice_serial_number` (nullable, **unik**), `tax_invoice_date` (timestamp), `tax_invoice_dpp_amount`, `tax_invoice_ppn_amount`, `tax_invoice_ppnbm_amount` (double, default 0). Nilai dalam mata uang faktur; Rekap Pajak mengalikannya dengan kurs dokumen. Kolom ini hanya menyimpan **satu** Faktur Pajak; tidak ada tempat untuk riwayat (nomor yang dibatalkan atau diganti).
6. **Kolom itu tidak bisa diisi lewat form.** `SalesInvoiceRequest` dan `PurchaseInvoiceRequest` tidak punya aturan untuk `tax_invoice_*`. Halaman `Show.jsx` kedua faktur tidak menampilkannya.
7. **Menulis faktur lewat model menjalankan hook `saving`.** Hook `saving` di `app/Traits/Submitable.php` dulu mengisi `submitted_at = now()` setiap kali dokumen non-draft disimpan; sejak 30 Desember 2026 hanya diisi sekali (saat masih kosong).
8. **Amend menyalin kolom Faktur Pajak.** `amendExcludedColumns()` kedua faktur tidak mengecualikan `tax_invoice_*`, sehingga amend faktur yang sudah bernomor akan gagal karena indeks unik.
9. **Rekap Pajak** (`TaxSummaryBuilder`): Faktur Pajak dianggap terbit bila `tax_invoice_serial_number` terisi, status pasca-persetujuan (`unpaid`, `partially_paid`, `paid`, `overdue`, `returned`), dan tidak `canceled` (`isIssued()`). Masa pajak memakai tanggal faktur (`date`), bukan `tax_invoice_date` (U-5-40). Laporan tidak menampilkan kode dokumen (U-5-38).
10. **Jurnal tidak membaca kolom Faktur Pajak.** Pencarian `tax_invoice_` di seluruh repo hanya menemukan model, kedua service, alokator, `TaxInvoiceAmounts`, `TaxSummaryBuilder`, kode pengaturan, migration kolom dan view laporan faktur, seeder, dan tes. Tidak ada berkas posting, buku besar, atau penutupan periode yang membacanya.
11. **Izin dan cabang untuk aksi pada dokumen yang sudah ada.** Aksi dipetakan ke izin di `Controller::__construct`; aksi lain lewat `enforcePermission()` (contoh `JournalController` untuk `reverse`). Izin tambahan per model lewat `extraPermissions()`. Cabang diperiksa `Controller::guardFinanceBranch()` (404, P3) bila nama parameter rute persis `{salesInvoice}`/`{purchaseInvoice}`, dan di service lewat `FinanceBranchAccess::assertCanActOn`. Decision log (11 Desember 2026, butir D dan G "Cabang dokumen turunan"): aturan "dapat menjangkau" hanya untuk membuat dokumen turunan dan form Payment Entry; aksi pada dokumen yang sudah ada tetap menuntut cabang aktif.

### Rujukan Coretax (sumber sekunder; teks PER-11/PJ/2025 belum diverifikasi)

Temuan dari sumber berikut (disebut namanya saja): halaman Coretaxpedia pajak.go.id "status waiting for amendment cancellation"; pajakku.com "E-Faktur Ganti, Cara Buat Faktur Pengganti via Coretax"; online-pajak.com "syarat pembatalan faktur pajak"; klikpajak.id "cara membuat faktur pajak pengganti dan ketentuannya"; ortax.org "penggantian dan pembatalan faktur pajak tak bisa lagi lewat aplikasi desktop".

- Kesalahan pengisian atau penulisan (selain identitas pembeli) dikoreksi dengan **Ganti/Amend** (Faktur Pajak Pengganti), hanya lewat Coretax, bukan e-Faktur Desktop.
- **Pembatalan** dipakai bila transaksi batal atau Faktur Pajak seharusnya tidak terbit.
- Kesalahan **identitas pembeli**: Faktur Pajak lama **dibatalkan** dulu, lalu diterbitkan Faktur Pajak baru (normal).
- Pembatalan dan penggantian memerlukan konfirmasi pembeli di Coretax.
- Masa pajak Faktur Pajak pengganti mengacu pada masa pajak Faktur Pajak normal yang diganti; soal tanggal dan nomor pengganti lihat "Keputusan U-FP-18" (ditutup 14 Desember 2026).
- Bila masa itu sudah dilaporkan dalam SPT Masa PPN, perlu pembetulan SPT.

### Keputusan lama yang dipakai (tidak diulang)

- Fase 3 Requirement 9 dan Q-P3-9: sumber DPP/PPN Faktur Pajak. Tidak diubah.
- Spek `dpp-discount-and-tax-compliance` Task 13.1 (16 Agustus 2026): data Faktur Pajak disimpan pada Sales/Purchase Invoice, bukan modul terpisah; daftar kode transaksi. Requirement 7.3 spek itu (nomor dari rentang yang diatur) **digantikan** untuk aksi ini oleh U-FP-2 (11 Desember 2026): nomor diketik dari Coretax.
- Fase 5 U-5-38, U-5-40, U-5-44 (Faktur Pajak Masukan ditunda ke Task 15).
- PRD: "e-Faktur API" di luar cakupan; D-11.

### Di luar cakupan

- Kirim atau tarik data ke Coretax/e-Faktur, cetak Faktur Pajak resmi, ekspor berkas impor (U-FP-11).
- Konfirmasi pembeli, pelaporan SPT, dan pembetulan SPT (dilakukan di Coretax).
- Nota Retur (U-FP-5). PPnBM. Kurs pajak resmi untuk valas (U-FP-10).
- Rekonsiliasi Faktur Pajak Masukan pada Rekap Pajak (Fase 5 Task 15, U-FP-15).
- Pembatalan atau penggantian Faktur Pajak Masukan sebagai catatan riwayat (data masukan cukup diubah dengan audit, U-FP-9, dan dikosongkan saat faktur pembelian dibatalkan, U-FP-13).
- Mengubah jurnal, buku besar, proyeksi saldo, atau penutupan periode.
- Menghapus `TaxInvoiceSerialAllocator` atau pengaturan rentang nomor (kode, kolom, dan data dibiarkan; sejak 18 Desember 2026 setelan rentang nomor DISEMBUNYIKAN dari UI Finance Settings, keputusan pemilik produk).

## Glossary

- **Faktur Pajak Keluaran**: Faktur Pajak atas penjualan, dibuat di Coretax, dicatat pada Sales Invoice.
- **Faktur Pajak Masukan**: Faktur Pajak dari pemasok, dicatat pada Purchase Invoice.
- **Faktur Pajak aktif**: Faktur Pajak keluaran yang tercatat pada kolom `tax_invoice_*` faktur dan belum ditandai dibatalkan atau diganti. Inilah yang dibaca Rekap Pajak.
- **Riwayat Faktur Pajak**: semua nomor Faktur Pajak keluaran yang pernah dicatat, termasuk yang dibatalkan atau diganti (tabel baru, design).
- **Pengganti**: Faktur Pajak hasil "Ganti/Amend" di Coretax, tertaut ke Faktur Pajak yang diganti.
- **Status pasca-persetujuan**: `unpaid`, `partially_paid`, `paid`, `overdue`, `returned`.

## Requirements

### Requirement 1: Mencatat Faktur Pajak Keluaran (normal) pada Sales Invoice

**User Story:** Sebagai staf pajak, sesudah membuat Faktur Pajak di Coretax, saya ingin mencatat nomor dan tanggalnya pada Sales Invoice, supaya Rekap Pajak bisa mencocokkannya.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan aksi "Catat Faktur Pajak" pada Sales Invoice berstatus pasca-persetujuan (apa pun status bayarnya), bukan retur, belum dibatalkan, dan tanpa Faktur Pajak aktif (U-FP-4, U-FP-5).
2. THE pengguna SHALL mengisi kode transaksi (daftar `TRANSACTION_CODES`, bawaan `01`; U-FP-17), **nomor Faktur Pajak yang diketik dari Coretax** (U-FP-2), dan tanggal Faktur Pajak (bawaan tanggal faktur; tidak sebelum tanggal faktur dan tidak sesudah hari ini menurut zona waktu perusahaan; U-FP-3). **Batas "tidak sebelum tanggal faktur" hanya untuk Faktur Pajak normal; Faktur Pajak pengganti memakai batas sendiri (Requirement 4.12; U-FP-18, 14 Desember 2026).**
3. THE nomor SHALL diperiksa formatnya (hanya angka, titik, dan tanda hubung; panjang maksimum 32; format resmi Coretax tidak dikodekan), lalu dinormalkan menjadi **angka saja** (semua titik, tanda hubung, dan spasi dibuang) sebelum cek duplikat dan sebelum disimpan, sehingga penulisan berbeda dari nomor yang sama dikenali sebagai satu nomor; nomor tanpa satu pun angka ditolak. Pembanding duplikat juga menyamakan nomor lama yang tersimpan dengan pemisah (data lama). Diputuskan 18 Desember 2026 (pemilik produk menyetujui, jawaban langsung di chat; alasan: mencegah nomor yang sama lolos hanya karena penulisan pemisahnya berbeda; ubah dari "disimpan sebagaimana diketik").
4. THE nomor SHALL unik terhadap semua nomor keluaran yang pernah dicatat (riwayat, termasuk yang dibatalkan atau diganti, dan baris faktur soft-delete). Nomor yang sudah ada SHALL ditolak dengan 422 yang jelas, tanpa menyebut kode faktur lain. Nomor yang pernah dicatat SHALL tidak dapat dipakai lagi.
5. THE `TaxInvoiceSerialAllocator` SHALL tidak dipakai aksi ini (U-FP-2); alokator dan pengaturan rentang dibiarkan.
6. THE DPP dan PPN SHALL dihitung oleh `TaxInvoiceAmounts::fromBreakdown()` dengan jatuhan jumlah item (Fase 3 Requirement 9), tidak diketik. PPnBM tetap 0.
7. IF PPN 0 dan kode transaksi bukan `07` atau `08`, THEN THE aksi SHALL ditolak (U-FP-6).
8. THE aksi SHALL boleh pada masa yang periodenya sudah ditutup (U-FP-16), karena tidak menulis jurnal.

### Requirement 2: Keamanan, idempoten, dan kunci

#### Acceptance Criteria

1. THE semua aksi Faktur Pajak keluaran (catat, tandai dibatalkan, catat pengganti) SHALL memerlukan izin tambahan baru `issue_tax_invoice` pada Sales Invoice (`extraPermissions()`); aksi masukan memerlukan `record_tax_invoice` pada Purchase Invoice (U-FP-1). Izin "hanya milik sendiri" berlaku seperti aksi dokumen lain (403), dan untuk pengganti lintas amend juga berlaku pada faktur sasaran: bila dibuat orang lain, pengganti ditolak 422 pada kunci `tax_invoice` (keputusan 13 Desember 2026, bagian "Perbaikan hasil review akhir").
2. THE aksi SHALL memakai aturan **cabang aktif** untuk aksi pada dokumen yang sudah ada, bukan aturan "dapat menjangkau" (U-FP-14): faktur yang cabangnya tidak dapat diakses dari cabang aktif dijawab 404 (`guardFinanceBranch`), dan service menolaknya lagi (`assertCanActOn`).
3. THE service SHALL, dalam satu transaksi, mengunci baris faktur (`lockForUpdate`) dan memeriksa ulang semua syarat pada baris terkunci sebelum menulis.
4. IF faktur sudah punya Faktur Pajak aktif saat diperiksa di dalam kunci, THEN aksi "Catat Faktur Pajak" SHALL tidak mengubah apa pun dan menjawab "Faktur Pajak sudah tercatat" (klik ganda aman).
5. IF dua pengguna mencatat nomor yang sama bersamaan, THEN THE indeks unik SHALL mencegah duplikat dan pelanggarannya SHALL diubah menjadi pesan 422 yang sama dengan Requirement 1.4.
6. THE aksi SHALL hanya menulis kolom Faktur Pajak (dan `updated_at`) pada faktur, serta baris riwayat; `submitted_at`, `status`, `code`, dan kolom lain SHALL tidak berubah.
7. THE request SHALL hanya menerima isian aksinya; request SHALL tidak memakai `BaseFormRequest` (agar `branch_id` sesi tidak disisipkan).
8. THE rute SHALL `POST`, karena `PUT /salesInvoices/{salesInvoice}/{level?}` milik `update` akan menangkap `PUT` lain.

### Requirement 3: Jejak audit

#### Acceptance Criteria

1. THE setiap aksi SHALL mengirim `AuditableModelSaved` pada faktur dengan aksi `tax_invoice_recorded`, `tax_invoice_canceled`, `tax_invoice_replaced` (keluaran), `tax_invoice_input_recorded`, atau `tax_invoice_input_cleared` (masukan), berisi nilai sebelum dan sesudah.
2. THE riwayat Faktur Pajak keluaran SHALL menyimpan siapa dan kapan mencatat, menandai batal, atau mencatat pengganti, beserta alasannya.

### Requirement 4: Pembatalan dan penggantian Faktur Pajak keluaran (mengikuti Coretax)

**User Story:** Sebagai staf pajak, sesudah membatalkan atau mengganti Faktur Pajak di Coretax, saya ingin mencatat hasilnya di ERP, supaya data ERP sama dengan Coretax dan nomor lama tetap tercatat. (U-FP-7, U-FP-8, diputuskan 11 Desember 2026: mengikuti mekanisme Coretax; disetujui pemilik produk.)

#### Acceptance Criteria

1. THE sistem SHALL menyediakan aksi **"Tandai Faktur Pajak dibatalkan"** pada Sales Invoice yang punya Faktur Pajak aktif, termasuk Sales Invoice yang sudah dibatalkan.
   - Alasan SHALL wajib diisi.
   - Dialog SHALL menyatakan bahwa pembatalan dilakukan dan dikonfirmasi (termasuk konfirmasi pembeli) di Coretax, dan ERP hanya mencatat hasilnya.
   - IF tanggal faktur berada pada bulan sebelum bulan berjalan (zona waktu perusahaan), THEN THE dialog SHALL memperingatkan bahwa bila masa itu sudah dilaporkan di SPT Masa PPN, perlu pembetulan SPT. ERP tidak tahu apakah SPT sudah dilaporkan; peringatan ini informatif.
2. WHEN ditandai dibatalkan, THE baris riwayat SHALL berstatus `canceled` (nomor, alasan, waktu, dan pengguna tetap tersimpan), dan kolom `tax_invoice_*` faktur SHALL dikosongkan (nomor, kode, tanggal null; nilai 0) sehingga Rekap Pajak menghitung faktur itu "belum diterbitkan". Nomor yang dibatalkan SHALL tidak dapat dicatat lagi (Requirement 1.4).
3. WHEN Faktur Pajak dibatalkan karena salah identitas pembeli, THE pengguna SHALL dapat mencatat Faktur Pajak baru (normal) pada faktur yang sama lewat Requirement 1 sesudah pembatalan ditandai.
4. THE sistem SHALL menyediakan aksi **"Catat Faktur Pajak pengganti"**:
   - pada Sales Invoice yang punya Faktur Pajak aktif (penggantian pada faktur yang sama), ATAU
   - pada Sales Invoice hasil amend yang belum punya Faktur Pajak aktif, bila faktur pada rantai amend asalnya (`amended_from_id`) masih punya Faktur Pajak aktif.
   Pada izin "hanya milik sendiri", pengganti lintas amend SHALL ditolak (422, kunci `tax_invoice`) bila faktur sasaran dibuat pengguna lain, dan aksinya tidak ditawarkan di layar (keputusan 13 Desember 2026).
   Isian: nomor dan tanggal dari Coretax dan kode transaksi; alasan opsional. Nomor mengikuti Requirement 1.3 sampai 1.4 (format dan unik penuh) ditambah peringatan Requirement 4.13; tanggal mengikuti Requirement 4.12 (bukan batas tanggal faktur pada Requirement 1.2).
5. WHEN pengganti dicatat, THE baris riwayat yang diganti SHALL berstatus `replaced` dan tertaut ke baris baru; baris baru SHALL berjenis `replacement` (setara kode status pengganti) dan tertaut ke yang diganti. Kolom `tax_invoice_*` faktur tempat pengganti dicatat SHALL berisi pengganti (DPP/PPN dihitung ulang dari faktur itu). Bila yang diganti ada pada faktur asal (amend), kolom `tax_invoice_*` faktur asal SHALL dikosongkan.
6. THE pengganti SHALL tidak dibuat otomatis saat amend; hanya lewat aksi Requirement 4.4.
7. THE data Faktur Pajak keluaran aktif SHALL tidak dapat diubah langsung; koreksi hanya lewat "Tandai dibatalkan" atau "Catat pengganti" (U-FP-9).
8. WHEN Sales Invoice yang punya Faktur Pajak aktif dibatalkan, THE pembatalan SHALL tetap diizinkan, data Faktur Pajak SHALL tetap tersimpan, dan dialog batal SHALL mengingatkan untuk membatalkan atau mengganti Faktur Pajak di Coretax lalu mencatat hasilnya (aksi 4.1 atau 4.4). Rekap Pajak sudah mengabaikan faktur yang dibatalkan.
9. THE `amendExcludedColumns()` kedua model SHALL mengecualikan keenam kolom Faktur Pajak (akibat langsung, bukan pilihan).
10. THE aksi SHALL tidak ditawarkan pada faktur retur (U-FP-5). WHEN faktur yang sudah ber-Faktur Pajak diretur, THE data Faktur Pajak faktur asal SHALL tidak berubah; pengurangan PPN tampil sebagai sebab "retur" di Rekap Pajak.
11. THE faktur berstatus `returned` tanpa Faktur Pajak SHALL tetap boleh dicatat, dengan DPP/PPN dari faktur asal utuh (U-FP-4).
12. THE tanggal Faktur Pajak pengganti SHALL adalah tanggal pembuatan pengganti di Coretax (PER-11/PJ/2025 Pasal 48 ayat 5, menurut sumber sekunder): bawaan hari ini (zona waktu perusahaan), tidak sebelum tanggal Faktur Pajak yang diganti, dan tidak sesudah hari ini. Pelanggaran ditolak 422 pada `tax_invoice_date` (request dan service). Batas "tidak sebelum tanggal faktur" Requirement 1.2 tidak berlaku untuk pengganti (U-FP-18, diputuskan 14 Desember 2026).
13. WHEN nomor pengganti dan nomor yang diganti sama-sama 17 digit setelah tanda baca dibuang, THE dialog pengganti SHALL memperingatkan (tidak menolak; server tetap menerima) bila 13 digit terakhir berbeda ATAU kode status (digit 3 sampai 4) tidak lebih besar dari kode status yang diganti. Kode transaksi (digit 1 sampai 2) tidak diperiksa. Perhitungan di sisi klien lewat fungsi murni `replacementSerialWarnings`; tanpa peringatan bila salah satu nomor bukan 17 digit (U-FP-18).
14. THE batas waktu penggantian SHALL tidak divalidasi (ERP tidak tahu status SPT); dialog pengganti hanya memuat keterangan informatif: catat pengganti sesudah status Coretax menjadi Amended (pembeli sudah menyetujui) (U-FP-18).

### Requirement 5: Mencatat Faktur Pajak Masukan pada Purchase Invoice

#### Acceptance Criteria

1. THE sistem SHALL menyediakan aksi "Catat Faktur Pajak Masukan" pada Purchase Invoice berstatus pasca-persetujuan, bukan retur, dan belum dibatalkan.
2. THE pengguna SHALL mengisi kode transaksi, nomor dari dokumen pemasok, dan tanggal (tidak sesudah hari ini). DPP/PPN dihitung dari faktur pembelian (U-FP-13).
3. THE nomor SHALL diperiksa format dan keunikannya terhadap faktur pembelian lain (termasuk soft-delete) dengan pesan 422 tanpa kode faktur lain; satu Faktur Pajak untuk beberapa faktur pembelian tidak didukung (U-FP-13).
4. THE aksi SHALL memakai izin `record_tax_invoice`, aturan cabang aktif, kunci baris, dan penulisan kolom yang sama dengan Requirement 2.
5. WHERE data sudah tercatat, THE pemegang izin SHALL dapat mengubahnya dengan audit (U-FP-9).
6. WHEN Purchase Invoice dibatalkan, THE data Faktur Pajak Masukan SHALL dikosongkan dengan audit nilai lama (U-FP-13).

### Requirement 6: Layar

#### Acceptance Criteria

1. THE halaman detail Sales Invoice SHALL menampilkan aksi "Catat Faktur Pajak", "Tandai Faktur Pajak dibatalkan", dan "Catat Faktur Pajak pengganti" pada menu Aksi sesuai syarat dan izin; menu Aksi SHALL muncul juga untuk faktur `paid`/`overdue`/`canceled` bila ada aksi Faktur Pajak yang berlaku.
2. THE dialog SHALL berisi isian aksinya, perkiraan DPP dan PPN (mata uang faktur, dan perkiraan rupiah dengan kurs faktur bila valas; U-FP-10), nomor yang diganti (pengganti), dan teks keterangan Coretax/SPT (Requirement 4.1). Galat 422 tampil pada isiannya.
3. THE halaman detail Sales Invoice SHALL menampilkan panel "Faktur Pajak" baca-saja: Faktur Pajak aktif dan riwayatnya (nomor, jenis normal/pengganti, status aktif/dibatalkan/diganti, tanggal, alasan). Purchase Invoice menampilkan data masukan.
4. THE daftar Sales Invoice dan Purchase Invoice SHALL dapat menampilkan dan menyaring status Faktur Pajak (sudah/belum).
5. THE teks baru SHALL tersedia dalam bahasa Indonesia dan Inggris.
6. THE Rekap Pajak SHALL tidak diberi aksi (U-5-38, U-FP-14); hanya teks petunjuk baru bahwa Faktur Pajak dicatat dari halaman Sales Invoice. Label sebab `not_issued` tidak diubah.

### Requirement 7: Hubungan dengan jurnal dan Rekap Pajak

#### Acceptance Criteria

1. THE semua aksi Faktur Pajak SHALL tidak membuat, mengubah, membalik, atau menghapus jurnal, baris `general_ledgers`, atau `account_balances`. Tes SHALL membuktikannya.
2. THE perhitungan Rekap Pajak SHALL tidak berubah: Rekap membaca kolom `tax_invoice_*` faktur (Faktur Pajak aktif); masa pajak tetap menurut tanggal faktur (U-5-40), sehingga Faktur Pajak pengganti pada faktur yang sama tetap jatuh pada masa faktur itu, sama dengan masa Faktur Pajak normal yang diganti (aturan DJP, U-FP-18). Tanggal pengganti (`tax_invoice_date`) tidak dipakai Rekap, jadi tanggal pembuatan di bulan lain tidak menggeser masa. Pengecualian yang diketahui: pengganti lintas amend (faktur hasil amend bertanggal di bulan lain) tercatat pada masa tanggal faktur hasil amend; lihat "Keputusan U-FP-19" (dibiarkan, 14 Desember 2026).
3. THE rekonsiliasi Faktur Pajak Masukan SHALL tetap di Fase 5 Task 15 (U-FP-15); dikerjakan 11 Desember 2026 (U-5-57).

### Requirement 8: Tes

#### Acceptance Criteria

1. THE `TaxInvoiceAssignmentTest` dan `TaxSummaryPostingEngineTest` SHALL tetap hijau.
2. THE tes fitur keluaran SHALL lewat HTTP sungguhan dan mencakup: catat berhasil; 403 tanpa izin; hanya-milik-sendiri; 404 cabang lain; status tidak memenuhi (draft, menunggu persetujuan, ditolak, dibatalkan, retur); sudah tercatat; format salah; nomor ganda (termasuk nomor yang dibatalkan atau diganti dan faktur soft-delete); alokator tidak dipanggil (`tax_invoice_serial_last_used` tetap); PPN 0; batas tanggal; `submitted_at`/`status`/`code` tidak berubah; jurnal tidak berubah; audit dan riwayat; tandai dibatalkan (alasan wajib, kolom dikosongkan, nomor tidak bisa dipakai lagi, boleh pada faktur dibatalkan, catat normal baru sesudahnya); pengganti pada faktur yang sama dan pada hasil amend (tautan dua arah, kolom faktur asal dikosongkan); amend tidak membawa kolom; faktur asal tidak berubah sesudah diretur; Rekap Pajak menghitung Faktur Pajak aktif dan "belum diterbitkan" sesudah ditandai batal.
3. THE tes masukan SHALL mencakup: berhasil; ubah; nomor ganda; format salah; izin dan cabang; batal mengosongkan data.
4. THE tes antarmuka SHALL memakai `.rtl.test.jsx`.
5. THE tes SHALL dijalankan di SQLite saja.

## Keputusan pemilik produk (11 Desember 2026, jawaban langsung di chat; disetujui pemilik produk)

| ID | Pertanyaan | Keputusan |
|---|---|---|
| U-FP-1 | Siapa yang boleh | Izin baru `issue_tax_invoice` (Sales Invoice, semua aksi keluaran) dan `record_tax_invoice` (Purchase Invoice). Sesuai rekomendasi |
| U-FP-2 | Nomor otomatis atau diketik | **Diketik dari aplikasi DJP/Coretax.** `TaxInvoiceSerialAllocator` tidak dipakai aksi ini; alokator dan pengaturan rentang dibiarkan, tidak dihapus. Validasi format dan keunikan tetap. Menggantikan rekomendasi awal (otomatis bila rentang masih dipakai) |
| U-FP-3 | Tanggal Faktur Pajak | Dipilih pengguna, bawaan tanggal faktur, tidak sebelum tanggal faktur dan tidak di masa depan. Sesuai rekomendasi. Menutup Fase 6 Task 11.3 dan PRD 18.5 butir 2 (tanggal pengganti: U-FP-18) |
| U-FP-4 | Kapan boleh dicatat | Sesudah faktur disetujui, apa pun status bayarnya. Sesuai rekomendasi |
| U-FP-5 | Faktur retur | Aksi tidak ditawarkan; Nota Retur di luar cakupan. Sesuai rekomendasi |
| U-FP-6 | Faktur tanpa PPN | Ditolak, kecuali kode 07 dan 08. Sesuai rekomendasi |
| U-FP-7 | Faktur dibatalkan sesudah Faktur Pajak tercatat | **Mengikuti mekanisme Coretax:** pembatalan Sales Invoice boleh dengan peringatan dan nomor tetap tersimpan; pembatalan Faktur Pajak dilakukan di Coretax lalu dicatat lewat aksi "Tandai Faktur Pajak dibatalkan" (alasan wajib, audit, nomor tidak dipakai ulang, peringatan pembetulan SPT). Menggantikan rekomendasi awal |
| U-FP-8 | Faktur Pajak pengganti | **Mengikuti mekanisme Coretax:** pengganti dibuat di Coretax lalu dicatat lewat aksi "Catat Faktur Pajak pengganti" (nomor dan tanggal dari Coretax, tertaut ke yang diganti, jenis pengganti), **bukan** dibuat otomatis saat amend. Menggantikan rekomendasi awal |
| U-FP-9 | Ubah data sesudah tercatat | Keluaran tidak bisa diubah langsung (koreksi lewat batal atau pengganti); masukan bisa dengan audit. Sesuai rekomendasi |
| U-FP-10 | Faktur valas | Nilai dalam mata uang faktur; perkiraan rupiah dengan kurs faktur; kurs pajak resmi di luar cakupan. Sesuai rekomendasi |
| U-FP-11 | Integrasi Coretax/e-Faktur | Di luar cakupan; ERP hanya mencatat. Sesuai rekomendasi |
| U-FP-12 | Data lama | Dicatat satu per satu, tanpa aksi massal. Sesuai rekomendasi |
| U-FP-13 | Faktur Pajak Masukan | Dikosongkan saat faktur pembelian dibatalkan; satu Faktur Pajak untuk beberapa faktur tidak didukung; PPN dihitung dari faktur. Sesuai rekomendasi |
| U-FP-14 | Tempat aksi dan cabang | Hanya halaman detail faktur; **aturan cabang aktif** (bukan "dapat menjangkau"); Rekap Pajak hanya teks petunjuk |
| U-FP-15 | Task 15 | Tetap terpisah, sesudah spek ini. Sesuai rekomendasi. **Status 11 Desember 2026:** dikerjakan sesudah spek ini selesai (Fase 5 Task 15, U-5-57) |
| U-FP-16 | Periode tertutup | Tetap boleh. Sesuai rekomendasi |
| U-FP-17 | Kode transaksi bawaan | 01. Sesuai rekomendasi |
| U-FP-18 | Tanggal, masa, dan nomor Faktur Pajak pengganti | **Diputuskan 14 Desember 2026:** lihat "Keputusan U-FP-18" (tanggal = tanggal pembuatan di Coretax, masa mengikuti yang diganti, nomor unik dipertahankan dengan peringatan, batas waktu tidak divalidasi). Menggantikan rekomendasi sementara A |
| U-FP-19 | Masa pajak pengganti pada faktur hasil amend | **Diputuskan 14 Desember 2026:** dibiarkan seperti sekarang, tanpa peringatan; lihat "Keputusan U-FP-19" |

## Keputusan U-FP-18 (14 Desember 2026): tanggal, masa, dan nomor Faktur Pajak pengganti

**Ditutup 14 Desember 2026 oleh pemilik produk** (jawaban langsung di chat: butir menggantung diputuskan merujuk ERP/aturan serupa karena produksi kosong; tambahan "peringatan format nomor pengganti" disetujui). Menggantikan rekomendasi sementara A (tanggal pengganti dengan batas yang sama seperti Faktur Pajak normal).

**Dasar (hasil riset 14 Desember 2026).** Aturan DJP Coretax PER-11/PJ/2025 (Pasal 37, 48 ayat 5, 50, Lampiran D) melalui **sumber sekunder** (DDTC mengutip Kring Pajak, Ortax, Pajakku, aguspajak); **teks peraturan resmi tidak dibaca langsung**. Odoo 17 `l10n_id_efaktur` (kode sumber): pengganti memakai nomor seri faktur yang diganti dengan digit status naik, tanggal dari faktur baru. Odoo 18 `l10n_id_efaktur_coretax` tidak mendukung pengganti. ERPNext, Accurate, Jurnal, Zahir, SAP: tidak ditemukan dokumentasi publik (bukan bukti tidak ada fitur). Tingkat keyakinan: tanggal dan masa tinggi; nomor sedang-tinggi (kode transaksi boleh berubah pada pengganti atau tidak: tidak dapat dipastikan, sehingga tidak diperiksa); batas waktu sedang.

| Butir | Keputusan |
|---|---|
| Tanggal | Tanggal Faktur Pajak pengganti = tanggal pembuatan pengganti di Coretax: bawaan hari ini (zona waktu perusahaan), tidak sebelum tanggal Faktur Pajak yang diganti, tidak sesudah hari ini. Batas tanggal faktur Requirement 1.2 tidak berlaku untuk pengganti (Requirement 4.12) |
| Masa pajak | Mengikuti masa Faktur Pajak normal yang diganti (Requirement 7.2). Pengganti pada faktur yang sama otomatis demikian karena Rekap Pajak memakai tanggal faktur; kasus lintas amend: dibiarkan, lihat "Keputusan U-FP-19" |
| Nomor | Aturan nomor unik penuh (Requirement 1.3 sampai 1.4) dipertahankan (aman karena kode status berbeda). Ditambah **peringatan, bukan penolakan** (Requirement 4.13) bila 13 digit terakhir berbeda atau kode status tidak naik; tidak ada perubahan indeks unik |
| Batas waktu | Tidak divalidasi; hanya keterangan informatif "catat pengganti sesudah status Coretax Amended" (Requirement 4.14) |

Sumber: DDTC (tiga artikel pengganti dan kode/nomor seri PER-11/PJ/2025), Ortax (kode transaksi dan nomor seri; membuat pengganti di Coretax), aguspajak (kode Faktur Pajak Coretax, Desember 2026), Pajakku, kode sumber Odoo 17 dan 18.

## Keputusan U-FP-19 (14 Desember 2026): masa pajak pengganti pada faktur hasil amend

**Ditutup 14 Desember 2026 oleh pemilik produk** (merujuk praktik ERP sesuai arahan): **biarkan seperti sekarang, tanpa peringatan tambahan dan tanpa perubahan kode.** Pengganti lintas amend tercatat pada masa tanggal faktur hasil amend. Alasan: Rekap Pajak memakai tanggal faktur, konsisten dengan jurnal menurut tanggal faktur yang sama (U-5-40); Odoo `l10n_id_efaktur` juga mengambil tanggal dan masa dari `invoice_date` faktur baru; amend menyalin tanggal faktur asal sehingga pergeseran jarang (hanya bila pengguna mengubah tanggal ke bulan lain); mengubah Rekap berisiko besar. Tingkat keyakinan: sedang.

## Pertanyaan terbuka

Tidak ada (U-FP-1 sampai U-FP-19 sudah diputuskan).

## Catatan deploy

- Izin baru (`issue_tax_invoice`, `record_tax_invoice`) perlu diberikan ke peran yang membutuhkan; periksa saat implementasi apakah peran bawaan mendapatkannya otomatis.
- Rentang nomor di Finances Settings tidak lagi diperlukan untuk aksi ini (U-FP-2); sejak 18 Desember 2026 tab "Faktur Pajak" (rentang nomor) dihapus dari UI Finance Settings (pemilik produk menyetujui; kode, kolom, dan data tetap).

## Keputusan teknis implementasi tahap A (11 Desember 2026): butir 1 sampai 4 DIPUTUSKAN 12 Desember 2026; butir 5 menunggu konfirmasi pemilik produk

Spek diam atau ambigu pada butir berikut; implementasi memilih perilaku teraman. **Butir 1 sampai 4 diputuskan pemilik produk 12 Desember 2026 (jawaban langsung di chat, disetujui pemilik produk) dan berlaku sebagai final; alasan: pilihan teraman bila spek diam atau ambigu. Perubahannya kelak mengikuti prosedur perubahan keputusan biasa.** Butir 5 belum termasuk keputusan 12 Desember 2026 dan tetap menunggu konfirmasi.

1. Data lama (nomor di kolom faktur tanpa baris riwayat, mis. dari `assignTaxInvoice`): aksi catat ditolak sebagai "sudah tercatat"; aksi batal dan pengganti ditolak dengan pesan data lama (`no_history`). Tidak ada adopsi otomatis. Nomor lama bertitik, strip, atau spasi dirapikan menjadi angka saja oleh perintah satu kali `php artisan finance:normalize-tax-invoice-serials` (keputusan pemilik produk 18 Desember 2026; bawaan hanya laporan, `--force` menulis, baris yang bentrok dilewati dan dilaporkan).
2. Sasaran pengganti pada rantai amend: hanya faktur yang lebih awal di keluarga amend yang sama (akar dan revisi dengan id lebih kecil). Bila lebih dari satu Faktur Pajak aktif ditemukan, ditolak (`ambiguous_target`), tidak menebak.
3. Kolom uang riwayat (`dpp_amount`, `ppn_amount`) bertipe `double`, sama dengan kolom `tax_invoice_*` pada faktur. Pada faktur, kolom uang tidak boleh null: "kosong" berarti 0, sedangkan kode, nomor, dan tanggal null.
4. Faktur Pajak Masukan: tanggal tidak dibatasi bawah (hanya tidak boleh sesudah hari ini menurut zona waktu perusahaan) dan tidak ada aturan PPN nol hanya untuk kode 07/08 (aturan itu hanya untuk keluaran).
5. Galat keadaan (status, retur, sudah tercatat, tidak ada yang aktif, cabang) dilaporkan pada kunci `tax_invoice`; galat isian pada kunci isiannya.

## Perbaikan hasil review p5r16 (11 Desember 2026)

Sesuai spek; dicatat agar reviewer berikutnya tidak menemukannya lagi.

1. Tanggal Faktur Pajak Masukan pada prop `taxInvoice` dikembalikan ke hari bisnis zona perusahaan (`FiscalPeriodService::businessDay`), karena kolom disimpan sebagai awal hari zona perusahaan dalam zona simpan. Tanpa itu, tampilan dan isian awal dialog "ubah" mundur sehari dan bergeser setiap kali disimpan.
2. Riwayat Faktur Pajak pada lookup generik dijaga `GuardsInvoiceChildLookup` (`$parentRelation = 'salesInvoice'`): izin `select` dan batas cabang mengikuti Sales Invoice induk, dan izin "hanya milik sendiri" ditolak untuk baris anak (keputusan 10 Desember 2026 untuk baris anak faktur).
3. Aksi "Catat pengganti" tidak ditawarkan di layar bila faktur sasaran pada rantai amend berada di cabang yang tidak dapat dijangkau pengguna (server sudah menolaknya).

## Perbaikan hasil review akhir (13 Desember 2026)

Keputusan pemilik produk 13 Desember 2026 (jawaban langsung di chat: "Tolak, bila faktur asal dibuat orang lain"); menutup temuan Minor 1 review akhir (Task 6).

1. Izin `issue_tax_invoice` "hanya milik sendiri" juga berlaku untuk faktur sasaran lintas amend: bila Faktur Pajak yang diganti berada pada faktur asal (bukan faktur yang sedang dibuka) dan faktur asal itu dibuat pengguna lain, aksi "Catat Faktur Pajak pengganti" SHALL ditolak dengan 422 pada kunci `tax_invoice` dan tidak menulis apa pun; layar SHALL tidak menawarkan aksi itu. Pengguna berizin penuh tidak terpengaruh. Alasan: konsisten dengan aturan izin hanya-milik-sendiri (Requirement 2.1), karena aksi itu mengubah status riwayat dan mengosongkan kolom Faktur Pajak faktur sasaran; produksi masih kosong sehingga tidak ada data yang terdampak. Mengubah Requirement 2.1 (izin "hanya milik sendiri" berlaku pada faktur yang dibuka dan faktur sasaran) dan Requirement 4.4 (syarat sasaran).
2. Tes hanya-milik-sendiri untuk rute cancel dan replace ditambahkan (Requirement 8.2).
