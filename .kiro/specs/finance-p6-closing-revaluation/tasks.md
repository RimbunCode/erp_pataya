# Implementation Plan: Finance P6 — Period Closing, Year-End, FX Revaluation

## Overview

Urutan: verifikasi + keputusan kebijakan (1), skema aditif (2), penegakan status periode (3), kerangka checklist + check (4), UI Tutup Periode (5), revaluasi FX (6–7), penutupan tahun (8), pelaporan `excludeClosing` (9), checkpoint akhir (10); Task 11 (tanggal pembukuan titik posting lain) adalah tugas lanjutan di luar checkpoint 10 dan dikerjakan sesudahnya. **`finance_enforce_fiscal_period` tetap `false` secara bawaan**: D-21 sudah diputuskan (4 Desember 2026), tetapi pengaktifan produksi menunggu periode historis terisi dan satu siklus tutup bulan berhasil di staging; merge tidak mengubah perilaku produksi selain: tanggal pembukuan Sales/Purchase Invoice dan tanggal pelepasan aset lewat invoice (D-21), hari kurs dan hari versi aturan pajak yang kini mengikuti hari zona waktu perusahaan (termasuk kurs Payment Entry dini hari 00.00 sampai 06.59 WIB, karena pemilih kurs dokumennya sama), penolakan approve penjualan aset yang punya penyusutan terposting sesudah tanggal faktur, serta izin `close_period` untuk mengubah setting `close_sequential` dan `enforce_fiscal_period`. Lint/Pint sekali di akhir.

**Status:** putaran 1 (6 Desember 2026) mengerjakan Task 1, 2, dan 3 (termasuk 3.3 opsional) serta penerapan D-21 pada invoice (3.4); perbaikan review (penjaga lookup, label status, identitas approver pada mode antrean, pelepasan aset, hari kurs dan pajak, izin `close_sequential`) dicatat di 3.5; putaran perbaikan r2 (6 Desember 2026: penolakan penjualan aset sesudah penyusutan terposting, pengguna nonaktif, izin `enforce_fiscal_period`, event lama tanpa `approvedById`) dicatat di 3.6. Putaran 3 (6 Desember 2026) mengerjakan Task 4 (kerangka checklist dan 12 pemeriksaan, override warning, perintah `finance:run-close-checks`); keputusan pemilik produk 7 Desember 2026 untuk U-6-12, U-6-13, U-6-14, U-6-19 (U-6-15, U-6-16, dan U-6-18 disetujui 7 Desember 2026; U-6-17 tetap usulan, `requirements.md`); perbaikan review Task 4 dikerjakan pada putaran yang sama. Putaran 4 (7 Desember 2026) mengerjakan Task 5 (5.0, 5.1, 5.2: gerbang soft close, halaman Tutup Periode, penanda pada halaman jurnal); U-6-20 sampai U-6-26 disetujui pemilik produk 7 Desember 2026, dengan U-6-22 diubah (`requirements.md`). Putaran perbaikan review Task 5 (7 Desember 2026) dicatat pada 5.3. Putaran 5 (7 Desember 2026) mengerjakan Task 6 (revaluasi unrealized FX, termasuk tugas opsional 6.5); usulan U-6-27 sampai U-6-36 menunggu pemilik produk (`requirements.md`). Putaran 6 (7 Desember 2026) mengerjakan Task 8 dan Task 9 (penutupan tahun buku, jurnal penutup, penyesuaian pelaporan; opsional 8.4 dan 9.2 ikut); U-6-37 sampai U-6-42 disetujui pemilik produk 7 Desember 2026 setelah review independen, dengan U-6-43 sampai U-6-45 (penegakan tidak dapat dimatikan selama ada tahun tertutup, izin tahun cukup, kolom jurnal penutup pada Neraca Saldo) dan putaran perbaikan review (`requirements.md`, dicatat pada 8.6 dan 9.3). Task 7 (manual, staging), 10, dan 11 belum dikerjakan.

**Prasyarat**: Fase 1, 4, 5 selesai; D-21/D-22/D-23/D-24 sudah terjawab (disetujui pemilik produk 4 Desember 2026, dicatat 6 Desember 2026); peran akun `unrealized_fx_*` dan `retained_earnings` dapat dipetakan akuntan. Branch baru dari `origin/feat/finance-engine` terbaru (BR-6, PRD Bagian 10). Sebelum Task 1.2 dan revaluasi (6-7): bahas lagi baris kas/bank valas yang belum mengisi `foreign_*` (U-7-8 Fase 4; keputusan 4 Desember 2026, lihat `requirements.md`, Prasyarat).

**Aturan eksekusi**:
- `transaction_date` posting hanya diubah sesuai keputusan D-21 (tanggal dokumen; Requirement 9): Sales Invoice, Purchase Invoice, dan pelepasan aset lewat invoice; titik posting lain (Delivery Note, Purchase Receipt, Stock Entry, depresiasi, scrap, penyesuaian aset) tetap tanggal approve sampai Task 11.
- Blocking check tidak boleh dapat di-override dalam kode maupun UI.
- Operasi penutupan/revaluasi harus atomik dan idempoten; uji dengan injeksi kegagalan.
- Task `*` opsional; konfirmasi sebelum dilewati.

## Tasks

- [x] 1. Verifikasi dan kebijakan
  - [x] 1.1 Dokumentasikan alur tanggal pembukuan setiap titik posting (invoice `now()`, payment `date ?? now()`, depresiasi, dll.) dan usulkan opsi D-21 bersama dampak ke Faktur Pajak/pajak; kirim ke pemilik produk dan akuntan
    - _Requirements: 9.1–9.4_
    - Putaran 1 (6 Desember 2026): didokumentasikan di `task-1-findings.md` (bagian 1.1). D-21 sudah diputuskan pemilik produk (4 Desember 2026); titik posting selain invoice dan pelepasan aset (U-6-4) serta `tax_invoice_date` kini menjadi tugas lanjutan Task 11 (11.1 sampai 11.3).
  - [x] 1.2 Audit akun bermata uang asing (`accounts.currency_code`) dan kelengkapan jejak `foreign_*` pada baris kas/bank dan piutang/utang valas (data Fase 4); daftar akun yang tidak dapat direvaluasi
    - _Requirements: 4.2_
    - Putaran 1: kueri audit disiapkan di `task-1-findings.md` (bagian 1.2) tetapi **belum dijalankan** (basis data dev tidak dapat diakses dari sesi ini); daftar akun yang tidak dapat direvaluasi menunggu hasil kueri di staging.
  - [x] 1.3 Tentukan pemetaan `retained_earnings` (akun "Laba" pada seeder = laba ditahan atau laba tahun berjalan?) dan `unrealized_fx_*` bersama akuntan; catat di decision log
    - _Requirements: 6.9, 4.10_
    - Putaran 1: hanya pencatatan. D-24 dicatat di decision log (4 Desember 2026): operator atau akuntan memilih akun; sistem tidak menebak. Temuan: akun "Laba" seeder adalah akun grup (tidak dapat diposting). Pemetaan akun COA nyata dikonfirmasi akuntan nanti.
  - [x] 1.4 Tinjau mekanisme notifikasi in-app yang ada (`app/Notifications`, `Services/Core/Notification`) untuk pemberitahuan pembukaan kembali
    - _Requirements: 7.6_
    - Putaran 1: ditinjau (`task-1-findings.md`, bagian 1.4); memakai `NotifyUser` dengan `PeriodReopenedNotification`.

- [x] 2. Skema aditif
  - [x] 2.1 Migration: perluas `fiscal_periods` (status tiga nilai, kolom `soft_closed_*`, `hard_closed_*`, `reopened_*`, `reopen_reason`) + migrasi data `closed → hard_closed` (reversible); `fiscal_years` (`closing_journal_id`, `closed_*`)
    - _Requirements: 1.1, 1.3_
  - [x] 2.2 Migration `journals`: `is_closing`, `is_revaluation`, `posted_in_soft_closed`, `posted_in_reopened_period` + indeks
    - _Requirements: 1.4, 6.3, 4.5, 7.5_
  - [x] 2.3 Migration + model: `fiscal_period_transitions`, `period_close_runs`, `period_close_run_items`, `fx_revaluations`, `fx_revaluation_lines`; izin per model; test `initPermissions()`
    - _Requirements: 1.3, 2.1, 4.1, 10.2_
    - Putaran 1: hanya `FxRevaluation` memakai `DataTable` (izin `select`, `read`, `post`) dan diuji `initPermissions()` no-op; tabel lain memakai model biasa (U-6-11); izin `FiscalPeriod` diperluas; izin `YearEndClosing` menyusul bersama Task 8.
  - [x] 2.4 Tambah peran `unrealized_fx_gain`, `unrealized_fx_loss`, `retained_earnings` ke `AccountRole` + label; perluas `finance:init-posting-profile` (laporan peran belum terpetakan); setting `finance_close_sequential`, `finance_pending_doc_check_types`
    - _Requirements: 4.10, 6.9_
    - Putaran 1: `finance:init-posting-profile` memuat bagian "peran penutupan periode" (belum dipetakan; akun ekuitas non-grup sebagai bahan pilihan, bukan usulan); peran tidak pernah dipetakan otomatis.

- [x] 3. Penegakan status periode (butuh D-22/D-23)
  - [x] 3.1 `FiscalPeriodService::assertCanPost()` dan properti `JournalDraft::allowSoftClosed`; integrasikan ke `JournalService::post()` (ganti `assertOpen`); tandai `posted_in_soft_closed`/`posted_in_reopened_period`
    - _Requirements: 1.4–1.6_
    - Putaran 1: juga menggantikan `assertOpen` pada pra-pemeriksaan Journal Voucher (request dan service); `allowSoftClosed` tidak pernah berasal dari input pengguna. Requirement 1.6 (soft close mensyaratkan penegakan aktif) belum dipasang: U-6-1.
  - [x] 3.2 Transisi status (`softClose`, `hardClose`, `reopen`) dengan `lockForUpdate`, izin (`close_period`, `hard_close_period`, `reopen_period`), riwayat `fiscal_period_transitions`, log audit, notifikasi pembukaan
    - _Requirements: 1.2–1.3, 1.7, 7.1, 7.3–7.4, 7.6, 8.1, 8.4_
    - Putaran 1: `softClose`, `hardClose`, `reopen` (rute dan tombol yang ada dipetakan ke soft close dan buka kembali dengan alasan wajib; hard close belum punya rute, menunggu Task 4-5). Gerbang checklist soft close (Req. 2.8) dipasang Task 4.4.
  - [x]* 3.3 Write tests
    - **P-1** matriks status × pengguna × izin × `allowSoftClosed` (acak seed tetap); transisi sah/tidak sah; konkurensi dua operator; **P-10** audit
    - **Validates: Requirements 1.2–1.7, 7.1–7.5, 8.1**
    - Putaran 1: opsional `*` dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026): `FiscalPeriodStatusTest` (matriks 36 kombinasi deterministik, bukan acak), `InvoiceBookingDateTest`, `PeriodClosingSchemaTest`.
  - [x] 3.4 (ditambahkan putaran 1) Terapkan D-21: `FiscalPeriodService::bookingDate()` dan `assertDocumentDateCanBePosted()`; Sales Invoice dan Purchase Invoice (termasuk retur, pelepasan aset lewat invoice, ulangan posting Purchase Invoice) memakai tanggal dokumen; tes karakterisasi F-19 diubah mengikuti keputusan
    - _Requirements: 9.1–9.2, 9.4_
  - [x] 3.5 (ditambahkan setelah review putaran 1, 6 Desember 2026) Perbaikan dan keputusan pemilik produk: penjaga lookup model baru tanpa `DataTable` (`lookupRequiresSelectPermission()` dan `lookupPermissionModel()`); validasi `pending_doc_check_types` (elemen harus string); label status pada pesan galat dan notifikasi; identitas approver pada mode antrean (`approvedById`, `PostingActor`) termasuk ulangan dari Status Posting; jurnal pelepasan aset ikut tanggal dokumen dengan akumulasi penyusutan sampai tanggal itu; hari kurs dan versi aturan pajak dibaca dari hari dokumen dalam zona waktu perusahaan; mengubah `close_sequential` memerlukan izin `close_period`
    - _Requirements: 1.10, 9.1, 9.5, 9.6_
  - [x] 3.6 (ditambahkan setelah review putaran 1, putaran perbaikan r2, 6 Desember 2026) Keputusan pemilik produk: approve Sales Invoice yang menjual aset ditolak bila aset punya jadwal penyusutan terposting sesudah tanggal pembukuan invoice (titik approve dan penjaga di listener); `PostingActor` memperlakukan pengguna nonaktif sebagai tanpa pengguna; listener posting membaca `approvedById ?? null` (event lama); mengubah `enforce_fiscal_period` memerlukan izin `close_period` (Pengaturan Keuangan dan halaman Periode Fiskal); catatan rilis kurs Payment Entry dan draft pajak dini hari; teks spek disegarkan
    - _Requirements: 1.10, 9.6, 9.7_

- [x] 4. Kerangka checklist dan pemeriksaan
  - [x] 4.1 `PeriodCloseCheck`, `CheckResult`, `CheckSeverity`; `PeriodCloseService::runChecks()` menyimpan run + item; konfigurasi daftar check di `config/finance.php`; kedaluwarsa run (Req. 2.7)
    - _Requirements: 2.1, 2.4, 2.7_
    - Putaran 3 (6 Desember 2026): `app/Services/Finances/Closing` (`CheckSeverity`, `CheckResult`, `PeriodCloseCheck`, `PeriodCloseService`); daftar check di `config/finance.php` (`closing.checks`); kedaluwarsa lewat `FiscalPeriodService::hasLedgerActivitySince()` (U-6-16; jurnal dan antrean baru, `runChecks()` mengunci baris periode lebih dulu). Hasil hanya hitungan dan id (U-6-15).
  - [x] 4.2 Check blocking: `PostingQueueCheck`, `LedgerIntegrityCheck`, `TrialBalanceCheck`, `BalanceProjectionCheck`, `SubledgerCheck`, `DepreciationPostedCheck`, `FxRevaluationPostedCheck`, `PreviousPeriodsClosedCheck`, `RevaluationReversalPendingCheck`
    - _Requirements: 2.2_
    - Putaran 3: sembilan check di `Checks/`; rekonsiliasi Fase 1/4/5 dipakai lewat service-nya dan dibatasi ke periode (`LedgerReconciliationService::run(..., $period)`, `AccountBalanceReconciler::forPeriod()`). Neraca Saldo tanpa jurnal `legacy_unbalanced` (keputusan U-6-12, 7 Desember 2026); seluruh antrean posting menahan; periode dengan saldo valas belum dapat lulus sebelum Task 6 (U-6-18).
  - [x] 4.3 Check warning: `PendingDocumentsCheck`, `UnclassifiedTaxCheck`, `LegacyUnbalancedCheck`, `StockValuationCheck`* (`PostingDateMismatchCheck` tidak dibuat: D-21 memilih tanggal dokumen)
    - _Requirements: 2.3_
    - Putaran 3: tiga check warning dibuat; `StockValuationCheck`* belum dibuat (U-6-17). Jenis dokumen `PendingDocumentsCheck` mengikuti setting `finance_pending_doc_check_types` (keputusan U-6-19, 7 Desember 2026: belum disetujui = `draft` atau `need_approval`).
  - [x] 4.4 Override warning dengan alasan + izin `override_close_warning`; blocking tidak dapat di-override; hard close ditolak bila blocking `fail`
    - _Requirements: 2.5–2.6, 2.8_
    - Putaran 3: `PeriodCloseService::overrideWarning()` (izin dari peran, alasan wajib, id diverifikasi, putaran terbaru dan segar, audit); gerbang hard close ditambah penolakan item blocking yang tidak lulus. **Gerbang soft close (Req. 2.8) belum dipasang**: ditunda ke Task 5 bersama tombol pemeriksaan (keputusan U-6-13, 7 Desember 2026); override ditolak pada periode `hard_closed`; gerbang hard close mewajibkan tiap kunci blocking terdaftar berstatus `pass`; `blockingFailures(forSoftClose: true)` sudah siap.
  - [x]* 4.5 Write tests tiap check (kasus lulus dan gagal yang disuntikkan)
    - **P-2** blocking tak dapat di-override; **P-3** run kedaluwarsa setelah jurnal baru
    - **Validates: Requirements 2.1–2.8**
    - Putaran 3: `PeriodCloseChecksTest`, `PeriodCloseServiceTest`, `RunPeriodCloseChecksCommandTest` (`tests/Feature/Finances/Closing`).
  - [x] 4.6 Perintah `finance:run-close-checks {period}` untuk eksekusi terjadwal/manual dan keluaran terstruktur
    - _Requirements: 8.3_
    - Putaran 3: `RunPeriodCloseChecksCommand` (`finance:run-close-checks {period} [--json]`; id atau nama periode; keluar non-nol bila blocking gagal).

- [x] 5. Antarmuka Tutup Periode
  - [x] 5.0 (catatan dari review Task 4, 7 Desember 2026) Pasang gerbang soft close (Req. 2.8, keputusan U-6-13) bersama tombol "Jalankan pemeriksaan"; controller membatasi frekuensi (pembatas bernama `periodCloseRun`) dan mengunci per periode agar dua putaran berat tidak berjalan bersamaan, serta memanggil `PeriodCloseService::runChecks()` di luar transaksi lain (kunci periode singkat di dalamnya akan tertahan bila ada transaksi luar; tidak ada penjaga `DB::transactionLevel()` karena tes berjalan di dalam transaksi tes); sediakan rute tujuan tautan yang belum ada (`balance_projection`, `depreciation_posted`, `fx_revaluation_posted`, `revaluation_reversal_pending`)
    - _Requirements: 2.8, 2.9_
    - Putaran 4 (7 Desember 2026): gerbang soft close dipasang di `FiscalPeriodService` (`closeGate()` dan `assertCloseGate()`, satu pintu dengan hard close), jadi berlaku bagi tombol Tutup pada halaman Periode Fiskal lama dan aksi soft close baru. `PeriodCloseController::runChecks` memeriksa `close_period` dari database (`userHolds`), menolak periode `hard_closed`, mengunci per periode (`Cache::lock`, batas umur `finance.closing.run_lock_seconds`), menolak putaran berulang dalam jeda `finance.closing.run_cooldown_seconds` (bawaan 10 detik, U-6-21), dan rutenya dibatasi pembatas bernama `periodCloseRun` (20 per menit per pengguna, kunci tersendiri); `runChecks()` dipanggil di luar transaksi lain. Tautan yang belum ada: `depreciation_posted` ke daftar Aset, `fx_revaluation_posted` ke Kurs, `revaluation_reversal_pending` ke Jurnal (cadangan di controller, bukan di check; halaman revaluasi menyusul Task 6.6), `balance_projection` berupa petunjuk teks perintah `finance:rebuild-balances` karena tidak ada halaman perbaikannya (U-6-24).
  - [x] 5.1 `PeriodCloseController` + rute + izin; halaman `Finances/PeriodClose/Index.jsx` (daftar periode, jalankan pemeriksaan, hasil checklist, aksi sesuai izin/status, konfirmasi + alasan, riwayat transisi, banner enforcement)
    - _Requirements: 3.1–3.3_
    - Putaran 4: rute `periodClose.*` di grup `/settings/periodClose` (`index`, `runChecks`, `softClose`, `hardClose`, `reopen`, `override`); izin mengikuti `FiscalPeriod` (`select` halaman, `close_period` pemeriksaan dan soft close, `close_period` dan `hard_close_period` hard close, `reopen_period`, `override_close_warning`), setiap aksi diperiksa ulang dari database oleh service; halaman `Finances/PeriodClose/Index.jsx` (dengan `CheckItem.jsx` dan `PeriodActionDialog.jsx`): daftar periode per tahun, periode terpilih lewat `?period=` (id diverifikasi server, id tak dikenal diabaikan), hasil putaran terbaru (status, item blocking dan peringatan, pesan, petunjuk, tautan, rincian hitungan/id), peringatan putaran kedaluwarsa, tombol sesuai status dan izin (Soft Close dan Hard Close nonaktif dengan alasan gerbang bila putaran belum ada, gagal, tidak lengkap, atau kedaluwarsa), dialog konfirmasi dengan alasan, riwayat transisi, banner penegakan nonaktif dengan tautan ke Periode Fiskal. Menu "Period Close" di grup Module Settings (urutan 35, model `FiscalPeriod`). Halaman Periode Fiskal lama tetap memiliki tombol Soft Close dan Buka Kembali; galat gerbang (kunci `status`) kini tampil di dialognya dengan tautan ke Tutup Periode, dan halaman itu menautkan ke Tutup Periode (U-6-20: pilihan paling sederhana, tanpa membuang fitur yang sudah dipakai). **Deploy:** jalankan `php artisan db:seed --class=DeskSeeder` (idempoten) agar menu muncul; izin tidak berubah (semua sudah ada pada `FiscalPeriod`), jadi `initPermissions` tidak perlu diulang.
  - [x] 5.3 (ditambahkan setelah review Task 5, 7 Desember 2026) Putaran perbaikan: keputusan pemilik produk (U-6-22 diubah: alasan wajib pada hard close lewat rute halaman; keterangan urutan D-23 pada tombol Tutup Sementara; U-6-15, 16, 18, 20, 21, 23 sampai 26 disetujui) dan perbaikan I-1 (putaran tanpa `finished_at` ditampilkan belum selesai, `set_time_limit` dan `run_lock_seconds` lewat env), M-1 (pembatas bernama `periodCloseRun`), M-2 (galat 403/429 inline), M-4 (alasan gerbang hanya bagi pemegang izin), M-5 (kedaluwarsa dihitung sekali per muat), M-6 (breadcrumb), M-7 (galat `run_id` di dialog override, galat halaman dibersihkan), M-8 (status dibaca ulang sesudah kunci), M-9 (aria-describedby dan penjelasan lencana untuk pembaca layar); batasan yang diketahui dicatat di `requirements.md` (Requirement 3, butir 9)
    - _Requirements: 2.12, 3.1–3.6_
  - [x] 5.4 (ditambahkan setelah review diff 5.3, 7 Desember 2026) Perbaikan: `set_time_limit` hanya dinaikkan bila batas PHP sekarang > 0 dan lebih kecil dari `run_lock_seconds`, dan dipulihkan di `finally` (tes `max_execution_time` tidak berubah); umur kunci = `run_lock_seconds` + 60 detik (catatan timeout web server/proxy di `config/finance.php` dan deploy); galat 403/429 lewat opsi per-visit `onHttpException` (return `false`: tanpa modal dan tanpa toast ganda) hanya pada tombol Jalankan Pemeriksaan dan dialog aksi, galat dialog tampil di dalam dialog, listener global dihapus; `PeriodCloseService::runChecks` menolak periode `hard_closed` di bawah kunci (perintah `finance:run-close-checks` melaporkannya tanpa jejak panggilan); `gate` (masalah dan nama periode sebelumnya) tidak dikirim bagi pengguna tanpa izin aksinya; `aria-invalid` hanya untuk galat alasan
    - _Requirements: 2.12, 3.6_
  - [x] 5.2 Penanda "diposting saat soft close" pada halaman jurnal; terjemahan `lang/id` & `lang/en`; test `.rtl.test.jsx`
    - _Requirements: 3.4–3.5_
    - Putaran 4: halaman detail Jurnal (`Journals/Form.jsx`) menampilkan lencana "Diposting saat soft close" dan "Diposting di periode yang dibuka kembali" dari kolom `posted_in_soft_closed` dan `posted_in_reopened_period` (keduanya dapat tampil bersamaan); kedua kolom juga tersedia (tersembunyi bawaan) di pemilih kolom daftar Jurnal lewat terjemahan kolomnya (U-6-26). Tes: `Journals/Form.rtl.test.jsx`, `PeriodClose/Index.rtl.test.jsx`, `FiscalPeriods/Index.rtl.test.jsx`, `PeriodCloseControllerTest`, `JournalControllerTest`, `PostingMenuItemsTest`, `FiscalPeriodStatusTest` (gerbang soft close).

- [x] 6. Revaluasi unrealized FX (butuh Q-P6-1 dan pemetaan peran)
  - [x] 6.1 (catatan review Task 4: M-9) Samakan definisi "saldo valas" `FxRevaluationService::preview()` dengan `FxRevaluationPostedCheck` (atau sebaliknya) agar pemeriksaan lulus tepat bila revaluasi lengkap; `FxRevaluationService::preview()` (piutang/utang valas dari `PartyLedgerService`, kas/bank valas dari `foreign_*`, kurs `closing`, daftar mata uang tanpa kurs, daftar akun tak dapat direvaluasi)
    - _Requirements: 4.1–4.4_
    - Putaran 5: `FxRevaluationService::preview()` + `RevaluationPreview` (`app/Services/Finances/Closing`); cakupan, kurs tepat akhir periode, pos tak dapat direvaluasi, dan penghalang dijelaskan di `design.md` dan `requirements.md` (Requirement 4.11, 4.12; U-6-27 sampai U-6-34). `FxRevaluationPostedCheck` kini lulus tepat bila pratinjau tidak menyisakan penyesuaian (M-9 selesai).
  - [x] 6.2 `post()` (jurnal berpihak/berreferensi, `is_revaluation`, `postingKey`, `allowSoftClosed`, `fx_revaluation_lines`, penolakan ganda, validasi periode berikutnya)
    - _Requirements: 4.5, 4.7–4.8_
    - Putaran 5: satu transaksi (kunci akun menaik lalu periode, pratinjau dihitung ulang dan dicocokkan dengan sidik jari), jurnal `is_revaluation` bersumber `FxRevaluation`, kunci `fx_revaluation:{periode}:{cakupan}:{urutan}`, `allowSoftClosed`; periode berikutnya wajib ada dan `open`, `hard_closed` ditolak. `JournalDraft::isRevaluation`, `JournalLineDraft` tidak berubah (U-6-27: baris merujuk revaluasi).
  - [x] 6.3 Auto-reversal: `autoReverseDue()` + perintah terjadwal `finance:auto-reverse-revaluations` (harian di `routes/console.php`)
    - _Requirements: 4.6_
    - Putaran 5: `autoReverseDue()`, `reverse()` manual (izin `post`, alasan wajib), `AutoReverseRevaluationsCommand` (`finance:auto-reverse-revaluations`, harian 00.30 WIB di `routes/console.php`; keluar non-nol bila ada yang tertinggal); `JournalReversalService::reverse()` menerima `allowSoftClosed` dan menyalin `is_revaluation`. `RevaluationReversalPendingCheck` diselaraskan (pembalikan lewat halaman Jurnal tidak dihitung tertunda).
  - [x] 6.4 `PartyLedgerService` mengekspos `revaluation_adjustment`; kolom "Penyesuaian revaluasi" pada Aging (Fase 5)
    - _Requirements: 4.9_
    - Putaran 5: tanpa kunci baru pada `openItems()` (bentuknya tidak berubah); `PartyLedgerService::revaluationAdjustments()` menyajikan penyesuaian per pihak, `balancesOutsideSubledger()` mengecualikannya, `SubledgerReconciliationService` dan `AgingBuilder`/`AgingReport` memakainya; kolom `revaluation` ("Penyesuaian Revaluasi") pada Umur dan ekspornya (U-6-35).
  - [x]* 6.5 Write tests dan golden G1–G3
    - **P-4** sub-ledger tetap hijau; **P-5** seimbang/idempoten/net nol setelah pembalikan; **P-6** total ekonomis; kurs tidak ada; akun tanpa jejak asing; periode tujuan tidak open
    - **Validates: Requirements 4.1–4.10, 5.2–5.3**
    - Putaran 5: opsional `*` dikerjakan (diminta brief putaran 5): `FxRevaluationServiceTest` (golden G1 piutang lewat posting, revaluasi, pembalikan, dan pelunasan sungguhan dengan total ekonomis +300.000; G2 utang; G3 kas/bank; kurs tidak ada; akun tanpa jejak asing; periode tujuan tidak open; hard close; izin; sidik jari; idempotensi; pembalikan lewat halaman Jurnal; keselarasan pemeriksaan; Umur; Laba Rugi), `FxRevaluationControllerTest`, `AutoReverseRevaluationsCommandTest`, `PeriodCloseChecksTest` (kasus gagal disuntikkan pada pos dalam cakupan, asersi tidak dilonggarkan), `AgingReportTest` (kolom baru), dan `Index.rtl.test.jsx`.
  - [x] 6.6 Controller + halaman `Finances/FxRevaluations` (preview rinci, post, daftar riwayat, tombol pembalik manual); `.rtl.test.jsx`
    - _Requirements: 4.1, 3.5_
    - Putaran 5: `FxRevaluationController` (`fxRevaluations.index`, `.post`, `.reverse`), `FxRevaluationPostRequest` dan `FxRevaluationReverseRequest` (izin `post` dari database), halaman `Finances/FxRevaluations/Index.jsx` (+ `RevaluationDialog.jsx`); menu "FX Revaluations" pada grup Accounting. **Deploy:** `php artisan db:seed --class=DeskSeeder` (idempoten); beri peran izin `FxRevaluation` (`select`, `read`, `post`); petakan peran `unrealized_fx_*`; isi kurs `closing` akhir bulan. Tautan cadangan Tutup Periode (`fx_revaluation_posted`, `revaluation_reversal_pending`) kini ke halaman ini.
  - [x] 6.7 Laba Rugi (Fase 5) menampilkan `unrealized_fx_*` pada bagian terpisah
    - _Requirements: 5.1_
    - Putaran 5: `StatementSection::UNREALIZED_FX` dan `FinancialStatementBuilder::incomeStatement()` (akun peran `unrealized_fx_*` pada bagian tersendiri yang ikut laba bersih; U-6-36); terjemahan `report.finance.statement.section.unrealized_fx` dan `total.unrealized_fx`.

- [ ] 7. **(Manual, staging)** Simulasi satu siklus tutup bulan
  - [ ] 7.1 Isi kurs `closing`, jalankan pemeriksaan → revaluasi → soft close → hard close → buka kembali → tutup lagi bersama akuntan; catat temuan
    - _Requirements: 8.5_

- [x] 8. Penutupan tahun buku (butuh D-24)
  - [x] 8.1 `YearEndClosingService::preview()` (saldo P&L per akun tahun itu, tanpa `is_closing`, laba bersih)
    - _Requirements: 6.1, 6.4_
    - Putaran 6 (7 Desember 2026): `YearEndClosingService::preview()` dan `ClosingPreview` (`app/Services/Finances/Closing`): saldo per akun `profit_and_loss` dibaca dari `report_ledger_line_view` untuk baris bertanggal dalam tahun fiskal itu saja dan tanpa baris `is_closing`, dibulatkan ke minor unit mata uang dasar; laba bersih; penghalang prasyarat dikembalikan sebagai daftar kode (tidak melempar); sidik jari pratinjau. U-6-37 sampai U-6-42 di `requirements.md` (disetujui 7 Desember 2026).
  - [x] 8.2 `close()` (prasyarat, jurnal penutup `is_closing`, `postingKey`, periode → `hard_closed`, tahun → `closed`, atomik, idempoten)
    - _Requirements: 6.2–6.6_
    - Putaran 6: satu transaksi dengan urutan kunci akun laba rugi dan laba ditahan (id menaik), seluruh tahun fiskal (tanggal mulai), lalu periode tahun itu; pratinjau dihitung ulang di bawah kunci dan dicocokkan dengan sidik jari; jurnal diposting (`allowSoftClosed`, `isClosing`) sebelum periode soft close menjadi `hard_closed` (riwayat transisi dan log audit per periode lewat `FiscalPeriodService::transitionForYearEnd()`); tahun menjadi `closed` dengan `closing_journal_id`; idempoten (tahun `closed` mengembalikan jurnal yang ada). `postingKey` `fiscal_year:{id}:closing`, penutupan ulang `fiscal_year:{id}:closing:{urutan}` (U-6-37). Izin `close` pada model baru `YearEndClosing` (jangkar izin di atas tabel `fiscal_years`).
  - [x] 8.3 `reopen()` (balik jurnal penutup lalu buka periode dari yang terakhir; tolak bila tahun berikutnya tertutup)
    - _Requirements: 7.2–7.3_
    - Putaran 6: periode terakhir `hard_closed` menjadi `soft_closed` lebih dulu (supaya pembalik dapat diposting), jurnal penutup dibalik lewat `JournalReversalService` (`allowSoftClosed`, `allowClosingJournal`) pada tanggal yang sama, tahun menjadi `open`; periode lain tetap `hard_closed` dan dibuka satu per satu dari yang terakhir (D-23). Alasan wajib, ditolak bila tahun mana pun sesudahnya `closed` (putaran perbaikan, M-2), notifikasi ke pemegang `close_period`. Pembalik jurnal penutup ikut bertanda `is_closing`. Pembukaan periode pada tahun yang `closed` (halaman Periode Fiskal dan Tutup Periode) ditolak: tahun dibuka lebih dulu (Requirement 7.2); jurnal penutup tidak dapat dibalik dari halaman Jurnal (U-6-39).
  - [x]* 8.4 Write tests dan golden G4–G5
    - **P-7** saldo P&L tahun = 0 setelah penutupan, Neraca seimbang, LR tidak berubah; **P-8** idempoten & reopen/close ulang; **P-9** atomik (injeksi kegagalan); dua tahun (tidak bocor lintas tahun)
    - **Validates: Requirements 6.1–6.8, 7.2–7.3**
    - Putaran 6: opsional `*` dikerjakan (diminta brief putaran 6): `YearEndClosingServiceTest` (golden G4 laba dan rugi, hasil nol, tahun tanpa saldo; G5 buka kembali lalu tutup ulang dengan baris yang sama; P-7 tidak bocor lintas tahun dan urutan dua tahun; P-8 idempoten; P-9 injeksi kegagalan pada penutupan dan pembukaan kembali; seluruh penghalang, izin dari database, sidik jari, pembalikan umum ditolak, pembukaan periode pada tahun tertutup ditolak).
  - [x] 8.5 Controller + halaman `Finances/YearEndClosing` (preview, tutup, buka kembali); `.rtl.test.jsx`
    - _Requirements: 6.1, 3.5_
    - Putaran 6: `YearEndClosingController` (`yearEndClosings.index`, `.close`, `.reopen`; pembatas bernama `yearEndClosing`, 10 per menit per pengguna), `YearEndClosingCloseRequest` dan `YearEndClosingReopenRequest` (izin dari database, pengguna berbatas cabang ditolak, hanya sidik jari atau alasan yang diterima), halaman `Finances/YearEndClosing/Index.jsx` (+ `YearEndDialog.jsx`), tes `YearEndClosingControllerTest` dan `Index.rtl.test.jsx`; menu "Year End Closing" pada grup Accounting. **Deploy:** jalankan `php artisan db:seed --class=DeskSeeder` (idempoten) dan `initPermissions` (izin baru `YearEndClosing`: `select`, `read`, `close`, `reopen`; peran System Manager memperolehnya lewat `AdministratorSeeder`, peran lain diberi manual); petakan peran `retained_earnings` pada Posting Profile aktif; migration `2026_12_08_100001` (kolom `is_closing` pada view laporan); aktifkan `finance_enforce_fiscal_period` (U-6-38).

  - [x] 8.6 Putaran perbaikan review Task 8 dan 9 (7 Desember 2026; review independen, disetujui pemilik produk)
    - I-1: `close()` menjadikan kunci pernyataan pertama transaksi (akun yang dipakai ditentukan dari pratinjau SEBELUM transaksi, lalu akun, tahun, periode); status periode, tahun sebelumnya, gerbang, saldo, dan peran dibaca ulang sesudah kunci, penghalang diperiksa dari baris yang terkunci; akun yang dipakai tidak boleh bertambah (`preview_changed`); deadlock atau lock timeout dicoba ulang satu kali lalu `lock_conflict` (hanya bila layanan memiliki transaksinya). Requirement 6.11 dan design.md diperbaiki; batas: tes konkurensi MySQL dua koneksi tidak mungkin di suite (dicatat).
    - I-2: `reopen()` membaca jurnal penutup dengan kunci, gagal tertutup bila tidak ditemukan (`closing_journal_missing`) atau id-nya berubah di bawah kunci (`year_changed`).
    - M-1: residu pembulatan di bawah minor unit pada baris lama diterima dan dicatat dengan tes; M-2: tolak buka kembali bila tahun mana pun sesudahnya `closed`; M-3: `scopeExcludeClosing` dihapus (tidak terpakai); M-4: halaman dibatasi lajunya (`yearEndClosingPreview`, 30 per menit) dan `with('periods')` dibuang; M-5: hanya akun laba rugi bersaldo (bersama laba ditahan) yang dikunci; M-6: pengguna berbatas cabang tidak menerima jumlah akun, akun laba ditahan, dan nomor akun pada penghalang; M-7: log audit `year_end_closed` tanpa laba bersih dan jumlah akun; M-8: penghalang `retained_earnings_unavailable`; M-9: pemeriksaan pra-deploy dicatat dan pembukaan kembali tahun tertutup tanpa jurnal bersaldo ditolak (`closed_without_journal`); M-10: tes yang kurang ditambahkan (`YearEndClosingServiceTest`, `YearEndClosingLockConflictTest`, `PeriodClosingSchemaTest`, `YearEndClosingReportsTest`).
    - D-1 (U-6-43): penegakan periode tidak dapat dimatikan selama ada tahun `closed` (penjaga pada model `FinanceSetting`; tes di Pengaturan Keuangan dan halaman Periode Fiskal). D-2 dan D-3 (U-6-44): izin `YearEndClosing.close`/`.reopen` cukup (tes dengan pengguna tanpa izin periode).
    - _Requirements: 6.7, 6.11, 7.1, 7.2_

- [x] 9. Penyesuaian pelaporan
  - [x] 9.1 Scope `excludeClosing` pada `LedgerLineRow`/pembaca saldo; Laba Rugi, mutasi TB, dan KPI laba default `true`; Neraca `false`; opsi filter "sertakan jurnal penutup"; baris Laba Berjalan/Laba Ditahan Belum Ditutup nol untuk tahun tertutup
    - Pembanding `pl_earnings` (`LedgerEarnings`) mengecualikan `is_closing` secara mandiri, atau tambah pemeriksaan yang gagal bila baris penutup masuk Laba Rugi (syarat dari review Fase 5, 5 Desember 2026)
    - _Requirements: 6.7–6.8, 6.10_
    - Putaran 6: migration `2026_12_08_100001_add_is_closing_to_report_ledger_line_view` (kolom `is_closing` pada view; `down()` memulihkan definisi semula); `BalanceReader::trialBalance(..., excludeClosing)` mengecualikan baris penutup dari MUTASI (saldo awal tetap memuatnya, jadi saldo awal tahun berikutnya benar dan saldo awal + mutasi = saldo akhir; jalur proyeksi mengurangkan baris penutup dari mutasi hasil proyeksi); Laba Rugi, Neraca Saldo (mutasi), dan Arus Kas memanggilnya dengan pengecualian bawaan, opsi filter "Jurnal penutup tahun buku: Disertakan" (`include_closing`) pada ketiganya; Neraca dan pembaca saldo lain tidak berubah (menyertakan penutup); `LedgerEarnings::net(..., excludeClosing)` mengecualikan `is_closing` dengan penyaring SENDIRI (Requirement 6.10, juga untuk `cf_net_profit`). Tidak ada KPI laba berbasis buku besar di luar halaman laporan di kode saat ini; KPI Laba Rugi mengikuti isinya (bawaan tanpa penutup). Baris Laba Berjalan dan Laba Ditahan Belum Ditutup nol sendirinya pada tahun yang ditutup (Neraca menyertakan penutup).
  - [x]* 9.2 Write tests laporan sebelum/sesudah penutupan (angka LR sama; Neraca seimbang; saldo ekuitas benar)
    - Pemeriksaan harus gagal bila pengecualian jurnal penutup pada isi Laba Rugi sengaja dilepas (Requirement 6.10)
    - **Validates: Requirements 6.7–6.8, 6.10, 5.3**
    - Putaran 6: `tests/Feature/Report/Finance/YearEndClosingReportsTest` (Laba Rugi sebelum dan sesudah penutupan sama dan pemeriksaan lulus; opsi "sertakan" menolkan LR tahun itu; tahun berikutnya tidak membawa tahun tertutup; Neraca seimbang dengan saldo laba ditahan dan baris laba virtual nol; Neraca Saldo mutasi dan saldo awal tahun berikutnya; Arus Kas sama; pemeriksaan `pl_earnings` gagal bila pengecualian pada isi dilepas; jalur proyeksi sama dengan jalur view).

  - [x] 9.3 Putaran perbaikan review Task 9 (7 Desember 2026)
    - D-4 (U-6-45): `BalanceReader::trialBalance(..., excludeClosing: true)` mengembalikan `closing_entry_debit` dan `closing_entry_credit` per akun dan `closing_balance` selalu saldo buku besar sebenarnya (saldo awal + mutasi + penutup); Neraca Saldo menampilkan kolom Jurnal Penutup Debit dan Kredit (halaman, kartu KPI, CSV, dan PDF) hanya bila rentang memuat jurnal penutup yang dipisah. Tes lama tidak diubah asersinya: tanpa pengecualian kolom tidak ada, dan tes mutasi Neraca Saldo hanya memeriksa kolom mutasi.
    - I-3: jalur proyeksi membaca baris penutup dari `journals.is_closing = 1` lalu `general_ledgers` (indeks terpakai), bukan lewat view; tes kesetaraan proyeksi dan view tetap hijau.
    - Tes: Neraca Saldo, Neraca, dan Buku Besar sepakat soal saldo akhir tahun tertutup; identitas saldo awal + mutasi + penutup = saldo akhir pada beberapa rentang; kolom penutup hilang tanpa jurnal penutup pada rentang atau dengan opsi "disertakan"; ekspor CSV; versi Arus Kas dari tes Requirement 6.10; kolom `is_closing` pada view ada sesudah `up` dan hilang sesudah `down`; skema `fiscal_years` tidak berubah oleh `YearEndClosing::initPermissions()` (F-12).
    - _Requirements: 6.7, 6.10_

- [ ] 10. Checkpoint akhir Fase 6 dan program
  - Jalankan seluruh suite terkait: `php artisan test --compact tests/Feature/Finances tests/Feature/Asset tests/Feature/Report tests/Unit` + test frontend yang disentuh
  - Setelah semua task: `vendor/bin/pint --dirty --format agent`, `npm run lint`, `graphify update .`
  - Exit criteria: P-1…P-10 hijau; satu siklus tutup bulan penuh di staging bersama akuntan tanpa temuan blocking; D-21…D-24 terdokumentasi; penegakan periode dapat dihidupkan/dimatikan tanpa deploy
  - **Penutupan program**: perbarui PRD (status fase, metrik keberhasilan terukur), arsipkan temuan F-xx yang selesai, dan catat utang teknis yang tersisa (kolom `double` operasional, penghapusan `balance_amount`, `legacy_account_fallback`)
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 11. (Tugas lanjutan sesudah checkpoint akhir Task 10, ditambahkan 6 Desember 2026) Tanggal pembukuan titik posting lain
  - Menunggu akuntan melihat dampak ke harga pokok sebelum dikerjakan; sampai itu tetap tanggal approve (keputusan pemilik produk 6 Desember 2026)
  - [ ] 11.1 Delivery Note, Purchase Receipt, dan Stock Entry memakai tanggal dokumen lewat `bookingDate()` (periksa kesejajaran pendapatan dan harga pokok di pergantian bulan)
    - _Requirements: 9.5_
  - [ ] 11.2 Depresiasi aset dijurnal pada `schedule_date` (perintah `assets:post-depreciation` saat ini mengirim `now()`), scrap dan penyesuaian nilai aset memakai tanggal dokumen
    - _Requirements: 9.5_
  - [ ] 11.3 Tanggal Faktur Pajak (`tax_invoice_date`): tetap saat nomor faktur diberikan atau mengikuti tanggal faktur (pertanyaan terbuka)
    - _Requirements: 9.1_

## Catatan

- Jangan mengaktifkan `finance_enforce_fiscal_period` di produksi sebelum periode historis terisi dan staging berhasil satu siklus (D-21 sudah diputuskan dan dicatat di decision log, 6 Desember 2026).
- Penambahan check penutupan baru cukup mendaftarkan kelas di `config/finance.php` tanpa mengubah `PeriodCloseService`.
- Jika Task 1.2 menunjukkan jejak `foreign_*` tidak lengkap pada saldo valas, revaluasi hanya mencakup pos yang jejaknya lengkap dan melaporkan sisanya; jangan menebak nilai asing.
