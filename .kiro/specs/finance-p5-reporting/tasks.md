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

- [x] 1. Verifikasi dan audit
  - [x] 1.1 Baca `ReportExporter` (`csv`, `pdf`), `ReportFilter`, `ReportKpi`, `ReportConsistencyChecker`, `ReportAccess`, `ReportFilterStore`, satu controller laporan (`SalesInvoiceReportController`), halaman `Report/SalesInvoice.jsx`, dan migration view `create_report_sales_invoice_view`; tentukan kebutuhan adaptor ekspor untuk statement (hapus `[TODO]` di design)
    - _Requirements: 1.4, 11.1–11.3_
  - [x] 1.2 Audit COA aktual: setiap akun berklasifikasi `root_type`/`report_type`/`balance_type` konsisten dengan induknya; akun HPP; akun ekuitas "Laba"; laporkan anomali ke akuntan (Q-P5-3). _(Diaudit terhadap seeder dan struktur karena produksi belum punya data; anomali di design.md.)_
    - _Requirements: 4.1, 5.2_
  - [x] 1.3 Verifikasi cara pembatasan cabang diterapkan pada laporan (`DataTableScope::applyBranchFilter`, `BranchScopeCache`) dan cara menerapkannya pada query agregat non-DataTable
    - _Requirements: 7.6, 11.2_
  - [x] 1.4 Ukur ukuran `general_ledgers` di staging/produksi untuk menetapkan target kinerja realistis
    - _Requirements: 12.1_
    - **Ditutup 12 Desember 2026 atas keputusan pemilik produk (jawaban langsung di chat):** produksi belum punya data (kosong) dan data staging hanya uji coba, jadi ukuran nyata tidak ada untuk diukur. Target kerja sudah ditetapkan (U-5-52 sampai U-5-56) dan terpenuhi pada data uji 1,1 juta baris (Task 9.1 dan 9.2). Pengukuran ulang `general_ledgers` di produksi menjadi pemantauan pascarilis, bukan penghalang.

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
  - [ ] 4.5 **(Manual, staging; TIDAK BERLAKU SEKARANG, diputuskan pemilik produk 14 Desember 2026 lewat jawaban langsung di chat: produksi kosong sehingga tidak ada baseline untuk dibandingkan, preseden Fase 2 Task 1.3; dikerjakan bila produksi sudah berisi data, PRD 18.6 butir 6)** Bandingkan TB dengan baseline Fase 0 (`finance:snapshot-balances`); catat selisih dan penyebab
    - _Requirements: 10.3_

- [x] 5. Laba Rugi dan Neraca (rilis 2 — setelah D-11 / Task 1.2)
  - [x] 5.1 `FinancialStatementBuilder`: Laba Rugi (bagian pendapatan/HPP/beban/lain-lain, laba kotor/bersih, kontra, pembanding)
    - _Requirements: 4.1–4.3_
  - [x] 5.2 Neraca (as-of, Laba Berjalan virtual, Laba Ditahan Belum Ditutup, cek keseimbangan, pembanding)
    - _Requirements: 5.1–5.5_
  - [x] 5.3 Controller, halaman, rute, ekspor; konsistensi (Neraca seimbang, LR=Laba Berjalan)
    - _Requirements: 4.5, 5.5, 9.2, 11.1_
  - [x]* 5.4 Write tests unit/feature _(test dan dataset golden ada; ditinjau lewat rujukan standar (IAS 1/PSAK 1 untuk Laba Rugi dan Neraca, IAS 7/PSAK 2 untuk Arus Kas) dan praktik ERPNext/Odoo/SAP oleh pemilik produk 14 Desember 2026; keputusan: tidak menunggu akuntan karena produksi kosong, peninjauan akuntan tetap disarankan sebelum produksi berisi data (PRD 18.6); invarian golden ditambah 14 Desember 2026: aditivitas bulan, perubahan ekuitas dengan modal dan prive, jumlah cabang = gabungan, di `FinancialStatementGoldenTest` dan `CashFlowInvariantsTest`)_
    - **P-2** Neraca seimbang; **P-5** LR = Laba Berjalan; akun kontra; golden dataset lengkap (ditinjau lewat rujukan standar, bukan akuntan)
    - **Validates: Requirements 4.1–4.4, 5.1–5.4**

- [x] 6. Arus Kas (rilis 3 — setelah D-20)
  - [x] 6.1 Migration `accounts.cash_flow_category`; UI pengaturan kategori pada form Akun; daftar peringatan akun neraca belum berkategori
    - _Requirements: 6.1, 6.4_
  - [x] 6.2 Builder Arus Kas tidak langsung + rekonsiliasi Δ kas + "belum terklasifikasi"
    - _Requirements: 6.2–6.3_
  - [x]* 6.3 Write tests **P-9** pada dataset golden; akun tak berkategori muncul sebagai peringatan _(test dan dataset golden ada; ditinjau lewat rujukan standar (IAS 7, PSAK 2) dan praktik ERPNext/Odoo/SAP oleh pemilik produk 14 Desember 2026; keputusan: tidak menunggu akuntan karena produksi kosong, peninjauan akuntan tetap disarankan sebelum produksi berisi data (PRD 18.6); ditambah 14 Desember 2026: alur nyata penjualan aset, P-3 Arus Kas dengan jurnal pelepasan dan revaluasi, penyusutan = beban Laba Rugi, pengaruh kurs terhadap kas)_
    - **Validates: Requirements 6.2–6.4**
  - [x] 6.4 Tugas lanjutan: susunan penjualan aset pada Arus Kas (laba/rugi pelepasan dikeluarkan dari operasi, hasil penjualan masuk investasi; U-5-25 dan Q6) **dikerjakan 14 Desember 2026**: diputuskan pemilik produk merujuk IAS 7 par. 14, 16(b), 20(c), 21, 28 dan PSAK 2 (bukan akuntan, produksi kosong), penyajian ulang tingkat baris jurnal, baris terpisah pengaruh kurs terhadap kas, keterangan laporan diperbarui. **Diperjelas 17 Desember 2026 (pemilik produk, jawaban langsung):** penyajian ulang pelepasan hanya berlaku bila akun harga perolehan dan akumulasi yang bergerak sudah berkategori aset; tanpa kategori jurnalnya tidak dicabut dan akunnya tetap penyebab "belum terklasifikasi" (U-5-24). **Catatan ukur (Task 9.1 dan PRD 18.6):** query revaluasi `BalanceReader::journalMovements` dibatasi ke akun berkategori kas (indeks `account_id, transaction_date`) dan query pelepasan ke akun peta aset; ukur `EXPLAIN` dan waktu Arus Kas di MySQL staging saat verifikasi 18.6. Ide lanjutan: hasil pelepasan dari alokasi pembayaran faktur berbaris aset, agar investasi sama dengan uang diterima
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
  - [x] 9.1 Seed ≥1 juta baris jurnal di MySQL staging; ukur TB/Buku Besar/Neraca; optimasi indeks/query; catat hasil vs target Req. 12.1–12.3
    - **Putaran 8 (6 Desember 2026): diukur di MySQL sementara lokal (1,1 juta baris), dioptimalkan sebagian; dicentang 7 Desember 2026 setelah Task 9.2 selesai (target kerja 5 detik terpenuhi pada ukur ulang, lihat 9.2 di bawah).** Target 12.1 (hangat), 12.2, 12.3, 12.4 terpenuhi; 12.1 tanpa proyeksi di batas. Keputusan pemilik produk 6 Desember 2026 (U-5-52 sampai U-5-56): target kerja 5 detik (Buku Besar, Laba Rugi, Neraca, Arus Kas, Rekap Pajak) dan 15 detik (Umur) disetujui; Buku Besar setahun penuh dan Rekap Pajak yang masih di atas 5 detik dioptimalkan di Task 9.2; Umur ditunda sebagai tugas lanjutan; tanpa indeks baru; `LedgerEarnings::net` tetap membaca view. **Alasan 9.1 baru dicentang setelah 9.2 (keadaan 6 Desember 2026):** target 5 detik pada Buku Besar setahun penuh (halaman 1: 7,0 detik; halaman tengah: 14,9 dan 16,1 detik; tanpa filter tanggal: 14,2 detik) dan Rekap Pajak (5,8 sampai 7,4 detik) belum terpenuhi, dan Umur masih jauh di atas 15 detik; 9.1 dicentang setelah 9.2 selesai (Umur tercatat sebagai tugas lanjutan di bawah, bukan syarat centang). Hasil: bagian "Putaran 8: Task 9.1" di bawah; 9.2 selesai 7 Desember 2026 dan 9.1 dicentang bersamanya.
    - [x] 9.2 Optimasi lanjutan (keputusan pemilik produk 6 Desember 2026; **selesai 7 Desember 2026, hasil di "Task 9.2" pada bagian Putaran 8 di bawah**): bawa Buku Besar setahun penuh semua akun (halaman 1, halaman tengah, dan tanpa filter tanggal) dan Rekap Pajak ke paling lama 5 detik pada data uji 1,1 juta baris, bacaan hangat, tanpa mengubah angka, tanpa indeks baru (U-5-55), dan dengan `LedgerEarnings::net` tetap membaca view (U-5-56). Pilihan A/B/C untuk ringkasan Buku Besar yang dihitung ulang di setiap halaman (U-5-53) dinilai di sini; yang mengubah perilaku dikonfirmasi dulu. Ukur ulang dengan cara yang sama (MySQL sementara) dan catat hasilnya di bagian "Putaran 8" ini. **Hasil (7 Desember 2026, jalan berpasangan lama dan baru pada sesi yang sama, tercepat dari 3):** Buku Besar setahun semua akun halaman 1 / tengah / halaman terakhir 2,6 / 2,9 / 2,7 detik (lama 4,3 / 5,3 / 4,0), tanpa filter tanggal halaman 1 / tengah 3,6 / 3,9 detik (lama 9,1 / 11,4), Rekap Pajak 1,9 sampai 3,0 detik (lama 3,1 sampai 4,3); angka identik dengan kode lama pada 1,1 juta baris (hash hasil sama) dan pada tes kesetaraan; ringkasan Buku Besar tetap dihitung ulang di tiap halaman (pilihan C; A dan B tidak diperlukan, lihat U-5-53).
    - [ ] Tugas lanjutan, ditunda (pantau dulu; keputusan pemilik produk 6 Desember 2026): Umur Piutang/Utang ke paling lama 15 detik pada 4.000 pelanggan dan 97 ribu faktur (U-5-54). Bila pemakaian nyata menunjukkan perlu: laporan latar belakang untuk data besar lebih dulu, lalu ringkasan umur per pihak yang diperbarui saat posting dan pelunasan bila umur sering dibuka.
    - _Requirements: 12.1–12.3_
    - Hasil putaran 8 untuk keempat catatan di bawah: Buku Besar setahun semua akun 340 ribu baris: ringkasan seluruh populasi saja 2,5 sampai 4,4 detik per halaman (tetap dihitung ulang; U-5-53), sedangkan halaman 1 penuh 7,0 detik (angka yang sama dengan "6 sampai 7 detik" di U-5-53): baris halaman diurutkan per akun sehingga halaman 1 turun dari 23 menjadi 7 detik; `LedgerEarnings::net` 1,0 sampai 1,6 detik per pembanding; umur piutang 77 sampai 139 detik (sebelum perbaikan 77 sampai 132; tidak berubah berarti) dan Rekap Pajak 5,8 sampai 7,4 detik (dari 10 sampai 17).
    - Yang wajib diukur (catatan putaran 2): Buku Besar menjumlahkan seluruh populasi filter pada **setiap halaman** (ringkasan per akun, saldo awal, pemeriksaan terhadap Neraca Saldo, dan mutasi sebelum baris pertama halaman); bila melewati target, simpan ringkasannya antar halaman atau hitung dari proyeksi
    - Yang wajib diukur (putaran 6): Rekap Pajak membaca per faktur dengan `EXISTS` pada `journals` dan `general_ledgers` (rekonsiliasi Faktur Pajak dan blok faktur tidak terpisah) dan menggabungkan view dengan `sales_invoices`/`purchase_invoices` untuk sisi dan cabang; belum diukur pada data besar maupun di MySQL. Pembacaan dilakukan per potongan 500 dokumen, jadi memori terbatas tetapi waktu naik sebanding jumlah faktur satu masa
    - Yang wajib diukur (putaran 5): umur piutang/utang memanggil `PartyLedgerService::openItems` untuk **setiap pihak** pada setiap permintaan halaman dan ekspor, dan `openItems` memuat seluruh dokumen pihak yang masih bersaldo pada buku besar (termasuk invoice lunas) sebelum menyaringnya. Pihak dengan sangat banyak dokumen atau jumlah pihak yang besar dapat melewati target; bila begitu, tambah pembacaan per kelompok pihak di layanan. Ekspor umur juga menahan satu baris teragregasi per pihak (beserta baris mata uang asingnya) di memori; bila jumlah pihak membuatnya terlalu besar, alirkan baris dan pindahkan KPI serta pencocokan ke putaran pertama
    - Yang wajib diukur (putaran 7): posting kini menjalankan satu `UPDATE accounts` cermin `balance_amount` per akun jurnal di samping satu upsert proyeksi; ikut dalam ukuran overhead Req. 12.3 (≤10%)
    - Yang wajib diukur (putaran 3): pembanding `LedgerEarnings::net` (Laba Rugi dan Neraca) menjumlahkan langsung dari view tanpa proyeksi. Bila rentang tanpa awal (Laba Rugi tanpa tahun fiskal yang mencakup hari ini, atau hanya tanggal akhir), seluruh riwayat akun laba rugi dipindai pada setiap permintaan, per kolom

- [x] 10. Pensiun `balance_amount` sebagai sumber (10.1 dan 10.2 selesai putaran 7; 10.3 selesai 12 Desember 2026)
  - [x] 10.1 Hapus mutasi langsung `balance_amount` di `StockEntryService` (~572–639); `AccountBalanceProjector` memperbarui cermin dalam transaksi posting
    - _Requirements: 10.1_
    - Selesai putaran 7 (6 Desember 2026); lihat catatan putaran 7.
  - [x]* 10.2 Write tests: total saldo per akun sebelum/sesudah migrasi sama (selisih drift lama dilaporkan); tampilan akun existing tetap benar
    - **Validates: Requirements 10.1, 10.4**
  - [x] 10.3 **(Diputuskan pemilik produk 12 Desember 2026: syarat "dua siklus tutup bulan hijau" tidak berlaku)** ganti pembaca `balance_amount` ke `BalanceReader`, tandai kolom deprecated
    - _Requirements: 10.2_
    - **Selesai 12 Desember 2026 (putaran 19, keputusan pemilik produk).** Inventarisasi pembaca (catatan putaran 7) diperiksa ulang dengan grep `balance_amount` di `app`, `resources/js`, `database`, dan tes: tidak ada pembaca tampilan, laporan, atau keputusan yang tersisa (daftar/penyaring Akun, kartu dasbor, serialisasi, dan log audit sudah dilepas lewat U-5-48), jadi tidak ada kode tampilan yang perlu dialihkan; semua laporan sudah memakai `BalanceReader`. Yang tersisa dibiarkan sengaja karena BUKAN sumber angka: penulis cermin `AccountBalanceProjector`, rebuild/rekonsiliasi (cermin dibandingkan dengan ledger), baseline `BalanceSnapshotService` (Requirement 10.3: membandingkan baseline lama dengan proyeksi baru), cast dan `$hidden` model Akun, serta migration dan tes. Kolom ditandai deprecated lewat docblock `Account` (tanpa migration; kolom tidak dihapus). Tes baru `Report/Finance/BalanceMirrorNotASourceTest` (cermin diubah sengaja: `BalanceReader` tetap benar, rekonsiliasi melaporkan selisih cermin; serialisasi Akun tanpa cermin).

- [x] 11. Antarmuka, terjemahan, dan menu
  - [x] 11.1 Halaman `Report/*` untuk seluruh laporan (filter, KPI/ringkasan, tabel/pohon, banner lag & konsistensi, ekspor, laporkan masalah) mengikuti pola halaman laporan existing; `.rtl.test.jsx` per halaman
    - _Requirements: 11.1, 11.3, 11.5_
  - [x] 11.2 Entri menu/desk laporan keuangan; izin; kunci terjemahan `lang/id` & `lang/en` (`report.finance.*`, `report_rows`); `LocaleKeysTest` hijau
    - _Requirements: 11.2, 11.4–11.5_
    - Sebagian sudah dikerjakan (5 dan 6 Desember 2026): entri menu, izin, dan terjemahan Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Umur Piutang/Utang, dan Buku Besar Pelanggan/Pemasok. Rekap Pajak dikerjakan pada putaran 6 (6 Desember 2026): halaman `Report/TaxSummary` beserta `.rtl.test.jsx`, entri menu, izin, dan terjemahan id/en (`LocaleKeysTest` hijau). Seluruh halaman laporan keuangan pada Requirement 11.1 kini ada dan punya test frontend, jadi task ini dicentang; verifikasi browser belum dilakukan

- [x] 12. Checkpoint akhir Fase 5 (ditutup dengan catatan 12 Desember 2026; lihat "Status penutupan" di bawah)
  - Jalankan `php artisan test --compact tests/Feature/Report tests/Feature/Finances tests/Unit` + test frontend yang disentuh
  - Setelah semua task: `vendor/bin/pint --dirty --format agent`, `npm run lint`, `graphify update .`
  - Prasyarat rilis laporan per cabang (G1b, diputuskan 6 Desember 2026): **TUGAS KHUSUS dengan spek tersendiri** untuk mengisi cabang pada jurnal posting otomatis (faktur, pembayaran, pengiriman/penerimaan barang, stok, aset, reklasifikasi alokasi) selesai sebelum laporan per cabang dipakai pengguna; perilaku posting tidak diubah di Fase 5. U-5-27 (cabang pada buku besar pihak) ikut selesai bersama tugas ini. **Diperbarui oleh G1b (10 Desember 2026):** spek `finance-g1b-journal-branch` mengerjakannya (posting baru bercabang, backfill, peringatan G1 bersyarat, U-5-27 dan U-5-39 disesuaikan); staging dan checkpoint G1b (Task 8.2 dan 9 di spek itu) masih menunggu
  - Exit criteria: P-1…P-10 hijau; keputusan D-11/D-19/D-20 terdokumentasi. **Diubah 12 Desember 2026 (pemilik produk, produksi kosong):** "rekonsiliasi `account_balances` nol selisih di staging", "TB cocok dengan baseline (selisih terklasifikasi)", dan "laporan ditinjau akuntan" tidak lagi menahan checkpoint; ketiganya menjadi daftar periksa pascadeploy (PRD 18.6 butir 6) yang wajib selesai sebelum penegakan periode dihidupkan di produksi
  - **Status penutupan (12 Desember 2026, pemilik produk menjawab langsung di chat "Tutup dengan catatan"; alasan: produksi kosong dan tidak ada data nyata untuk direkonsiliasi):** Task 12 DICENTANG sebagai checkpoint dengan catatan jujur. **Terbukti:** P-1 sampai P-10 hijau di tes otomatis (SQLite), suite penuh (PHPUnit shard dan Vitest) hijau di CI pada PR yang merged ke `feat/finance-engine`, D-11/D-19/D-20 terdokumentasi, Task 10.3 dan tugas lanjutan 13 sampai 16 selesai. **BELUM terbukti:** TB terhadap baseline Fase 0 dan rekonsiliasi `account_balances` di staging (Task 4.5), peninjauan akuntan atas golden test (5.4, 6.3) dan susunan penjualan aset pada Arus Kas (6.4; **diperbarui 14 Desember 2026:** 5.4, 6.3, dan 6.4 dikerjakan dan dicentang berdasarkan rujukan standar IAS 7 dan PSAK 2 oleh pemilik produk; peninjauan akuntan tetap disarankan), ukur kinerja di MySQL staging (hanya diukur sebagian pada MySQL sementara lokal; Umur Piutang/Utang di atas target 15 detik dan ditunda), uji MySQL, verifikasi browser. Bukti itu DIALIHKAN ke daftar periksa pascadeploy (PRD 18.6 butir 4, 6, dan 9). **Task 4.5 TETAP `[ ]`** (manual), begitu pula butir tugas lanjutan Umur Piutang/Utang; semula (12 Desember 2026) 6.4 juga `[ ]` serta 5.4 dan 6.3 `[-]`, kini `[x]` sejak 14 Desember 2026 (lihat catatan di atas); induk Task 4 tetap `[ ]`. **Syarat sebelum penegakan periode dihidupkan di produksi:** seluruh butir wajib 18.6 selesai dan hasilnya dicatat. Prasyarat G1b (cabang pada jurnal otomatis) ditutup terpisah (PRD 18.3 butir 4).
  - Ensure all tests pass, ask the user if questions arise.

- [x] 13. Tugas lanjutan: termin otomatis dihitung dari tanggal faktur (U-5-29, disetujui pemilik produk 6 Desember 2026)
  - Perbaiki `SalesInvoiceService::submit` dan `PurchaseInvoiceService::submit` agar jatuh tempo termin otomatis dihitung dari tanggal faktur, bukan dari waktu pengajuan; mengubah perilaku dokumen, jadi tidak dikerjakan di putaran 5
  - **Selesai 10 Desember 2026.** `InvoiceDefaultDueDate` (hari faktur zona perusahaan + 30 hari, pukul 12.00 zona perusahaan) dipakai kedua `submit`. Penelusuran: hanya dua tempat itu yang membuat termin otomatis (termin template dihitung di frontend dari tanggal faktur; SO/PO, Payment Entry, dan receipt tidak membuat jadwal; `Submitable::amend()` hanya menyalin baris termin dokumen asal), jadi tidak ada pemanggil lain yang sengaja memakai waktu pengajuan. Jadwal isian pengguna tidak disentuh, nominal dan pembulatan tidak berubah, dan dokumen yang sudah diajukan tidak dihitung ulang (tanpa migrasi data; produksi belum punya data). Tes: `InvoiceAutoPaymentScheduleTest` (tanggal lampau/hari ini/mendatang, tepi hari WIB dan zona di belakang UTC, jadwal manual, pengajuan ulang, pembayaran), `AgingReportTest` (umur dari jatuh tempo yang benar, piutang dan utang). Penelusuran tes (kata "Auto generated", `addDays(30)`, dan asersi `due_date`) tidak menemukan tes lama yang mengasumsikan jatuh tempo dari waktu pengajuan, dan tidak ada asersi lama yang diubah. Tes frontend: kasus termin berjenjang dari tanggal faktur pada `documentDefaults.test.js` (termin template dihitung di frontend). **Tindak lanjut review (10 Desember 2026, disetujui pemilik produk):** saat faktur ditolak, termin otomatis yang belum tersentuh dibuang (`InvoiceDefaultDueDate::discardUntouched` dari `onRejected` SI dan PI; syarat ketat: tepat satu baris, deskripsi otomatis faktur itu, porsi 100, belum dibayar atau dikreditkan), jadi pengajuan ulang sesudah tanggal diubah menghitung dari tanggal baru; jadwal isian pengguna, lebih dari satu baris, dan baris terbayar tidak dihapus (tes per sisi). **Batas yang diketahui:** `Submitable::amend()` (dipanggil `Controller::amend`) menyalin semua baris termin termasuk termin otomatis, sehingga revisi yang tanggalnya diubah tetap memakai jatuh tempo lama, termasuk bila revisi itu ditolak: salinan berkode dokumen asal tidak dibuang (kode revisi berbeda dari kode pada deskripsi salinan); amend sengaja tidak diubah (keputusan pemilik produk 10 Desember 2026) dan dikunci tes

- [x] 14. Tugas lanjutan: pencarian pihak di server pada filter buku besar pihak (U-5-37, disetujui pemilik produk 6 Desember 2026)
  - Ganti pilihan pihak yang dibatasi 500 dengan pencarian di server, agar pihak yang tidak punya tagihan terbuka dan berada di luar 500 pertama dapat dibuka dari filter; perlu pekerjaan antarmuka (isian filter bertipe pencarian)
  - Selesai 10 Desember 2026: `PartySearch` (id dan nama, maksimum 20 hasil, kata kunci 100 karakter dan di-escape), rute JSON `reports.customerStatement.parties` dan `reports.supplierStatement.parties` pada `PartyStatementReportController` (izin laporan, izin `select` modul pihak, batas cabang lewat `FinanceBranchScope`, 403 seragam, `throttle:120,1`), isian `party_id` bertipe `search` pada `FinanceFilterFields::partyStatement` (konstanta `PARTY_OPTION_LIMIT` dan teks `party_limited` dihapus), `Select` mendapat mode `remote` dan `ReportFilterBar` memakainya. Himpunan pihak sama dengan pilihan lama (baris buku besar pada cabang efektif). Customer dan Supplier tidak punya kolom kode, jadi pencarian hanya menurut nama. Batas yang diketahui (menunggu pemilik produk, bukan bagian spek): sesudah memilih pihak baru dari hasil pencarian, isian sempat menampilkan nama pihak lama sampai halaman selesai dimuat. Catatan untuk pengukuran kinerja (Task 9.1, bukan regresi): subquery `general_ledgers` kini dijalankan per ketikan (sesudah jeda 300 ms); indeks `partyable_index` (`partyable_type`, `partyable_id`) ada, tetapi `branch_id` tidak tercakup indeks itu, sama dengan query pilihan lama; ukur pada data ≥1 juta baris. Tes: `PartySearchTest` (baru), `PartyStatementReportTest` (asersi batas 500 diganti pencarian), `ReportFilterBar.search.rtl.test.jsx`, `Select.rtl.test.jsx` (mode remote)

- [x] 15. Tugas lanjutan: rekonsiliasi Faktur Pajak Masukan (pembelian) pada Rekap Pajak (U-5-44, ditunda atas keputusan pemilik produk 6 Desember 2026)
  - Rekap Pajak hanya merekonsiliasi Faktur Pajak keluaran (faktur penjualan, Requirement 8.2). Tambahkan rekonsiliasi `tax_invoice_ppn_amount` faktur pembelian (`recordTaxInvoice`) dengan PPN masukan di jurnal, dengan himpunan sebab yang sama
  - **Selesai 11 Desember 2026 (diimplementasikan; butir (a) sampai (e) U-5-57 DIPUTUSKAN dan disetujui pemilik produk 12 Desember 2026).** `TaxSummaryBuilder::faktur()` menerima sisi (`SIDE_PURCHASE`): tabel `purchase_invoices`, PPN Masukan = debit dikurangi kredit baris PPN penambah, himpunan sebab, tanggal faktur, dan cabang faktur sama dengan sisi penjualan; `groups()` mengembalikan `inputFakturSources` (id faktur pembelian ber-PPN, dibaca bersama baris pajak). `TaxSummaryReport` mengirim `fakturInput` (null tanpa izin Purchase Invoice) dan pemeriksaan `tax_faktur_input` (`FinanceConsistencyChecker::taxFakturInput`, kunci masuk `KEYS`; laporan masalahnya digerbangi izin Purchase Invoice di `ReportIssueController`). Ekspor memuat blok yang sama; halaman memakai komponen `Faktur` dengan `scope="faktur_input"`; teks `report.finance.tax_summary.faktur_input.*` dan `report.finance.check.tax_faktur_input.*` (id dan en). Perhitungan sisi keluaran tidak berubah. Tes: `TaxSummaryInputFakturTest` (baru), `TaxSummary.rtl.test.jsx`

- [x] 16. Tugas lanjutan: aksi penerbitan Faktur Pajak di antarmuka (temuan review Rekap Pajak, 6 Desember 2026). **Keputusan pemilik produk 11 Desember 2026: buat; spek disusun** di `.kiro/specs/finance-tax-invoice-issue/` (penerbitan Faktur Pajak Keluaran pada Sales Invoice dan pencatatan Faktur Pajak Masukan pada Purchase Invoice). U-FP-1 sampai U-FP-17 diputuskan pemilik produk 11 Desember 2026 (nomor diketik dari Coretax, pembatalan dan penggantian dicatat mengikuti mekanisme Coretax, cabang aktif, sisanya sesuai rekomendasi); U-FP-18 (tanggal dan nomor pengganti) menunggu akuntan. **Selesai 12 Desember 2026 (PR 390 merged; review independen tanpa temuan Critical/Important tersisa)**; Task 15 (rekonsiliasi Faktur Pajak Masukan) selesai di PR 391
  - (Catatan 18 Desember 2026: `assignTaxInvoice` dan `recordTaxInvoice` dihapus, pemilik produk menyetujui; penerbitan lewat `TaxInvoice\*TaxInvoiceService`.) `SalesInvoiceService::assignTaxInvoice` tidak punya pemanggil pada rute atau controller mana pun, jadi di produksi `tax_invoice_ppn_amount` tidak pernah terisi dan semua faktur penjualan tampil "Faktur Pajak belum diterbitkan" pada Rekap Pajak. Hal yang sama untuk pembelian (`recordTaxInvoice`). Task 15 tetap terpisah menurut rekomendasi U-FP-15 spek itu

## Catatan

- Fase 6 menambah jurnal penutup dan status periode; Neraca/Laba Berjalan sudah disiapkan agar tetap benar sebelum dan sesudah penutupan (Req. 5.2).
- Jangan menduplikasi query sub-ledger di laporan; gunakan `PartyLedgerService`.
- Task 1.1: `ReportExporter` cocok untuk baris objek, jadi adaptor tidak dibuat. Task 4/5 harus menangani nomor akun bertitik (`1251.1`) yang diformat sebagai angka oleh exporter.
- Task `*` 2.5, 2.6, dan 3.3 dikerjakan (disetujui pemilik produk lewat arahan "lakukan test", 4 Desember 2026).
- Task 1.4 (ukur `general_ledgers` di staging) ditutup 12 Desember 2026 atas keputusan pemilik produk (produksi kosong; target kerja terpenuhi pada data uji 1,1 juta baris); pengukuran ulang di produksi menjadi pemantauan pascarilis.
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

- Task `*` 5.4 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026). Dataset golden dibuat di `FinancialStatementGoldenTest` dengan angka hitungan manual dan **belum ditinjau akuntan**; karena itu 5.4 dan induk Task 5 belum dicentang. **Diperbarui 14 Desember 2026:** ditinjau lewat rujukan standar oleh pemilik produk; 5.4 dan Task 5 dicentang.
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

- Task `*` 6.3 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026). Angka golden Arus Kas (`FinancialStatementGoldenTest`) dihitung manual dan **belum ditinjau akuntan**; karena itu 6.3 dan induk Task 6 belum dicentang. **Diperbarui 14 Desember 2026:** ditinjau lewat rujukan standar oleh pemilik produk; angka golden operasi 8.300 dan investasi 3.800; 6.3, 6.4, dan Task 6 dicentang.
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

- G1: peringatan laporan per cabang pada kelima laporan keuangan (halaman, PDF, CSV Arus Kas), sesudah diverifikasi lewat test. Pembayaran ternyata juga tanpa cabang; kata "pembayaran" pada teks disetujui pemilik produk 6 Desember 2026. **Diperbarui oleh G1b (10 Desember 2026):** peringatan menjadi bersyarat dengan jumlah jurnal, ditambah keterangan revaluasi dan peringatan alokasi lintas cabang (U-G1b-13), serta peringatan saldo awal untuk laporan bersaldo awal (U-G1b-19) dan penghapusan `statement_branch` pada buku besar pihak (U-G1b-20, U-G1b-21), semuanya disetujui pemilik produk 10 Desember 2026.
- G1b: pengisian cabang pada jurnal otomatis dicatat sebagai tugas khusus (Task 12, design Rollout 8). Dikerjakan di spek `finance-g1b-journal-branch` (10 Desember 2026; posting, backfill, dan laporan selesai di kode; staging menunggu).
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

- U-5-26, U-5-27, U-5-29, U-5-31 sampai U-5-34 disetujui seperti yang diterapkan; U-5-28 dan U-5-30 diubah (disetujui pemilik produk 6 Desember 2026 lewat pertanyaan langsung). Tugas lanjutan: Task 13 (selesai 10 Desember 2026); U-5-27 ikut selesai bersama G1b (Task 12; diperbarui 10 Desember 2026: peringatan bersyarat dan `statement_branch` diganti peringatan alokasi lintas cabang).
- Izin buku besar (U-5-30): pencocokan akun kontrol, akun, kode jurnal, dan deskripsi hanya dikirim dengan `select` `GeneralLedger`, di halaman, ekspor, banner, pemeriksaan, dan laporan masalah.
- Kinerja: umur dihitung per kelompok 100 pihak (`PartyLedgerService::openItemsByParty`); `openItems` dan `balance` tidak berubah perilakunya.
- Termin (U-5-28): kelebihan dipangkas dari termin terakhir, bagian tak tercakup jatuh tempo pada tanggal faktur; Requirement 7.2 diperbarui. Urutan pelunasan (U-5-35, disetujui) dan sisa pembulatan di bawah 0,01 ke termin terakhir (U-5-36, diubah pemilik produk) dicatat pada putaran perbaikan 6.
- Temuan Minor: peringatan termin keadaan sekarang pada tanggal lampau, pilihan pihak dibatasi 500, pengenalan pihak diperketat.
- Verifikasi browser dan uji MySQL belum dilakukan.

Berkas: `Settlement/PartyLedgerService`, `Report/ReportAccess`, `Report/Finance/{AgingBuilder,AgingReport,FinanceConsistencyChecker,FinanceFilterFields,FinanceReportExport,PartyDirectory,PartyStatementFilter,PartyStatementReport}`, `ReportIssueController`, `lang/{id,en}/report.php`, `Pages/Report/PartyStatement.jsx` beserta test-nya, `Report/Finance/{AgingGroupingTest,PartyReportLedgerAccessTest}` (baru), `AgingReportTest`, `AgingSettlementFlowTest`, `PartyStatementReportTest`, spek, decision log.

### Putaran perbaikan 6: hasil review dan keputusan 6 Desember 2026

- U-5-35 disetujui, U-5-36 diubah, U-5-37 disetujui (requirements); pertanyaan terbuka tentang urutan pelunasan, sisa pembulatan, dan batas 500 pilihan ditutup. Tugas lanjutan: Task 14 (selesai 10 Desember 2026).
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

- U-5-38 sampai U-5-46 diputuskan pemilik produk (requirements, bagian "Putaran 6"): tanggal faktur tetap; cabang menurut faktur sampai G1b (diperbarui oleh G1b, 10 Desember 2026: bagian jurnal menurut cabang baris jurnal, bagian faktur tetap menurut cabang faktur; U-5-39); izin buku besar DAN izin faktur; Faktur Pajak Masukan ditunda (Task 15); sebab selisih ditambah retur, pembalikan jurnal, dan belum diposting; blok "tidak terpisah" memuat semua faktur yang pajaknya tidak dipisah. Temuan konteks `assignTaxInvoice` tanpa pemanggil dicatat sebagai Task 16.
- Temuan review: label sebab Faktur Pajak (I-1), pembuktian dengan mesin posting sungguhan (I-2; selisih nyata 0,01 pada valas dengan dua pajak potong, U-5-43), tanda rincian selisih (I-3), filter PPN blok Faktur Pajak sama dengan KPI (M-1), keterbatasan unclassified dan baris tanpa jurnal dicatat (M-3, M-7), tes jumlah query melewati batas potongan (M-4), tes izin hanya-pembuat pada bagian dokumen (M-5), tes batas masa pada tanggal faktur di zona non-UTC (M-6).
- Berkas: `Finance/{TaxSummaryBuilder,TaxSummaryReport,FinanceReportExport,FinanceConsistencyChecker}`, `lang/{id,en}/report.php`, `Pages/Report/TaxSummary.rtl.test.jsx`, `Report/Finance/{TaxSummaryReportTest,TaxSummaryPostingEngineTest}` (baru), spek, decision log.

### Putaran perbaikan 8: keputusan pemilik produk 6 Desember 2026 dan sisa temuan review

- U-5-43: toleransi pembulatan valas diputuskan. Faktur valas dengan W >= 2 pajak potong mendapat jatah (W - 1) satuan terkecil per jurnal; selisih dalam jatah tampil sebagai "pembulatan" dan pemeriksaan `tax_breakdown` tetap OK; rupiah, PPN, dan selisih di atas jatah tetap gagal. Mesin posting tidak diubah. Tes yang mengunci "pemeriksaan gagal" diubah menjadi OK dengan selisih tertampil; tes batas ditambahkan.
- U-5-44: sebab "belum diposting" disetujui; sebab "pembalikan jurnal" dipertegas (hanya bila pembalikan mengubah PPN masa itu; faktur yang dibalik lalu dijurnal ulang dalam masa yang sama tampil "jumlah berbeda" dan `tax_faktur` gagal). Hitungan jurnal untuk sebab itu dibatasi pada jurnal yang memuat baris PPN.
- M-b: tes batas potongan membandingkan juga isi laporan (`sections`, `faktur`, `unsplit`, `checks`) pada ukuran potongan 5 dan 100, ditambah tes dengan semua jenis selisih. M-c: Faktur Pajak pada tes mesin posting diterbitkan lewat `assignTaxInvoice`.

### Putaran perbaikan 9: review atas putaran perbaikan 8 (6 Desember 2026)

- N-1b: sebab `reversal` dikoreksi mengikuti maksud keputusan yang sama: hanya jurnal pembalik yang memicunya; jurnal asal berstatus `reversed` yang pembaliknya di bulan lain dihitung aktif pada bulan asalnya. Tes bulan asal dan bulan pembalik ditambah; requirements (U-5-44), design, dan decision log dikoreksi.
- M-1: jatah pembulatan menghitung W hanya dari komponen potong bernilai positif (tes ditambah). M-2: tes jatah untuk retur valas, jurnal pembalik valas, dan faktur pembelian valas dengan dua pajak potong (mesin posting sungguhan). M-3: dicatat di design (dua sebab pada satu faktur terjumlah menjadi satu sebab `reversal`).

### Putaran perbaikan review Task 9.1 (6 Desember 2026)

Review independen menemukan hanya temuan Minor; semuanya dikerjakan tanpa mengubah perilaku laporan, dan tanpa ukuran ulang (tidak memakai MySQL). M-1: design `movementBefore` dikoreksi (hanya ganti nama, tetap perbandingan tuple). M-2: klaim "masing-masing punya tes kesetaraan" dijadikan jujur (hanya Buku Besar); tes Rekap Pajak untuk faktur yang di-soft-delete ditambah. M-3: tes daftar pihak umur memakai acuan mandiri. M-4: konstanta bersama `InListLimit` (1.000 kunci utama, 5.000 lainnya; angka tidak diubah). M-5: dokumen Umur dinyatakan jujur (manfaat waktu belum terbukti) beserta alasan `forceIndex` diterima dan `JOIN_ORDER` ditolak. M-6: angka halaman tengah Buku Besar (14,9 dan 16,1 detik) dan ringkasan 2,5 sampai 4,4 detik terhadap halaman 7 detik diseragamkan. M-7: butir 6 Requirement 12 dijadikan catatan. Keputusan pemilik produk U-5-52 sampai U-5-56 dicatat (requirements, design, decision log); Task 9.2 dan tugas lanjutan Umur ditambahkan di atas.

### Putaran 8: Task 9.1, kinerja di MySQL sementara lokal (6 Desember 2026)

**Hasil: Task 9.1 belum dicentang.** Requirement 12.1 (dengan proyeksi, bacaan hangat), 12.2, 12.3, dan 12.4 terpenuhi. Requirement 12.1 tanpa proyeksi berada di batas (9 sampai 17 detik terhadap batas 15). Beberapa laporan melewati target kerja (U-5-52, disetujui pemilik produk 6 Desember 2026): Buku Besar setahun penuh semua akun dan Rekap Pajak (dioptimalkan di Task 9.2), dan terutama Umur Piutang/Utang (ditunda sebagai tugas lanjutan). Keputusan U-5-52 sampai U-5-56: requirements "Putaran 8". Tidak ada perubahan perilaku posting dan tidak ada migration baru.

**Cara ukur dan asumsi**

- Mesin: Windows 11, RAM 8 GB dengan sisa sekitar 200 MB dan banyak proses lain; MySQL 8.0.45 lokal sementara (datadir di folder sementara, port 33999, `innodb_buffer_pool_size` 1 GB, tanpa binlog, `innodb_flush_log_at_trx_commit=2`), PHP 8.4. Data dan indeks `general_ledgers` 1,1 GB, jadi buffer pool lebih kecil dari data dan bacaan pertama ("dingin") berat. Sisa disk 3 GB. **Angka bersifat pesimistis dan berfluktuasi sampai dua kali pada kode yang tidak berubah** (contoh: Neraca Saldo tanpa proyeksi 9, 15, dan 21 detik pada tiga sesi). Karena itu tabel memakai "tercepat dari 3 kali jalan" dan, untuk kode yang diubah, jalan berpasangan (kode lama dan baru berurutan pada sesi yang sama).
- Diukur pada lapisan layanan (`TrialBalanceReport::build`, `GeneralLedgerReport::page/summary/export`, dan seterusnya) sebagai pengguna cabang utama; tidak termasuk middleware, render Inertia, dan pembuatan PDF. Skrip pengisi dan pengukur ada di folder sementara, bukan di repo.
- Data buatan (pengisi massal berpotongan, bukan lewat service posting; urutan waktu mengikuti tanggal): **1.097.078 baris `general_ledgers`**, 407.164 jurnal (99% `posted`, 0,6% `reversed` dengan jurnal pembalik, 0,4% `voided` dengan baris soft-delete), 996 akun (bagan bawaan ditambah sekitar 950 akun, sebaran Zipf), 4 tahun fiskal (2023 sampai 2026, 48 periode bulanan), 5 cabang (baris jurnal otomatis tanpa cabang seperti G1, jurnal manual berpecah menurut cabang), 4.000 pelanggan dan 1.200 pemasok (Zipf; pelanggan terbesar 6.078 baris, pemasok 4.414), 97.501 faktur penjualan, 52.001 faktur pembelian, 107.250 Payment Entry, 101.890 alokasi, 110.348 termin. USD 6% (penjualan) dan 10% (pembelian); 70% faktur penjualan bernomor Faktur Pajak; 3% penjualan dan 5% pembelian tanpa baris pajak (tidak dipisah); 5% pembayaran berupa uang muka; sekitar 35% faktur masih terbuka. Debit sama dengan kredit per jurnal (diperiksa), proyeksi `account_balances` 126.897 kelompok dibangun `finance:rebuild-balances` (62 detik) dan lolos `finance:reconcile-balances` (50 detik).
- **Tidak ada pada data**: retur dan nota kredit, jurnal legacy tak seimbang, pembalikan jurnal faktur, pembatalan legacy atas faktur, kurs pembayaran valas berbeda dari kurs faktur. Hasil Umur dan Rekap Pajak pada data nyata dengan hal-hal itu dapat berbeda.

**Hasil terhadap target Requirement 12**

| Butir | Hasil | Status |
|---|---|---|
| 12.1 Neraca Saldo setahun dari proyeksi, paling lama 3 detik | 1,2 detik hangat (sampai 1,9 saat mesin berat); bacaan pertama 5,6 sampai 7,4 detik karena buffer pool lebih kecil dari data; 17 query, 0,66 juta baris dibaca, memori 36 MB | Terpenuhi (hangat) |
| 12.1 tanpa proyeksi, paling lama 15 detik dan ada peringatan | Setahun 9,1 detik (tercepat), 15 sampai 17 detik saat mesin berat (pertama 20 sampai 26); jalur ini membaca seluruh riwayat lewat view (2,59 juta baris dibaca); peringatan proyeksi sudah tampil | Di batas |
| 12.2 paginasi dan ekspor tanpa memuat seluruh baris | Memori puncak 38 sampai 64 MB pada semua laporan keuangan (160 sampai 180 MB pada Umur dan Rekap Pajak yang menahan satu kelompok dokumen); ekspor 49.435 baris 60 MB. Tidak tumbuh bersama jumlah baris | Terpenuhi |
| 12.3 overhead proyeksi paling banyak 10% | 1,9% (jurnal 3 baris) dan 1,2% (jurnal 8 baris); `apply()` rata-rata 4,8 dan 5,9 ms terhadap posting 258 dan 504 ms. Cara ukur: 150 `JournalService::post()` per ukuran jurnal, tiap kali `apply()` dijalankan ulang dalam transaksi yang digulung untuk mengukur biayanya; overhead = apply / (posting - apply) | Terpenuhi |
| 12.4 migration aditif dengan `down()` | Seluruh 281 migration berjalan dari nol di MySQL; keenam migration Fase 4 dan 5 (`account_balances`, view, `cash_flow_category`, `aging_buckets`, dan dua milik Fase 4) di-rollback lalu dijalankan lagi tanpa galat; `up()` view dan `account_balances` dijalankan dua kali berturut-turut tanpa galat (idempoten) | Terpenuhi |

**Hasil terhadap target kerja (U-5-52, disetujui pemilik produk 6 Desember 2026)**; untuk kode yang tidak berubah angkanya tercepat dari seluruh sesi ukur

| Laporan | Sekarang (tercepat, detik) | Target kerja | Status |
|---|---|---|---|
| Buku Besar halaman 1, setahun semua akun (340 ribu baris) | 7,0 (sebelumnya 23) | 5 | Belum |
| Buku Besar halaman tengah, setahun semua akun | 14,9 (jalan berpasangan, memuat satu ringkasan tambahan) dan 16,1 (sesi seluruh skenario, `gl.year_pmid`); sebelumnya 74,6 dan 65,4 | 5 | Belum |
| Buku Besar tanpa filter tanggal (1,1 juta baris) | 14,2 (sebelumnya gagal: ruang disk sementara habis) | 5 | Belum |
| Buku Besar satu bulan, semua akun | 2,5 | 5 | Terpenuhi |
| Buku Besar satu akun terbesar (49 ribu baris), halaman 1 dan tengah | 1,6 dan 3,3 | 5 | Terpenuhi |
| Buku Besar filter pihak | 0,4 | 5 | Terpenuhi |
| Ekspor Buku Besar satu akun setahun (49.435 baris) | 29 (sebelumnya 64 sampai 75) | tanpa angka | Dicatat: sekitar 1.700 baris per detik, memori 60 MB |
| Ekspor Buku Besar satu bulan semua akun (34.580 baris) | 23 (sebelumnya 23) | tanpa angka | Dicatat: biaya per akun (996 akun) dominan |
| Laba Rugi setahun / dengan pembanding / rentang tanpa awal | 2,4 / 4,8 / 3,8 | 5 | Terpenuhi |
| Neraca per tanggal / dengan pembanding | 3,4 / 4,5 | 5 | Terpenuhi |
| Arus Kas setahun / dengan pembanding | 2,2 / 4,8 | 5 | Terpenuhi |
| Rekap Pajak satu bulan (2,3 sampai 2,9 ribu faktur penjualan dan sekitar 1,5 ribu pembelian) | 5,8 sampai 7,4 (sebelumnya 10 sampai 17) | 5 | Belum |
| Buku Besar Pihak (pelanggan terbesar, 6.078 baris) halaman 1, tengah, ekspor | 1,0 / 1,0 / 3,0 | 3 | Terpenuhi |
| Umur Piutang halaman 1 (4.000 pelanggan, 97 ribu faktur) | 77 sampai 139 (tidak berubah berarti; sebelum perbaikan 77 sampai 132) | 15 | Belum, jauh |
| Umur Utang halaman 1 (1.200 pemasok, 52 ribu faktur) | 46 sampai 88 (sebelum perbaikan 46 sampai 68) | 15 | Belum, jauh |
| Umur Piutang dibatasi satu cabang | 60 | 15 | Belum |

**Pembanding sebelum dan sesudah untuk kode yang diubah** (jalan berpasangan pada sesi yang sama; "tercepat (pertama)" dalam detik)

| Skenario | Lama | Baru | Query | Baris dibaca (juta) |
|---|---|---|---|---|
| Buku Besar halaman 1, setahun semua akun | 23,0 (23,0) | 7,0 (16,3) | 26 -> 30 | 2,02 -> 1,34 |
| Buku Besar halaman tengah, setahun semua akun (angka ini memuat satu ringkasan tambahan karena pengukur memanggil `summary()` terpisah) | 74,6 (83,5) | 14,9 (14,9) | 43 -> 47 | 2,97 -> 2,34 |
| Buku Besar satu bulan, halaman 1 | 2,5 (3,1) | 2,5 (2,5) | 26 -> 30 | 0,67 -> 0,61 |
| Buku Besar satu akun, halaman tengah | 2,6 (2,9) | 3,3 (3,3) | 44 -> 48 | 0,75 -> 0,75 |
| Ekspor satu akun setahun (49.435 baris) | 63,6 | 28,9 | 414 -> 711 | 2,67 -> 0,48 |
| Rekap Pajak November 2026 | 16,8 (18,2) | 7,4 (14,7) | 117 -> 92 | 0,89 -> 0,80 |
| Rekap Pajak Juni 2025 | 16,5 (20,3) | 6,7 (7,0) | 98 -> 79 | 1,25 -> 0,83 |
| Umur Utang halaman 1 | 63,7 (67,9) | 59,6 (87,8) | 226 -> 293 | 6,91 -> 4,23 |

Satu-satunya yang melambat adalah Buku Besar satu akun pada halaman tengah (2,6 menjadi 3,3 detik): dua langkah (urutan atas id, lalu baris lengkap) lebih mahal daripada satu query bila populasinya hanya satu akun. Dibiarkan karena kasus banyak akun membaik jauh dan selisihnya kecil.

**Seluruh skenario, sebelum dan sesudah** (sesi berbeda; kode yang tidak diubah selisihnya adalah fluktuasi mesin: Neraca Saldo, Laba Rugi, Neraca, Arus Kas, Buku Besar Pihak)

| Skenario | Sebelum: tercepat (pertama), detik | Sesudah: tercepat (pertama), detik | Query | Baris dibaca (juta) | Memori puncak (MB) |
|---|---|---|---|---|---|
| `aging.receivable_p1` | 77,4 (131,9) | 107,9 (107,9) | 588 -> 689 | 16.04 -> 9.03 | 180 -> 180 |
| `aging.receivable_export` | 115,3 (115,3) | 116,3 (116,3) | 588 -> 580 | 16.04 -> 19.00 | 180 -> 170 |
| `aging.payable_p1` | 45,7 (48,6) | 54,2 (58,7) | 226 -> 293 | 6.90 -> 4.23 | 178 -> 176 |
| `aging.receivable_branch` | 60,2 (60,2) | 60,5 (60,5) | 639 -> 631 | 8.38 -> 8.38 | 184 -> 170 |
| `party.big_p1` | 1,2 (2,3) | 1,0 (1,4) | 31 -> 31 | 0.25 -> 0.25 | 176 -> 164 |
| `party.big_pmid` | 0,8 (1,0) | 1,0 (1,1) | 32 -> 32 | 0.25 -> 0.25 | 176 -> 164 |
| `party.big_year` | 1,0 (1,1) | 0,9 (1,0) | 33 -> 33 | 0.24 -> 0.24 | 176 -> 164 |
| `party.mid_p1` | 0,6 (0,8) | 0,7 (0,7) | 31 -> 31 | 0.22 -> 0.22 | 176 -> 164 |
| `party.supplier_big_p1` | 0,8 (1,7) | 0,9 (1,0) | 31 -> 31 | 0.24 -> 0.24 | 176 -> 164 |
| `party.big_export` | 3,0 (3,0) | 3,6 (3,6) | 66 -> 66 | 0.26 -> 0.26 | 176 -> 164 |
| `tax.2026_11` | 5,4 (22,9) | 7,7 (16,4) | 117 -> 92 | 0.88 -> 0.80 | 176 -> 172 |
| `tax.2025_06` | 9,6 (12,9) | 7,2 (7,7) | 98 -> 79 | 1.25 -> 0.83 | 176 -> 172 |
| `tax.2023_03` | 10,1 (15,3) | 5,8 (6,1) | 68 -> 58 | 1.38 -> 0.85 | 176 -> 172 |
| `tb.year` | 1,2 (6,1) | 1,7 (7,4) | 17 -> 17 | 0.66 -> 0.66 | 36 -> 36 |
| `tb.alltime` | 0,7 (0,8) | 1,1 (1,2) | 13 -> 13 | 0.54 -> 0.54 | 36 -> 36 |
| `tb.year_branch` | 0,7 (5,3) | 0,8 (4,9) | 18 -> 18 | 0.11 -> 0.11 | 36 -> 36 |
| `tb.year_nolegacy_view` | 9,1 (19,7) | 17,5 (25,6) | 14 -> 14 | 2.59 -> 2.59 | 36 -> 36 |
| `tb.month` | 0,8 (1,0) | 1,2 (1,3) | 17 -> 17 | 0.54 -> 0.54 | 36 -> 36 |
| `gl.year_p1` | 13,4 (15,1) | 6,9 (7,3) | 26 -> 30 | 2.01 -> 1.34 | 38 -> 38 |
| `gl.year_pmid` | 65,4 (65,4) | 16,1 (16,4) | 43 -> 47 | 2.96 -> 2.37 | 40 -> 40 |
| `gl.alltime_p1` | gagal, disk penuh | 14,2 (21,7) | - -> 20 | - -> 2.72 | - -> 40 |
| `gl.month_p1` | 3,1 (6,2) | 2,6 (2,7) | 26 -> 30 | 0.67 -> 0.61 | 38 -> 40 |
| `gl.account_p1` | 1,6 (1,8) | 1,6 (2,1) | 31 -> 35 | 0.60 -> 0.60 | 38 -> 40 |
| `gl.account_pmid` | 3,1 (3,1) | 4,5 (4,6) | 44 -> 48 | 0.75 -> 0.80 | 38 -> 40 |
| `gl.party_p1` | 0,4 (1,4) | 0,4 (0,5) | 26 -> 30 | 0.42 -> 0.42 | 38 -> 40 |
| `gl.export_account_year` | 74,7 (74,7) | 29,0 (29,0) | 414 -> 711 | 2.66 -> 0.48 | 60 -> 60 |
| `gl.export_month_all` | 22,6 (22,6) | 23,9 (23,9) | 4752 -> 4831 | 0.32 -> 0.34 | 64 -> 64 |
| `is.year` | 2,4 (3,7) | 3,3 (4,0) | 20 -> 20 | 0.88 -> 0.88 | 64 -> 64 |
| `is.year_compare` | 4,8 (7,5) | 6,3 (8,3) | 33 -> 33 | 1.74 -> 1.74 | 64 -> 64 |
| `is.open_ended_to` | 3,8 (9,4) | 5,8 (12,1) | 19 -> 19 | 1.25 -> 1.25 | 64 -> 64 |
| `bs.asof` | 3,4 (3,4) | 3,4 (3,8) | 24 -> 24 | 0.89 -> 0.89 | 64 -> 64 |
| `bs.asof_compare` | 4,5 (9,2) | 6,4 (6,4) | 33 -> 33 | 1.35 -> 1.35 | 64 -> 64 |
| `cf.year` | 2,2 (2,3) | 3,4 (3,7) | 20 -> 20 | 0.88 -> 0.88 | 64 -> 64 |
| `cf.year_compare` | 4,8 (4,8) | 6,8 (12,6) | 33 -> 33 | 1.74 -> 1.74 | 64 -> 64 |

**Yang dioptimalkan** (tanpa mengubah angka atau perilaku; penjelasan teknis di design, "Kinerja (Task 9.1)")

1. **Buku Besar, halaman**: sebelumnya satu `ORDER BY` atas seluruh populasi (filesort `select *` atas 340 ribu baris: 12 sampai 15 detik per halaman, 65 detik halaman tengah, dan gagal pada 1,1 juta baris karena berkas sementara MySQL melebihi 3 GB). Sekarang offset dipetakan ke akun lewat jumlah baris per akun dari ringkasan, dan hanya akun yang tersentuh yang diurutkan (urutan atas id saja, lalu baris lengkap). `GeneralLedgerReport::{slice,accountRows,hydrate,movementBefore}`.
2. **Buku Besar, ekspor**: tiap potongan 1.000 baris mengurutkan seluruh sisa akun (kuadratik). Sekarang tanggal baris ke-1.001 membatasi potongan; akun kecil dibaca satu query. `exportChunk`.
3. **Rekap Pajak**: himpunan faktur untuk rekonsiliasi Faktur Pajak dibaca sekali dari sisi jurnal, bukan `OR EXISTS` per faktur penjualan; id jurnal bermuatan pajak dibaca sekali, bukan satu query berkunci per potongan. `TaxSummaryBuilder::{fakturCandidates,ppnLedgerLines,documentPass}`.
4. **Umur piutang/utang**: daftar pihak satu potongan 5.000 (sebelumnya sembilan query yang masing-masing memindai ulang baris akun kontrol); pembacaan dokumen menurut kunci utama dibatasi 1.000 id (di atas sekitar 2.000 id MySQL melepas pembacaan rentang dan membaca seluruh tabel); query alokasi menurut dokumen sumber memaksa indeks `payment_allocations_source_status_index` (statistik indeksnya menyesatkan karena kolomnya hampir selalu kosong). **Perbaikan Umur belum terbukti bermanfaat pada waktu.** Baris dibaca turun dari 16,04 menjadi 9,03 juta pada halaman piutang, tetapi naik dari 16,04 menjadi 19,00 juta pada ekspor piutang; jumlah query halaman utang naik dari 226 menjadi 293; waktu tercepat halaman 1 piutang naik dari 77,4 menjadi 107,9 detik (mesin berfluktuasi sampai dua kali, jadi tidak dapat dibaca sebagai lebih cepat atau lebih lambat). Waktunya didominasi pemeriksaan akun kontrol dan pembacaan acak. `forceIndex` diterima padahal `JOIN_ORDER` ditolak: Laravel menerjemahkan `forceIndex` sesuai database (MySQL `FORCE INDEX`, SQLite `INDEXED BY`) dan indeksnya dijamin ada (migration `2026_12_04_100003` membuatnya bila belum ada, `hasIndex`); `JOIN_ORDER` adalah petunjuk optimizer khusus MySQL dan tidak menjangkau tabel di dalam view. Batas ukuran daftar `IN` kini dua konstanta bersama `App\Services\Finances\InListLimit`: `PRIMARY_KEY` (1.000, pembacaan menurut kunci utama; alasan: range optimizer MySQL) dan `OTHER` (5.000, kolom selain kunci utama). Angka `OTHER` sengaja tidak diubah dan belum diukur ulang. `AgingReport`, `AgingBuilder`, `PartyLedgerService`.
5. **Penjagaan perilaku**: hanya Buku Besar yang punya tes kesetaraan baru, `GeneralLedgerPagingEquivalenceTest` (3 tes, 2.621 pernyataan) membandingkan setiap halaman (urutan baris, saldo berjalan, `continuesBefore/After`, blok akun) dan seluruh ekspor dengan urutan acuan yang dihitung terpisah, pada akun yang berakhir tepat di batas halaman, lebih dari satu potongan ekspor berbaris tanggal sama, baris tanpa jurnal, filter akun, filter pihak. Lulus pada kode lama maupun baru (diuji dengan mengganti sementara berkas ke versi `HEAD`), jadi memang menjaga perilaku. Rekap Pajak dan Umur tidak punya tes kesetaraan yang membandingkan kode lama dan baru; keduanya dijaga tes yang sudah ada (`TaxSummaryReportTest` termasuk ukuran potongan 5 dan 100, `Aging*`, `PartyOpenItemsTest`, `AdvanceApplicationTest`, `GeneralLedgerReportTest`), yang tetap hijau di SQLite. Ditambah pada putaran perbaikan: satu tes Rekap Pajak untuk faktur yang di-soft-delete tetapi masih punya baris PPN (lulus pada kode lama maupun baru), dan `AgingGroupingTest::test_the_party_list_equals_an_independent_distinct_query_for_any_chunk_size` (acuannya query `DISTINCT` langsung atas tabel, bukan keluaran kode pada ukuran potongan lain).

**Diukur dan tidak dipakai (tidak ada migration baru)**

- Indeks tutup `general_ledgers (account_id, transaction_date, partyable_type, partyable_id, journal_id, debit, credit, deleted_at)`: 153 MB (14% dari tabel dan indeksnya). Neraca Saldo tanpa proyeksi 9,2 turun ke 7,2 detik, ringkasan Buku Besar tidak berubah (optimizer tidak memakainya sebagai rentang), pemeriksaan akun kontrol umur hanya cepat bila dipaksa dengan petunjuk optimizer. Tidak sebanding dengan biaya tulis pada tabel terbesar.
- Indeks `general_ledgers (transaction_date)`: Buku Besar satu bulan dua kali lebih cepat (1,3 menjadi 0,7 detik), tetapi query Rekap Pajak menjadi dua kali lebih lambat (1,1 menjadi 2,1 detik) karena rencana join berubah.
- Indeks tutup `account_balances (fiscal_period_id, account_id, branch_id, debit_total, credit_total)`: tidak dipakai optimizer (memilih memindai `account_balances_dimension_unique`); tanpa perubahan waktu.
- Petunjuk optimizer `JOIN_ORDER(gl, j)` pada query akun kontrol `PartyLedgerService` (5,5 menjadi 2,2 detik per jumlah) dan `INDEX(...)`: terbukti membantu, tidak diterapkan karena mengikat kode ke optimizer MySQL dan hanya menurunkan umur sekitar 10%. Petunjuk tidak menjangkau tabel di dalam view (`Unresolved name`).

**EXPLAIN query terberat (sebelum)**

- Buku Besar halaman: `Sort: account_number, account_id, transaction_date, coalesce(code), coalesce(line_no), id` di atas `Stream results` 339.024 baris (join akun, baris jurnal per indeks `(account_id, transaction_date)`, `journals` per kunci utama), `actual time` 15.062 ms untuk 51 baris.
- Ringkasan Buku Besar dan Neraca Saldo tanpa proyeksi: `Aggregate using temporary table` di atas `Nested loop` akun -> `general_ledgers` (indeks `(account_id, transaction_date)`, rentang tanggal sebagai kondisi indeks) -> `journals` (kunci utama, `LEFT JOIN` dalam view sehingga urutan join tetap); 339.024 baris, 2,5 sampai 3,3 detik (setahun) dan 9 sampai 21 detik untuk seluruh riwayat.
- Pemeriksaan akun kontrol umur: optimizer memulai dari `journals` (memindai ratusan ribu jurnal, `Filter: status in (posted, reversed)`) lalu mencari baris buku besar per `journal_id`: 9 detik per jumlah untuk 256.752 baris, padahal memulai dari `general_ledgers` memakan 2 sampai 3 detik.
- Pembacaan dokumen umur: `type=ALL` (seluruh `sales_invoices`, `payment_entries`, `payment_allocations`) untuk daftar `IN` lebih dari sekitar 2.000 id atau kolom `source_id` yang hampir selalu kosong; sesudah perbaikan `type=range`.
- Rekap Pajak, `faktur()`: `Filter: (serial and date) OR EXISTS(...)` atas pemindaian kunci utama `sales_invoices`; 17 dari 30 detik.

**Perbedaan SQLite dan MySQL** (tes Fase 5 dijalankan juga terhadap MySQL sementara pada database terpisah)

- Dijalankan di MySQL 8.0.45 sementara (database `erp_phpunit` terpisah dari data ukur, `DB_*` lewat variabel lingkungan proses): `GeneralLedgerPagingEquivalenceTest` (3 tes) dan `BalanceReaderTest` (8 tes): 11 tes, 2.930 pernyataan, **hijau** (1.264 detik). `ReportTimeSeriesTest` dan `ReportViewSchemaTest`: 3 tes, 11 pernyataan, **hijau**, jadi jalur time-series Chart (`DATE_FORMAT`, alias `lines`) dan view berfungsi di MySQL. `LedgerLineViewTest` dan sebagian `AccountBalanceProjectorTest` (upsert MySQL, proyeksi = ledger acak, rebuild) dimulai tetapi dihentikan sebelum selesai karena lambat (lebih dari 45 menit); keduanya dibuktikan di jalur lain di MySQL: migration view dan `account_balances` dari nol, `down()`, dan `up()` dua kali; `finance:rebuild-balances` dan `finance:reconcile-balances` pada 1,1 juta baris (0 selisih); 300 posting nyata lewat `JournalService::post()` (upsert proyeksi).
- Tidak ditemukan perbedaan perilaku atau galat pada tes yang dijalankan. Tes lain (Neraca Saldo, Buku Besar, Umur, Buku Besar Pihak, Rekap Pajak, Laba Rugi/Neraca, Arus Kas) hanya dijalankan di SQLite karena waktunya.
- Perbedaan nyata: (1) tes di MySQL sekitar 30 sampai 100 kali lebih lambat: `initPermissions()` menjalankan `ALTER TABLE` pada tiap setup (DDL berkomit implisit, MySQL menyalin tabel), dan karena komit itu transaksi `RefreshDatabase` tidak mengisolasi sepenuhnya (terlihat satu baris `users` tertinggal); suite Fase 5 penuh di MySQL tidak praktis. (2) Rencana query: `report_ledger_line_view` memakai `LEFT JOIN journals` sehingga urutan join tetap dan petunjuk optimizer tidak menjangkau tabel di dalamnya; daftar `IN` panjang membuat MySQL membaca seluruh tabel (SQLite tidak punya batas ini); statistik indeks pada kolom yang hampir selalu kosong menyesatkan MySQL. (3) `forceIndex` pada `payment_allocations_source_status_index` berjalan di SQLite (tes hijau) dan MySQL; di MySQL nama indeks yang tidak ada adalah galat.

**Yang tidak dijalankan**

- Waktu HTTP penuh (middleware, render Inertia dan React, SSR) dan pembuatan PDF; verifikasi browser; beban pengguna bersamaan (posting dan laporan bersamaan, kunci akun pada baris panas).
- Ekspor seluruh Buku Besar 1,1 juta baris (dua potongan nyata diukur: 49 ribu dan 34 ribu baris; perkiraan sekitar 10 menit pada 1.700 baris per detik, memori tetap sekitar 60 MB).
- Data dengan retur dan nota kredit, uang muka dalam jumlah besar, jurnal legacy tak seimbang, pembalikan atau pembatalan faktur, kurs pembayaran valas berbeda; dan Umur/Rekap Pajak pada cabang lain selain cabang jurnal manual.
- Staging asli (hanya MySQL sementara di mesin lokal, sesuai arahan); MySQL dev dan MySQL80 lokal tidak disentuh.

**Berkas yang berubah**: `app/Services/Report/Finance/{GeneralLedgerReport,TaxSummaryBuilder,AgingReport,AgingBuilder}`, `app/Services/Finances/Settlement/PartyLedgerService`, `app/Services/Finances/InListLimit` (baru, putaran perbaikan); tes `Report/Finance/GeneralLedgerPagingEquivalenceTest` (baru), `AgingGroupingTest`, `TaxSummaryReportTest` (satu tes ditambah); spek (tasks, design, requirements) dan decision log.

**Task 9.2: optimasi lanjutan Buku Besar setahun penuh dan Rekap Pajak (7 Desember 2026)**

Hasil: **target kerja 5 detik terpenuhi** untuk Buku Besar setahun penuh semua akun (halaman 1, tengah, terakhir), Buku Besar tanpa filter tanggal (halaman 1 dan tengah), dan Rekap Pajak. Task 9.2 dan 9.1 dicentang. Tanpa indeks baru dan tanpa migration (U-5-55), `LedgerEarnings::net` tetap membaca view (U-5-56), Umur tidak disentuh (U-5-54), tidak ada perubahan perilaku posting, angka, izin, dan batas cabang.

*Cara ukur.* Data dibuat ulang dengan pengisi yang sama seperti putaran 8 (SCALE 0,65): 1.097.078 baris `general_ledgers`, 407.164 jurnal, 97.501 faktur penjualan, 52.001 faktur pembelian, 996 akun, 5 cabang; proyeksi `account_balances` dibangun `finance:rebuild-balances` dan lolos `finance:reconcile-balances` (status proyeksi `ok`, memakai cache berkas karena status disimpan di cache). MySQL 8.0.45 sementara (datadir di folder sementara, port 33999, `innodb_buffer_pool_size` 1 GB, redo 512 MB), PHP 8.4, lapisan layanan sebagai pengguna cabang utama, bacaan hangat. Pengisian mata uang dilakukan langsung karena `CountrySeeder` memerlukan jaringan; seeder tampilan dan templat cetak tidak dijalankan (tidak memengaruhi laporan ini). Satu skrip memuat salinan kode lama (HEAD sebelum 9.2) dan kode baru dalam satu proses, menjalankan keduanya bergantian per skenario 3 kali, dan membandingkan hash seluruh hasil (baris, saldo, ringkasan, pemeriksaan, peringatan): semua SAMA pada dua jalan penuh. Mesin berfluktuasi, dan hari ini lebih ringan daripada sesi putaran 8 (kode lama: halaman 1 setahun 4,3 detik, bukan 7,0), jadi bandingkan kolom lama dengan baru pada baris yang sama, bukan dengan angka putaran 8.

| Skenario | Lama, jalan 1 (detik) | Baru, jalan 1 | Lama, jalan 2 | Baru, jalan 2 | Query | Baris dibaca (juta) |
|---|---|---|---|---|---|---|
| Buku Besar setahun semua akun, halaman 1 (339.024 baris) | 4,3 | 2,6 | 4,9 | 3,2 | 29 -> 32 | 1,34 -> 1,89 |
| Buku Besar setahun, halaman tengah | 5,3 | 2,9 | 5,4 | 3,2 | 36 -> 39 | 1,40 -> 1,91 |
| Buku Besar setahun, halaman 77% | 4,3 | 2,7 | 5,2 | 3,2 | 40 -> 46 | 1,34 -> 1,89 |
| Buku Besar setahun, halaman terakhir | 4,0 | 2,7 | 5,1 | 3,0 | 34 -> 37 | 1,34 -> 1,89 |
| Buku Besar tanpa filter tanggal (1.095.357 baris), halaman 1 | 9,1 | 3,6 | 10,0 | 3,8 | 19 -> 20 | 2,72 -> 2,04 |
| Buku Besar tanpa filter tanggal, halaman tengah | 11,4 | 3,9 | 11,6 | 4,0 | 24 -> 25 | 2,92 -> 2,13 |
| Ringkasan seluruh populasi, setahun (`summary()`) | 4,1 | 2,3 | 4,2 | 2,4 | 11 -> 11 | 0,93 -> 1,48 |
| Ringkasan seluruh populasi, tanpa filter tanggal | 8,5 | 3,0 | 8,1 | 3,0 | 8 -> 8 | 2,31 -> 1,63 |
| Buku Besar satu bulan, halaman 1 | 1,6 | 1,6 | 1,7 | 1,6 | 29 -> 32 | 0,61 -> 1,65 |
| Buku Besar satu akun terbesar setahun (49.283 baris), halaman 1 / tengah | 1,0 / 1,5 | 0,5 / 0,8 | 0,9 / 1,5 | 0,5 / 0,8 | 34 -> 37 / 37 -> 40 | 0,60 -> 0,51 / 0,65 -> 0,60 |
| Buku Besar filter pihak (pelanggan terbesar) / filter cabang | 0,3 / 0,9 | 0,3 / 0,9 | 0,3 / 1,0 | 0,2 / 0,8 | 29 -> 32 / 32 -> 35 | 0,42 -> 0,42 / 0,20 -> 0,18 |
| Ekspor Buku Besar satu akun, dua bulan (sampel) | 1,7 | 1,7 | 1,7 | 1,5 | 94 -> 94 | 0,05 -> 0,05 |
| Rekap Pajak November 2026 | 4,3 | 3,0 | 3,9 | 2,8 | 93 -> 92 | 0,80 -> 0,41 |
| Rekap Pajak Juni 2025 | 3,7 | 2,4 | 3,7 | 2,3 | 80 -> 79 | 0,83 -> 0,44 |
| Rekap Pajak Maret 2023 | 3,1 | 1,9 | 3,4 | 1,9 | 58 -> 57 | 0,85 -> 0,46 |
| Rekap Pajak Januari 2026 | 3,5 | 2,3 | 3,8 | 2,2 | 80 -> 79 | 0,80 -> 0,42 |
| Rekap Pajak September 2024 | 3,6 | 2,2 | 3,5 | 2,2 | 71 -> 70 | 0,84 -> 0,46 |
| Rekap Pajak November 2026, satu cabang | 2,6 | 1,4 | 2,6 | 1,5 | 43 -> 40 | 0,65 -> 0,26 |
| Buku Besar setahun tanpa jurnal legacy tak seimbang, halaman tengah (opsi non-bawaan, bukan sasaran 9.2) | 13,9 | 12,2 | 13,4 | 13,6 | 33 -> 36 | 3,33 -> 3,29 |

Rentang sempit (jalan terpisah, halaman 1, tercepat dari 3, lama -> baru): satu hari 1,6 -> 1,5 detik, satu minggu 1,5 -> 1,6, satu bulan 1,3 -> 1,4, satu kuartal 1,8 -> 1,5; baris dibaca naik dari 0,6 menjadi 1,7 juta karena MySQL memindai tabel `general_ledgers` untuk rentang sempit juga (tidak ada indeks `transaction_date` di depan, U-5-55), tanpa kemunduran waktu yang terukur karena pemindaian itu (sekitar 0,5 detik) tertutup biaya lain pada halaman. Biaya jalur tabel dasar mengikuti ukuran tabel, bukan ukuran rentang: pada tabel beberapa kali lebih besar rentang sempit dapat menjadi lebih lambat daripada jalur lama; ukur ulang bila tabel tumbuh. **Diperbarui 7 Desember 2026 (temuan M-5 review):** rentang sempit (selisih kedua ujung paling banyak 30 hari) kini dibaca dari view, lihat "Putaran perbaikan review Task 9.2".

Memori puncak tidak berubah antara kode lama dan baru: 40 sampai 44 MB untuk Buku Besar dan 88 MB untuk Rekap Pajak (angka Rekap Pajak sesi ini tidak sebanding dengan 160 sampai 180 MB pada tabel putaran 8, karena urutan skenario dan keadaan proses pengukur berbeda; yang sahih hanya lama versus baru pada sesi yang sama). Pada versi pertama jendela tanggal menahan seluruh baris satu rentang tanggal di PHP (id dan dua jumlah). **Diperbarui 7 Desember 2026 (I-1):** pernyataan itu keliru untuk akun yang seluruh barisnya bertanggal sama (rentangnya seluruh akun, 144 MB pada 159.000 baris); kini jendela diiris di SQL dan memori hanya sebesar satu halaman. Id jurnal bermuatan pajak sudah dibaca sebelumnya. Ekspor dan Buku Besar satu bulan tidak berubah, karena MySQL memilih memindai tabel untuk satu bulan dan itu sama cepat dengan jalur lama.

*Sebelum (rincian waktu kode lama, halaman 1 setahun 3,9 detik dan tanpa filter tanggal 8,1 detik).* Ringkasan populasi (`movements`, agregasi `COUNT/SUM` per akun atas view) menghabiskan 2,7 detik dari 3,9 (69%) pada setahun dan 7,1 detik dari 8,1 (88%) tanpa filter tanggal. Sisanya: proyeksi untuk saldo awal dan Neraca Saldo 0,8 detik (dua query atas `account_balances`), baris halaman dan akun kurang dari 0,3 detik. Pada halaman tengah ditambah urutan penuh satu akun besar: 0,7 detik (akun 49 ribu baris) sampai 1,5 detik (akun 159 ribu baris). Rekap Pajak 2026-11 (4,3 detik, 92 query): query himpunan faktur lewat `ppnLedgerLines` 1,3 detik; agregasi per pajak (`groups`) 0,7 detik; id jurnal bermuatan pajak 0,7 detik; sisanya (potongan jurnal, dokumen, faktur tidak terpisah) 1,5 detik.

*EXPLAIN query terberat (sebelum).* (1) Ringkasan Buku Besar: `Nested loop` akun -> `general_ledgers` (indeks `(account_id, transaction_date)`, rentang tanggal sebagai kondisi indeks) -> `journals` per kunci utama (`LEFT JOIN` di view): 339.024 baris dalam 2,9 detik, pembacaan acak ke `journals` 2,6 mikrodetik per baris karena urutannya per akun, bukan urutan jurnal. (2) `ppnLedgerLines`: MySQL memulai dari `journals` lewat `journals_source_type_source_id_index` (97.501 jurnal faktur penjualan seluruh tahun), lalu mencari baris buku besar per jurnal dan menyaring tanggalnya: 1,3 detik untuk 2.809 faktur. (3) Urutan penuh satu akun halaman tengah: 159.090 baris digabung dengan `journals` dan diurutkan penuh untuk mengambil 51 baris.

**Yang dioptimalkan** (penjelasan teknis di design, "Kinerja (Task 9.2)")

1. **Ringkasan Buku Besar dari tabel dasar** (`GeneralLedgerReport::baseMovements`). Agregasi per akun dibaca langsung dari `general_ledgers` dengan `NOT EXISTS` atas jurnal yang bukan `posted`/`reversed`, tanpa melewati view. Tanpa `INNER JOIN accounts` MySQL memindai tabel menurut kunci utama (ULID berurutan waktu, jadi jurnal terbaca hampir berurutan: 0,9 mikrodetik per baris, bukan 2,6). Tanpa filter tanggal 7,1 menjadi sekitar 3,0 detik, setahun 2,7 menjadi sekitar 1,5 detik. Syarat query diambil apa adanya dari query view (termasuk batas cabang pengguna dari global scope `HasBranch`) dan dipetakan kolom demi kolom; bentuk atau kolom yang tidak dikenal (mis. `legacy_unbalanced`, `source_type`) memakai view seperti semula, jadi syarat tidak pernah dibuang.
2. **Baris halaman dengan jendela tanggal** (`accountRows`). Urutan penuh satu akun (gabung `journals`, urutkan 159 ribu baris) diganti: tanggal baris pertama dan terakhir halaman dibaca lewat indeks (urutan tanggal saja), hanya baris pada rentang tanggal itu yang diurutkan penuh, dan mutasi sebelum halaman dihitung satu agregasi (atau selisih terhadap total akun bila halaman di paruh kedua akun, supaya paling banyak setengah akun dibaca). Satu langkah ini menggantikan `accountRows` + `movementBefore` yang lama. Pengukuran halaman tengah akun 49 ribu baris ada di tabel (1,5 menjadi 0,8 detik); angka "akun 159 ribu baris 1,5 menjadi 0,3 detik" pada versi pertama dokumen ini tidak ada di tabel ukur dan dicabut (koreksi review, 7 Desember 2026). Ukuran akun 159 ribu baris yang sahih ada di "Putaran perbaikan review Task 9.2" di bawah.
3. **Rekap Pajak: satu pembacaan baris pajak untuk jurnal dan faktur** (`TaxSummaryBuilder::documentPass/faktur/fakturCandidates`). Query id jurnal bermuatan pajak kini juga mengembalikan id faktur penjualan yang jurnalnya memuat PPN penambah, sehingga `ppnLedgerLines` (1,3 detik) tidak dijalankan lagi; `faktur()` menerima id itu dari `groups()` (`fakturSources`) dan tetap dapat membacanya sendiri bila tidak diberi.
4. **Diperiksa dan dibiarkan.** Pemeriksaan kualitas data (`dataQuality`, tiga query) hanya 0,15 detik; proyeksi saldo 0,8 detik (dua query yang membaca periode berbeda); `ppnLedgerLines` tetap sebagai jalur mandiri `faktur()`; query `unsplit` dan dokumen 0,4 detik.

**Penjagaan perilaku (Task 9.2).** (a) Hash seluruh hasil laporan lama (salinan HEAD) dan baru pada 1,1 juta baris di MySQL: SAMA pada 15 skenario halaman Buku Besar (setahun: halaman 1, tengah, 77%, terakhir; tanpa filter tanggal: halaman 1 dan tengah; satu hari, satu minggu, satu bulan, satu kuartal; akun besar halaman 1 dan tengah; pihak; cabang; tanpa jurnal legacy), dua ringkasan, ekspor sampel, dan enam skenario Rekap Pajak (lima bulan dan satu cabang). Pada jalan pertama ringkasan berbeda hanya urutan kunci `movements` (isi, saldo awal, pemeriksaan, total sama); urutan kini selalu menurut id akun (`ksort`). (b) `GeneralLedgerPagingEquivalenceTest` (7 tes, 3.221 pernyataan) ditambah: ringkasan dari tabel dasar sama dengan acuan mandiri (baris view dibaca apa adanya dan dijumlahkan di PHP) untuk tanpa filter, rentang, akun, pihak, cabang, rentang dan cabang, dan tanpa jurnal legacy, pada populasi yang dirusak (baris dihapus lunak, jurnal batal, jurnal dibalik, jurnal legacy tak seimbang, baris tanpa jurnal, tiga cabang), beserta pemeriksaan bahwa jalur tabel dasar benar-benar dipakai bila syarat dapat dipetakan dan view dipakai bila tidak; pengguna cabang terbatas tetap di dalam cabangnya (diuji dengan menghilangkan sementara syarat cabang: tes gagal); setiap halaman sama dengan acuan pada populasi yang dirusak; halaman pada akun besar dengan tanggal berulang dari kedua ujung akun, termasuk saldo bawaan. (c) `TaxSummaryReportTest` ditambah satu tes: `faktur()` dengan id dari `groups()` sama dengan `faktur()` yang membaca sendiri pada populasi campuran (nomor seri tanpa jurnal, jurnal tanpa nomor seri, faktur masa lain, pembalikan, pembelian, faktur dihapus lunak, cabang lain) pada empat filter; 64 tes Rekap Pajak hijau.

**Tes yang dijalankan.** SQLite (per berkas): `GeneralLedgerPagingEquivalenceTest` 7 tes hijau; `GeneralLedgerReportTest` 12 tes hijau (dijalankan dengan `withoutVite()` sementara karena worktree tidak punya build Vite; perubahan itu tidak ikut commit); `TaxSummaryReportTest` 64 tes hijau; `TaxSummaryPostingEngineTest` 7, `FinanceReportFilterTest` 12, `BalanceReaderTest` 8, `ReportExporterRowsTest` 2 hijau. MySQL 8.0.45 sementara (database `erp_phpunit` terpisah dari data ukur; `DB_*` dan `APP_KEY` lewat variabel lingkungan proses): `GeneralLedgerPagingEquivalenceTest` 7 tes hijau dan `TaxSummaryReportTest` 4 tes terpilih (jumlah PPN per pajak, faktur dihapus lunak, rekonsiliasi Faktur Pajak, id faktur bermuatan PPN) hijau. Pada jalan pertama dua tes baru Buku Besar gagal hanya karena pernyataan saya mencocokkan kutipan SQLite (`"general_ledgers"`) pada teks SQL padahal MySQL memakai tanda kutip balik (seluruh pernyataan data lulus); pencocokan diganti memakai teks tanpa kutip dan kedua tes hijau di SQLite dan MySQL. Percobaan pertama Rekap Pajak galat karena `APP_KEY` uji buatan saya salah panjang (tes HTTP perlu kunci 32 byte), bukan karena kode. Tidak ditemukan perbedaan perilaku antara SQLite dan MySQL; yang berbeda hanya kutipan teks SQL tersebut. Waktu tes sekitar 10 menit per proses (`migrate:fresh` dan DDL di MySQL, sama dengan putaran 8). `AgingReportTest` tidak dijalankan: `PartyLedgerService` dan kode Umur tidak berubah. Tes yang melewati rute laporan (butuh build Vite, yang tidak ada di worktree; dijalankan dengan `withoutVite()` sementara di `tests/TestCase.php` yang tidak ikut commit): `BranchReportNoticeTest` 11, `AutomaticJournalBranchTest` 10 (baris jurnal otomatis tanpa cabang dan peringatan cabang), `ReportExportRecountTest` 7, `ReportArrayFilterTest` 21, `ReportIssueControllerTest` 15, `FinanceReportMenuTest` 10, `TrialBalanceReportTest` 26, `GeneralLedgerControllerTest` 4: semuanya hijau.

**Belum memenuhi / saran.** (1) Buku Besar dengan opsi "tanpa jurnal legacy tak seimbang" (bukan skenario sasaran 9.2) tetap 12 sampai 14 detik: proyeksi tidak memisahkan jurnal legacy, jadi saldo awal dan Neraca Saldo untuk opsi itu dibaca dari view (8 sampai 9 detik) dan ringkasannya dari view. Perbaikannya memerlukan komponen persisten atau perilaku baru (proyeksi dengan pemisahan legacy), jadi tidak diterapkan; diterima sebagai pengecualian pada 7 Desember 2026 (U-5-52). (2) Pada beban jauh lebih besar (tanpa filter tanggal 3 sampai 4 kali lipat dari 1,1 juta baris), ringkasan yang dihitung ulang tiap halaman akan kembali menjadi biaya dominan; saran: pilihan B (kolom jumlah baris pada proyeksi) hanya sebagai pemicu ukur ulang bila waktu itu tiba (U-5-53; pilihan C dikonfirmasi final pada 7 Desember 2026).


**Putaran perbaikan review Task 9.2 (7 Desember 2026)**

Review independen atas Task 9.2 (commit b511bb20, 78b1dcff, df4e9578): Critical 0, Important 1, Minor 8, keamanan tanpa temuan (batas cabang, izin, dan binding SQL aman). Semua temuan dikerjakan; tidak ada perubahan angka, urutan, izin, batas cabang, indeks, atau migration (migration hanya ditambah komentar), dan `LedgerEarnings::net` tetap membaca view.

| Temuan | Perbaikan |
|---|---|
| I-1 `accountRows` memuat seluruh baris jendela tanggal ke PHP | Halaman diiris di SQL (`offset`/`limit` atas urutan penuh rentang, hanya id). Mutasi sebelum halaman: agregasi SQL (jumlah baris sebelum rentang, ditambah baris rentang yang mendahului baris pertama halaman lewat perbandingan tuple). Memori konstan sebesar satu halaman. Tes baru: akun yang seluruh barisnya bertanggal sama (4 halaman, dari kedua ujung akun, dengan saldo bawaan) dan tes yang menolak query atas view yang membaca baris tanpa batas. Klaim design diperbaiki. |
| M-1 akun dihapus lunak / baris yatim | Fixture kesetaraan memuat akun dihapus lunak yang masih punya baris (perilaku benar, terkunci tes). Baris yatim tidak dapat dibuat selama kunci asing berlaku; perilakunya didokumentasikan di design (diterima sebagai kegagalan data). |
| M-2 halaman kosong tanpa jejak | Pembacaan yang tidak sesuai hitungan ringkasan dicatat lewat `Log::warning` dan dibaca dari depan menurut urutan penuh akun (`accountRowsInFullOrder`); tes. |
| M-3 `fakturSources` bernilai `[]` | Null bila sisi penjualan tidak dibaca; tes `assertNull` dan `faktur($filter, null)` sama dengan `faktur($filter)`; docblock `faktur()` menjelaskan arti `[]`. |
| M-4 kolom `Expression` | `baseMovements` mengembalikan null (jatuh ke view) bila nama kolom bukan string; tes. Catatan: temuan ini tertulis di `TaxSummaryBuilder` pada brief, kodenya ada di `GeneralLedgerReport::baseMovements`. |
| M-5 rentang sempit memindai seluruh tabel | Rentang dengan selisih kedua ujung paling banyak 30 hari dibaca dari view (angka sama, tidak lebih lambat; ukuran di bawah). Tes: batas 31 hari kalender sempit, 32 hari lebar, rentang terbuka lebar. |
| M-6 definisi view diduplikasi | Komentar saling menunjuk di `baseMovements` dan kedua migration view (`2026_12_04_100011`, `2026_12_08_100001`); tes kontrak membaca definisi view dari database (SQLite dan MySQL) dan gagal bila klausa WHERE berubah. |
| M-7 branch tertinggal dari engine | Sudah disinkronkan (merge 83fd9e8e); tes dijalankan ulang. |
| M-8 angka spek dan bukti hash | Angka "akun 159 ribu baris 1,5 menjadi 0,3 detik" dicabut dan diganti ukuran sahih (di bawah). Skrip pembanding tidak disimpan di repo (alasan dan cara mengulang di bawah). |

*Ukuran I-1 (MySQL 8.0.45 sementara, 1,1 juta baris data uji, ditambah satu akun buatan 159.000 baris yang seluruhnya bertanggal 15 Juni 2026; tiga versi dijalankan bergantian pada sesi yang sama: `cf3fa411` sebelum 9.2, `83fd9e8e` versi pertama 9.2, dan kode kerja; halaman penuh termasuk ringkasan, tercepat dari 3).*

| Skenario | Sebelum 9.2 | 9.2 versi pertama | Sekarang |
|---|---|---|---|
| Akun 159.000 baris satu tanggal, halaman 1 | 1,46 s | 5,67 s | 1,44 s |
| idem, halaman 1.590 / 2.448 / 3.180 (tengah dan sekitarnya) | 4,78 / 4,82 / 5,54 s | 6,05 / 8,34 / 8,20 s | 5,71 / 5,80 / 5,00 s |
| idem, memori puncak PHP (satu versi per proses, halaman tengah) | 36 MB | 144 MB | 36 MB |
| Akun 159.090 baris tanggal beragam (tanpa filter tanggal), halaman 1 / 1.591 / 2.450 / 3.182 | 1,91 / 7,63 / 5,88 / 5,36 s | 0,93 / 1,74 / 1,23 / 0,98 s | 0,93 / 1,74 / 1,36 / 0,94 s |

Hash seluruh hasil halaman sama di ketiga versi pada delapan halaman di atas. Pembacaan: pada kasus terburuk (seluruh akun satu tanggal) jendela tanggal tidak memberi keuntungan waktu terhadap kode sebelum 9.2 (MySQL mengurutkan seluruh akun; per halaman pada sesi yang sama: halaman 1.590 4,78 s lawan 5,71 s, halaman 2.448 4,82 s lawan 5,80 s, halaman 3.180 5,54 s lawan 5,00 s, jadi dua dari tiga halaman tengah sekitar 19 sampai 20% lebih lambat dan satu 10% lebih cepat; penyebabnya tidak dapat dipastikan: agregasi tambahan untuk mutasi sebelum halaman memang ada, tetapi pola per halaman tidak sepenuhnya cocok dengan itu), tetapi memorinya kembali konstan dan tidak lebih lambat daripada versi pertama (yang 6 sampai 8 detik dan 144 MB). Pada akun bertanggal beragam keuntungan tetap (halaman tengah 7,6 menjadi 1,7 detik). Pada halaman paruh akhir akun yang seluruhnya bertanggal sama, pengurutan jendela memakai berkas sementara beberapa ratus MB (kunci urut memuat `varchar`); hal yang sama terjadi pada kode sebelum 9.2 dan versi pertama, dan ketiga versi gagal "No space left on device" pada halaman terakhir setahun di mesin uji yang ruang diskinya nyaris habis. Tidak dioptimalkan lebih lanjut (urutan menurun untuk paruh akhir jendela dapat mengurangi separuhnya) karena kasusnya langka dan tidak lebih buruk daripada sebelum 9.2.

Pembanding lain (versi pertama 9.2 lawan kode sekarang, 13 skenario halaman pada data uji tanpa akun buatan; hash hasil SAMA pada semuanya, tidak ada kemunduran): setahun halaman 1 / tengah / terakhir 2,14 / 2,20 / 2,10 detik lawan 2,09 / 2,12 / 2,08; tanpa filter tanggal halaman 1 / tengah 2,97 / 3,23 lawan 3,04 / 3,34; satu hari 1,52 lawan 1,45, satu minggu 1,54 lawan 1,50, satu bulan 1,29 lawan 1,31, satu kuartal 1,41 lawan 1,35; akun terbesar setahun halaman 1 / tengah 0,47 / 0,75 lawan 0,44 / 0,69; pihak 0,24 lawan 0,24; cabang 0,72 lawan 0,65.

*Ukuran M-5 (ringkasan `movements` saja, 1,25 juta baris, tercepat dari 5; tabel dasar lawan view, hasil SAMA pada keenamnya).* Satu hari 0,63 lawan 0,54 detik; satu minggu 0,64 lawan 0,54; satu bulan 0,69 lawan 0,71 (impas); satu kuartal 0,78 lawan 1,03; setahun 1,36 lawan 3,10; tanpa filter tanggal 2,57 lawan 7,28. Batas 30 hari selisih dipilih di titik impas.

*Cara mengulang pengukuran dan bukti hash (M-8).* Skrip pembanding tidak disimpan di repo: ia bergantung pada skrip pengisi data 1,1 juta baris dan pada MySQL sementara (datadir dihapus setelah ukur), jadi tidak berguna tanpa keduanya, dan memuat jalur lokal mesin pengukur. Cara mengulang: (1) MySQL 8.0 sementara di port bebas (tanpa password, `innodb_buffer_pool_size` 1 GB) dengan database kosong, dan aplikasi diarahkan lewat variabel lingkungan proses (`DB_*`), bukan `.env`; (2) `migrate`, seeder `PermissionSeeder`, `UnitSeeder`, `PreferenceSeeder`, `AdministratorSeeder`, `ModuleSettingPermissionSeeder`, `GlPostingStatusPermissionSeeder`, `AccountSeeder`, `TaxSeeder` (`CountrySeeder` memerlukan jaringan: isi baris mata uang `IDR` langsung di tabel `currencies`); (3) pengisi data berskala 0,65 (1,1 juta baris `general_ledgers`, 407 ribu jurnal, 97 ribu faktur penjualan), lalu `finance:rebuild-balances` dan `finance:reconcile-balances`; (4) salin `GeneralLedgerReport` (dan `TaxSummaryBuilder`/`TaxSummaryReport` untuk Rekap Pajak) dari commit pembanding dengan `git show <commit>:<berkas>` ke namespace lain (mis. `Legacy`, mengganti `namespace` dan menambah `use` untuk kelas satu namespace asal), buat dengan dependensi yang sama dari container, jalankan versi lama dan baru bergantian per skenario dalam satu proses (3 kali, ambil tercepat), dan bandingkan md5 dari JSON hasil `page()` atau `build()`. Skenario: lihat daftar di tabel; untuk kasus terburuk, tambah satu akun dengan 159.000 baris bertanggal sama (salin satu baris `general_ledgers` dengan id dan kode baru, `INSERT` per 2.000 baris, lalu `ANALYZE TABLE`). Pembanding Task 9.2: `cf3fa411` (lama) dan `b511bb20` (baru); putaran perbaikan ini: `cf3fa411`, `83fd9e8e`, dan kode kerja.

**Tes putaran perbaikan.** SQLite (per berkas, sesudah semua perubahan): `GeneralLedgerPagingEquivalenceTest` 12 tes (4.254 pernyataan; 5 tes baru: akun bertanggal seragam, tanpa baris dimuat, ringkasan tidak sesuai dicatat dan dibaca ulang, kolom bukan string, kontrak definisi view; fixture campuran ditambah akun dihapus lunak dan satu kasus rentang sempit); `GeneralLedgerReportTest` 12; `TaxSummaryReportTest` 64 (tes id faktur diperketat: `assertNull` dan kesetaraan `faktur()`); `FinanceReportFilterTest` 12; `BalanceReaderTest` 8; `YearEndClosingReportsTest` 19; `TrialBalanceReportTest` 26 (semua hijau; `withoutVite()` sementara di `tests/TestCase.php` tidak ikut commit). MySQL 8.0.45 sementara (database terpisah dari data ukur): `GeneralLedgerPagingEquivalenceTest` 12 tes hijau, termasuk tes kontrak definisi view terhadap cetakan `SHOW CREATE VIEW` MySQL. `TaxSummaryReportTest` tidak dijalankan di MySQL pada putaran ini (perubahannya hanya nilai null pada `fakturSources`; disk mesin uji nyaris penuh).

**Dua butir keputusan produk diputuskan pemilik produk 7 Desember 2026.** (1) Opsi "tanpa jurnal legacy tak seimbang" tetap 12 sampai 14 detik, diterima sebagai pengecualian eksplisit di U-5-52. (2) Pilihan C untuk ringkasan Buku Besar dikonfirmasi final (U-5-53); usulan B hanya menjadi pemicu ukur ulang, bukan janji implementasi.


### Berkas yang berubah (putaran 1: Task 1.1-1.3, 2, 3)

- Migration: `2026_12_04_100010_create_account_balances_table`, `2026_12_04_100011_create_report_ledger_line_view`.
- Model: `Finances/AccountBalance`, `Report/LedgerLineRow`.
- Ledger: `AccountBalanceProjector`, `AccountBalanceBucket`, `AccountBalanceReconciler`, `BalanceProjectionStatus`, `RebuildReport` (baru); `JournalService`, `FiscalPeriodService`, `JournalBackfillService`, `SalesInvoiceService`, `Traits/Submitable` (diubah).
- Laporan: `app/Services/Report/Finance/{BalanceReader,DateRange,FinanceBranchScope,FinanceReportFilter,TrialBalanceFilter,LedgerFilter}`.
- Perintah dan jadwal: `RebuildBalancesCommand`, `ReconcileBalancesCommand`, `routes/console.php`; `lang/{id,en}/report.php`.
- Test: `AccountSeederClassificationAuditTest`, `Ledger/AccountBalanceProjectorTest`, `Ledger/LedgerLineViewTest`, `Report/Finance/{BalanceReaderTest,FinanceReportFilterTest,ReportExporterRowsTest}`, `Support/AssertsAccountBalances` (baru); `AssetDisposalGainLossPostingTest`, `JournalRelationsTest`, `TaxSchemaTest` (diubah).
