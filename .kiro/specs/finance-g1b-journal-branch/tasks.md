# Implementation Plan: Finance G1b — Cabang pada Jurnal Posting Otomatis

## Overview

Urutan pengerjaan:

1. Keputusan dan audit data (Task 0–1).
2. Infrastruktur penentu cabang dan cabang per baris (Task 2).
3. Posting baru per jenis (Task 3).
4. Revaluasi Fase 6 (Task 4).
5. Checkpoint A (Task 5).
6. Backfill (Task 6).
7. Laporan dan peringatan (Task 7).
8. Dokumen dan staging (Task 8).
9. Checkpoint akhir (Task 9).

Lint/Pint dijalankan sekali di akhir.

**Prasyarat:**

- Branch baru dari `origin/feat/finance-engine` terbaru (BR-6, PRD Bagian 10). Jangan dari `feat/finance-p4-lookup-guard` (PR #381).
- Usulan U-G1b-1 sampai U-G1b-18 sudah diputuskan pemilik produk pada 10 Desember 2026 (disetujui sesuai rekomendasi); U-G1b-19 sampai U-G1b-21 (peringatan saldo awal, tiga tafsiran peringatan laporan, cakupan Buku Besar Pihak) juga 10 Desember 2026. Tidak ada task yang menunggu keputusan; dua hal terbuka (sikap backfill terhadap `soft_closed`, bentuk query peringatan bila MySQL lambat) dicatat di decision log dan Task 8.2.

**Aturan eksekusi:**

- Angka tidak boleh berubah (Requirement 4). Setiap task yang menyentuh posting membawa golden test-nya.
- Jangan melonggarkan guard `Journal::booted` dan `GeneralLedger::boot`.
- Jangan membaca sesi atau input pengguna untuk cabang jurnal.
- Test hanya di SQLite. Jangan menjalankan artisan atau test ke MySQL dev. Verifikasi MySQL dilakukan di staging (Task 8).
- Task `*` opsional; konfirmasi sebelum dilewati.

## Tasks

- [x] 0. Keputusan pemilik produk (diputuskan 10 Desember 2026)
  - [x] 0.1 U-G1b-1 sampai U-G1b-18 diputuskan pemilik produk 10 Desember 2026 (bagian "Pertanyaan yang sudah dijawab" `requirements.md`). Catat keputusan dengan tanggal absolut di `requirements.md` (tabel usulan menjadi tabel keputusan, kriteria yang bertentangan diubah) dan di `docs/prd/finance-decision-log.md`
  - [x] 0.2 Tidak ada butir yang ditolak atau diubah (semua disetujui sesuai rekomendasi), sehingga requirement, design, dan task tidak berubah selain status keputusan

- [-] 1. Audit data dan verifikasi anggapan (tanpa menulis data)
  - [x] 1.1 Pastikan kolom runtime `branch_id` ada pada `sales_invoices`, `purchase_invoices`, `payment_entries`, `delivery_notes`, `purchase_receipts`, `stock_entries`, `journal_vouchers`, dan `asset_value_adjustments` di skema test (`initPermissions`) dan staging. Catat bila ada yang tidak ada
    - _Requirements: 1.1, 5.1_
  - [ ] 1.2 Di staging (hanya baca), hitung per jenis dokumen yang sudah diposting:
    - dokumen bercabang kosong;
    - dokumen bercabang bukan cabang perusahaan;
    - aset tanpa lokasi;
    - aset yang pernah pindah lokasi antarcabang;
    - pelepasan aset dengan cabang faktur ≠ cabang lokasi aset;
    - dokumen stok dengan gudang beda cabang dari dokumen;
    - alokasi lintas cabang.
    
    Lampirkan hasilnya ke catatan task. Tujuannya mengukur besar kasus cabang tak tentu sebelum kode ditulis
    - _Requirements: 2.1, 5.10_
  - [x] 1.3 Verifikasi arti "perpindahan aset disetujui" pada `asset_movements` (status `Submitable`, pembatalan, amend) untuk rekonstruksi lokasi historis
    - _Requirements: 5.7; U-G1b-11_
  - [x] 1.4 Pastikan definisi cabang perusahaan di `BranchAccess` (SEC-11) dapat dipakai untuk cabang yang di-soft-delete; tentukan bentuk `CompanyBranchCheck`
    - _Requirements: 1.3_

- [x] 2. Infrastruktur penentu cabang dan cabang per baris
  - [x] 2.1 `BranchSubject`, `BranchResolution` (alasan sebagai konstanta), antarmuka `SourceBranchSource`, `SourceBranchRegistry`, `CompanyBranchCheck`, `DocumentBranchSource`, `NoBranchSource`; registrasi di service provider. Unit test per alasan
    - _Requirements: 1.1–1.3, 1.6_
  - [x] 2.2 `StockDocumentBranchSource` (Inventory) dengan cadangan gudang; `AssetBranchSource` (Asset) untuk jadwal, scrap, penyesuaian, dan pelepasan, termasuk mode `historical`. Unit test per kasus
    - _Requirements: 2.1–2.3_
  - [x] 2.3 `JournalLineDraft::$branchId` opsional; `JournalService::insertLines`/`insertJournal` memakai cabang baris efektif; `JournalDraftValidator` menolak kelompok cabang yang tidak seimbang (exception dan pesan baru, `lang/{id,en}`); `JournalReversalService` menyalin cabang per baris. Test: jurnal satu cabang identik dengan perilaku lama; jurnal multi-cabang seimbang diterima; tidak seimbang ditolak; pembalik menyalin per baris
    - _Requirements: 3.1–3.3, 4.4, 4.6_

- [x] 3. Posting baru membawa cabang
  - [x] 3.1 Sales Invoice dan Purchase Invoice (termasuk retur): pabrik konteks memakai registry. Golden: baris jurnal identik kecuali cabang; dokumen tanpa cabang tetap terposting tanpa cabang
    - _Requirements: 2.1, 4.1; U-G1b-1, U-G1b-4_
  - [x] 3.2 Payment Entry (bentuk Fase 2 dan pelunasan), `AllocationReclassPoster` (uang muka dan nota kredit). Test alokasi lintas cabang: seluruh jurnal di cabang sumber, angka sama
    - _Requirements: 2.1; U-G1b-3_
    - Pembaruan 11 Desember 2026 (pemilik produk, mengubah U-G1b-3): Payment Entry pembayaran faktur kini memakai cabang faktur yang dibayar (`DerivedDocumentBranch::forPaymentEntry`), bukan cabang aktif; tes alokasi lintas cabang di atas memakai Payment Entry yang cabangnya diatur langsung, jadi tetap sah untuk kasus yang tersisa (Payment Entry lama, nota kredit, uang muka). Tes controller: `DerivedBranchControllersTest`.
  - [x] 3.3 Delivery Note, Purchase Receipt (termasuk retur), Stock Entry (`item_receipt`, `item_issue`, biaya tambahan semua jenis). Test cadangan gudang dan gudang campuran
    - _Requirements: 2.1–2.2; U-G1b-7_
  - [x] 3.4 Empat jalur aset: pabrik konteks menentukan cabang sendiri lewat registry dan `AssetBranchSource` (bentuk ini disetujui pemilik produk 10 Desember 2026, menggantikan rumusan "pabrik menerima cabang dari listener"); listener tetap memilih `AssetCategoryAccount` dari lokasi aset yang sama (`$asset->branch()`). Test: penyusutan, scrap, penyesuaian, pelepasan (cabang faktur, kasus lokasi beda cabang ujung ke ujung, dan kunci posting pelepasan dikunci terhadap `PostingService`)
    - _Requirements: 2.1, 2.3, 2.4; U-G1b-5, U-G1b-6_
  - [x] 3.5 Balik `AutomaticJournalBranchTest` dan pernyataan cabang kosong di `ReturnCreditAllocationTest`: jurnal otomatis membawa cabang dokumen
    - _Requirements: 7.6_
  - [ ]* 3.6 Write golden tests lintas jenis: satu skenario per jenis posting dibandingkan dengan snapshot baris sebelum perubahan (B-1)
    - **Validates: Requirements 4.1, 11.2**

- [x] 4. Revaluasi selisih kurs per cabang (Fase 6)
  - [x] 4.1 `FxRevaluationService::postUnderLock`: cabang per baris posisi dari registry; baris laba/rugi lawan dipecah per cabang; kas/bank tanpa cabang. `posting_key`, `fx_revaluations`, `fx_revaluation_lines` tidak berubah
    - _Requirements: 9.1, 3.4_
  - [x] 4.2 Test: total laba/rugi sama dengan sebelum; setiap cabang seimbang; pembalikan terjadwal menyalin cabang per baris; pratinjau tidak berubah
    - _Requirements: 9.1, 11.1_
  - [x] 4.3 Test Neraca per cabang seimbang sesudah jurnal penutup tahun tanpa cabang (B-8, U-G1b-9)
    - _Requirements: 9.2, 11.5_

- [x] 5. Checkpoint A: posting baru
  - Jalankan test Finance (Ledger, Posting, Settlement, Closing) dan Report Finance per berkas, termasuk `LedgerWriteAllowlistTest`, P-3 proyeksi (Fase 5), dan test paritas. Semua hijau sebelum lanjut
  - [ ]* 5.1 Write property tests B-2 dan B-3 (dataset acak: 2–3 cabang, dokumen tanpa cabang, pembalikan, pembatalan, alokasi lintas cabang, revaluasi)
    - **Validates: Requirements 4.3, 4.4, 11.3**

- [x] 6. Backfill
  - Catatan wajib sebelum 6.1 (putaran perbaikan 1, 10 Desember 2026):
    - Zona waktu: `asset_movements.transaction_date` adalah `date` dalam hari kalender perusahaan, sedangkan `journals.transaction_date` memakai konvensi hari penyimpanan. Ubah tanggal jurnal ke hari kalender perusahaan sebelum membangun `BranchSubject` historis, dan tambah test untuk perpindahan pada hari yang sama dan dekat tengah malam. Dikerjakan di Task 6.1 (`JournalBranchBackfillService::companyDay`) dengan tes hari yang sama dan dekat tengah malam di `JournalBranchBackfillTest`.
    - Dry-run tidak dapat membedakan kolom `branch_id` dokumen yang tidak ada dari dokumen yang memang tanpa cabang (`document_without_branch`; daftar alasan dikunci Requirement 5.10). Laporan dry-run menyebut log peringatan pembaca dokumen sebagai pembedanya.
    - Cache dokumen `DocumentBranchReader` tumbuh tanpa batas pada proses konsol panjang: service backfill dan perintahnya WAJIB memanggil `SourceBranchRegistry::flush()` per jendela (design, bagian `SourceBranchRegistry`).
    - Aturan keamanan yang disetujui pemilik produk: lokasi aset historis hanya bila perpindahan jelas (tujuan terakhir sama dengan lokasi sekarang; perpindahan `canceled` sesudah tanggal jurnal membuat lokasi tak tentu); cadangan gudang hanya bila baris bernilai (tidak dihapus, `quantity` bukan nol) berada pada satu gudang/cabang. Test 6.4 mencakup keduanya.
  - [x] 6.1 `JournalBranchBackfillService` + `JournalBranchBackfillLog`: jendela primary key; pemeriksaan konsistensi header/baris; pembalik memakai subjek jurnal asal; `preload` + `resolve(historical)`; UPDATE query builder `WHERE branch_id IS NULL` pada `journals` dan `general_ledgers` (hanya `branch_id`, `updated_at`); log sebelum commit; `BalanceProjectionStatus::forget()` sebelum tulis pertama; keluaran sesuai design
    - _Requirements: 5.2–5.7, 5.9–5.11, 6.1_
  - [x] 6.2 Perintah `finance:backfill-journal-branches {--dry-run} {--chunk=500} {--limit=}` dengan validasi rentang opsi (pola `BackfillPartyLinesCommand`) dan pesan langkah berikutnya (`finance:rebuild-balances`, `finance:reconcile-balances`)
    - _Requirements: 5.1, 5.8, 6.2, 8.4_
  - [x] 6.3 Daftarkan service di `LedgerWriteAllowlistTest::ALLOWED_BULK_MUTATIONS` dengan pemeriksaan kolom per kolom (hanya untuk service ini). Perluas pola UPDATE ke tabel `journals`, lalu masukkan penulis `journals` yang sudah ada ke daftar izin: `JournalReversalService`, `SalesInvoiceService`, `Traits/Submitable.php`. Sebelum itu jalankan pemindaian ulang (`Journal::query()` / `table('journals')` dengan `update`) supaya tidak ada yang terlewat
    - _Requirements: 5.12, 11.6_
    - Usulan menunggu konfirmasi pemilik produk (belum disetujui): sikap backfill terhadap periode `soft_closed`/putaran cek yang berjalan; sementara hanya peringatan pada keluaran perintah (lihat design, catatan penyempurnaan sesudah review).
  - [x] 6.4 Test backfill (B-4, B-5, B-6), yang membuktikan:
    - dry-run tanpa tulis;
    - idempoten;
    - nilai yang ada tidak ditimpa;
    - debit/kredit tetap;
    - baris soft-deleted ikut terisi;
    - jurnal tidak konsisten dilewati;
    - revaluasi multi-cabang dan jurnal penutup tidak dihitung tidak konsisten;
    - setiap alasan terhitung;
    - hasil sama dengan posting baru;
    - pembalik sama dengan asalnya;
    - status proyeksi terhapus;
    - `BalanceProjectionCheck` gagal sebelum rebuild dan lulus sesudahnya;
    - rebuild lalu reconcile hijau;
    - `balance_amount` tidak berubah
    - _Requirements: 5, 6, 11.4_

- [x] 7. Laporan dan peringatan
  - [x] 7.1 `branch_incomplete` bersyarat dengan jumlah jurnal; teks baru `lang/{id,en}/report.php`; halaman, PDF, dan CSV Arus Kas mengikuti aturan Fase 5 Requirement 9.5
    - _Requirements: 7.1, 7.7_
  - [x] 7.2 Peringatan `branch_cross_allocation` pada laporan per cabang; `statement_branch` Buku Besar Pihak diganti
    - _Requirements: 7.2, 7.3_
  - [x] 7.3 Rekap Pajak: bagian jurnal menurut cabang baris, bagian faktur menurut cabang faktur; `tax_summary_branch` diganti
    - _Requirements: 7.4_
  - [x] 7.4 Test laporan: peringatan muncul saat ada jurnal otomatis tanpa cabang dan hilang sesudah backfill; laporan semua cabang identik sebelum/sesudah; ukur biaya query peringatan pada dataset besar test (catat angka)
    - _Requirements: 7.1–7.4, 4.2, 11.5_
    Hasil ukur 10 Desember 2026 (sebelum penambahan `branch_opening`, yang menambah satu query berbentuk sama; SQLite dalam memori di mesin pengembang RAM 8 GB, bukan MySQL; dataset dibuat dengan pengisi massal, bukan lewat service posting: 400.000 jurnal dan 1.080.000 baris `general_ledgers`, empat tahun, lima cabang, 5% jurnal bukan bersumber dokumen; skrip ukur sementara tidak disimpan di repo, karena default-nya memasukkan jutaan baris). Pada kasus terburuk sebelum backfill (99% jurnal tanpa cabang): bentuk awal (baris tanpa cabang lebih dulu, di-join ke jurnal) 1,8 sampai 2,2 detik karena SQLite memindai seluruh jurnal; bentuk final (jurnal menurut `transaction_date` lebih dulu, lalu `EXISTS` baris tanpa cabang lewat indeks `(journal_id, line_no)`) 0,28 detik untuk satu bulan, 0,45 detik untuk setahun, dan 1,06 detik tanpa batas tanggal. Sesudah backfill (1% tanpa cabang): sekitar 0,30 detik satu bulan, 0,56 detik setahun, dan 1,77 detik tanpa batas tanggal. **Target "tidak lebih dari 100 ms pada 1 juta baris" TIDAK tercapai di SQLite** (waktu bergantung pada jumlah jurnal dalam rentang karena tiap jurnal diperiksa lewat indeks). Angka MySQL belum ada: pengukuran MySQL, termasuk EXPLAIN, menjadi butir Task 8.2. Biaya query alokasi lintas cabang (`payment_allocations`) belum diukur karena dataset tidak memuat alokasi; query itu memakai indeks `(allocatable_type, allocatable_id, status)` dan tabel `payment_entries` dan faktur menurut kunci utama. Tes memastikan jumlah query peringatan tetap (tidak tumbuh bersama jumlah jurnal). Pilihan bila MySQL ternyata lambat dan butir ukurnya (Task 8.2 butir 9) ada di langkah 8.2. Catatan: Neraca per cabang selalu membayar kasus tanpa batas tanggal (rentangnya dari awal sampai tanggal laporan), jadi 1 sampai 2 detik pada data uji ini adalah biaya normal, bukan kasus terburuk.

- [-] 8. Dokumen, keputusan, dan staging
  - [x] 8.1 Perbarui `docs/prd/finance-engine-prd.md`:
    - butir 18.3 #4 (status G1b);
    - langkah deploy khusus G1b di 18.4 (urutan Requirement 10.1);
    - catatan efek visibilitas (Requirement 8.2).
    
    Perbarui juga `docs/prd/finance-decision-log.md` (entri G1b dan keputusan U-G1b) dan `.kiro/specs/finance-p5-reporting/{requirements,design,tasks}.md` (G1, Requirement 9.5, U-5-27, U-5-39 ditandai diperbarui oleh G1b)
    - _Requirements: 10.3, 8.2_
  - [ ] 8.2 Staging (manual, bersama pemilik produk):
    1. snapshot laporan semua cabang;
    2. dry-run;
    3. tinjau alasan cabang tak tentu;
    4. backfill, sambil mencatat waktu jalan per jenis sumber (menentukan perlu tidaknya `preload` untuk `AssetBranchSource`, yang kini satu query per jurnal aset);
    4a. EXPLAIN UPDATE `journals` dan UPDATE baris `general_ledgers` (indeks terpakai, tidak ada pemindaian penuh);
    4b. uji dua sesi paralel untuk `lockForUpdate`: sesi kedua yang mengisi header jurnal yang sama tidak menimpa dan terhitung `concurrent`, header dan baris tidak pernah berbeda cabang;
    5. rebuild;
    6. reconcile hijau;
    7. bandingkan snapshot (harus identik);
    8. coba laporan per cabang dan daftar Jurnal dengan pengguna cabang biasa;
    9. **Syarat rilis (review putaran 3, I-4 dan M-1): ukur peringatan cakupan cabang di MySQL staging.** EXPLAIN dan waktu KEDUA bentuk query, "jurnal dulu menurut `transaction_date` lalu EXISTS baris tanpa cabang" (bentuk sekarang) dan "baris dulu lewat indeks FK `branch_id` lalu join jurnal" (di MySQL InnoDB indeks FK itu otomatis ada; di SQLite tidak, sehingga pilihan bentuk dari SQLite dapat terbalik), sebelum dan sesudah backfill, untuk Neraca tanpa batas tanggal (biaya NORMAL setiap Neraca per cabang), Buku Besar satu bulan, hitungan `branch_opening` (termasuk Arus Kas per cabang dengan rentang pembanding yang tidak tercakup, yang bisa menjalankan DUA hitungan saldo awal tanpa batas bawah tanggal, selain dua hitungan rentang dan dua hitungan alokasi), dan query alokasi lintas cabang (`CrossBranchAllocations`; belum pernah diukur). Tanpa indeks baru (U-5-55, tanpa migration G1b); keputusan bentuk query atau indeks menunggu angka MySQL. Bila di atas target, pemilik produk memilih: terima biaya itu, ganti bentuk query (dapat per driver), batasi rentang, simpan hitungan di proyeksi saldo, atau tambah indeks (berbenturan dengan U-5-55).
    
    Lampirkan keluaran ke PR checkpoint
    - _Requirements: 10.1, 10.2_

- [ ] 9. Checkpoint akhir
  - Jalankan suite penuh (paratest, seperti catatan Fase 4) dan Vitest bila ada perubahan JS; `vendor/bin/pint --dirty --format agent`; `npm run lint` bila ada perubahan JS. Review akhir putaran (kesesuaian spek + `security-audit` terfokus pada penentu cabang, backfill, dan visibilitas). Tanyakan pemilik produk sebelum menutup G1b
