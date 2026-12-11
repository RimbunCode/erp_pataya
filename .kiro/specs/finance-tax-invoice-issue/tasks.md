# Implementation Plan: Penerbitan Faktur Pajak di Antarmuka

## Overview

Finance Fase 5 Task 16. Keputusan pemilik produk 11 Desember 2026: buat. Spek disusun 11 Desember 2026; belum ada task yang dikerjakan.

Urutan pengerjaan:

1. Keputusan pemilik produk dan akuntan (Task 0). **Wajib selesai sebelum Task 1**, karena U-FP-2 (nomor otomatis atau diketik) mengubah bentuk Task 1.
2. Putaran 1, implementasi (Task 1 sampai 4): backend Sales, backend Purchase, layar, Rekap Pajak.
3. Checkpoint (Task 5).
4. Review akhir putaran (Task 6): satu review menyeluruh, independen.
5. Putaran perbaikan (Task 7).
6. Penutup (Task 8): lint/Pint sekali, dokumen.

**Aturan eksekusi:**

- Branch dari `origin/feat/finance-engine` terbaru.
- Tidak boleh mengubah jurnal, baris `general_ledgers`, `account_balances`, atau perhitungan Rekap Pajak (Requirement 7).
- Tes hanya di SQLite. Jangan menjalankan artisan atau tes ke MySQL dev atau staging.
- Tiap task menyebut U-FP yang menjadi dasarnya. Bila pemilik produk memilih opsi lain dari rekomendasi, ubah requirement, design, dan task terkait lebih dulu (catat keputusan dengan tanggal absolut), baru kerjakan.
- Task `*` opsional; konfirmasi sebelum dikerjakan atau dilewati.

## Tasks

- [ ] 0. Keputusan pemilik produk (dan akuntan untuk butir bertanda)
  - [ ] 0.1 Ajukan U-FP-1 sampai U-FP-17 (`requirements.md`, bagian "Pertanyaan terbuka"). U-FP-2, U-FP-3, U-FP-5, U-FP-8, dan U-FP-10 perlu jawaban atau konfirmasi akuntan
  - [ ] 0.2 Catat keputusan dengan tanggal absolut di `requirements.md` (tabel pertanyaan menjadi tabel keputusan; ubah kriteria yang bertentangan dan hapus tanda "bergantung U-FP-n" yang sudah terjawab), `design.md` (termasuk bagian "Bila U-FP-2 = B" bila dipilih), task ini, dan `docs/prd/finance-decision-log.md`
  - [ ] 0.3 Bila U-FP-3 diputuskan, tutup juga Fase 6 Task 11.3 (`finance-p6-closing-revaluation/tasks.md`) dan PRD 18.5 butir 2 dengan rujukan ke keputusan ini

- [ ] 1. Backend Sales Invoice: penerbitan Faktur Pajak Keluaran
  - [ ] 1.1 Konstanta status pasca-persetujuan di satu tempat bersama, dipakai `TaxSummaryBuilder` dan service baru (perilaku Rekap Pajak tidak berubah)
    - _Requirements: 1.1, 7.2_ (U-FP-4)
  - [ ] 1.2 `SalesInvoiceService::issueTaxInvoice()`: transaksi, kunci baris, `assertBranch`, pemeriksaan status, retur, sudah terbit (sebelum alokator), tanggal, PPN 0 kecuali 07/08, kode status pengganti, alokator, penulisan kolom Faktur Pajak lewat query builder (tanpa menggeser `submitted_at`), audit `tax_invoice_issued`. `assignTaxInvoice()` dipecah agar perhitungan dipakai bersama; penulisannya juga lewat query builder. Periksa apakah template judul command-search dan `HaveTransactionsSyncService` membaca kolom Faktur Pajak; bila ya, panggil sinkronisasinya manual sesudah menulis (design, Risiko 2)
    - _Requirements: 1.1-1.7, 2.3-2.6, 3.1, 4.3, 4.5-4.7_ (U-FP-2, U-FP-3, U-FP-4, U-FP-5, U-FP-6, U-FP-8, U-FP-16)
  - [ ] 1.3 Izin `issue_tax_invoice` di `SalesInvoice::extraPermissions()`; `SalesInvoiceController::enforcePermission()`; `IssueTaxInvoiceRequest` (bukan `BaseFormRequest`); rute `POST /salesInvoices/{salesInvoice}/tax-invoice` bernama `salesInvoices.issueTaxInvoice`; aksi controller dengan flash sukses. Periksa apakah peran bawaan mendapat izin baru otomatis, catat hasilnya untuk catatan deploy
    - _Requirements: 2.1, 2.2, 2.7, 2.8_ (U-FP-1, U-FP-14)
  - [ ] 1.4 Prop `taxInvoice` di `SalesInvoiceController::show()` (`can_issue`, tanggal bawaan dan batas, kode transaksi, perkiraan nilai dan rupiah bila valas, `replaces`)
    - _Requirements: 6.1, 6.2_ (U-FP-8, U-FP-10)
  - [ ] 1.5 `amendExcludedColumns()` Sales Invoice dan Purchase Invoice mengecualikan keenam kolom Faktur Pajak
    - _Requirements: 4.2_
  - [ ] 1.6 Tes `SalesInvoiceTaxInvoiceIssueTest` dan `TaxInvoiceAmendTest` (daftar kasus di design, bagian Tes); jalankan juga `TaxInvoiceAssignmentTest` dan `TaxSummaryPostingEngineTest`
    - _Requirements: 8.1, 8.2, 8.5_

- [ ] 2. Backend Purchase Invoice: pencatatan Faktur Pajak Masukan
  - [ ] 2.1 `PurchaseInvoiceService::saveTaxInvoice()`: transaksi, kunci baris, `assertBranch`, status, retur, normalisasi dan format nomor, keunikan (termasuk baris soft-delete) dengan pesan tanpa kode faktur lain, tangkap `UniqueConstraintViolationException`, penulisan lewat query builder, audit sebelum/sesudah (catat dan ubah)
    - _Requirements: 5.1-5.5, 3.1, 3.2_ (U-FP-9, U-FP-13)
  - [ ] 2.2 Pembatalan Purchase Invoice mengosongkan kolom Faktur Pajak sesudah semua pemeriksaan penolakan, dengan audit `tax_invoice_cleared`
    - _Requirements: 5.6, 3.2_ (U-FP-13)
  - [ ] 2.3 Izin `record_tax_invoice`, `enforcePermission`, `RecordTaxInvoiceRequest`, rute `POST /purchaseInvoices/{purchaseInvoice}/tax-invoice` (`purchaseInvoices.recordTaxInvoice`), prop `taxInvoice` di `show()`
    - _Requirements: 5.4, 2.7, 2.8, 6.1_ (U-FP-1)
  - [ ] 2.4 Tes `PurchaseInvoiceTaxInvoiceRecordTest`
    - _Requirements: 8.3, 8.5_

- [ ] 3. Layar
  - [ ] 3.1 `TaxInvoiceDialog.jsx` (mode `issue` dan `record`) dan `TaxInvoicePanel.jsx` di `resources/js/Pages/Finances/Components/TaxInvoice/`
    - _Requirements: 6.2, 6.3_
  - [ ] 3.2 `SalesInvoice/Show.jsx`: syarat menu Aksi diperluas, menu "Terbitkan Faktur Pajak", panel, peringatan pada dialog batal bila sudah terbit. `PurchaseInvoice/Show.jsx`: menu "Catat/Ubah Faktur Pajak Masukan", panel
    - _Requirements: 6.1, 6.3, 4.1_ (U-FP-7)
  - [ ] 3.3 Daftar Sales Invoice dan Purchase Invoice: kolom dan saringan status Faktur Pajak (pakai saringan kosong/tidak kosong yang ada; bila tidak didukung, kolom turunan; catat pilihan di task ini)
    - _Requirements: 6.4_
  - [ ] 3.4 Teks id/en (`lang/id|en/finances/salesInvoice.php`, `purchaseInvoice.php`)
    - _Requirements: 6.5_
  - [ ] 3.5 Tes `.rtl.test.jsx`: `TaxInvoiceDialog`, `TaxInvoicePanel`, tambahan di `SalesInvoice/Show`, `PurchaseInvoice/Show`, dan `Index` bila kolom turunan dibuat
    - _Requirements: 8.4_

- [ ] 4. Rekap Pajak
  - [ ] 4.1 Kunci teks baru untuk petunjuk "terbitkan dari halaman Sales Invoice" (`lang/id/report.php`, `lang/en/report.php`), tampil dekat sebab `not_issued`; label sebab yang ada (dipakai ekspor CSV/PDF) tidak diubah; tanpa perubahan perhitungan
    - _Requirements: 6.6, 7.2_ (U-FP-14)
  - [ ]* 4.2 Tautan dari Rekap Pajak ke daftar Sales Invoice tersaring "belum terbit" pada masa itu (hanya bila U-FP-14 = B)
    - _Requirements: 6.6_ (U-FP-14)
  - [ ] 4.3 Tes tambahan di `TaxSummaryReportTest`: faktur yang diterbitkan lewat rute baru dihitung terbit
    - _Requirements: 7.2, 8.2_

- [ ] 5. Checkpoint putaran 1
  - Jalankan semua tes yang disebut di Task 1 sampai 4 (SQLite) dan tes Vitest berkas yang berubah. Semua hijau sebelum review

- [ ] 6. Review akhir putaran (satu kali, menyeluruh, reviewer independen tanpa context implementer; diberi diff dan spek ini tanpa kesimpulan implementer)
  - [ ] 6.1 Kesesuaian dengan spek dan kebenaran: setiap acceptance criterion, keputusan U-FP yang tercatat, tidak ada perubahan jurnal atau Rekap Pajak, `submitted_at` tidak bergeser, tidak ada regresi pada tes faktur, amend, dan pembatalan
  - [ ] 6.2 Security review memakai skill `security-audit`, difokuskan pada perubahan putaran dan permukaan yang disentuhnya: dua rute baru (izin, hanya-milik-sendiri, cabang 404, mass assignment lewat request, validasi input nomor), kebocoran data pada pesan nomor ganda dan prop `replaces`, race condition pada alokasi nomor dan pada keunikan nomor masukan. Bukan audit seluruh codebase

- [ ] 7. Putaran perbaikan
  - [ ] 7.1 Temuan yang sesuai spek dikerjakan oleh implementer yang sama; temuan di luar spek menunggu konfirmasi pemilik produk dan dicatat di spek bila disetujui
  - [ ] 7.2 Satu review atas diff perbaikan saja; ulangi putaran perbaikan hanya bila ada temuan Critical/Important baru

- [ ] 8. Penutup
  - [ ] 8.1 `vendor/bin/pint --dirty --format agent` dan `npm run lint` sekali di akhir
  - [ ] 8.2 Perbarui `finance-p5-reporting/tasks.md` Task 16 (status dan rujukan PR), `finance-p5-reporting/requirements.md` (butir keterbatasan Task 16), PRD bagian 18.3 butir 5, dan `docs/prd/finance-decision-log.md`
  - [ ] 8.3 Catatan deploy: pemberian izin `issue_tax_invoice` dan `record_tax_invoice` ke peran yang membutuhkan; rentang nomor di Finances Settings (bila U-FP-2 = A)
  - [ ] 8.4 `graphify update .` bila alat tersedia

## Catatan

- Fase 5 Task 15 (rekonsiliasi Faktur Pajak Masukan pada Rekap Pajak) tidak termasuk spek ini (rekomendasi U-FP-15); data masukan yang dicatat di Task 2 menjadi dasarnya.
- File yang diubah dicatat per task saat selesai.
