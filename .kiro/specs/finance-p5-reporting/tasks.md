# Implementation Plan: Finance P5 — Reporting

## Overview

Urutan: verifikasi infrastruktur laporan dan audit COA (1), proyeksi saldo + view (2), pembaca saldo dan builder (3–4), laporan datar dan statement per rilis (5–9), pensiun `balance_amount` (10), UI/ekspor (11), checkpoint (12). Laporan dirilis **bertahap** (lihat Rollout di design): TB dan Buku Besar tidak menunggu fase lain. Lint/Pint sekali di akhir.

**Prasyarat**: Fase 1 selesai (TB/Buku Besar); Fase 2 (semua posting via engine) untuk keandalan angka; Fase 3/4 untuk Rekap Pajak/Aging. Branch baru dari `origin/feat/finance-engine` terbaru (BR-6, PRD Bagian 10).

**Aturan eksekusi**:
- Jangan mengubah laporan operasional existing (`tests/Feature/Report/*` harus hijau).
- Task statement (Laba Rugi/Neraca/Arus Kas) dibuat versi dasar bersusunan umum (D-11) dengan arus kas metode tidak langsung (D-20), diputuskan pemilik produk 4 Desember 2026; format final disesuaikan akuntan kemudian.
- Jangan menebak klasifikasi akun yang tidak jelas; tampilkan sebagai peringatan.
- Task `*` opsional; konfirmasi sebelum dilewati.

## Tasks

- [ ] 1. Verifikasi dan audit
  - [x] 1.1 Baca `ReportExporter` (`csv`, `pdf`), `ReportFilter`, `ReportKpi`, `ReportConsistencyChecker`, `ReportAccess`, `ReportFilterStore`, satu controller laporan (`SalesInvoiceReportController`), halaman `Report/SalesInvoice.jsx`, dan migration view `create_report_sales_invoice_view`; tentukan kebutuhan adaptor ekspor untuk statement (hapus `[TODO]` di design)
    - _Requirements: 1.4, 11.1–11.3_
  - [x] 1.2 Audit COA aktual: setiap akun berklasifikasi `root_type`/`report_type`/`balance_type` konsisten dengan induknya; akun HPP; akun ekuitas "Laba"; laporkan anomali ke akuntan (Q-P5-3). _(Diaudit terhadap seeder dan struktur karena produksi belum punya data; anomali di design.md.)_
    - _Requirements: 4.1, 5.2_
  - [x] 1.3 Verifikasi cara pembatasan cabang diterapkan pada laporan (`DataTableScope::applyBranchFilter`, `BranchScopeCache`) dan cara menerapkannya pada query agregat non-DataTable
    - _Requirements: 7.6, 11.2_
  - [ ] 1.4 Ukur ukuran `general_ledgers` di staging/produksi untuk menetapkan target kinerja realistis
    - _Requirements: 12.1_

- [x] 2. Proyeksi saldo dan view dasar
  - [x] 2.1 Migration `create_account_balances_table` + model `AccountBalance`; migration `create_report_ledger_line_view` (pola view existing, aman SQLite) + model `LedgerLineRow`; test `initPermissions()` untuk model baru
    - _Requirements: 1.1–1.3, 1.6, 3.1_
  - [x] 2.2 `AccountBalanceProjector::apply()` dipanggil di dalam `JournalService::post()` (satu transaksi); optimasi upsert per driver; penjaga duplikasi baris `NULL`
    - _Requirements: 3.2, 3.8_
  - [x] 2.3 `AccountBalanceProjector::void()` dan panggil dari hook `Submitable` (legacy cancel) pada titik yang sama dengan penandaan `voided`
    - _Requirements: 3.5_
  - [x] 2.4 `rebuild()` + `finance:rebuild-balances {--from=} {--to=} {--dry-run}` (chunk, idempoten) dan `finance:reconcile-balances` (jadwal harian; status hijau/merah disimpan untuk `BalanceReader`)
    - _Requirements: 3.4, 3.6–3.7_
  - [x]* 2.5 Write tests proyeksi
    - **P-3** proyeksi = agregasi view pada dataset acak (posting, reversal, void legacy); **P-7** void legacy; **P-8** rebuild idempoten; transaksi posting gagal tidak menyisakan proyeksi; baris tanpa periode
    - **Validates: Requirements 3.1–3.8**
  - [x]* 2.6 Write tests view: baris soft-deleted dan jurnal `voided` tidak muncul; `reversed` muncul; baris tanpa `journal_id` tetap muncul; `legacy_unbalanced` bertanda
    - **Validates: Requirements 1.1–1.3**

- [x] 3. Pembaca saldo dan filter
  - [x] 3.1 `BalanceReader` (`trialBalance`, `closingBalance`, `usesProjection`; sumber proyeksi vs view; rentang memotong periode)
    - _Requirements: 2.1–2.2, 2.6_
  - [x] 3.2 `TrialBalanceFilter`, `LedgerFilter` (+ `KEYS`, `applyTo`, `toSummary`) dan filter bersama (rentang/periode, cabang, mata uang, opsi legacy)
    - _Requirements: 1.5_
  - [x]* 3.3 Write tests: hasil proyeksi = hasil view (identik); rentang memotong periode; pembatasan cabang (**P-10**)
    - **Validates: Requirements 2.6, 1.5**

- [ ] 4. Trial Balance dan Buku Besar (rilis 1)
  - [x] 4.1 `FinancialStatementBuilder` bagian TB (rollup `lft/rgt`, hanya-akun-bertransaksi) + `StatementNode`
    - _Requirements: 2.1–2.3_
  - [x] 4.2 `TrialBalanceReportController`, `GeneralLedgerDetailReportController` (Row model `LedgerLineRow`, KPI, paginasi, saldo berjalan, filter pihak/sumber, tautan jurnal), entri `ReportCatalog`, rute `/reports/trial-balance` dan `/reports/general-ledger`, ekspor CSV/PDF
    - _Requirements: 2.4–2.7, 11.1–11.2_
  - [x] 4.3 `FinanceConsistencyChecker` + `PostingLagIndicator` + banner (TB: debit=kredit; Buku Besar: saldo akhir=TB; lag)
    - _Requirements: 9.1–9.4_
  - [x]* 4.4 Write tests
    - **P-1** TB seimbang; **P-4** Buku Besar = TB; ekspor; banner lag muncul saat ada `GlPostingStatus` pending/failed; kasus tabel kosong
    - **Validates: Requirements 2.1–2.7, 9.1–9.2**
  - [ ] 4.5 **(Manual, staging)** Bandingkan TB dengan baseline Fase 0 (`finance:snapshot-balances`); catat selisih dan penyebab
    - _Requirements: 10.3_

- [ ] 5. Laba Rugi dan Neraca (rilis 2 — setelah D-11 / Task 1.2)
  - [x] 5.1 `FinancialStatementBuilder`: Laba Rugi (bagian pendapatan/HPP/beban/lain-lain, laba kotor/bersih, kontra, pembanding)
    - _Requirements: 4.1–4.3_
  - [x] 5.2 Neraca (as-of, Laba Berjalan virtual, Laba Ditahan Belum Ditutup, cek keseimbangan, pembanding)
    - _Requirements: 5.1–5.5_
  - [x] 5.3 Controller, halaman, rute, ekspor; konsistensi (Neraca seimbang, LR=Laba Berjalan)
    - _Requirements: 4.5, 5.5, 9.2, 11.1_
  - [-]* 5.4 Write tests unit/feature _(test dan dataset golden sudah ada; peninjauan akuntan belum dilakukan)_
    - **P-2** Neraca seimbang; **P-5** LR = Laba Berjalan; akun kontra; golden dataset lengkap ditinjau akuntan
    - **Validates: Requirements 4.1–4.4, 5.1–5.4**

- [ ] 6. Arus Kas (rilis 3 — setelah D-20)
  - [x] 6.1 Migration `accounts.cash_flow_category`; UI pengaturan kategori pada form Akun; daftar peringatan akun neraca belum berkategori
    - _Requirements: 6.1, 6.4_
  - [x] 6.2 Builder Arus Kas tidak langsung + rekonsiliasi Δ kas + "belum terklasifikasi"
    - _Requirements: 6.2–6.3_
  - [-]* 6.3 Write tests **P-9** pada dataset golden; akun tak berkategori muncul sebagai peringatan _(test dan dataset golden sudah ada; peninjauan akuntan belum dilakukan)_
    - **Validates: Requirements 6.2–6.4**
  - [ ] 6.4 Tugas lanjutan: tetapkan bersama akuntan susunan penjualan aset pada Arus Kas (laba/rugi pelepasan dikeluarkan dari operasi, hasil penjualan masuk investasi; U-5-25 dan Q6), lalu sesuaikan laporan dan keterangan versi dasarnya
    - _Requirements: 6.2, 6.5_

- [x] 7. AR/AP Aging dan Buku Besar Pihak (rilis 4 — setelah rekonsiliasi sub-ledger Fase 4)
  - [x] 7.1 `AgingBuilder` (bucket dikonfigurasi, jatuh tempo dari termin, valas, uang muka/kredit terbuka) dan `AgingFilter`
    - _Requirements: 7.1–7.3_
  - [x] 7.2 Controller + halaman Aging (piutang/utang) dan Buku Besar Pihak (`PartyStatement`); rekonsiliasi dengan akun kontrol; cabang
    - _Requirements: 7.4–7.6_
  - [x]* 7.3 Write tests **P-6** Aging = akun kontrol; bucket batas hari; valas; cabang (**P-10**)
    - **Validates: Requirements 7.1–7.6**

- [x] 8. Rekap Pajak (rilis 5 — setelah cutover Fase 3)
  - [x] 8.1 `TaxSummaryBuilder` + `TaxSummaryFilter` + Row/controller/halaman; blok rekonsiliasi Faktur Pajak; invoice pra-cutover dipisah _(tanpa Row model baru; cara mewujudkannya U-5-38 sampai U-5-46, diputuskan pemilik produk 6 Desember 2026)_
    - _Requirements: 8.1–8.7_
  - [x]* 8.2 Write tests rekonsiliasi (invoice terpisah vs pra-cutover; campuran PPN + pajak lain)
    - **Validates: Requirements 8.1–8.3**

- [ ] 9. Kinerja
  - [ ] 9.1 Seed ≥1 juta baris jurnal di MySQL staging; ukur TB/Buku Besar/Neraca; optimasi indeks/query; catat hasil vs target Req. 12.1–12.3
    - _Requirements: 12.1–12.3_
    - Yang wajib diukur (catatan putaran 2): Buku Besar menjumlahkan seluruh populasi filter pada **setiap halaman** (ringkasan per akun, saldo awal, pemeriksaan terhadap Neraca Saldo, dan mutasi sebelum baris pertama halaman); bila melewati target, simpan ringkasannya antar halaman atau hitung dari proyeksi
    - Yang wajib diukur (putaran 6): Rekap Pajak membaca per faktur dengan `EXISTS` pada `journals` dan `general_ledgers` (rekonsiliasi Faktur Pajak dan blok faktur tidak terpisah) dan menggabungkan view dengan `sales_invoices`/`purchase_invoices` untuk sisi dan cabang; belum diukur pada data besar maupun di MySQL. Pembacaan dilakukan per potongan 500 dokumen, jadi memori terbatas tetapi waktu naik sebanding jumlah faktur satu masa
    - Yang wajib diukur (putaran 5): umur piutang/utang memanggil `PartyLedgerService::openItems` untuk **setiap pihak** pada setiap permintaan halaman dan ekspor, dan `openItems` memuat seluruh dokumen pihak yang masih bersaldo pada buku besar (termasuk invoice lunas) sebelum menyaringnya. Pihak dengan sangat banyak dokumen atau jumlah pihak yang besar dapat melewati target; bila begitu, tambah pembacaan per kelompok pihak di layanan. Ekspor umur juga menahan satu baris teragregasi per pihak (beserta baris mata uang asingnya) di memori; bila jumlah pihak membuatnya terlalu besar, alirkan baris dan pindahkan KPI serta pencocokan ke putaran pertama
    - Yang wajib diukur (putaran 7): posting kini menjalankan satu `UPDATE accounts` cermin `balance_amount` per akun jurnal di samping satu upsert proyeksi; ikut dalam ukuran overhead Req. 12.3 (≤10%)
    - Yang wajib diukur (putaran 3): pembanding `LedgerEarnings::net` (Laba Rugi dan Neraca) menjumlahkan langsung dari view tanpa proyeksi. Bila rentang tanpa awal (Laba Rugi tanpa tahun fiskal yang mencakup hari ini, atau hanya tanggal akhir), seluruh riwayat akun laba rugi dipindai pada setiap permintaan, per kolom

- [-] 10. Pensiun `balance_amount` sebagai sumber (10.1 dan 10.2 selesai putaran 7; 10.3 menunggu dua siklus tutup bulan hijau dan persetujuan)
  - [x] 10.1 Hapus mutasi langsung `balance_amount` di `StockEntryService` (~572–639); `AccountBalanceProjector` memperbarui cermin dalam transaksi posting
    - _Requirements: 10.1_
    - Selesai putaran 7 (6 Desember 2026); lihat catatan putaran 7.
  - [x]* 10.2 Write tests: total saldo per akun sebelum/sesudah migrasi sama (selisih drift lama dilaporkan); tampilan akun existing tetap benar
    - **Validates: Requirements 10.1, 10.4**
  - [ ] 10.3 **(Setelah dua siklus tutup bulan hijau, atas persetujuan)** ganti pembaca `balance_amount` ke `BalanceReader`, tandai kolom deprecated
    - _Requirements: 10.2_

- [x] 11. Antarmuka, terjemahan, dan menu
  - [x] 11.1 Halaman `Report/*` untuk seluruh laporan (filter, KPI/ringkasan, tabel/pohon, banner lag & konsistensi, ekspor, laporkan masalah) mengikuti pola halaman laporan existing; `.rtl.test.jsx` per halaman
    - _Requirements: 11.1, 11.3, 11.5_
  - [x] 11.2 Entri menu/desk laporan keuangan; izin; kunci terjemahan `lang/id` & `lang/en` (`report.finance.*`, `report_rows`); `LocaleKeysTest` hijau
    - _Requirements: 11.2, 11.4–11.5_
    - Sebagian sudah dikerjakan (5 dan 6 Desember 2026): entri menu, izin, dan terjemahan Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Umur Piutang/Utang, dan Buku Besar Pelanggan/Pemasok. Rekap Pajak dikerjakan pada putaran 6 (6 Desember 2026): halaman `Report/TaxSummary` beserta `.rtl.test.jsx`, entri menu, izin, dan terjemahan id/en (`LocaleKeysTest` hijau). Seluruh halaman laporan keuangan pada Requirement 11.1 kini ada dan punya test frontend, jadi task ini dicentang; verifikasi browser belum dilakukan

- [ ] 12. Checkpoint akhir Fase 5
  - Jalankan `php artisan test --compact tests/Feature/Report tests/Feature/Finances tests/Unit` + test frontend yang disentuh
  - Setelah semua task: `vendor/bin/pint --dirty --format agent`, `npm run lint`, `graphify update .`
  - Prasyarat rilis laporan per cabang (G1b, diputuskan 6 Desember 2026): **TUGAS KHUSUS dengan spek tersendiri** untuk mengisi cabang pada jurnal posting otomatis (faktur, pembayaran, pengiriman/penerimaan barang, stok, aset, reklasifikasi alokasi) selesai sebelum laporan per cabang dipakai pengguna; perilaku posting tidak diubah di Fase 5. U-5-27 (cabang pada buku besar pihak) ikut selesai bersama tugas ini
  - Exit criteria: P-1…P-10 hijau; rekonsiliasi `account_balances` nol selisih di staging; TB cocok dengan baseline (selisih terklasifikasi); laporan ditinjau akuntan; keputusan D-11/D-19/D-20 terdokumentasi
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 13. Tugas lanjutan: termin otomatis dihitung dari tanggal faktur (U-5-29, disetujui pemilik produk 6 Desember 2026)
  - Perbaiki `SalesInvoiceService::submit` dan `PurchaseInvoiceService::submit` agar jatuh tempo termin otomatis dihitung dari tanggal faktur, bukan dari waktu pengajuan; mengubah perilaku dokumen, jadi tidak dikerjakan di putaran 5

- [ ] 14. Tugas lanjutan: pencarian pihak di server pada filter buku besar pihak (U-5-37, disetujui pemilik produk 6 Desember 2026)
  - Ganti pilihan pihak yang dibatasi 500 dengan pencarian di server, agar pihak yang tidak punya tagihan terbuka dan berada di luar 500 pertama dapat dibuka dari filter; perlu pekerjaan antarmuka (isian filter bertipe pencarian)

- [ ] 15. Tugas lanjutan: rekonsiliasi Faktur Pajak Masukan (pembelian) pada Rekap Pajak (U-5-44, ditunda atas keputusan pemilik produk 6 Desember 2026)
  - Rekap Pajak hanya merekonsiliasi Faktur Pajak keluaran (faktur penjualan, Requirement 8.2). Tambahkan rekonsiliasi `tax_invoice_ppn_amount` faktur pembelian (`recordTaxInvoice`) dengan PPN masukan di jurnal, dengan himpunan sebab yang sama

- [ ] 16. Tugas lanjutan: aksi penerbitan Faktur Pajak di antarmuka (temuan review Rekap Pajak, 6 Desember 2026; belum diputuskan pemilik produk)
  - `SalesInvoiceService::assignTaxInvoice` tidak punya pemanggil pada rute atau controller mana pun, jadi di produksi `tax_invoice_ppn_amount` tidak pernah terisi dan semua faktur penjualan tampil "Faktur Pajak belum diterbitkan" pada Rekap Pajak. Kemungkinan perlu aksi penerbitan Faktur Pajak di antarmuka (dan untuk pembelian `recordTaxInvoice`); perlu keputusan pemilik produk dan spek tersendiri

## Catatan

- Fase 6 menambah jurnal penutup dan status periode; Neraca/Laba Berjalan sudah disiapkan agar tetap benar sebelum dan sesudah penutupan (Req. 5.2).
- Jangan menduplikasi query sub-ledger di laporan; gunakan `PartyLedgerService`.
- Task 1.1: `ReportExporter` cocok untuk baris objek, jadi adaptor tidak dibuat. Task 4/5 harus menangani nomor akun bertitik (`1251.1`) yang diformat sebagai angka oleh exporter.
- Task `*` 2.5, 2.6, dan 3.3 dikerjakan (disetujui pemilik produk lewat arahan "lakukan test", 4 Desember 2026).
- Task 1.4 (ukur `general_ledgers` di staging) manual dan belum dikerjakan; karena itu induk Task 1 belum dicentang.
- Sesudah deploy: jalankan `finance:rebuild-balances` lalu `finance:reconcile-balances` (lihat Rollout di design).

### Putaran perbaikan 1 (5 Desember 2026)

- Keamanan: `LedgerLineRow` dan `AccountBalance` mewajibkan izin `select` `GeneralLedger` pada endpoint lookup generik (`LedgerModelLookupPermissionTest`).
- `AccountBalanceProjector::void()`: semua jurnal lalu semua akun dikunci di awal secara urut; diulang bila himpunannya bertambah.
- `FinanceBranchScope`: tanpa pengguna login ditolak.
- Keputusan pemilik produk 5 Desember 2026 (U-5-1, U-5-2, cara teknis) dicatat di requirements, design, dan decision log.

### Putaran 2: Task 4.1-4.4 (5 Desember 2026)

- Task `*` 4.4 dikerjakan (disetujui pemilik produk lewat arahan "lakukan test", 4 Desember 2026).
- Task 4.5 (manual, staging) belum dikerjakan; karena itu induk Task 4 belum dicentang.
- U-5-3 sampai U-5-9 (requirements) disetujui pemilik produk 5 Desember 2026.
- Entri menu kedua laporan (bagian Task 11.2) dibuat pada putaran perbaikan di bawah. Halaman, test, dan terjemahannya sebagian dari Task 11.1/11.2 sudah ada, tetapi Task 11 belum dicentang.
- Verifikasi browser belum dilakukan.

Berkas yang berubah:

- Laporan (baru): `app/Services/Report/Finance/{AccountBalanceSign,StatementNode,TrialBalanceStatement,FinancialStatementBuilder,TrialBalanceReport,GeneralLedgerReport,LedgerReferenceResolver,FinanceFilterFields,FinanceConsistencyChecker,PostingLagIndicator,FinanceReportNotices,FinanceReportExport}`, `app/Services/Report/Export/{ExportValue,ExportText,ExportAmount,ExportFileResponse}`.
- Controller: `TrialBalanceReportController`, `GeneralLedgerDetailReportController`, `Concerns/ResolvesFinanceReport` (baru); `ReportExportController`, `ReportRecountController`, `ReportIssueController` (diubah).
- Diubah: `ReportCatalog`, `ReportDefinition`, `ReportExporter`, `ReportFilterStore`, `ReportIssueReporter`, `LedgerFilter`, `TrialBalanceFilter`, `routes/web.php`, `resources/views/reports/export.blade.php`, `lang/{id,en}/report.php`.
- Frontend: `Pages/Report/{TrialBalance,GeneralLedgerDetail}.jsx`, `Pages/Report/Components/{FinanceBanners.jsx,formatAmount.js}` (baru); `KpiStrip.jsx`, `ReportFilterBar.jsx` (diubah); test `.rtl.test.jsx`/`.test.js` terkait.
- Test: `tests/Feature/Report/Finance/{TrialBalanceReportTest,GeneralLedgerReportTest}`, `tests/Support/BuildsLedgerReports` (baru); `ReportExportRecountTest` (jumlah katalog 9 menjadi 11).

### Putaran perbaikan 2: temuan review Task 4 (5 Desember 2026)

- Filter berbentuk array ditolak `ReportFilterStore::resolve` untuk semua laporan (sebelumnya galat 500 pada ekspor).
- Neraca Saldo: baris induk yang punya saldo sendiri menampilkan angkanya dan tautan ke Buku Besar.
- Pelaporan masalah mensyaratkan izin baca laporan yang dilaporkan dan mengenalinya lewat kunci katalog (Requirement 11.6).
- Neraca Saldo dan `ReportLayout` dapat dirender di server (`route` global).
- Entri menu "Trial Balance" dan "General Ledger Report" di `DeskSeeder`; sesudah deploy muncul lewat `db:seed`.
- Berkas ekspor sementara juga dihapus saat proses PHP berakhir (`TemporaryExportFile`); proses yang dimatikan paksa masih dapat meninggalkannya.
- Biaya hitung per halaman Buku Besar dicatat pada Task 9.1.
- Ekspor Neraca Saldo (CSV dan PDF) memuat baris "(akun ini sendiri)" di bawah akun induk yang punya saldo sendiri (disetujui pemilik produk 5 Desember 2026, supaya unduhan dapat dicocokkan; Requirement 2.5 dan 2.7). Berkas: `FinanceReportExport`, `lang/{id,en}/report.php`, `TrialBalanceReportTest`.
- Keterbatasan, tidak dikerjakan: menu laporan tetap tampil bagi pengguna yang izin `select`-nya hanya-pembuat, padahal halamannya menolak (403). Sama dengan 9 laporan lama karena `visibility_permission` tidak mengenal hanya-pembuat; memperbaikinya perubahan lintas laporan.
- `FinanceReportFilterTest` dirapikan Pint (gagal `pint --test` sejak basis).
- Verifikasi browser belum dilakukan.

Berkas yang berubah: `ReportFilterStore`, `ResolvesFinanceReport`, `ReportIssueController`, `FinancialStatementBuilder`, `StatementNode`, `TrialBalanceReportController`, `ReportExporter`, `Export/TemporaryExportFile` (baru), `DeskSeeder`, `lang/{id,en}/report.php`, `Pages/Report/TrialBalance.jsx`, `Pages/Report/Components/{ReportLayout,ConsistencyWarning,FinanceBanners}.jsx` beserta test-nya, `ReportArrayFilterTest`, `FinanceReportMenuTest`, `TemporaryExportFileTest` (baru), `ReportIssueControllerTest`, `TrialBalanceReportTest`, `ReportLayout.rtl.test.jsx` (baru), `GeneralLedgerDetail.rtl.test.jsx`.

### Putaran 3: Task 5.1-5.4 (5 Desember 2026)

- Task `*` 5.4 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026). Dataset golden dibuat di `FinancialStatementGoldenTest` dengan angka hitungan manual dan **belum ditinjau akuntan**; karena itu 5.4 dan induk Task 5 belum dicentang.
- Entri menu Laba Rugi dan Neraca ditambahkan (mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu).
- U-5-10 sampai U-5-17 (requirements) disetujui pemilik produk 5 Desember 2026 (putaran perbaikan 3).
- Rollout butir 4 (design): rilis ke pengguna tetap menunggu akuntan menyetujui struktur dan klasifikasi akun.
- Verifikasi browser belum dilakukan.

Berkas yang berubah:

- Laporan (baru): `app/Services/Report/Finance/{StatementSection,SectionTree,StatementLine,FinancialStatement,IncomeStatementFilter,BalanceSheetFilter,IncomeStatementReport,BalanceSheetReport,LedgerEarnings,ReportFiscalYear}`.
- Controller (baru): `IncomeStatementReportController`, `BalanceSheetReportController`, `Concerns/RendersFinancialStatement`.
- Diubah: `FinancialStatementBuilder`, `FinanceConsistencyChecker`, `FinanceReportNotices`, `FinanceReportExport`, `FinanceReportFilter`, `FinanceFilterFields`, `ReportCatalog`, `Export/ExportText`, `DeskSeeder`, `routes/web.php`, `lang/{id,en}/report.php`.
- Frontend (baru): `Pages/Report/{IncomeStatement,BalanceSheet}.jsx`, `Pages/Report/Components/FinancialStatementPage.jsx`, masing-masing dengan `.rtl.test.jsx`.
- Test: `tests/Feature/Report/Finance/{FinancialStatementGoldenTest,FinancialStatementReportTest}` (baru); `FinanceReportMenuTest`, `ReportExportRecountTest` (jumlah katalog 11 menjadi 13), `ReportArrayFilterTest` (dua laporan baru), `tests/Support/BuildsLedgerReports` (diubah).

### Putaran perbaikan 3: temuan review Task 5 dan keputusan 5 Desember 2026

- U-5-10 sampai U-5-17 disetujui, dengan tambahan pada U-5-11, U-5-12 (saldo normal HPP bagan akun bawaan menjadi debit untuk pemasangan baru), U-5-14, dan U-5-16 (lihat requirements).
- Temuan review: nama pemeriksaan `pl_earnings`; teks `unknown_report_type` per laporan; periode fiskal bersama `as_of` ditolak; isian tanggal menampilkan rentang bawaan; indentasi PDF; syarat jurnal penutup disalin ke Fase 6 (Requirement 6.10).
- Catatan kecil: biaya `LedgerEarnings::net` dicatat pada Task 9.1; test 403 pengguna tanpa cabang pada rute baru.
- Sesudah review perbaikan (tidak ada temuan Critical/Important), pemilik produk memutuskan 5 Desember 2026: periode fiskal bersama `date_from`/`date_to` ditolak pada Neraca Saldo, Buku Besar, dan Laba Rugi (Requirement 1.5); pesan U-5-14 ditambah permintaan pemeriksaan jurnal bila selisih tersisa (Requirement 5.3). Berkas: `FinanceReportFilter`, `ReportExportController`, `lang/{id,en}/report.php`, `FinanceReportFilterTest`, `FinancialStatementReportTest`.
- Verifikasi browser belum dilakukan.

Berkas yang berubah: `AccountSeeder`, `Export/ExportText`, `Finance/{BalanceSheetFilter,IncomeStatementFilter,FinanceFilterFields,FinancialStatement,FinancialStatementBuilder,FinanceConsistencyChecker,FinanceReportNotices,BalanceSheetReport,IncomeStatementReport,FinanceReportExport}`, `{IncomeStatement,BalanceSheet}ReportController`, `lang/{id,en}/report.php`, `Pages/Report/Components/ReportFilterBar.jsx` beserta test-nya, `AccountSeederClassificationAuditTest`, `Report/Finance/{FinancialStatementGoldenTest,FinancialStatementReportTest,TrialBalanceReportTest}`, spek Fase 6.

### Putaran 4: Task 6.1-6.3, Arus Kas (5 Desember 2026)

- Task `*` 6.3 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026). Angka golden Arus Kas (`FinancialStatementGoldenTest`) dihitung manual dan **belum ditinjau akuntan**; karena itu 6.3 dan induk Task 6 belum dicentang.
- Entri menu Arus Kas ditambahkan (mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu).
- U-5-18 sampai U-5-25 (requirements) diputuskan pemilik produk 5 Desember 2026 (lihat putaran perbaikan 4).
- Rollout butir 6 (design): rilis ke pengguna tetap menunggu klasifikasi akun oleh akuntan. Sesudah deploy: `migrate`, `db:seed` (menu), lalu isi kategori di bagan akun; selama belum diisi seluruh perubahan tampil sebagai belum terklasifikasi.
- Verifikasi browser belum dilakukan.

Berkas yang berubah:

- Migration: `2026_12_05_100001_add_cash_flow_category_to_accounts_table`.
- Akun: `Enums/CashFlowCategory` (baru), `Models/Finances/Account`, `AccountRequest`, `AccountCashFlowCategoryRequest` (baru), `AccountController`, `lang/{id,en}/finances/account.php`, `routes/web.php`.
- Laporan (baru): `app/Services/Report/Finance/{CashFlowPlacement,CashFlowFilter,CashFlowReport,ComparativePeriodFilter}`, `CashFlowReportController`.
- Diubah: `FinancialStatementBuilder`, `FinancialStatement`, `FinanceConsistencyChecker`, `FinanceFilterFields`, `FinanceReportExport`, `IncomeStatementFilter`, `IncomeStatementReport`, `ReportCatalog`, `DeskSeeder`, `lang/{id,en}/report.php`.
- Frontend: `Pages/Report/CashFlow.jsx`, `Pages/Finances/Accounts/CashFlowCategoryField.jsx` (baru, masing-masing dengan `.rtl.test.jsx`); `Pages/Finances/Accounts/Form.jsx` beserta test-nya, `Pages/Report/Components/FinancialStatementPage.jsx`.
- Test: `Finances/AccountCashFlowCategoryTest`, `Report/Finance/CashFlowReportTest` (baru); `FinancialStatementGoldenTest`, `FinanceReportMenuTest`, `ReportExportRecountTest` (jumlah katalog 13 menjadi 14), `ReportArrayFilterTest`.

### Putaran perbaikan 4: temuan review Task 6 dan keputusan 5 Desember 2026 (6 Desember 2026)

- U-5-18 sampai U-5-24 disetujui; U-5-25 dipertahankan sebagai versi dasar dengan keterangan penjualan aset belum dipisah di halaman, PDF, dan CSV; syarat jurnal penutup untuk Arus Kas (Fase 6, Requirement 6.10) disetujui. Tugas lanjutan: Task 6.4.
- Temuan review: pemeriksaan `cf_unclassified_detail`; log sekali sehari bila penyebabnya hanya akun belum berkategori; label selisih pada laporan per cabang menyebut jurnal lintas cabang; kalimat U-5-19 diperbaiki; banner akun belum berkategori dibatasi 20.
- Ditemukan, tidak dikerjakan: (a) masalah lama, `PUT /accounts/{account}` pada akun bertransaksi hanya mengunci `account_type` di server; (b) keterbatasan, pabrik konteks posting otomatis (faktur penjualan dan pembelian, pembayaran, nota pengiriman, penerimaan barang, stock entry, aset, reklasifikasi alokasi) mengirim `branchId` null demi kesamaan dengan jalur lama (design Fase 2), sehingga jurnalnya tidak masuk laporan per cabang mana pun (ditindaklanjuti di putaran penutup di bawah).
- Verifikasi browser belum dilakukan.

Berkas yang berubah: `Finance/{CashFlowReport,FinanceConsistencyChecker,FinanceReportExport,FinanceReportNotices,FinancialStatement,FinancialStatementBuilder}`, `ReportExporter`, `CashFlowReportController`, `AccountController` (komentar), `lang/{id,en}/report.php`, `Report/Finance/{CashFlowReportTest,FinancialStatementGoldenTest}`, spek Fase 6, decision log.

### Putaran penutup 4: keputusan 6 Desember 2026

- G1: peringatan laporan per cabang pada kelima laporan keuangan (halaman, PDF, CSV Arus Kas), sesudah diverifikasi lewat test. Pembayaran ternyata juga tanpa cabang; kata "pembayaran" pada teks disetujui pemilik produk 6 Desember 2026.
- G1b: pengisian cabang pada jurnal otomatis dicatat sebagai tugas khusus (Task 12, design Rollout 8).
- G2: "Akun penyebab" di halaman dibatasi 20. Minor review: log dan penanda sekali sehari dijalankan sesudah transaksi laporan.
- Berkas: `Finance/{CashFlowReport,FinanceConsistencyChecker,FinanceReportExport,FinanceReportNotices}`, `lang/{id,en}/report.php`, `Report/Finance/{AutomaticJournalBranchTest,BranchReportNoticeTest}` (baru), `CashFlowReportTest`, `ReturnCreditAllocationTest`, spek, decision log.

### Putaran 5: Task 7.1-7.3, umur piutang/utang dan buku besar pihak (6 Desember 2026)

- Task `*` 7.3 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026).
- Entri menu empat laporan ditambahkan (mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu).
- U-5-26 sampai U-5-34 (requirements) diputuskan pemilik produk 6 Desember 2026 (lihat putaran perbaikan 5).
- Sesudah deploy: `migrate`, `db:seed` (menu). Sebelum dipakai: rekonsiliasi sub-ledger Fase 4 hijau (design Rollout 5), termasuk backfill pihak dan alokasi bila ada data lama.
- Verifikasi browser dan uji MySQL belum dilakukan.

Berkas yang berubah:

- Migration: `2026_12_06_100001_add_aging_buckets_to_finance_settings_table`.
- Fase 4: `Settlement/{PartyLedgerService,ControlAccountSet,ReturnCreditAudit}`, `Models/Finances/FinanceSetting`.
- Laporan (baru): `app/Services/Report/Finance/{PartySide,PartyDirectory,AgingBuckets,AgingAmounts,AgingFilter,AgingBuilder,AgingReport,PartyStatementFilter,PartyStatementReport}`, `{AgingReport,PartyStatementReport}Controller`, `Concerns/ResolvesPartyReport`.
- Diubah: `FinanceConsistencyChecker`, `FinanceFilterFields`, `FinanceReportExport`, `FinanceReportNotices`, `ReportCatalog`, `DeskSeeder`, `routes/web.php`, `lang/{id,en}/report.php`, `lang/{id,en}/finances/setting.php`.
- Frontend: `Pages/Report/{Aging,PartyStatement}.jsx` beserta `.rtl.test.jsx`; `Pages/Settings/Modules/FinanceSettings.jsx` beserta test-nya.
- Test: `Report/Finance/{AgingReportTest,AgingSettlementFlowTest,PartyStatementReportTest}`, `Support/BuildsPartyReports` (baru); `Support/BuildsLedgerReports`, `FinanceReportMenuTest`, `ReportExportRecountTest` (jumlah katalog 14 menjadi 18), `ReportArrayFilterTest`.
### Putaran perbaikan 5: keputusan 6 Desember 2026 dan temuan review Task 7

- U-5-26, U-5-27, U-5-29, U-5-31 sampai U-5-34 disetujui seperti yang diterapkan; U-5-28 dan U-5-30 diubah (disetujui pemilik produk 6 Desember 2026 lewat pertanyaan langsung). Tugas lanjutan: Task 13; U-5-27 ikut selesai bersama G1b (Task 12).
- Izin buku besar (U-5-30): pencocokan akun kontrol, akun, kode jurnal, dan deskripsi hanya dikirim dengan `select` `GeneralLedger`, di halaman, ekspor, banner, pemeriksaan, dan laporan masalah.
- Kinerja: umur dihitung per kelompok 100 pihak (`PartyLedgerService::openItemsByParty`); `openItems` dan `balance` tidak berubah perilakunya.
- Termin (U-5-28): kelebihan dipangkas dari termin terakhir, bagian tak tercakup jatuh tempo pada tanggal faktur; Requirement 7.2 diperbarui. Urutan pelunasan (U-5-35, disetujui) dan sisa pembulatan di bawah 0,01 ke termin terakhir (U-5-36, diubah pemilik produk) dicatat pada putaran perbaikan 6.
- Temuan Minor: peringatan termin keadaan sekarang pada tanggal lampau, pilihan pihak dibatasi 500, pengenalan pihak diperketat.
- Verifikasi browser dan uji MySQL belum dilakukan.

Berkas: `Settlement/PartyLedgerService`, `Report/ReportAccess`, `Report/Finance/{AgingBuilder,AgingReport,FinanceConsistencyChecker,FinanceFilterFields,FinanceReportExport,PartyDirectory,PartyStatementFilter,PartyStatementReport}`, `ReportIssueController`, `lang/{id,en}/report.php`, `Pages/Report/PartyStatement.jsx` beserta test-nya, `Report/Finance/{AgingGroupingTest,PartyReportLedgerAccessTest}` (baru), `AgingReportTest`, `AgingSettlementFlowTest`, `PartyStatementReportTest`, spek, decision log.

### Putaran perbaikan 6: hasil review dan keputusan 6 Desember 2026

- U-5-35 disetujui, U-5-36 diubah, U-5-37 disetujui (requirements); pertanyaan terbuka tentang urutan pelunasan, sisa pembulatan, dan batas 500 pilihan ditutup. Tugas lanjutan: Task 14.
- `source.id` pada baris yang sumbernya jurnal dikosongkan tanpa izin Buku Besar; `PartyStatementFilter` menerima `PermissionChecker` lewat parameter (tanpa `request()` di konstruktor); tes angka tetap hasil hitungan tangan pada `AgingGroupingTest`.
- Berkas: `Finance/{AgingBuilder,PartyStatementFilter,PartyStatementReport}`, `PartyStatementReportController`, `ReportCatalog`, `Report/Finance/{AgingGroupingTest,AgingReportTest,PartyReportLedgerAccessTest}`, spek, decision log.

### Putaran 7: Task 10.1 dan 10.2, pensiun `balance_amount` (6 Desember 2026)

- Task `*` 10.2 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026). Task 10.3 TIDAK dikerjakan (menunggu dua siklus tutup bulan hijau dan persetujuan pemilik produk); hanya pembacanya didata di bawah.
- **Penulis tunggal cermin:** `StockEntryService` tidak lagi menyentuh `accounts.balance_amount`; ia hanya masih mengisi `have_transactions` akun jurnalnya (perilaku lama dipertahankan; mekanisme generik tidak menandainya pada jurnal engine di uji SQLite, dibuktikan dengan tes sementara). `AccountBalanceProjector` menulis cermin dalam `increment()` (dipakai `apply` dan `void`), `rebuild()`, dan `refreshMirror()`; semuanya di bawah kunci akun yang ada. Jalur yang tercakup: semua posting lewat `JournalService::post` (stok masuk/keluar, HPP, posting manual, penyesuaian, aset, faktur, pembayaran), reversal (jurnal biasa), void legacy dan pembatalan dokumen (`void`), serta perubahan `balance_type` (`Account::updated`). Tidak ada penulis lain `balance_amount` di `app`, `database`, atau `resources/js` (diperiksa dengan grep).
- **Tanda:** `credit` = kredit − debit, selain itu debit − kredit. Pembaruan berupa `UPDATE ... SET balance_amount = ROUND(balance_amount + tanda × selisih, 4)` per akun (bukan baca-lalu-tulis, karena MySQL REPEATABLE READ dapat membaca snapshot lama); cermin yang basi diperbaiki `rebuild`, bukan memperbaiki diri.
- **Rebuild dan rekonsiliasi:** `finance:rebuild-balances` menghitung ulang cermin dari seluruh ledger (`mirrorDifferences`/`mirrorWritten` pada `RebuildReport`, dry-run tidak menulis, idempoten). `finance:reconcile-balances` melaporkan `mirror_*` terpisah dan keluar non-nol, tanpa mengubah status proyeksi yang dipakai laporan. `finance:snapshot-balances` tetap berjalan; `difference` = `net` × tanda − `balance_amount`.
- **Tes:** `Ledger/BalanceMirrorTest` (baru, 11 tes: tanda per `balance_type`, `balance_type` kosong, reversal/void tanpa hitung ganda, rollback, kegagalan proyeksi, perubahan `balance_type`, total sebelum/sesudah dengan laporan drift lama, rebuild berentang dan akun terhapus, rekonsiliasi terpisah dari status laporan, snapshot); `AccountBalanceProjectorTest` (acak 120 langkah kini juga memeriksa cermin; hitungan pernyataan posting: satu upsert dan satu UPDATE cermin per akun jurnal); `CancelSoftDeletesLedgerTest` dan `BalanceSnapshotTest` disesuaikan dengan perilaku baru; helper `assertMirrorMatchesLedger` pada `Support/AssertsAccountBalances`.
- **Keputusan pemilik produk, 6 Desember 2026 (disetujui; alasan singkat di decision log):** (U-5-47, disetujui) tanda cermin menurut `balance_type` seperti Requirement 10.1, sehingga akun bersaldo normal kredit berbalik tanda dan DV-A (snapshot `difference`) diperbarui; semua jalur posting mengisi cermin; pembatalan dokumen mengoreksi cermin (drift F-04 bagian saldo selesai); selisih cermin membuat `finance:reconcile-balances` keluar non-nol tanpa memengaruhi status proyeksi laporan. (U-5-48, diputuskan: sembunyikan dan hapus kartu) `balance_amount` kini cermin internal yang tidak ditampilkan: `Account::$hidden`, `Account::logableFields` tanpa kolom itu, kartu dasbor "Total Saldo Account" dihapus dari `DeskSeeder` beserta migration data yang menghapus kartu lama; Requirement 10.1 diubah (maksud "tampilan existing tetap berfungsi" tidak berlaku). Keterbatasan: salinan lama di log audit tidak dapat diperbaiki.
- **Putaran perbaikan 7 (6 Desember 2026, temuan review):** `refreshMirror` menghitung dari agregasi ledger (sama dengan `rebuild`), bukan dari proyeksi; dipanggil dari `saved` karena `TreeView::updateQuietly` membuat `updated` tidak terpanggil bila induk akun ikut berubah (terbukti lewat tes `AccountController::update`). Perbandingan `balance_type` diseragamkan (`LOWER(TRIM())` di SQL, `AccountBalanceBucket::isCreditNormal` di PHP). Checklist deploy wajib ditambahkan (design.md). Putaran perbaikan 7b: Quick List dasbor tidak membaca/mengurutkan/menyaring kolom tersembunyi; `AccountController::update` mengunci baris akun lebih dulu tanpa syarat sebelum bacaan lain; migration penghapus kartu juga menghapus penugasan kartu; perbandingan `balance_type` di Buku Besar, Laba Rugi, dan Neraca diseragamkan lewat `AccountBalanceBucket::isCreditNormal`. Pemeriksaan kartu/grafik atas `balance_amount` diverifikasi setelah perbaikan terpisah digabung. Tes baru: `AccountBalanceMirrorHiddenTest` (serialisasi, show Payment Entry, daftar/tampilan Akun, kartu, log audit, migration), `Ledger/BalanceMirrorDocumentPathTest` (Payment Entry atas Purchase Invoice pada akun kredit-normal, `AccountController::update` dan penguncian `AccountTypeLock`, 'Credit'/'credit '), `Ledger/BalanceMirrorStockEntryTest` (stok masuk/batal tanpa hitung ganda); `CancelSoftDeletesLedgerTest` tidak lagi memuat bagian saldo (tetap grup known-issue hanya untuk F-04 bagian GL/SLE).
- **Inventarisasi pembaca `balance_amount` untuk keputusan Task 10.3** (tidak ada yang dipakai untuk keputusan bisnis, kuota, atau validasi; semuanya tampilan atau audit; keadaan sesudah putaran perbaikan 7):
  1. `app/Models/Finances/Account.php:22` (cast `float`) beserta `app/Traits/DataTable.php:406` (semua kolom tabel tersedia sebagai kolom daftar/penyaring "Jumlah Saldo", label `lang/{id,en}/finances/account.php:96`): tampilan dan penyaringan daftar Akun; bukan kolom bawaan di `configColumns`. Sejak U-5-48 kolom tersembunyi (tidak ada lagi di daftar/penyaring); tidak ada yang perlu diganti pada Task 10.3.
  2. `database/seeders/DeskSeeder.php:938`: kartu dasbor "Total Saldo Account" (Σ `balance_amount`). Dihapus sejak U-5-48 (seeder dan migration data); kartu pengganti (mis. saldo kas/bank dari `BalanceReader`) hanya bila diminta kelak.
  3. `app/Services/Finances/Audit/BalanceSnapshotService.php:36,63`: baseline audit Fase 0; tetap membaca kolom (Requirement 10.3), tidak perlu diganti.
  4. Migration `2025_08_29_093841_create_accounts_table.php:26` (definisi kolom) dan `2026_11_22_100001_drop_is_contra_from_accounts_table.php` (hanya penempatan kolom): tidak berperilaku.
  5. Tes dan fixture: `tests/Support/BuildsFinanceFixtures.php:111`, `PaymentEntrySubmitTest`, `StockEntrySubmitTest` (mengisi 0), karakterisasi `StockEntryPostingTest`, `PostingParityGroup2Test`, `PostingAdaptersTest`: memeriksa atau mengisi cermin.
  Kartu angka, grafik, dan filter tersimpan buatan pengguna yang memakai kolom itu tidak terlihat dari kode dan tidak dihapus migration (hanya kartu bawaan yang cocok persis); periksa di staging sebelum Task 10.3.
- Belum dilakukan: uji MySQL, verifikasi browser, dan `finance:rebuild-balances` pada DB dev (belum dimigrasi).

### Putaran 6: Task 8.1-8.2, Rekap Pajak (6 Desember 2026)

- Task `*` 8.2 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026).
- Entri menu Rekap Pajak ditambahkan (mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu); bagian Task 11.1 dan 11.2 untuk Rekap Pajak dikerjakan, sehingga Task 11 dicentang.
- U-5-38 sampai U-5-46 (requirements, bagian "Putaran 6") diputuskan pemilik produk 6 Desember 2026 (lihat putaran perbaikan 7 di bawah).
- Sesudah deploy: `db:seed` (menu). Rekap Pajak berarti hanya setelah cutover pemisahan pajak Fase 3 (`finance_tax_split_from`) diisi; sebelum itu semua faktur tampil pada blok "tidak terpisah di jurnal".
- Verifikasi browser dan uji MySQL belum dilakukan.

Berkas yang berubah:

- Laporan (baru): `app/Services/Report/Finance/{TaxSummaryFilter,TaxSummaryBuilder,TaxSummaryReport}`, `TaxSummaryReportController`.
- Diubah: `FinanceConsistencyChecker` (pemeriksaan `tax_breakdown` dan `tax_faktur`), `FinanceFilterFields`, `FinanceReportExport`, `ReportCatalog`, `ReportIssueController`, `DeskSeeder`, `routes/web.php`, `lang/{id,en}/report.php`.
- Frontend: `Pages/Report/TaxSummary.jsx` beserta `.rtl.test.jsx` (baru); `Pages/Report/Components/ReportFilterBar.jsx` (tipe `month`) beserta test-nya.
- Test: `Report/Finance/TaxSummaryReportTest` (baru); `FinanceReportMenuTest`, `ReportExportRecountTest` (jumlah katalog 18 menjadi 19), `ReportArrayFilterTest`.

### Putaran perbaikan 7: review Rekap Pajak dan keputusan 6 Desember 2026

- U-5-38 sampai U-5-46 diputuskan pemilik produk (requirements, bagian "Putaran 6"): tanggal faktur tetap; cabang menurut faktur sampai G1b; izin buku besar DAN izin faktur; Faktur Pajak Masukan ditunda (Task 15); sebab selisih ditambah retur, pembalikan jurnal, dan belum diposting; blok "tidak terpisah" memuat semua faktur yang pajaknya tidak dipisah. Temuan konteks `assignTaxInvoice` tanpa pemanggil dicatat sebagai Task 16.
- Temuan review: label sebab Faktur Pajak (I-1), pembuktian dengan mesin posting sungguhan (I-2; selisih nyata 0,01 pada valas dengan dua pajak potong, U-5-43), tanda rincian selisih (I-3), filter PPN blok Faktur Pajak sama dengan KPI (M-1), keterbatasan unclassified dan baris tanpa jurnal dicatat (M-3, M-7), tes jumlah query melewati batas potongan (M-4), tes izin hanya-pembuat pada bagian dokumen (M-5), tes batas masa pada tanggal faktur di zona non-UTC (M-6).
- Berkas: `Finance/{TaxSummaryBuilder,TaxSummaryReport,FinanceReportExport,FinanceConsistencyChecker}`, `lang/{id,en}/report.php`, `Pages/Report/TaxSummary.rtl.test.jsx`, `Report/Finance/{TaxSummaryReportTest,TaxSummaryPostingEngineTest}` (baru), spek, decision log.

### Putaran perbaikan 8: keputusan pemilik produk 6 Desember 2026 dan sisa temuan review

- U-5-43: toleransi pembulatan valas diputuskan. Faktur valas dengan W >= 2 pajak potong mendapat jatah (W - 1) satuan terkecil per jurnal; selisih dalam jatah tampil sebagai "pembulatan" dan pemeriksaan `tax_breakdown` tetap OK; rupiah, PPN, dan selisih di atas jatah tetap gagal. Mesin posting tidak diubah. Tes yang mengunci "pemeriksaan gagal" diubah menjadi OK dengan selisih tertampil; tes batas ditambahkan.
- U-5-44: sebab "belum diposting" disetujui; sebab "pembalikan jurnal" dipertegas (hanya bila pembalikan mengubah PPN masa itu; faktur yang dibalik lalu dijurnal ulang dalam masa yang sama tampil "jumlah berbeda" dan `tax_faktur` gagal). Hitungan jurnal untuk sebab itu dibatasi pada jurnal yang memuat baris PPN.
- M-b: tes batas potongan membandingkan juga isi laporan (`sections`, `faktur`, `unsplit`, `checks`) pada ukuran potongan 5 dan 100, ditambah tes dengan semua jenis selisih. M-c: Faktur Pajak pada tes mesin posting diterbitkan lewat `assignTaxInvoice`.

### Putaran perbaikan 9: review atas putaran perbaikan 8 (6 Desember 2026)

- N-1b: sebab `reversal` dikoreksi mengikuti maksud keputusan yang sama: hanya jurnal pembalik yang memicunya; jurnal asal berstatus `reversed` yang pembaliknya di bulan lain dihitung aktif pada bulan asalnya. Tes bulan asal dan bulan pembalik ditambah; requirements (U-5-44), design, dan decision log dikoreksi.
- M-1: jatah pembulatan menghitung W hanya dari komponen potong bernilai positif (tes ditambah). M-2: tes jatah untuk retur valas, jurnal pembalik valas, dan faktur pembelian valas dengan dua pajak potong (mesin posting sungguhan). M-3: dicatat di design (dua sebab pada satu faktur terjumlah menjadi satu sebab `reversal`).

### Berkas yang berubah (putaran 1: Task 1.1-1.3, 2, 3)

- Migration: `2026_12_04_100010_create_account_balances_table`, `2026_12_04_100011_create_report_ledger_line_view`.
- Model: `Finances/AccountBalance`, `Report/LedgerLineRow`.
- Ledger: `AccountBalanceProjector`, `AccountBalanceBucket`, `AccountBalanceReconciler`, `BalanceProjectionStatus`, `RebuildReport` (baru); `JournalService`, `FiscalPeriodService`, `JournalBackfillService`, `SalesInvoiceService`, `Traits/Submitable` (diubah).
- Laporan: `app/Services/Report/Finance/{BalanceReader,DateRange,FinanceBranchScope,FinanceReportFilter,TrialBalanceFilter,LedgerFilter}`.
- Perintah dan jadwal: `RebuildBalancesCommand`, `ReconcileBalancesCommand`, `routes/console.php`; `lang/{id,en}/report.php`.
- Test: `AccountSeederClassificationAuditTest`, `Ledger/AccountBalanceProjectorTest`, `Ledger/LedgerLineViewTest`, `Report/Finance/{BalanceReaderTest,FinanceReportFilterTest,ReportExporterRowsTest}`, `Support/AssertsAccountBalances` (baru); `AssetDisposalGainLossPostingTest`, `JournalRelationsTest`, `TaxSchemaTest` (diubah).
