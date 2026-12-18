# Design Document: Finance P6 — Period Closing, Year-End, FX Revaluation

## Overview

Fase 6 menambahkan *kontrol* di atas ledger yang sudah benar (Fase 1–5): periode dapat dikunci bertahap, kesiapan penutupan diperiksa otomatis, saldo valas dinilai ulang di akhir periode, dan tahun buku ditutup ke laba ditahan. Semua jurnal yang dibuat fase ini melewati `JournalService` (Fase 1) dengan `postingKey` idempoten.

Fakta kode yang membentuk desain:

| Fakta | Dampak |
|---|---|
| Invoice memposting dengan `transaction_date = now()` saat approve (F-19) | D-21 (4 Desember 2026) memutuskan tanggal pembukuan = tanggal dokumen; diterapkan pada Sales/Purchase Invoice di putaran 1 lewat `FiscalPeriodService::bookingDate()`; penegakan tetap bergantung setting |
| Posting asinkron (D-1) | Blocking check pertama = tidak ada `GlPostingStatus` pending/failed |
| Fase 1: `fiscal_periods.status ∈ {open, closed}`, penegakan di `FiscalPeriodService::assertOpen` | Diperluas menjadi tiga status + `assertCanPost` |
| `accounts.currency_code` ada; jurnal valas membawa `foreign_*` (Fase 4) | Sumber saldo asing untuk revaluasi |
| `FxEngine` + tipe kurs `closing` (Fase 4) | Kurs revaluasi |
| Aging/Neraca (Fase 5) sudah memuat Laba Berjalan virtual | Penutupan tahun harus menjaga Neraca benar |

**Keputusan pemilik produk 4 Desember 2026 (D-21 sampai D-24, Q-P6-1 sampai Q-P6-3)** tercatat di `requirements.md` (bagian "Keputusan dan Pertanyaan") dan decision log; rincian yang semula usulan (U-6-1 sampai U-6-11) disetujui pemilik produk pada 6 Desember 2026 dan dicatat di sana juga, bersama catatan rilis perubahan perilaku produksi.

Prinsip: **(1)** penutupan tidak pernah mengubah jurnal terposting — semua koreksi adalah jurnal baru; **(2)** blocking check tidak dapat di-override; **(3)** semua operasi idempoten dan teraudit; **(4)** penegakan dapat dimatikan lewat setting.

## Architecture

```mermaid
flowchart TD
    UI["Halaman Tutup Periode / Tutup Tahun"] --> PCS
    subgraph CLOSE["Period Close (app/Services/Finances/Closing)"]
        PCS["PeriodCloseService<br/>runChecks • softClose • hardClose • reopen"]
        CHK["PeriodCloseCheck[]<br/>blocking / warning"]
        FRS["FxRevaluationService<br/>preview • post • autoReverse"]
        YES["YearEndClosingService<br/>preview • close • reopen"]
        PCS --> CHK
        PCS --> FRS
        YES --> PCS
    end
    CHK -->|rekonsiliasi| REC["reconcile-ledger / balances / subledger"]
    CHK --> GPS[("GlPostingStatus")]
    FRS --> FX["FxEngine (closing)"]
    FRS --> PL["PartyLedgerService"]
    FRS --> AB["BalanceReader"]
    FRS --> JS
    YES --> JS
    JS["JournalService<br/>assertCanPost(date, user, draft)"] --> FP["FiscalPeriodService"]
    FP --> PER[("fiscal_periods<br/>open • soft_closed • hard_closed")]
    PCS --> PER
    PCS --> TR[("fiscal_period_transitions")]
    PCS --> RUN[("period_close_runs / items")]
    FRS --> FXR[("fx_revaluations / lines")]
    YES --> YR[("fiscal_years")]
    SCH["Scheduler harian"] -->|auto-reverse jatuh tempo| FRS
```

## Components and Interfaces

### Struktur file

```text
app/Services/Finances/Closing/
├── PeriodCloseService.php
├── PeriodCloseCheck.php                (interface) + CheckResult + CheckSeverity
├── Checks/
│   ├── PostingQueueCheck.php           blocking
│   ├── LedgerIntegrityCheck.php        blocking
│   ├── TrialBalanceCheck.php           blocking
│   ├── BalanceProjectionCheck.php      blocking
│   ├── SubledgerCheck.php              blocking
│   ├── DepreciationPostedCheck.php     blocking
│   ├── FxRevaluationPostedCheck.php    blocking (bila ada saldo valas)
│   ├── PreviousPeriodsClosedCheck.php  blocking (sesuai D-23)
│   ├── PendingDocumentsCheck.php       warning
│   ├── UnclassifiedTaxCheck.php        warning
│   ├── LegacyUnbalancedCheck.php       warning
│   ├── PostingDateMismatchCheck.php    warning (hanya D-21 = tanggal approve)
│   └── StockValuationCheck.php         warning (opsional)
├── FxRevaluationService.php
├── YearEndClosingService.php
└── Exceptions/{ClosingBlockedException,RevaluationException,YearAlreadyClosedException}.php
app/Services/Finances/Ledger/FiscalPeriodService.php   (diperluas: assertCanPost, transisi)
app/Models/Finances/{FiscalPeriodTransition,PeriodCloseRun,PeriodCloseRunItem,FxRevaluation,FxRevaluationLine}.php
app/Console/Commands/Finances/{AutoReverseRevaluationsCommand,RunPeriodCloseChecksCommand}.php
app/Http/Controllers/Finances/{PeriodCloseController,FxRevaluationController,YearEndClosingController}.php
resources/js/Pages/Finances/{PeriodClose,FxRevaluations,YearEndClosing}/*
```

### `FiscalPeriodService::assertCanPost`

```php
public function assertCanPost(CarbonInterface $date, ?User $user, JournalDraft $draft): FiscalPeriod;
```

| Status periode | Pengguna | Hasil |
|---|---|---|
| `open` | siapa pun | diizinkan |
| `soft_closed` | terautentikasi + izin `post_in_soft_closed` | diizinkan; `journals.posted_in_soft_closed = true` |
| `soft_closed` | tanpa pengguna (job/command) kecuali `draft->allowSoftClosed` | `ClosedPeriodException` |
| `hard_closed` | siapa pun | `ClosedPeriodException` |
| tidak ada periode (enforce aktif) | — | `ClosedPeriodException` (periode tak terdefinisi) |

`hard_closed` menolak juga bila `allowSoftClosed` diisi: satu-satunya jalan pada hard close adalah membukanya kembali. Izin `post_in_soft_closed` dibaca dari peran pengguna di database (`FiscalPeriodService::userHolds()`), bukan sesi, dan izin hanya-pembuat tidak cukup. Penanda `posted_in_soft_closed`/`posted_in_reopened_period` dihitung `JournalService` dari periode yang dikembalikan, baik penegakan aktif maupun tidak.

`JournalDraft` mendapat properti `allowSoftClosed` (default `false`), hanya diisi oleh `FxRevaluationService`, `YearEndClosingService`, dan pembalikan terjadwal. Pengguna diambil dari `Auth::user()`; jurnal yang diposting pada periode yang pernah dibuka kembali ditandai `posted_in_reopened_period`.

### Status periode dan transisi

```mermaid
stateDiagram-v2
    [*] --> open
    open --> soft_closed: soft close (izin close_period, checklist tanpa blocking fail)
    soft_closed --> hard_closed: hard close (izin hard_close_period, semua blocking pass)
    soft_closed --> open: buka (izin reopen_period)
    hard_closed --> soft_closed: buka kembali (izin reopen_period, alasan, tahun belum ditutup)
```

Setiap transisi: `lockForUpdate` seluruh periode tahun fiskal itu (urutan tanggal, anti-deadlock) → validasi izin pelaku (peran di database) → idempotensi/konflik terhadap status yang dilihat pemanggil → gerbang hard close → urutan D-23 → ubah status → tulis `fiscal_period_transitions` → log audit (`soft_closed`, `hard_closed`, `reopened`) → (buka kembali, sesudah transaksi) notifikasi in-app ke pemegang `close_period` lewat `PeriodReopenedNotification`. API: `softClose()`, `hardClose()`, `reopen()` pada `FiscalPeriodService`; `reopen()` menentukan tujuan dari status yang dilihat pemanggil (hard→soft, soft→open) dan alasan wajib. Soft close (dari `open`) dan hard close menolak tanpa putaran pemeriksaan yang segar (gagal tertutup) lewat satu pintu `closeGate()` (Task 5); pembukaan kembali tidak digerbang. Hasil `runChecks` disimpan di `period_close_runs` dan hanya valid selama tidak ada jurnal baru pada periode setelah `started_at` (Req. 2.7): dicek lewat `MAX(journals.posted_at)` periode vs `run.started_at`.

### `PeriodCloseCheck`

```php
interface PeriodCloseCheck {
    public function key(): string;
    public function severity(): CheckSeverity;     // blocking|warning
    public function run(FiscalPeriod $period): CheckResult; // status pass|warn|fail, message, details[], links[]
}
```

Daftar check terdaftar di `PeriodCloseService` melalui konfigurasi (`config/finance.php: closing.checks`) sehingga check baru dapat ditambah tanpa mengubah service.

**Terpasang (putaran 3, Task 4).** `CheckSeverity` (enum), `CheckResult` (`pass`/`warn`/`fail` + pesan + `details` + `links`), `PeriodCloseCheck`, dan 12 check di `Checks/`: blocking `PostingQueueCheck`, `LedgerIntegrityCheck`, `TrialBalanceCheck`, `BalanceProjectionCheck`, `SubledgerCheck`, `DepreciationPostedCheck`, `FxRevaluationPostedCheck`, `PreviousPeriodsClosedCheck`, `RevaluationReversalPendingCheck`; warning `PendingDocumentsCheck`, `UnclassifiedTaxCheck`, `LegacyUnbalancedCheck`. `PostingDateMismatchCheck` tidak dibuat (D-21) dan `StockValuationCheck` ditunda (U-6-17). `PeriodCloseService`: `runChecks(period, ?actor)`, `latestRun`, `orderedItems`, `isStale`/`refreshStale`, `blockingFailures(run, forSoftClose)`, `overrideWarning(period, runId, checkKey, actor, reason)`.

- *Memakai rekonsiliasi yang ada, dibatasi ke periode.* `LedgerReconciliationService::run($limit, $ignoreUnjournaled, $period)` menyaring jurnal/baris menurut `transaction_date` periode (rentang dari `FiscalPeriodService::storageRange()`) dan melewati audit Fase 0 (global); `AccountBalanceReconciler::forPeriod()` membandingkan proyeksi dan ledger untuk satu periode tanpa mencatat `BalanceProjectionStatus`; `TrialBalanceCheck` membaca `BalanceReader::trialBalance` (semua cabang, tanpa jurnal `legacy_unbalanced`, U-6-12) dan menjumlah saldo akhir; `SubledgerCheck` memanggil `SubledgerReconciliationService::run(akhir periode)`. Tidak ada rumus baru.
- *Tanpa scope cabang atau data contoh.* Check membaca dengan query builder (company-wide); karena itu hasilnya hanya hitungan dan id (U-6-15).
- *Alur `runChecks`.* Tolak bila tidak ada check blocking terdaftar; dalam transaksi singkat kunci baris periode (`lockForUpdate`, posting berjalan memegang kunci bersama dan selesai lebih dulu), baca ulang tanggalnya, dan buat putaran (`started_at` = sekarang dikurangi satu detik); jalankan tiap check (galat dibatasi per check), simpan item dan selesaikan putaran dalam satu transaksi; galat penyimpanan menghapus putaran setengah jadi dan dilempar ulang. Log audit `close_checks_run`. Batas sisa: tanpa penegakan periode posting tidak mengunci periode, jadi hanya margin satu detik yang melindungi (U-6-16).
- *Gerbang.* `FiscalPeriodService::closeGate($period, $forSoftClose)` (tanpa tulis, tanpa lempar; mengembalikan `run_id` atau `problem` salah satu `needs_run`, `run_failed`, `run_incomplete`, `run_stale`) dipakai `assertCloseGate()` pada transisi dan halaman Tutup Periode untuk mengaktifkan tombol; pada soft close, check di `closing.deferrable_for_soft_close` tidak dihitung dan status putaran `fail` sendiri tidak menahan (hanya item). Untuk hard close, gerbang menolak bila ada item blocking tidak lulus walau status putaran bukan `fail`, bila ada kunci blocking terdaftar yang tidak punya item `pass` (`PeriodCloseService::blockingKeys()`), atau bila tidak ada check blocking terdaftar; kedaluwarsa memakai `hasLedgerActivitySince()` (jurnal periode diposting atau berubah, atau antrean `pending`/`failed` baru; empat query `EXISTS` jurnal yang masing-masing memindai jurnal satu periode lewat indeks cakupan `fiscal_period_id` atau `transaction_date` (kolom `posted_at`/`updated_at` tidak berindeks), ditambah satu pada antrean dengan indeks `gl_posting_statuses (status, created_at)`). `isStale` gagal tertutup untuk periode yang tidak ada. Override ditolak pada periode `hard_closed`. Gerbang soft close dipasang pada Task 5 (keputusan 7 Desember 2026).

### Halaman Tutup Periode (Task 5)

`PeriodCloseController` (model `FiscalPeriod`, grup `/settings/periodClose`, nama rute `periodClose.*`): `index` (izin `select`), `runChecks` (`close_period`), `softClose` (`close_period`), `hardClose` (`close_period`; service menuntut `hard_close_period` juga), `reopen` (`reopen_period`), `overrideWarning` (`override_close_warning`). Izin tiap aksi diperiksa dua kali: sesi untuk pintu masuk (kelas dasar), lalu peran di database oleh service (`FiscalPeriodService::userHolds()`); `runChecks` memeriksa `close_period` sendiri karena `PeriodCloseService::runChecks()` tidak memeriksa pemanggil. Jalur `runChecks`: tolak periode `hard_closed`, ambil `Cache::lock` per periode (gagal = "sedang berjalan"), tolak bila putaran terakhir periode itu lebih baru dari `run_cooldown_seconds`, jalankan `runChecks()` di luar transaksi lain, lepas kunci pada semua jalur; rute memakai pembatas bernama `periodCloseRun` (20 per menit per pengguna). `index` mengirim daftar tahun dan periode, `selected` (periode dari `?period=` yang diverifikasi atau periode terbuka paling awal, dengan gerbang, putaran terbaru, dan 50 transisi terakhir), dan bendera izin. Item putaran dikirim sebagai nama check terjemahan, tingkat, status, pesan, rincian yang disaring (hanya skalar atau daftar skalar; kunci `links` dipindah), tautan (nama rute diubah menjadi URL relatif; rute yang tidak ada atau butuh parameter dibuang; tautan cadangan dan petunjuk untuk check tanpa tautan: `FALLBACK_LINKS` dan `finances/periodClose.hints`), dan catatan override. Frontend: `Finances/PeriodClose/{Index,CheckItem,PeriodActionDialog}.jsx`; teks pengguna (alasan, pesan, nama) dirender sebagai teks biasa. Halaman Periode Fiskal lama tetap hidup (U-6-20). Perbaikan review (7 Desember 2026): rute hard close memakai `PeriodCloseHardCloseRequest` (izin dari database dicek di `authorize()`, alasan wajib; API service tidak berubah); `gate` memuat `previous` dan masalah `previous_period_open` dari `FiscalPeriodService::previousOpenPeriod()` (urutan D-23 sebagai keterangan tombol); `closeGate()` menerima hasil kedaluwarsa yang sudah dihitung (`$stale`) sehingga halaman memindai jurnal sekali; putaran tanpa `finished_at` dikirim apa adanya (status null, tanpa item) dan ditampilkan belum selesai; pembatas `periodCloseRun` didefinisikan di `AppServiceProvider`; `runChecks` membaca ulang status periode setelah kunci dan memanggil `set_time_limit(run_lock_seconds)`; frontend memakai opsi per-visit `onHttpException` (403/429, return `false`) pada tombol pemeriksaan dan dialog aksi untuk galat inline (bukan listener global); `gate` dikirim hanya bagi pengguna yang memegang izin aksinya; `set_time_limit` dipulihkan di `finally` dan umur kunci memakai margin 60 detik.
- *Check yang diselaraskan dengan perintah/laporan.* `PostingQueueCheck` menahan seluruh antrean tanpa batas tanggal; `DepreciationPostedCheck` setara `assets:post-depreciation` (jadwal bertanggal sampai akhir periode, belum dihapus, pada aset yang belum terjual habis dan belum terlepas penuh lewat penjualan/disposal terposting; selesai = antrean `posted` atau `skipped`; keputusan 7 Desember 2026); `PendingDocumentsCheck` menghitung `draft` dan `need_approval` dengan pesan netral dan membandingkan kolom DATE dengan tanggal periode; `UnclassifiedTaxCheck` mengabaikan item terhapus lunak dan memakai hitungan serta contoh ber-batas. Tiap hasil bermasalah memuat tautan ke rute daftar yang sudah ada.
- *Check rekonsiliasi* memanggil logika perintah Fase 1/4/5 lewat service-nya (bukan menjalankan perintah via shell) dan memberi hasil terstruktur.

### `FxRevaluationService`

```php
final class FxRevaluationService {
    public function preview(FiscalPeriod $period, RateType $type = RateType::Closing): RevaluationPreview;
    public function post(FiscalPeriod $period, ?string $scope = 'all'): FxRevaluation;
    public function autoReverseDue(CarbonInterface $today): int;  // dipanggil scheduler
}
```

**Menghitung per pos**

1. *Piutang/utang valas*: dari `PartyLedgerService::openItems(asOf = akhir periode)` ambil item bermata uang ≠ dasar: `foreign_open` (jumlah asing sisa), `base_carrying` (nilai dasar tercatat = sisa × kurs asal + revaluasi aktif yang belum dibalik). `base_target = round(foreign_open × closing_rate)`; `closing_rate` = kurs `closing` TERBARU bertanggal pada atau sebelum akhir periode dalam batas `finance_fx_max_age_days` (U-6-28, diubah 12 Desember 2026; `FxEngine` → `ExchangeRateService`, tidak pernah memakai kurs sesudah akhir periode), dan tanggal kurs yang dipakai dicatat pada `fx_revaluation_lines.rate_date`, `RevaluationPreview::$rateDates`/`staleRates()` (peringatan di halaman Revaluasi Kurs bila bukan akhir periode), dan log audit `fx_revaluation_posted` (`rate_dates`). Kurs lebih lama dari batas umur atau tidak ada → mata uang tanpa kurs, posting ditahan. `adjustment = base_target − base_carrying`.
2. *Kas/bank valas*: untuk akun dengan `currency_code ≠ dasar`, `foreign_balance = Σ(foreign_debit − foreign_credit)` dari baris `foreign_*`; `base_carrying = saldo GL`; `adjustment` sama. Akun yang bermata uang asing tetapi tanpa `foreign_*` pada barisnya dilaporkan sebagai tak dapat direvaluasi.
3. Tanda: untuk aset (piutang/kas) kenaikan nilai = untung (`unrealized_fx_gain` kredit); untuk liabilitas (utang) kenaikan nilai = rugi (`unrealized_fx_loss` debit).

**Jurnal** (`purpose = revaluation`, `is_revaluation = true`, `allowSoftClosed = true`): per pos satu baris pada akun kontrol/bank (dengan `party` + referensi dokumen untuk piutang/utang) senilai `adjustment`, dan lawan teragregasi pada `unrealized_fx_gain`/`unrealized_fx_loss`. Seimbang secara konstruksi. Baris revaluasi tidak mengisi `foreign_*` (hanya penyesuaian nilai dasar) dan ditandai di `description`.

**Auto-reversal:** `fx_revaluations.reverse_on` = hari pertama periode berikutnya; perintah terjadwal harian `finance:auto-reverse-revaluations` memanggil `autoReverseDue(today)` → `JournalReversalService::reverse(journal, date = reverse_on)` dengan `allowSoftClosed` bila periode tujuan `open`; status → `reversed`. Bila periode tujuan tidak `open`, revaluasi tidak dibalik dan muncul pada checklist periode tujuan sebagai blocking (`RevaluationReversalPendingCheck`).

**Terpasang (putaran 5, Task 6; usulan U-6-27 sampai U-6-36 di `requirements.md`, dengan U-6-30 dan U-6-33 disetujui pemilik produk 7 Desember 2026 pada putaran perbaikan review).** `FxRevaluationService` (`app/Services/Finances/Closing`): `preview()` mengembalikan `RevaluationPreview` (pos, mata uang tanpa kurs, pos tak dapat direvaluasi, penghalang, `fingerprint()`); `post($period, $actor, $fingerprint)`; `reverse($revaluation, $actor, $reason)`; `autoReverseDue($today)`; `dueCount($today)`. Rincian:

- *Pos dokumen.* Open item `invoice` dan `credit` bermata uang asing dari `PartyLedgerService::openItemsByParty()` pada akhir periode. Tanda: invoice penjualan dan retur pembelian +1, invoice pembelian dan retur penjualan -1. `carrying = outstanding_base + revaluasi aktif dokumen` dengan revaluasi aktif dibaca dari `fx_revaluation_lines` (jurnal berlaku dan pembaliknya, dibaca dari `journals.reversed_by_journal_id`, belum berlaku pada tanggal pratinjau); dokumen lunas yang masih membawa revaluasi aktif ikut sebagai pos bersasaran nol. `target = tanda x pembulatan(jumlah asing x kurs)`, memakai `storedRate` dan `inverse` dari `FxConversion` (bukan kurs kebalikan yang dibulatkan). Akun pos = akun kontrol dengan saldo terbesar pada baris yang merujuk dokumen itu. Dokumen tidak dapat direvaluasi hanya bila nilai bersih baris akun kontrolnya yang tanpa jumlah asing tidak nol; baris penyerapan pembulatan pelunasan terakhir (jurnal `settlement` dan pembaliknya, Requirement 7.9 Fase 4) dan pasangan yang saling meniadakan tidak dihitung (U-6-30). Tanda dokumen yang hanya muncul dari revaluasi aktif (sudah lunas) mengikuti jenis dokumen dan status retur (`return_against_id`), sama dengan open item.
- *Pos kas/bank.* Akun jenis `cash`/`bank` bermata uang asing yang bukan akun kontrol; saldo asing = jumlah asing baris pada mata uang akun; nilai tercatat = seluruh baris aktif (termasuk revaluasi aktif). Baris aktif tanpa jumlah asing (selain jurnal revaluasi dan pembaliknya) dihitung menurut NILAI BERSIHNYA: akun tidak dapat direvaluasi hanya bila nilai bersih baris-baris itu tidak nol, sehingga pasangan yang saling meniadakan (mis. sudah dibalik) tidak menghalangi (U-6-30, disetujui 7 Desember 2026).
- *Jurnal.* Satu jurnal `is_revaluation`, sumber `FxRevaluation` (id dibuat lebih dulu karena `journal_id` wajib), `postingKey` `fx_revaluation:{periode}:{cakupan}:{urutan}`, tanggal tengah hari pada hari terakhir periode, `allowSoftClosed`. Baris akun kontrol membawa pihak tetapi merujuk revaluasi (U-6-27), jadi open item, `documentBalance()` dan realized FX tidak berubah; `balancesOutsideSubledger()` mengecualikan jurnal revaluasi dan `revaluationAdjustments()` menyajikannya per pihak untuk `SubledgerReconciliationService` dan kolom Umur (`AgingAmounts::REVALUATION`).
- *Urutan kunci dan atomik.* Di luar transaksi (tanpa kunci): peran `unrealized_fx_*` di-resolve (`AccountRoleResolver::resolveClosingRole()`, hanya akun default profil aktif pada hari periode; belum dipetakan menjadi penolakan `role_unmapped`, bukan galat server) dan pratinjau awal menentukan akun yang dipakai (akun pos yang disesuaikan, akun untung, dan akun rugi); kas/bank valas dan akun kontrol lain TIDAK ikut dikunci. Satu transaksi: akun itu dikunci menaik sebagai pernyataan pertama (supaya pembacaan sesudahnya melihat data terbaru, bukan snapshot sebelum kunci), baris periode dikunci, peran dibaca ulang (berbeda dari sebelumnya menjadi `preview_changed`), status revaluasi yang dibalik lewat halaman Jurnal disamakan, revaluasi aktif ditolak, pratinjau dihitung ulang di bawah kunci (penghalang, kurs, sidik jari, dan akun yang dipakai tidak boleh bertambah dari yang dikunci), jurnal dan baris revaluasi ditulis; `DuplicatePostingException` dari kunci posting dipetakan menjadi `already_posted`. Kegagalan di tengah membatalkan semuanya. Penghalang `previous_reversal_pending` memakai query yang sama dengan `RevaluationReversalPendingCheck` (`FxRevaluationService::pendingReversals()`). Deadlock atau lock wait timeout dengan posting lain dicoba ulang satu kali oleh `DB::transaction` dan, bila tetap gagal, menjadi penolakan `lock_conflict` (tidak ada yang tersimpan; bukan 500). Batasan yang diketahui (putaran perbaikan kedua, 7 Desember 2026): (1) "dihitung ulang di bawah kunci" berlaku untuk akun yang dipakai jurnal; posting pada akun di luar himpunan yang dikunci yang di-commit sesudah snapshot tidak terlihat oleh pratinjau ulang, tetapi tetap gagal-tertutup karena `FxRevaluationPostedCheck` akan meminta revaluasi ulang; (2) bila ada satu saja pos dokumen, akun kontrol piutang/utang tetap ikut dikunci selama pratinjau di dalam transaksi, dan kunci periode menahan semua posting ke periode itu selama itu, jadi revaluasi sebaiknya dijalankan di luar jam sibuk; (3) pratinjau dihitung dua kali (di luar transaksi untuk menentukan akun, lalu di dalam transaksi di bawah kunci). Nilai bersih baris tanpa jumlah asing pada dokumen dibaca per akhir periode (`transaction_date < akhir`), sama dengan kas/bank; pengecualian baris pembulatan bergantung pada akhiran `posting_key` `:settlement` dan dicatat sebagai kontrak pada `PaymentSettlementRule`.
- *Pembalikan.* `JournalReversalService::reverse(..., allowSoftClosed: true)` pada tanggal `reverse_on` (hari mulai periode berikutnya yang wajib ada dan `open` saat posting); `autoReverseDue()` hanya bila periode tujuan `open`, pembalikan manual juga boleh ke `soft_closed`. `is_revaluation` disalin ke pembalik.
- *Check.* `FxRevaluationPostedCheck` lulus tepat bila `preview()` tidak menyisakan penyesuaian dan tidak ada mata uang tanpa kurs; `RevaluationReversalPendingCheck` mengabaikan revaluasi yang jurnalnya sudah dibalik lewat halaman Jurnal.
- *Antarmuka.* `FxRevaluationController` (`/fxRevaluations`: `index`, `post`, `reverse`) dan `Finances/FxRevaluations/Index.jsx`; izin `select`/`read`/`post`; request form memeriksa `post` dari peran di database dan batas cabang pelaku (`FxRevaluationService::mayPost()` memakai `FinanceBranchAccess::allowedBranchIdsFor()`: hanya pengguna tanpa batas cabang yang memposting atau membalik, U-6-33; pengguna cabang utama yang memilih cabang biasa di sesi juga berbatas, dan pesan penolakan menyebut jalan keluarnya), dan `FxRevaluationService` memeriksa lagi; rincian per dokumen dan pihak hanya bagi pengguna tanpa batas cabang (`FinanceBranchAccess`), nama pihak butuh `select` modul pihaknya dan kode dokumen butuh `select` modul dokumennya (Sales Invoice atau Purchase Invoice; tanpa itu tampil "-"); aksi hanya menerima id yang diverifikasi server, sidik jari, dan alasan (maksimal 1000 karakter). Pembalikan jurnal revaluasi lewat halaman Jurnal (`JournalReverseRequest`, tombol di `JournalController::show`) juga butuh izin `post` FxRevaluation dan tanpa batas cabang selain `reverse` Journal.
- *Laporan.* `FinancialStatementBuilder::incomeStatement()` memindahkan akun peran `unrealized_fx_*` ke bagian `unrealized_fx` (sisi kredit) yang ikut laba bersih.

**Interaksi dengan sub-ledger (Fase 4/5):** `PartyLedgerService.balance` menjumlahkan baris pada akun kontrol per pihak, jadi nilai dasar saldo pihak ikut penyesuaian revaluasi. `openItems` tetap mengembalikan nilai dasar asal dan jumlah asing; revaluasi aktif per pihak/dokumen diekspos sebagai `revaluation_adjustment` agar Aging menampilkan kolom terpisah dan `Σ = akun kontrol` (P-4).

### `YearEndClosingService`

```php
final class YearEndClosingService {
    public function preview(FiscalYear $year): ClosingPreview;
    public function close(FiscalYear $year): Journal;     // idempoten
    public function reopen(FiscalYear $year, string $reason): void;
}
```

`close()` dalam satu transaksi dengan `lockForUpdate` pada tahun dan periode:

1. Prasyarat (Req. 6.2): semua periode ≥ `soft_closed`; checklist periode terakhir lulus; revaluasi periode terakhir terposting.
2. Saldo akun `profit_and_loss` tahun itu: `Σ(debit − credit)` untuk baris dengan `transaction_date` dalam tahun fiskal, **mengecualikan** `is_closing`.
3. Satu jurnal `is_closing = true`: tiap akun P&L bersaldo ≠ 0 dinolkan (debit bila saldo kredit, sebaliknya); selisih ke akun peran `retained_earnings` (kredit bila laba, debit bila rugi). Tanggal = hari terakhir tahun fiskal; `postingKey = fiscal_year:{id}:closing`; `allowSoftClosed`.
4. Semua periode tahun → `hard_closed`; tahun → `closed`; `fiscal_year.closing_journal_id` diisi; transisi dicatat.

`reopen()`: periksa belum ada tahun SESUDAHNYA (mana pun) yang tertutup; `JournalReversalService::reverse(closingJournal)` (tanggal pembalik pada periode terbuka — karena periode akhir tahun `hard_closed`, pembalikan memakai `allowSoftClosed` dengan tanggal yang sama dan membuka periode akhir ke `soft_closed` lebih dulu); tahun → `open`. Urutan ini diuji agar tidak membentuk keadaan tengah yang tidak konsisten.

**Terpasang (putaran 6, Task 8; U-6-37 sampai U-6-45 di `requirements.md`, disetujui pemilik produk 7 Desember 2026).** `YearEndClosingService` (`app/Services/Finances/Closing`) dengan `ClosingPreview` dan `YearClosingException`; jangkar izin `App\Models\Finances\YearEndClosing` (tabel `fiscal_years`; `select`, `read`, `close`, `reopen`). Perbedaan dari sketsa di atas: `close(FiscalYear, ?User, ?string $fingerprint): ?Journal` (null bila tahun tanpa saldo laba rugi) dan `reopen(FiscalYear, ?User, ?string $reason)` menerima pelaku dan alasan; izin dibaca dari peran di database. Urutan kunci: akun yang dipakai jurnal penutup (akun laba rugi bersaldo dan `retained_earnings`, id menaik; ditentukan dari pratinjau SEBELUM transaksi, bukan seluruh akun laba rugi), seluruh tahun fiskal (tanggal mulai; tetangga untuk urutan D-23 lintas tahun), lalu periode tahun itu; pernyataan pertama transaksi adalah pembacaan terkunci (di MySQL REPEATABLE READ pembacaan biasa pertama menetapkan snapshot), dan sesudah kunci penghalang diperiksa dari baris yang terkunci, saldo dan gerbang dibaca ulang, sidik jari dicocokkan, dan akun yang dipakai tidak boleh keluar dari himpunan terkunci (`preview_changed`); posting ke tahun itu tertahan oleh kunci periode sehingga agregasi tidak melewatkan jurnal; deadlock atau lock wait timeout dicoba ulang satu kali lalu menjadi `lock_conflict` (hanya bila layanan memiliki transaksinya; di transaksi luar galat aslinya dilempar ulang). `reopen()` membaca jurnal penutup dengan kunci dan gagal tertutup bila tidak ditemukan atau id-nya berubah di bawah kunci. Batas: tes konkurensi MySQL dua koneksi tidak ada (SQLite tanpa snapshot); residu pembulatan di bawah minor unit pada baris lama diterima dan dicatat dengan tes; transaksi dokumen yang memposting LEBIH DARI SATU jurnal dalam satu transaksi luar mengunci akun X, periode P (bersama), lalu akun Y, sedangkan `close()` mengunci akun, tahun, lalu periode, sehingga siklus mungkin terjadi bila dokumen itu memposting ke periode tahun yang sedang ditutup (periode `soft_closed`, perlu izin `post_in_soft_closed`): InnoDB mendeteksinya dan membatalkan salah satu pihak (penutupan menjadi `lock_conflict` setelah satu percobaan ulang, atau dokumen gagal), tanpa data rusak; pola yang sama sudah ada antara posting dan transisi periode, diterima dan dicatat bersama "jalankan penutupan di luar jam sibuk"; penjaga penegakan pada model `FinanceSetting` membaca tahun `closed` dengan kunci bersama (urutan setting lalu tahun; `close()` tidak pernah mengunci setting, jadi tidak ada siklus) sehingga menunggu penutupan yang sedang berjalan lalu melihat tahun `closed`, dan tidak dapat diuji di SQLite (tanpa kunci baris); `FiscalPeriodService::transitionForYearEnd()` publik tanpa pemeriksaan izin sendiri dan hanya dipanggil `YearEndClosingService` yang memeriksa izin tahun dari database terlebih dulu, pemanggil baru wajib melakukan hal yang sama; `FiscalPeriodService::transition()` mengunci tahun lebih dulu untuk pembukaan periode (urutan yang sama) dan menolak tahun `closed`. `FiscalPeriodService::transitionForYearEnd()` menulis perubahan status, riwayat, dan audit tiap periode di dalam transaksi penutupan. `JournalDraft::isClosing` dan `journals.is_closing`; izin tahun (`YearEndClosing.close` dan `.reopen`) cukup, termasuk meng-hard-close periode lain dan membuka periode terakhir (U-6-44); pembalik jurnal penutup ikut bertanda `is_closing` dan hanya `reopen()` yang boleh membalik jurnal penutup (`allowClosingJournal`). Prasyarat dan penghalang (`ClosingPreview::blockers`): `enforcement_off`, `no_periods`, `period_open`, `last_period_hard_closed`, `last_period_gate`, `closing_date_uncovered`, `previous_year_open`, `role_unmapped`, `retained_earnings_not_equity`, `accounts_unavailable`, `retained_earnings_unavailable` (akun laba ditahan terhapus, nonaktif, atau grup); penolakan pembukaan kembali: `next_year_closed` (tahun mana pun sesudahnya), `closed_without_journal`, `closing_journal_missing`, `year_changed`, dan `lock_conflict`. Penegakan periode tidak dapat dimatikan selama ada tahun `closed` (penjaga pada model `FinanceSetting`, U-6-43). Halaman Tutup Tahun: `YearEndClosingController` (`yearEndClosings.index`, `.close`, `.reopen`), `Finances/YearEndClosing/Index.jsx`; pengguna berbatas cabang tidak menerima angka, jumlah akun, akun laba ditahan, maupun daftar nomor akun pada penghalang, dan tidak dapat menutup atau membuka (U-6-41); pemuatan halaman dibatasi lajunya (`throttle:yearEndClosingPreview`, 30 per menit per pengguna) karena pratinjau menjumlahkan seluruh baris laba rugi tahun itu.

**Pelaporan (Fase 5):** parameter `excludeClosing` (default true) pada pembaca saldo dipakai Laba Rugi, mutasi TB, dan Arus Kas; Neraca memakai `excludeClosing=false`. **Terpasang (putaran 6, Task 9):** kolom `is_closing` pada `report_ledger_line_view` (migration `2026_12_08_100001`), dan `BalanceReader::trialBalance(..., excludeClosing)` (bawaan false; Laba Rugi, Neraca Saldo, dan Arus Kas memintanya bawaan, opsi filter `include_closing`) yang mengecualikan baris penutup hanya dari mutasi (U-6-42) dan mengembalikannya terpisah per akun sebagai `closing_entry_debit` dan `closing_entry_credit`, sedangkan `closing_balance` selalu saldo buku besar sebenarnya: saldo awal + mutasi + penutup (U-6-45); Neraca Saldo menampilkan kolom Jurnal Penutup (halaman dan ekspor) hanya bila rentang memuatnya. Jalur proyeksi membaca baris penutup langsung dari `journals` (`is_closing = 1`, memakai indeks `journals_is_closing_index`) lalu `general_ledgers`, dengan saringan yang sama dengan view, bukan lewat `report_ledger_line_view` (I-3 review). Scope `LedgerLineRow::scopeExcludeClosing()` tidak jadi dibuat (semua jalur memakai saringan masing-masing), sedangkan `LedgerEarnings::net(..., excludeClosing)` mengecualikan dengan penyaring sendiri. Setelah penutupan, "Laba Ditahan Belum Ditutup" tahun itu menjadi nol secara alami karena P&L tahun tersebut sudah ternolkan oleh jurnal penutup yang disertakan pada Neraca.

**Risiko yang wajib ditutup (Requirement 6.10, dari review Fase 5, 5 Desember 2026):** `LedgerEarnings` dan isi Laba Rugi Fase 5 membaca baris yang sama (`report_ledger_line_view` / `BalanceReader`). Bila pengecualian `is_closing` hanya dipasang di satu tempat bersama, atau tidak dipasang, laba tahun tertutup terbaca nol dan `pl_earnings` tetap lulus. Pembanding harus mengecualikan `is_closing` sendiri (atau ada pemeriksaan yang gagal saat baris penutup masuk Laba Rugi), dibuktikan dengan test yang sengaja melepas pengecualian pada isi laporan.

### Kebijakan tanggal pembukuan (D-21, diputuskan 4 Desember 2026)

Tanggal pembukuan = tanggal dokumen. `FiscalPeriodService::bookingDate($date)` mengembalikan pukul 12.00 pada hari dokumen dalam zona waktu perusahaan; `SalesInvoiceService::onApproved` dan `PurchaseInvoiceService::onApproved` memakainya untuk event posting, event pelepasan aset, dan pemeriksaan peran withholding, dan `GlPostingStatusController` memakainya pada ulangan posting Purchase Invoice. `FiscalPeriodService::assertDocumentDateCanBePosted()` menolak approve (sebelum efek apa pun, bila penegakan aktif) untuk tanggal pada periode tertutup atau tanpa periode. Rincian dampak per titik posting ada di `task-1-findings.md`. **Diperluas 12 Desember 2026 (Task 11, pemilik produk menyetujui):** `StockEntryService`, `DeliveryNoteService`, `PurchaseReceiptService` (awal `onApproved`), `Asset::scrap()`, dan `AssetValueAdjustmentService::onApproved` memanggil `bookingDate()` lalu `assertDocumentDateCanBePosted()` sebelum efek apa pun dan mengirim tanggal itu sebagai `transactionDate`; perintah `assets:post-depreciation` memakai `bookingDate($schedule->schedule_date)` dan, untuk jadwal yang periodenya tertutup atau tak terdefinisi, memakai catch-up (`FiscalPeriodService::bookingDateWithCatchUp()`: awal periode terbuka pertama sesudahnya, penanda pada keterangan jurnal lewat `AssetDepreciationDue::$description`; tanpa periode terbuka dilewati dengan peringatan tanpa baris antrean). `submit()` ketiga service stok juga memanggil pra-pemeriksaan periode. Event `DeliveryNoteGeneralLedgerPostingRequested`, `PurchaseReceiptGeneralLedgerPostingRequested`, `AssetDepreciationDue`, `AssetScrapped`, dan `AssetValueAdjustmentApproved` membawa `approvedById` (opsional), listenernya berjalan lewat `PostingActor::runAs`, dan `GlPostingStatusController` membangun ulang event dengan tanggal dokumen yang sama. Jurnal pelepasan aset lewat invoice (`PostAssetDisposalGainLoss`) memakai tanggal yang sama sebagai `transactionDate` dan menghitung akumulasi penyusutan sampai tanggal itu (`Asset::accumulatedDepreciation($asOf)`). Agar tidak ada saldo akumulasi penyusutan tertinggal pada aset terjual, approve Sales Invoice yang menjual aset **ditolak** bila aset punya jadwal penyusutan terposting bertanggal sesudah tanggal pembukuan (keputusan 6 Desember 2026, putaran perbaikan r2): `SalesInvoiceService::onApproved` memanggil `Asset::latestPostedDepreciationDateAfter()` untuk tiap baris aset non-retur sebelum efek apa pun (`ValidationException` pada `date`), jadi berlaku juga pada mode antrean; `PostAssetDisposalGainLoss` memegang pemeriksaan yang sama sebagai penjaga terakhir untuk penyusutan yang terposting sesudah approve. Hari dokumen dibaca satu pintu lewat `FiscalPeriodService::documentDay()` (zona waktu perusahaan; tanggal saja dipakai apa adanya, instan dikonversi): dipakai `bookingDate()`, `DocumentExchangeRateResolver` (hari kurs), dan `DocumentTaxRules` (versi aturan pajak pada simpan dan approve), sehingga dokumen pukul 00.30 WIB tanggal 1 memakai kurs dan versi pajak tanggal 1. Delivery Note, Purchase Receipt, Stock Entry, depresiasi, scrap, dan penyesuaian aset semula tetap `now()` sebagai tugas lanjutan; sejak 12 Desember 2026 semuanya ikut tanggal dokumen atau `schedule_date` (`tasks.md`, Task 11; paragraf di atas). `PostingDateMismatchCheck` tidak dibuat. **Pra-pemeriksaan submit (review 12 Desember 2026):** `submit()` Stock Entry, Delivery Note, dan Purchase Receipt memanggil `FiscalPeriodService::assertDocumentDateCanBeSubmitted($bookingDate, $user, $dokumen)` sebelum efek apa pun (kode terbit, stok dicadangkan, draft lain dibatalkan): periode `hard_closed` dan tanpa periode ditolak; periode `soft_closed` ditolak hanya bila submit itu auto-approve (tanpa skema aktif, skema tanpa langkah, atau pemohon cocok dengan langkah terakhir skema lewat `ApprovalInstance::wouldAutoApproveOnSubmit()`, yang berbagi `requesterMatchedSequence()` dengan `runAutoApprovePass()`), karena pada approval manual yang memposting adalah approver dan `onApproved` memeriksa izin `post_in_soft_closed`-nya.

**Mode antrean (keputusan 6 Desember 2026).** Event `SalesInvoiceGeneralLedgerPostingRequested`, `PurchaseInvoiceGeneralLedgerPostingRequested`, dan `AssetSoldViaInvoice` membawa `approvedById` (id pengguna yang meng-approve, diisi dari `Auth::id()` saat approve). Listener antreannya menjalankan posting lewat `PostingActor::runAs($approvedById, ...)`: pengguna itu dimuat dari database dan dipasang sebagai pengguna login selama satu pemanggilan (lalu keadaan login semula dikembalikan, karena worker memakai ulang proses), sehingga `JournalService` dan `assertCanPost()` memeriksa izin `post_in_soft_closed` dari peran pengguna itu di database; `posted_by_id` juga terisi pengguna itu. Id kosong, pengguna yang sudah dihapus, atau pengguna berstatus nonaktif (`FormStatus::INACTIVE`) berarti tanpa pengguna (soft close menolak; keputusan 6 Desember 2026, putaran perbaikan r2). Listener membaca `$event->approvedById ?? null` supaya event yang sudah diserialisasi sebelum properti itu ada dibaca sebagai tanpa pengguna, bukan galat. Hard close tidak pernah dilonggarkan. Ulangan dari Status Posting membawa pengguna yang menekan ulang: pengguna approve asal tidak tersimpan, dan model izinnya adalah yang bertindak yang diperiksa; ia sendiri harus memegang izin.

**Setting `close_sequential` dan `enforce_fiscal_period`.** `FinanceSettingController::update` dan `FiscalPeriodController::updateEnforcement` menuntut izin `close_period` (dari peran di database, bukan hanya-pembuat; satu pintu `FiscalPeriodService::assertMayChangeClosingControl()`, 403 bila tidak punya) selain izin `write` pada setting keuangan, hanya bila nilai benar-benar berubah (halaman setting mengirim kembali semua kunci). `enforce_fiscal_period` disamakan dengan `close_sequential` pada putaran perbaikan r2 (6 Desember 2026): pengaturan keuangan biasa tidak boleh melemahkan kontrol penutupan. Halaman Periode Fiskal menampilkan toggle aktif hanya bagi pemegang `write` setting dan `close_period` (`canEnforce`).

**Hari kurs Payment Entry.** `DocumentExchangeRateResolver` juga dipakai Payment Entry (`PaymentEntryService`, `PaymentRateOverride::check`, `PaymentSettlementPreview`), sehingga hari kurs Payment Entry berjam dini hari (00.00 sampai 06.59 WIB) mengikuti hari zona waktu perusahaan; kurs tersimpan dapat terbaca berbeda saat dokumen diedit. Draft invoice lama berjam dini hari tepat pada tanggal mulai berlaku versi aturan pajak dapat ditolak saat approve (`StaleTaxRuleVersionException`) karena versi tersimpan memakai hari UTC lama (jarang). Keduanya dicatat sebagai catatan rilis di `requirements.md`.

### Kunci masa pajak PPN (Task 12, 14 Desember 2026)

`App\Services\Finances\Tax\TaxPeriodLockService` (satu-satunya pembaca dan penulis kunci):

- `lockDate()` membaca `finance_settings.tax_lock_date` (string `Y-m-d`, tanpa cast tanggal seperti `discountSplitFrom()`); `enforcedLockDate()` null bila `enforce_fiscal_period` nonaktif.
- `assertTaxInvoiceDateOpen($day)` dan `assertStoredDateOpen($instant)` melempar `ValidationException` (`tax_invoice`) bila hari <= kunci. Dipanggil di `SalesInvoiceTaxInvoiceService` (`record`, `markCanceled`, `recordReplacement`), `PurchaseInvoiceTaxInvoiceService::record`, dan `PurchaseInvoiceService::cancel` (hanya bila ada Faktur Pajak Masukan tercatat), masing-masing sesudah baris faktur terkunci supaya pembacaan konsisten.
- `assertJournalMayPost($date, NormalizedJournal)` dipanggil `JournalService::postWithBaseCurrency()` di dalam transaksi, tepat sesudah `assertCanPost()`, hanya bila penegakan periode aktif. Biaya: satu `SELECT` pada `finance_settings` per posting selama penegakan periode aktif (tanpa query lain bila tanggal jurnal sesudah kunci); bila tanggal <= kunci, ditambah satu query gabungan `posting_profile_accounts` dan `posting_profile_rules` (peran `tax_output`/`tax_input`, profil bukan draft) yang di-cache per instance. Menolak dengan `TaxPeriodLockedException extends ClosedPeriodException`.
- `change($newDate, $reason, $actor)`: izin `lock_tax_period` dari `FiscalPeriodService::userHolds()`; satu transaksi yang menulis lewat `SettingsService::updateInternal()` (baris setting dikunci, aturan alasan dihitung dari nilai terkunci), lalu `tax_lock_changes` dan `AuditableModelSaved('tax_lock_changed')`.

`App\Services\Finances\Ledger\JournalVoidGuard` (diputuskan 17 Desember 2026): satu penjaga pembatalan yang menghapus jurnal (jalur void D-13). Dipanggil `AccountBalanceProjector::void()` di dalam transaksi, sesudah jurnal dan akun terkunci dan sebelum `$mutate` mengubah baris GL, sehingga semua pemanggil (hook `Submitable`: Sales/Purchase Invoice, Journal Voucher, Delivery Note, Purchase Receipt, Stock Entry, aset; dan `SalesInvoiceService::voidAssetDisposalJournals`) terjaga tanpa mengubah masing-masing. Menolak dengan `ValidationException` (kolom `status`, 422) bila jurnal yang keluar dari ledger berada di periode `hard_closed`, tahun fiskal `closed`, atau memuat akun `tax_output`/`tax_input` pada hari <= tanggal kunci pajak; hanya aktif bila `finance_enforce_fiscal_period` aktif. Payment Entry tetap memakai `PaymentEntryService::assertJournalPeriodsNotHardClosed` (tidak mengikuti sakelar; keputusan 13 Desember 2026) yang berjalan lebih dulu, tetapi pembatalannya JUGA lewat hook `Submitable` sehingga `JournalVoidGuard` ikut berlaku untuk tahun tertutup dan kunci masa pajak (bila sakelar aktif). **Risiko diterima (review independen M-1, 17 Desember 2026):** penjaga membaca periode dan tahun tanpa `sharedLock`, sehingga pembatalan yang sudah membaca periode `open` dapat ter-commit sesudah hard close bersamaan. Mengambil kunci bersama periode lebih dulu sebelum kunci jurnal dan akun ditimbang dan TIDAK dilakukan: jalur reversal sudah memegang kunci jurnal lalu meminta kunci bersama periode (lewat posting), sedangkan transisi periode dan `YearEndClosingService` mengambil kunci eksklusif periode; menaruh kunci periode di depan kunci jurnal pada `void()` menambah siklus tunggu (void memegang kunci bersama periode dan menunggu jurnal, reversal memegang jurnal dan menunggu kunci bersama yang tertahan antrean kunci eksklusif transisi) pada belasan pemanggil `void()` yang masing-masing sudah memegang kunci dokumen sendiri. Jendelanya sempit (satu transaksi pembatalan melawan satu transisi hard close) dan dampaknya terbatas pada satu dokumen yang dapat dikenali lewat laporan periode; diterima sampai ada urutan kunci global untuk periode.

Data: `finance_settings.tax_lock_date` date nullable (`internalRules`, tidak ada pada `rules()`), tabel `tax_lock_changes` (`old_date`, `new_date`, `reason`, `changed_by_id`, `created_at`). Antarmuka: bagian "Kunci Masa Pajak PPN" pada halaman Periode Fiskal (`FiscalPeriodController::updateTaxLock`, `TaxLockRequest`, lang `finances/taxLock`). Batas yang diketahui: Requirement 11.8.

### Pemeriksaan akun penampung (Task 13, 14 Desember 2026)

`Checks/SuspenseBalanceCheck` (warning, kunci `suspense_balance`, didaftarkan terakhir di `closing.checks`). `run()`: (1) `AccountRoleResolver::resolveClosingRole(AccountRole::Suspense, bookingDate(akhir periode))`; `UnresolvedAccountRoleException` (peran belum dipetakan, akun nonaktif, atau akun grup) menghasilkan `CheckResult::pass` dengan `details.skipped`; (2) saldo = `BalanceReader::closingBalance(akun, akhir periode, semua cabang)`; (3) lulus bila `|saldo| < FinanceConsistencyChecker::tolerance(minorUnit)`, selain itu `CheckResult::warn` dengan `account_id` dan `side` serta tautan `reports.trialBalance`. Tidak ada tabel, kolom, atau setting baru; peran `suspense` ditambahkan ke `AccountRole` dan lang `finances/postingRole`; pesan di lang `finances/periodClose.checks.suspense_balance` (`name`, `pass`, `warn`, `skipped`). Rekonsiliasi bank tidak ada di kode dan tidak dibuat (Requirement 12.6).

## Data Models

### Perubahan `fiscal_periods` / `fiscal_years`

`fiscal_periods`: `status` string(16) (`open`/`soft_closed`/`hard_closed`), `soft_closed_at/by`, `hard_closed_at/by`, `reopened_at/by`, `reopen_reason`. Migrasi data: `closed → hard_closed`. `fiscal_years`: `status` (`open`/`closed`), `closing_journal_id` (FK nullable → `journals`), `closed_at/by`.

### `journals` (tambahan)

`is_closing`, `is_revaluation`, `posted_in_soft_closed`, `posted_in_reopened_period` (boolean default false); indeks `(is_closing)` dan `(fiscal_period_id, is_revaluation)`.

### Tabel baru

| Tabel | Kolom utama |
|---|---|
| `fiscal_period_transitions` | `fiscal_period_id`, `from_status`, `to_status`, `user_id`, `reason`, `period_close_run_id` nullable, `created_at` |
| `period_close_runs` | `fiscal_period_id`, `started_at`, `finished_at`, `status` (`pass`/`warn`/`fail`), `triggered_by_id`, `stale` (bool) |
| `period_close_run_items` | `period_close_run_id`, `check_key`, `severity`, `status`, `message`, `details` json, `overridden` bool, `override_reason`, `overridden_by_id` |
| `fx_revaluations` | `fiscal_period_id`, `as_of_date`, `rate_type`, `scope`, `status` (`posted`/`reversed`), `journal_id`, `reversal_journal_id`, `reverse_on` date, `total_gain`, `total_loss`, `created_by_id` |
| `fx_revaluation_lines` | `fx_revaluation_id`, `account_id`, `party_type/id` nullable, `document_type/id` nullable, `currency_code`, `foreign_amount`, `carrying_base`, `target_base`, `adjustment`, `rate`, `rate_date` |

Peran baru di `AccountRole`: `unrealized_fx_gain`, `unrealized_fx_loss`, `retained_earnings`. Setting: `finance_close_sequential` (D-23), `finance_pending_doc_check_types` (daftar jenis dokumen), `finance_enforce_fiscal_period` (dari Fase 1).

## Correctness Properties

- **P-1 Penegakan:** `hard_closed` menolak semua posting; `soft_closed` hanya untuk pengguna ber-izin (ditandai); job tanpa pengguna ditolak kecuali `allowSoftClosed`.
- **P-2 Blocking tak dapat di-override:** hard close ditolak bila ada blocking `fail`; override hanya untuk warning dengan alasan.
- **P-3 Run kedaluwarsa:** jurnal baru pada periode setelah run membuat run tidak valid untuk menutup.
- **P-4 Revaluasi menjaga sub-ledger:** setelah revaluasi, rekonsiliasi sub-ledger tetap hijau (basis nilai dasar) dan Aging menampilkan kolom penyesuaian.
- **P-5 Revaluasi seimbang & idempoten:** jurnal seimbang; posting ulang periode/cakupan yang sama ditolak; auto-reversal menghasilkan net nol per akun.
- **P-6 Total FX ekonomis:** unrealized (periode n) + pembalikan + realized saat pelunasan = selisih kurs ekonomi sebenarnya (golden).
- **P-7 Penutupan tahun:** setelah `close`, saldo semua akun P&L tahun itu (menyertakan jurnal penutup) = 0; Neraca seimbang; Laba Rugi tahun itu (mengecualikan penutup) tidak berubah.
- **P-8 Idempoten & reopen:** `close` dua kali = satu jurnal; `reopen` lalu `close` ulang menghasilkan jurnal penutup baru dengan saldo sama (bila tak ada koreksi).
- **P-9 Atomik:** kegagalan di tengah `close`/`post` tidak menyisakan sebagian (periode tetap, tidak ada jurnal).
- **P-10 Audit:** setiap transisi dan override tercatat dengan pengguna dan alasan.

## Error Handling

| Kondisi | Perilaku |
|---|---|
| Blocking check gagal | `ClosingBlockedException` berisi daftar check gagal; UI menampilkan tautan penyebab |
| Run kedaluwarsa | Tolak; minta jalankan ulang pemeriksaan |
| Kurs `closing` tidak ada | `NoExchangeRateException` pada preview/post; daftar mata uang tanpa kurs |
| Periode tujuan pembalikan tidak `open` | Revaluasi tidak dapat diposting/dibalik; pesan jelas; checklist periode tujuan blocking |
| Pemetaan peran `unrealized_fx_*`/`retained_earnings` belum ada | `UnresolvedAccountRoleException` (preview menandai sebelum post) |
| Penutupan tahun saat tahun berikutnya sudah tertutup (reopen) | `YearAlreadyClosedException`/penolakan terurut |
| Dua operator bersamaan | Kunci baris periode; yang kedua menunggu atau menerima penolakan "sedang diproses" |

## Testing Strategy

- **Unit:** matriks `assertCanPost` (status × pengguna × izin × `allowSoftClosed`), perhitungan penyesuaian revaluasi (aset/utang, untung/rugi, pembulatan, minor unit 0), saldo penutup per akun, urutan transisi.
- **Feature:** `PeriodCloseService` (run, stale, override warning, blocking tak dapat di-override, transisi + riwayat), setiap `PeriodCloseCheck` (kasus lulus/gagal yang disuntikkan), `FxRevaluationService` (preview vs post, cakupan piutang/utang/bank, akun tanpa jejak asing, kurs tidak ada, idempotensi, auto-reversal, periode tujuan tidak open), `YearEndClosingService` (preview, close, idempotensi, reopen), pelaporan dengan `excludeClosing`.
- **Golden (ditinjau akuntan):** (G1) revaluasi piutang USD 1.000 (kurs asal 15.500 → closing 15.700) lalu dibalik dan dilunasi @15.800 → unrealized +200.000, reversal −200.000, realized +300.000 (total ekonomis +300.000); (G2) utang valas dengan kurs naik (rugi); (G3) bank valas; (G4) penutupan tahun dengan laba dan dengan rugi; (G5) reopen lalu close ulang.
- **Property:** P-1 (matriks acak), P-5/P-7 dataset acak (seed tetap), P-9 injeksi kegagalan.
- **Regresi:** semua test Fase 0–5, `tests/Feature/Report/*`.
- **Frontend:** halaman Tutup Periode (checklist, aksi sesuai izin/status, konfirmasi, riwayat), Revaluasi (preview/post), Tutup Tahun, `.rtl.test.jsx`.
- **Siklus tutup bulan:** terbukti di kode oleh `PeriodCloseCycleTest` (kurs closing → revaluasi → pemeriksaan → soft close → jurnal baru membuat putaran kedaluwarsa → pemeriksaan ulang → hard close → buka kembali → tutup lagi). **Staging (manual, PRD 18.6 butir 7):** urutan yang sama bersama akuntan; satu simulasi tutup tahun pada salinan data.

## Rollout

1. Migration aditif; `finance_enforce_fiscal_period` tetap `false`.
2. Rilis checklist dan UI baca-saja (jalankan pemeriksaan tanpa transisi) untuk melihat kesiapan data.
3. Putuskan D-21…D-24 (akuntan); petakan peran `unrealized_fx_*` dan `retained_earnings`.
4. Rilis revaluasi (preview dulu, lalu post) pada periode contoh di staging.
5. Aktifkan penegakan di staging → tutup bulan percobaan → buka kembali → periksa audit.
6. Produksi: aktifkan penegakan setelah D-21 diputuskan dan periode historis diisi; mulai soft close periode terkini; hard close setelah satu siklus berjalan baik.
7. Penutupan tahun pertama dilakukan dengan pendampingan akuntan dan cadangan DB.

## Risiko Spesifik Fase

| Risiko | Mitigasi |
|---|---|
| ~~Tanggal pembukuan titik posting selain invoice dan pelepasan aset masih `now()` (Task 11)~~ **Diatasi 12 Desember 2026** | Delivery Note, Purchase Receipt, Stock Entry, penyusutan, scrap, dan penyesuaian aset kini mengikuti tanggal dokumen atau `schedule_date`, jadi pendapatan dan harga pokok tidak lagi terpisah bulan karena waktu approve. Sisa risiko: jadwal penyusutan lama yang menumpuk dijurnal mundur ke periodenya (dikejar ke periode terbuka pertama bila periodenya tertutup); stock ledger PR/SE tetap `now()` (M-1); akuntan meninjau di staging; penegakan produksi menunggu staging |
| Revaluasi merusak sub-ledger | Baris revaluasi membawa pihak/referensi; P-4; rekonsiliasi sebagai blocking check |
| Auto-reversal gagal (periode tujuan tertutup) | Blocking check di periode tujuan; alarm; pembalikan manual lewat UI |
| Kebocoran lintas-tahun pada jurnal penutup (P&L tahun lain ikut) | Saldo dihitung per rentang tahun fiskal; test P-7 dengan dua tahun |
| Operator salah buka kembali | Izin terpisah, alasan wajib, notifikasi, tanda `posted_in_reopened_period` |
| Beban checklist pada data besar | Komponen berat memakai proyeksi; batas 60 detik; job bila perlu |
| Dokumen draft lama menghalangi penutupan | Check bersifat warning dan dapat di-override dengan alasan |

## Konfirmasi yang Masih Diperlukan

D-21 sampai D-24 dan Q-P6-1 sampai Q-P6-3 diputuskan pada 4 Desember 2026, U-6-1 sampai U-6-11 pada 6 Desember 2026, serta U-6-12 sampai U-6-16, U-6-18 sampai U-6-26 pada 7 Desember 2026 (pemilik produk menyetujui; lihat `requirements.md`; U-6-17, `StockValuationCheck`, tetap usulan). U-6-30, U-6-33, dan U-6-37 sampai U-6-45 disetujui 7 Desember 2026 pada putaran 5 dan 6. U-6-27, U-6-28 (diubah: kurs `closing` terbaru pada atau sebelum akhir periode dalam batas umur kurs, bukan lagi tepat tanggal akhir periode), U-6-29, U-6-31, U-6-32, U-6-34, U-6-35, dan U-6-36 diputuskan pemilik produk 12 Desember 2026 (tabel "Diputuskan 12 Desember 2026" di `requirements.md`). Yang masih terbuka/ditunda: hanya U-6-17 (`StockValuationCheck`, opsional, belum dibuat). Satu siklus tutup bulan di staging bersama akuntan (Task 7) belum dilakukan.
