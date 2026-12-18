# Implementation Plan: Faktur Pajak di Antarmuka (mencatat hasil Coretax)

## Overview

Finance Fase 5 Task 16. Keputusan pemilik produk 11 Desember 2026: buat. U-FP-1 sampai U-FP-17 diputuskan pemilik produk 11 Desember 2026 (lihat `requirements.md`); U-FP-18 (tanggal dan nomor Faktur Pajak pengganti) ditutup 14 Desember 2026 (Task 0.2, 9); U-FP-19 (masa pajak pengganti lintas amend) juga ditutup 14 Desember 2026: dibiarkan. Putaran 1 tahap A (backend, Task 1, 2, 4) dan tahap B (layar, Task 3) selesai 11 Desember 2026.

Urutan pengerjaan:

1. Keputusan (Task 0).
2. Putaran 1, implementasi (Task 1 sampai 4): backend keluaran, backend masukan, layar, Rekap Pajak.
3. Checkpoint (Task 5).
4. Review akhir putaran (Task 6): satu review menyeluruh, independen.
5. Putaran perbaikan (Task 7).
6. Penutup (Task 8): lint/Pint sekali, dokumen.

**Aturan eksekusi:**

- Branch dari `origin/feat/finance-engine` terbaru.
- Tidak boleh mengubah jurnal, `general_ledgers`, `account_balances`, atau perhitungan Rekap Pajak.
- `TaxInvoiceSerialAllocator`, pengaturan rentang nomor, dan `assignTaxInvoice()` dan `recordTaxInvoice()` lama dihapus (18 Desember 2026, pemilik produk menyetujui); alokator dan pengaturan rentang dibiarkan.
- Tes hanya di SQLite. Jangan menjalankan artisan atau tes ke MySQL dev atau staging.
- Task `*` opsional; konfirmasi sebelum dikerjakan atau dilewati.

## Tasks

- [x] 0. Keputusan pemilik produk
  - [x] 0.1 U-FP-1 sampai U-FP-17 diputuskan 11 Desember 2026 (jawaban langsung di chat; disetujui pemilik produk): U-FP-2 nomor diketik dari Coretax, U-FP-7 dan U-FP-8 mengikuti mekanisme Coretax (aksi tandai dibatalkan dan catat pengganti), U-FP-14 cabang aktif, sisanya sesuai rekomendasi. Dicatat di `requirements.md`, `design.md`, dan `docs/prd/finance-decision-log.md`; Fase 6 Task 11.3 dan PRD 18.5 butir 2 ditutup lewat U-FP-3
  - [x] 0.2 U-FP-18 (tanggal dan nomor Faktur Pajak pengganti): **diputuskan 14 Desember 2026** oleh pemilik produk berdasarkan rujukan PER-11/PJ/2025 (sumber sekunder; teks resmi tidak dibaca langsung) dan Odoo 17 (lihat `requirements.md`, "Keputusan U-FP-18"); diimplementasikan di Task 9. Butir daftar periksa pascadeploy PRD 18.6 butir 8 untuk akuntan tidak lagi menghalangi; PRD disunting pemilik produk sendiri

- [x] 1. Backend Sales Invoice: Faktur Pajak keluaran
  - [x] 1.1 Migration dan model `sales_invoice_tax_invoices` (`SalesInvoiceTaxInvoice`), relasi dari `SalesInvoice`; konstanta status pasca-persetujuan di satu tempat bersama dengan `TaxSummaryBuilder` (perilaku Rekap tidak berubah)
    - _Requirements: 1.4, 3.2, 4.2, 4.5_
  - [x] 1.2 `SalesInvoiceTaxInvoiceService::record()`: kunci baris, cabang aktif, syarat status/retur/sudah tercatat, batas tanggal, normalisasi dan format nomor, keunikan (riwayat dan kolom faktur termasuk soft-delete, tangkap pelanggaran unik), nilai dari `TaxInvoiceAmounts`, PPN 0 kecuali 07/08, tulis riwayat dan kolom lewat query builder, audit. Periksa apakah template judul command-search dan `HaveTransactionsSyncService` membaca kolom Faktur Pajak; bila ya, panggil sinkronisasinya manual. Docblock `assignTaxInvoice()`: tidak dipakai aplikasi (U-FP-2)
    - _Requirements: 1.1-1.8, 2.2-2.6, 3.1, 4.10, 4.11_ (U-FP-2, U-FP-3, U-FP-4, U-FP-5, U-FP-6, U-FP-16, U-FP-17)
  - [x] 1.3 `markCanceled()` dan `recordReplacement()` (sasaran pada faktur sendiri atau rantai amend, kunci urut id, cabang kedua faktur, status riwayat dan tautan, kolom faktur asal dikosongkan, audit). Batas tanggal pengganti mengikuti U-FP-18 (Task 9.1); keunikan nomor pengganti sama dengan nomor normal
    - _Requirements: 4.1-4.7, 4.12, 3.1, 3.2_ (U-FP-7, U-FP-8, U-FP-9, U-FP-18)
  - [x] 1.4 Izin `issue_tax_invoice`, `enforcePermission`, tiga request (bukan `BaseFormRequest`), tiga rute `POST` dengan parameter `{salesInvoice}`, aksi controller dengan flash; prop `taxInvoice` di `show()`. Periksa apakah peran bawaan mendapat izin baru otomatis; catat untuk catatan deploy
    - _Requirements: 2.1, 2.2, 2.7, 2.8, 6.1, 6.2_ (U-FP-1, U-FP-10, U-FP-14)
  - [x] 1.5 `amendExcludedColumns()` kedua faktur mengecualikan kolom Faktur Pajak; pastikan riwayat tidak ikut disalin oleh `Submitable::amend()` dan amend tidak membuat pengganti
    - _Requirements: 4.6, 4.9_
  - [x] 1.6 Tes `SalesTaxInvoiceRecordTest`, `SalesTaxInvoiceCancelReplaceTest`, `TaxInvoiceAmendTest` (kasus di design); jalankan juga `TaxInvoiceAssignmentTest` dan `TaxSummaryPostingEngineTest`
    - _Requirements: 8.1, 8.2, 8.5_

- [x] 2. Backend Purchase Invoice: Faktur Pajak masukan
  - [x] 2.1 `PurchaseInvoiceTaxInvoiceService::record()` (catat dan ubah), izin `record_tax_invoice`, request, rute `POST /purchaseInvoices/{purchaseInvoice}/tax-invoice`, prop `taxInvoice` di `show()`
    - _Requirements: 5.1-5.5, 2.2-2.8, 3.1_ (U-FP-1, U-FP-9, U-FP-13)
  - [x] 2.2 Pembatalan Purchase Invoice mengosongkan kolom Faktur Pajak sesudah semua pemeriksaan penolakan, dengan audit
    - _Requirements: 5.6, 3.1_ (U-FP-13)
  - [x] 2.3 Tes `PurchaseTaxInvoiceRecordTest`
    - _Requirements: 8.3, 8.5_

- [x] 3. Layar
  - [x] 3.1 `TaxInvoiceDialog.jsx`, `TaxInvoiceCancelDialog.jsx`, `TaxInvoicePanel.jsx` di `resources/js/Pages/Finances/Components/TaxInvoice/`
    - _Requirements: 6.2, 6.3, 4.1_
  - [x] 3.2 `SalesInvoice/Show.jsx` (menu Aksi diperluas, tiga aksi, panel, pengingat pada dialog batal faktur) dan `PurchaseInvoice/Show.jsx` (aksi masukan, panel)
    - _Requirements: 6.1, 6.3, 4.8_
  - [x] 3.3 Daftar Sales/Purchase Invoice: kolom dan saringan status Faktur Pajak (saringan kosong/tidak kosong yang ada, atau kolom turunan; catat pilihan di sini)
    - _Requirements: 6.4_
  - [x] 3.4 Teks id/en
    - _Requirements: 6.5_
  - [x] 3.5 Tes `.rtl.test.jsx` untuk komponen baru dan tambahan di kedua `Show`
    - _Requirements: 8.4_

- [x] 4. Rekap Pajak
  - [x] 4.1 Kunci teks baru untuk petunjuk "Faktur Pajak dicatat dari halaman Sales Invoice" (`lang/id/report.php`, `lang/en/report.php`), tampil dekat sebab `not_issued`; label sebab yang ada tidak diubah; perhitungan tidak berubah
    - _Requirements: 6.6, 7.2_ (U-FP-14)
  - [x] 4.2 Tes tambahan `TaxSummaryReportTest`: aktif dihitung terbit, ditandai batal dihitung belum diterbitkan, pengganti tetap pada masa tanggal faktur
    - _Requirements: 7.2, 8.2_

- [x] 5. Checkpoint putaran 1
  - Jalankan semua tes Task 1 sampai 4 (SQLite) dan Vitest berkas yang berubah; semua hijau sebelum review

- [x] 6. Review akhir putaran (satu kali, menyeluruh, reviewer independen tanpa context implementer; diberi diff dan spek ini)
  - [x] 6.1 Kesesuaian dengan spek dan keputusan U-FP; jurnal dan Rekap Pajak tidak berubah; `submitted_at` tetap; invarian satu riwayat `active` per faktur dan kesesuaian kolom faktur dengan riwayat; tidak ada pemanggil baru `assignTaxInvoice`; regresi pada tes faktur, amend, pembatalan
  - [x] 6.2 Security review memakai skill `security-audit`, difokuskan pada perubahan putaran dan permukaan yang disentuhnya: empat rute baru (izin, hanya-milik-sendiri, cabang aktif 404, mass assignment, validasi nomor), kebocoran data pada pesan nomor ganda dan pada riwayat lintas amend, race condition pada keunikan nomor dan pada pengganti yang mengunci dua faktur. Bukan audit seluruh codebase

- [x] 7. Putaran perbaikan
  - [x] 7.1 Temuan yang sesuai spek dikerjakan implementer yang sama; temuan di luar spek menunggu konfirmasi pemilik produk dan dicatat di spek bila disetujui
  - [x] 7.2 Satu review atas diff perbaikan; ulangi hanya bila ada temuan Critical/Important baru. Review diff perbaikan selesai 13 Desember 2026: 0 Critical, 0 Important, 4 Minor, semua dikerjakan

- [x] 8. Penutup
  - [x] 8.1 `vendor/bin/pint --dirty --format agent` dan `npm run lint` sekali di akhir
  - [x] 8.2 Perbarui `finance-p5-reporting/tasks.md` Task 16 dan `requirements.md`, PRD 18.3 butir 5, dan `docs/prd/finance-decision-log.md`
  - [x] 8.3 Catatan deploy: pemberian izin `issue_tax_invoice` dan `record_tax_invoice` ke peran yang membutuhkan; migration tabel riwayat
  - [x] 8.4 `graphify update .` bila alat tersedia (alat `graphify` tidak tersedia di lingkungan ini pada 13 Desember 2026; tidak dijalankan)

- [x] 9. Aturan Faktur Pajak pengganti menurut keputusan U-FP-18 (14 Desember 2026)
  - [x] 9.1 Tanggal pengganti: bawaan hari ini, batas bawah tanggal Faktur Pajak yang diganti, batas atas hari ini; request, service, prop panel, dialog, dan tes (batas tanggal faktur tidak berlaku)
    - _Requirements: 4.12, 1.2_
  - [x] 9.2 Peringatan nomor pengganti (fungsi murni `replacementSerialWarnings` dan tesnya, tampil di dialog pengganti tanpa menghalangi simpan) dan keterangan "sesudah status Amended"; kunci lang id/en
    - _Requirements: 4.13, 4.14_
  - [x] 9.3 Masa pajak: diperiksa di `TaxSummaryBuilder` (memakai tanggal faktur `date`, bukan `tax_invoice_date`); tidak diubah. Temuan lintas amend (U-FP-19) diputuskan 14 Desember 2026: dibiarkan, tanpa perubahan kode
    - _Requirements: 7.2_
  - [x] 9.4 Dokumen: `requirements.md`, `design.md`, `tasks.md`, `docs/prd/finance-decision-log.md` (PRD tidak disunting)

## Catatan

- Fase 5 Task 15 (rekonsiliasi Faktur Pajak Masukan) tidak termasuk spek ini (U-FP-15).
- File yang diubah dicatat per task saat selesai.
- Task 9 (14 Desember 2026), berkas: `app/Services/Finances/TaxInvoice/TaxInvoiceRules.php`, `SalesInvoiceTaxInvoiceService.php`, `TaxInvoicePanel.php`, `app/Http/Requests/Finances/SalesTaxInvoiceRequest.php`, `SalesTaxInvoiceReplaceRequest.php`, `lang/id|en/finances/taxInvoice.php`, `resources/js/Pages/Finances/Components/TaxInvoice/TaxInvoiceDialog.jsx`, `replacementSerialWarnings.js` (+ `.test.js`), `TaxInvoiceDialog.rtl.test.jsx`, `tests/Feature/Finances/TaxInvoice/SalesTaxInvoiceCancelReplaceTest.php`, `TaxInvoicePanelTest.php`.

### Berkas yang diubah, tahap A (11 Desember 2026)

- 1.1: `database/migrations/2026_12_11_100001_create_sales_invoice_tax_invoices_table.php`, `app/Models/Finances/SalesInvoiceTaxInvoice.php`, `app/Models/Finances/SalesInvoice.php` (relasi `taxInvoices`), `app/Services/Finances/TaxInvoice/TaxInvoiceRules.php` (konstanta status pasca-persetujuan bersama), `app/Services/Report/Finance/TaxSummaryBuilder.php` (hanya memakai konstanta bersama).
- 1.2: `app/Services/Finances/TaxInvoice/SalesInvoiceTaxInvoiceService.php`, `app/Listeners/Core/Audit/RecordAuditLog.php`, `lang/id|en/finances/taxInvoice.php`, `app/Services/Finances/SalesInvoiceService.php` (docblock). Temuan: hook `saved` `LinkModel` (`HaveTransactionsSyncService`, `CommandSearchIndexService`) tidak membaca kolom Faktur Pajak, jadi tidak ada sinkronisasi manual.
- 1.3: `SalesInvoiceTaxInvoiceService` (`markCanceled`, `recordReplacement`, `replacementTarget`).
- 1.4: `app/Http/Controllers/Finances/SalesInvoiceController.php`, `app/Http/Requests/Finances/SalesTaxInvoiceRequest.php`, `SalesTaxInvoiceReplaceRequest.php`, `TaxInvoiceCancelRequest.php`, `routes/web.php`, `app/Services/Finances/TaxInvoice/TaxInvoicePanel.php`. Peran bawaan: lihat catatan deploy di `.superpowers/sdd/p5r16/report-a.md`.
- 1.5: `app/Models/Finances/SalesInvoice.php`, `app/Models/Finances/PurchaseInvoice.php`, `app/Traits/Submitable.php` (hook `amendExcludedRelations()`).
- 1.6: `tests/Feature/Finances/TaxInvoice/SalesTaxInvoiceRecordTest.php`, `SalesTaxInvoiceCancelReplaceTest.php`, `TaxInvoiceAmendTest.php`, `tests/Support/BuildsTaxInvoiceFixtures.php`.
- 2.1: `app/Services/Finances/TaxInvoice/PurchaseInvoiceTaxInvoiceService.php`, `app/Http/Requests/Finances/PurchaseTaxInvoiceRequest.php`, `app/Http/Controllers/Finances/PurchaseInvoiceController.php`, `routes/web.php`, `TaxInvoicePanel.php`.
- 2.2: `app/Services/Finances/PurchaseInvoiceService.php` (`cancel()` dan docblock `recordTaxInvoice()`).
- 2.3: `tests/Feature/Finances/TaxInvoice/PurchaseTaxInvoiceRecordTest.php`.
- 4.1: `lang/id/report.php`, `lang/en/report.php` (kunci `report.finance.tax_summary.faktur.not_issued_hint`; belum ditampilkan, menunggu layar tahap B).
- 4.2: `tests/Feature/Report/Finance/TaxSummaryReportTest.php`.

### Berkas yang diubah, tahap B (11 Desember 2026)

- 3.1: `resources/js/Pages/Finances/Components/TaxInvoice/TaxInvoiceDialog.jsx`, `TaxInvoiceCancelDialog.jsx`, `TaxInvoicePanel.jsx`, `formatAmount.js`. Submit dialog memanggil `stopPropagation` agar tidak ikut men-submit form FormPage di atasnya (event React menembus portal).
- 3.2: `resources/js/Pages/Finances/SalesInvoice/Show.jsx`, `PurchaseInvoice/Show.jsx` (menu Aksi diperluas dengan aksi Faktur Pajak; item Pembayaran dan Nota tetap hanya untuk status valid), `resources/js/Pages/Core/FormPage.jsx` (prop `cancelNote`), `resources/js/Pages/Report/TaxSummary.jsx` (petunjuk dekat sebab `not_issued`, label dan hitungan tidak berubah).
- 3.3 (pilihan dicatat): tidak ada kolom turunan baru. Daftar memakai kolom `tax_invoice_serial_number`, `tax_invoice_date`, `tax_invoice_transaction_code` yang sudah terdaftar di model kedua faktur dan saringan kosong/tidak kosong yang sudah ada di `FilterItem2` (kolom nomor kosong = belum ada Faktur Pajak).
- 3.4: `lang/id/finances/taxInvoice.php`, `lang/en/finances/taxInvoice.php` (satu tempat dengan pesan backend; design 3.4 disesuaikan).
- 3.5: `Components/TaxInvoice/TaxInvoiceDialog.rtl.test.jsx`, `TaxInvoiceCancelDialog.rtl.test.jsx`, `TaxInvoicePanel.rtl.test.jsx`, tambahan di `SalesInvoice/Show.rtl.test.jsx`, `PurchaseInvoice/Show.rtl.test.jsx`, `Report/TaxSummary.rtl.test.jsx`.

### Perbaikan review p5r16 (11 Desember 2026)

- I-1: `app/Services/Finances/TaxInvoice/TaxInvoicePanel.php` (hari bisnis untuk tanggal masukan). Tes: `tests/Feature/Finances/TaxInvoice/TaxInvoicePanelTest.php`.
- I-2: `app/Models/Finances/SalesInvoiceTaxInvoice.php` (`GuardsInvoiceChildLookup`, `templateLink()`; dua method kustom dihapus). Tes: `SalesTaxInvoiceLookupTest.php`.
- M-1: `TaxInvoicePanel.php` (`can_replace` memeriksa cabang faktur sasaran). Tes di `TaxInvoicePanelTest.php`.
- M-2: komentar alasan di `SalesInvoiceTaxInvoiceService::lockFamily()`.

### Penutupan Task 5 sampai 8 dan perbaikan hasil review akhir (13 Desember 2026)

- Task 5: tes Task 1 sampai 4 dijalankan satu berkas per perintah (SQLite) dan semuanya lulus: `SalesTaxInvoiceRecordTest` (43), `SalesTaxInvoiceCancelReplaceTest` (25 setelah perbaikan), `TaxInvoiceAmendTest` (7), `SalesTaxInvoiceLookupTest` (13), `PurchaseTaxInvoiceRecordTest` (21), `TaxInvoicePanelTest` (5), `TaxSummaryReportTest` (70), `LocaleKeysTest`. `TaxInvoiceAssignmentTest` (16) dan `TaxSummaryPostingEngineTest` (8) juga lulus; Vitest `Components/TaxInvoice` lulus (3 berkas, 17 tes).
- Task 6: 6.1 dan 6.2 selesai 13 Desember 2026 oleh reviewer independen: 0 Critical, 0 Important, 2 Minor.
- Task 7.1: kedua temuan Minor dikerjakan. Minor 1 (keputusan pemilik produk 13 Desember 2026, lihat `requirements.md` bagian "Perbaikan hasil review akhir"): `SalesInvoiceTaxInvoiceService::recordReplacement()` memanggil `assertTargetOwnership()` untuk faktur sasaran lintas amend, kunci lang `finances/taxInvoice.errors.replace_target_not_own`, dan `TaxInvoicePanel` tidak menawarkan `can_replace` pada kasus itu. Minor 2: tes data provider hanya-milik-sendiri untuk rute cancel dan replace di `SalesTaxInvoiceCancelReplaceTest`. Berkas: `app/Services/Finances/TaxInvoice/SalesInvoiceTaxInvoiceService.php`, `TaxInvoicePanel.php`, `lang/id|en/finances/taxInvoice.php`, `tests/Feature/Finances/TaxInvoice/SalesTaxInvoiceCancelReplaceTest.php`.
- Task 8: `pint --dirty` dan `npm run lint` (0 galat) dijalankan; 8.2 dan 8.3 sudah tercermin di `finance-p5-reporting/tasks.md` Task 16, PRD 18.3 butir 5, PRD 18.6 butir 2 (izin `issue_tax_invoice`, `record_tax_invoice`, migration riwayat) dan butir 8 (U-FP-18).

- Putaran 3 (18 Desember 2026, keputusan pemilik produk): (1) setelan rentang nomor seri disembunyikan dari UI Finance Settings (tab Faktur Pajak dihapus dari `FinanceSettings.jsx`; kode, kolom, data tetap); (2) perintah satu kali `finance:normalize-tax-invoice-serials` merapikan nomor lama menjadi angka saja (bawaan laporan, `--force` menulis, bentrok dilewati dan dilaporkan; `TaxInvoiceSerialNormalizer`, tes `NormalizeTaxInvoiceSerialsCommandTest`; dokumentasi `docs/artisan-commands.md`). Langkah deploy: jalankan tanpa `--force`, periksa daftar bentrok, lalu dengan `--force`.
