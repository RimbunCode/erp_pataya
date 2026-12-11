# Implementation Plan: Faktur Pajak di Antarmuka (mencatat hasil Coretax)

## Overview

Finance Fase 5 Task 16. Keputusan pemilik produk 11 Desember 2026: buat. U-FP-1 sampai U-FP-17 diputuskan pemilik produk 11 Desember 2026 (lihat `requirements.md`); yang terbuka hanya U-FP-18 (tanggal dan nomor Faktur Pajak pengganti, untuk akuntan). Belum ada task yang dikerjakan.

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
- `TaxInvoiceSerialAllocator`, pengaturan rentang nomor, dan `assignTaxInvoice()` dibiarkan (tidak dihapus, tidak dipakai aksi baru).
- Tes hanya di SQLite. Jangan menjalankan artisan atau tes ke MySQL dev atau staging.
- Task `*` opsional; konfirmasi sebelum dikerjakan atau dilewati.

## Tasks

- [x] 0. Keputusan pemilik produk
  - [x] 0.1 U-FP-1 sampai U-FP-17 diputuskan 11 Desember 2026 (jawaban langsung di chat; disetujui pemilik produk): U-FP-2 nomor diketik dari Coretax, U-FP-7 dan U-FP-8 mengikuti mekanisme Coretax (aksi tandai dibatalkan dan catat pengganti), U-FP-14 cabang aktif, sisanya sesuai rekomendasi. Dicatat di `requirements.md`, `design.md`, dan `docs/prd/finance-decision-log.md`; Fase 6 Task 11.3 dan PRD 18.5 butir 2 ditutup lewat U-FP-3
  - [ ] 0.2 U-FP-18 (tanggal dan nomor Faktur Pajak pengganti): tanyakan ke akuntan/konsultan pajak; sampai dijawab dipakai rekomendasi A. Catat jawabannya dan ubah Task 1.3 bila berbeda

- [ ] 1. Backend Sales Invoice: Faktur Pajak keluaran
  - [ ] 1.1 Migration dan model `sales_invoice_tax_invoices` (`SalesInvoiceTaxInvoice`), relasi dari `SalesInvoice`; konstanta status pasca-persetujuan di satu tempat bersama dengan `TaxSummaryBuilder` (perilaku Rekap tidak berubah)
    - _Requirements: 1.4, 3.2, 4.2, 4.5_
  - [ ] 1.2 `SalesInvoiceTaxInvoiceService::record()`: kunci baris, cabang aktif, syarat status/retur/sudah tercatat, batas tanggal, normalisasi dan format nomor, keunikan (riwayat dan kolom faktur termasuk soft-delete, tangkap pelanggaran unik), nilai dari `TaxInvoiceAmounts`, PPN 0 kecuali 07/08, tulis riwayat dan kolom lewat query builder, audit. Periksa apakah template judul command-search dan `HaveTransactionsSyncService` membaca kolom Faktur Pajak; bila ya, panggil sinkronisasinya manual. Docblock `assignTaxInvoice()`: tidak dipakai aplikasi (U-FP-2)
    - _Requirements: 1.1-1.8, 2.2-2.6, 3.1, 4.10, 4.11_ (U-FP-2, U-FP-3, U-FP-4, U-FP-5, U-FP-6, U-FP-16, U-FP-17)
  - [ ] 1.3 `markCanceled()` dan `recordReplacement()` (sasaran pada faktur sendiri atau rantai amend, kunci urut id, cabang kedua faktur, status riwayat dan tautan, kolom faktur asal dikosongkan, audit). Batas tanggal dan keunikan nomor pengganti mengikuti U-FP-18 (sementara rekomendasi A)
    - _Requirements: 4.1-4.7, 4.12, 3.1, 3.2_ (U-FP-7, U-FP-8, U-FP-9, U-FP-18)
  - [ ] 1.4 Izin `issue_tax_invoice`, `enforcePermission`, tiga request (bukan `BaseFormRequest`), tiga rute `POST` dengan parameter `{salesInvoice}`, aksi controller dengan flash; prop `taxInvoice` di `show()`. Periksa apakah peran bawaan mendapat izin baru otomatis; catat untuk catatan deploy
    - _Requirements: 2.1, 2.2, 2.7, 2.8, 6.1, 6.2_ (U-FP-1, U-FP-10, U-FP-14)
  - [ ] 1.5 `amendExcludedColumns()` kedua faktur mengecualikan kolom Faktur Pajak; pastikan riwayat tidak ikut disalin oleh `Submitable::amend()` dan amend tidak membuat pengganti
    - _Requirements: 4.6, 4.9_
  - [ ] 1.6 Tes `SalesTaxInvoiceRecordTest`, `SalesTaxInvoiceCancelReplaceTest`, `TaxInvoiceAmendTest` (kasus di design); jalankan juga `TaxInvoiceAssignmentTest` dan `TaxSummaryPostingEngineTest`
    - _Requirements: 8.1, 8.2, 8.5_

- [ ] 2. Backend Purchase Invoice: Faktur Pajak masukan
  - [ ] 2.1 `PurchaseInvoiceTaxInvoiceService::record()` (catat dan ubah), izin `record_tax_invoice`, request, rute `POST /purchaseInvoices/{purchaseInvoice}/tax-invoice`, prop `taxInvoice` di `show()`
    - _Requirements: 5.1-5.5, 2.2-2.8, 3.1_ (U-FP-1, U-FP-9, U-FP-13)
  - [ ] 2.2 Pembatalan Purchase Invoice mengosongkan kolom Faktur Pajak sesudah semua pemeriksaan penolakan, dengan audit
    - _Requirements: 5.6, 3.1_ (U-FP-13)
  - [ ] 2.3 Tes `PurchaseTaxInvoiceRecordTest`
    - _Requirements: 8.3, 8.5_

- [ ] 3. Layar
  - [ ] 3.1 `TaxInvoiceDialog.jsx`, `TaxInvoiceCancelDialog.jsx`, `TaxInvoicePanel.jsx` di `resources/js/Pages/Finances/Components/TaxInvoice/`
    - _Requirements: 6.2, 6.3, 4.1_
  - [ ] 3.2 `SalesInvoice/Show.jsx` (menu Aksi diperluas, tiga aksi, panel, pengingat pada dialog batal faktur) dan `PurchaseInvoice/Show.jsx` (aksi masukan, panel)
    - _Requirements: 6.1, 6.3, 4.8_
  - [ ] 3.3 Daftar Sales/Purchase Invoice: kolom dan saringan status Faktur Pajak (saringan kosong/tidak kosong yang ada, atau kolom turunan; catat pilihan di sini)
    - _Requirements: 6.4_
  - [ ] 3.4 Teks id/en
    - _Requirements: 6.5_
  - [ ] 3.5 Tes `.rtl.test.jsx` untuk komponen baru dan tambahan di kedua `Show`
    - _Requirements: 8.4_

- [ ] 4. Rekap Pajak
  - [ ] 4.1 Kunci teks baru untuk petunjuk "Faktur Pajak dicatat dari halaman Sales Invoice" (`lang/id/report.php`, `lang/en/report.php`), tampil dekat sebab `not_issued`; label sebab yang ada tidak diubah; perhitungan tidak berubah
    - _Requirements: 6.6, 7.2_ (U-FP-14)
  - [ ] 4.2 Tes tambahan `TaxSummaryReportTest`: aktif dihitung terbit, ditandai batal dihitung belum diterbitkan, pengganti tetap pada masa tanggal faktur
    - _Requirements: 7.2, 8.2_

- [ ] 5. Checkpoint putaran 1
  - Jalankan semua tes Task 1 sampai 4 (SQLite) dan Vitest berkas yang berubah; semua hijau sebelum review

- [ ] 6. Review akhir putaran (satu kali, menyeluruh, reviewer independen tanpa context implementer; diberi diff dan spek ini)
  - [ ] 6.1 Kesesuaian dengan spek dan keputusan U-FP; jurnal dan Rekap Pajak tidak berubah; `submitted_at` tetap; invarian satu riwayat `active` per faktur dan kesesuaian kolom faktur dengan riwayat; tidak ada pemanggil baru `assignTaxInvoice`; regresi pada tes faktur, amend, pembatalan
  - [ ] 6.2 Security review memakai skill `security-audit`, difokuskan pada perubahan putaran dan permukaan yang disentuhnya: empat rute baru (izin, hanya-milik-sendiri, cabang aktif 404, mass assignment, validasi nomor), kebocoran data pada pesan nomor ganda dan pada riwayat lintas amend, race condition pada keunikan nomor dan pada pengganti yang mengunci dua faktur. Bukan audit seluruh codebase

- [ ] 7. Putaran perbaikan
  - [ ] 7.1 Temuan yang sesuai spek dikerjakan implementer yang sama; temuan di luar spek menunggu konfirmasi pemilik produk dan dicatat di spek bila disetujui
  - [ ] 7.2 Satu review atas diff perbaikan; ulangi hanya bila ada temuan Critical/Important baru

- [ ] 8. Penutup
  - [ ] 8.1 `vendor/bin/pint --dirty --format agent` dan `npm run lint` sekali di akhir
  - [ ] 8.2 Perbarui `finance-p5-reporting/tasks.md` Task 16 dan `requirements.md`, PRD 18.3 butir 5, dan `docs/prd/finance-decision-log.md`
  - [ ] 8.3 Catatan deploy: pemberian izin `issue_tax_invoice` dan `record_tax_invoice` ke peran yang membutuhkan; migration tabel riwayat
  - [ ] 8.4 `graphify update .` bila alat tersedia

## Catatan

- Fase 5 Task 15 (rekonsiliasi Faktur Pajak Masukan) tidak termasuk spek ini (U-FP-15).
- File yang diubah dicatat per task saat selesai.
