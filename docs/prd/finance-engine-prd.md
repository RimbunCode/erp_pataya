# PRD: Finance Engine — Arsitektur Keuangan ERP

| | |
|---|---|
| **Status** | Draft v1.1 — menunggu konfirmasi keputusan bertanda **PENDING** atau **DITUNDA** (Bagian 7); keputusan proses Fase 0 disahkan 2026-11-03; **Fase 0 selesai 2026-11-04**; D-3, D-8 (diubah), dan D-14 diputuskan 2026-11-04; **per 7 Desember 2026 Fase 0 sampai 6 sudah dikerjakan di kode, tetapi program belum dinyatakan selesai penuh** (checkpoint akhir, verifikasi staging, dan beberapa tugas lanjutan masih terbuka; lihat Bagian 18) |
| **Revisi v1.1** | 2026-10-18 — keputusan pemilik produk: satu perusahaan, akun hanya dari konfigurasi, aturan akun bersyarat, setting keuangan dipindah dari `preferences` (D-4, D-25, D-26, D-27) |
| **Tanggal** | 2026-10-18 |
| **Cakupan** | Fondasi keuangan seluruh ERP: Journal/GL, Posting, Pajak, Mata Uang/FX, AR/AP, Pelaporan, Penutupan Periode |
| **Spec turunan** | `finance-p0-foundation-audit` … `finance-p6-closing-revaluation` (lihat Bagian 10) |
| **Dokumen terkait** | [`module-settings-prd.md`](module-settings-prd.md) — program Konfigurasi Modul; fondasinya (spec S) menjadi prasyarat Fase 1 dan menampung setting keuangan |
| **Sumber gagasan** | Dokumen rancangan "Financial Engine" (pasted) + audit kode pada branch `claude/financial-engine-erp-06535d` |

> **Cara membaca dokumen ini.** Bagian 1–5 menjelaskan *mengapa* dan *apa*. Bagian 6–9 menjelaskan *bentuk* sistem target. Bagian 10–12 adalah *rencana kerja*. Lampiran A memuat temuan audit kode yang mendasari seluruh keputusan; setiap temuan diberi ID (`F-xx`) yang dirujuk oleh spec fase.

---

## 1. Ringkasan Eksekutif

ERP ini sudah memiliki General Ledger, Chart of Accounts, posting otomatis dari Sales/Purchase/Inventory/Asset, dan master mata uang serta pajak. Namun fondasinya **belum menjamin kebenaran akuntansi**: ledger tidak punya header jurnal sehingga keseimbangan debit/kredit tidak dijamin, pajak tidak dipisah ke akun sendiri, pembatalan dokumen tidak membalik ledger, tidak ada periode fiskal, dan aturan pemilihan akun tertanam di kode.

Finance Engine adalah program **bertahap (strangler)** untuk menjadikan ledger sebagai *single source of truth* yang tidak dapat diubah, dengan aturan (akun, pajak, kurs) yang dapat dikonfigurasi dan berversi, sehingga perubahan regulasi menjadi perubahan data — bukan perubahan kode.

Target akhir:

```text
Dokumen bisnis  →  Tax Engine  →  FX Engine  →  Posting Engine  →  Journal (immutable)  →  Laporan
```

Program dibagi **7 fase (0–6)**. MVP yang dapat diandalkan untuk laporan keuangan adalah Fase 0–5 (±27–42 minggu-orang, satu developer senior); Fase 6 menambah penutupan periode dan revaluasi.

## 2. Latar Belakang dan Kondisi Saat Ini (As-Is)

Ringkasan hasil audit (rincian dan rujukan file di Lampiran A):

| Area | Kondisi saat ini | Dampak |
|---|---|---|
| Ledger | `general_ledgers` berisi baris berpasangan (`account_id` ↔ `against_account_id`), tanpa header jurnal, kolom uang `double`, `SoftDeletes` | Tidak ada jaminan Σdebit = Σkredit; jurnal ≥3 baris (mis. pajak) tidak dapat dinyatakan dengan benar (F-01, F-02, F-07) |
| Pajak | `taxes` hanya `name` + `rate`; GL menerima satu `totalAmount` | PPN Masukan/Keluaran tidak terpisah di GL; laporan pajak tidak dapat diturunkan dari ledger (F-03, F-14) |
| Pembatalan | Cancel dokumen men-soft-delete baris GL/SLE (bukan reversal); ada potensi balapan dengan posting asinkron | Riwayat ledger hilang dari laporan; periode lampau dapat berubah diam-diam; GL aktif bisa muncul untuk dokumen canceled (F-04, F-16) |
| Posting | Campuran: queue (invoice, receipt, DN, aset), sinkron inline (Payment), langsung ubah saldo (Stock Entry) | Perilaku dan pemulihan kegagalan tidak seragam (F-05, F-09) |
| Pemilihan akun | `where('account_type','stock')->latest()->first()` di beberapa listener | "Posting profile" tersirat dan rapuh; tidak dapat dikonfigurasi menurut jenis barang, kategori, atau retur (F-06) |
| FX | `exchange_rate` per dokumen; tanpa tipe kurs, realized/unrealized FX | Selisih kurs tidak tercatat (F-11, F-13) |
| Periode | Tidak ada fiscal year/period | Transaksi dapat diposting ke periode mana pun, tanpa penguncian (F-08) |
| Aset | Skema depresiasi, disposal, akun per kategori & cabang sudah ada | Paling matang; menjadi acuan pola |
| Pengujian | 389 file test; ada test GL controller & depresiasi | Basis untuk characterization/golden test, belum ada test invarian akuntansi |

**Keputusan terdahulu yang harus dihormati.** Spec `event-listener-migration-phase-3` menetapkan GL posting via queue sebagai "keputusan desain kunci — jangan diubah tanpa alasan kuat", beserta tabel `gl_posting_statuses`, halaman monitoring, dan kolom `transaction_date`. PRD ini **tidak membalik** keputusan itu secara sepihak; lihat D-1.

## 3. Tujuan dan Non-Tujuan

### 3.1 Tujuan

- **G1 — Ledger yang benar:** setiap jurnal seimbang, tidak dapat diubah setelah diposting, dan koreksi hanya lewat reversal.
- **G2 — Ledger sebagai sumber kebenaran:** seluruh laporan keuangan diturunkan dari journal lines; saldo cache hanya turunan yang dapat dibangun ulang.
- **G3 — Aturan berversi:** pajak, kurs, dan pemetaan akun memiliki *effective dating*; transaksi lama dihitung dengan aturan saat transaksi itu terjadi.
- **G4 — Modul bisnis tidak mengenal detail akuntansi:** modul menghasilkan *accounting event/context*; engine yang memutuskan akun dan jurnal.
- **G5 — Dapat dijelaskan:** setiap angka pajak/FX/jurnal dapat ditelusuri ke aturan, versi aturan, dan dokumen sumbernya.
- **G6 — Migrasi tanpa mengganggu operasi:** transisi bertahap per jenis dokumen, dengan feature flag, parity test, dan rekonsiliasi.
- **G7 — Akun ditentukan konfigurasi:** user transaksi tidak memilih akun pada form dokumen; akun ditentukan oleh profil dan aturan bersyarat (jenis dokumen, retur, atribut barang), dan akun yang dipakai tetap tercatat pada dokumen untuk audit.

### 3.2 Non-Tujuan (di luar program ini)

- Multi-company / konsolidasi antar entitas hukum (lihat D-4).
- Paket lokalisasi multi-negara; hanya Indonesia, dengan kolom `jurisdiction_code` sebagai titik ekstensi (D-5).
- Pengakuan pendapatan kompleks (IFRS 15 / PSAK 72), sewa pembiayaan (IFRS 16 / PSAK 73), dan impairment aset (D-10).
- Penggantian metode valuasi persediaan (FIFO/rata-rata); stock ledger existing dipertahankan (D-9).
- Integrasi bank/ISO 20022, e-Faktur API, dan rekonsiliasi bank otomatis.
- Penggantian UI lain di luar halaman Finance yang disentuh fase.

## 4. Prinsip Arsitektur

1. **Immutable ledger.** Jurnal terposting tidak di-`update`/`delete`; koreksi = reversal + jurnal baru.
2. **Balanced by construction.** Tidak ada jalur kode yang dapat menulis jurnal tidak seimbang; validasi di satu pintu (`JournalService`), bukan di tiap listener.
3. **Versioned rules + effective dating.** `effective_from`, `effective_to`, `version`, `status` pada aturan pajak, kurs, dan posting profile.
4. **Stable logic in code, variable rules in data.** Double-entry, penguncian periode, pembulatan = kode. Tarif, akun, kategori = konfigurasi. Hindari DSL/skrip yang dapat diedit pengguna.
5. **Satu arah ketergantungan.** Modul bisnis → Finance Engine; Finance Engine tidak mengimpor model Sales/Purchase. Antarmuka lewat DTO/kontrak.
6. **Explainable.** Hasil perhitungan menyimpan jejak (kode pajak, versi aturan, basis, tarif, pembulatan; tipe kurs, kurs, tanggal, sumber).
7. **Backward compatible dulu, bersih kemudian.** Struktur lama tetap hidup sampai parity terbukti; baru dipensiunkan.

## 5. Arsitektur Target

```mermaid
flowchart TD
    subgraph BIZ["Modul Bisnis (tidak mengenal akuntansi)"]
        S[Sales] --- P[Purchase] --- I[Inventory] --- A[Asset] --- PAY[Payment]
    end
    BIZ -->|PostingContext / DTO| FC
    subgraph FC["Financial Calculation"]
        TAX[Tax Engine<br/>aturan berversi]
        FX[FX Engine<br/>kurs & realized FX]
    end
    FC --> PE
    subgraph ACC["Accounting Engine"]
        PE[Posting Engine<br/>profile + account role resolver]
        JS[JournalService<br/>atomik, seimbang, cek periode]
        FP[Fiscal Period]
        PE --> JS
        FP --> JS
    end
    JS --> GL[(Journals + Journal Lines<br/>immutable)]
    GL --> SUB[AR/AP Sub-ledger<br/>Payment Allocation]
    GL --> REP[Reporting<br/>TB, P&L, BS, Arus Kas, Aging, Pajak]
    GL -.cache turunan.-> BAL[(account_balances)]
    PER[Period Closing<br/>Revaluasi FX] --> JS
```

**Aturan ketergantungan** (ditegakkan lewat review dan test arsitektur ringan):

- `app/Services/Finances/{Ledger,Posting,Tax,Currency,Settlement}` tidak boleh `use` kelas dari `App\Models\Sales`, `Purchase`, atau `Inventory`.
- Modul bisnis memanggil Finance Engine hanya lewat `PostingService::post(PostingContext)` atau event posting yang sudah ada.

**Struktur kode** mengikuti konvensi project `{Domain}/{Feature}` (domain `Finances`), tanpa folder dasar baru (menggantikan usulan `Modules/` pada dokumen sumber):

```text
app/Services/Finances/
├── Ledger/        JournalService, JournalDraft, JournalLineDraft, FiscalPeriodService, JournalReversalService
├── Posting/       PostingService, PostingContext, AccountRoleResolver, Strategies/*
├── Tax/           TaxEngine, TaxRuleResolver, TaxResult
├── Currency/      ExchangeRateService, FxEngine
└── Settlement/    PaymentAllocationService, PartyLedgerService
app/Models/Finances/   Journal, GeneralLedger (= journal line), FiscalYear, FiscalPeriod, PostingProfile, ...
```

## 6. Model Domain Target

### 6.1 Pemetaan entitas (existing → target)

| Konsep | Existing | Target | Fase |
|---|---|---|---|
| Header jurnal | — | `journals` | 1 |
| Baris jurnal | `general_ledgers` (berpasangan) | `general_ledgers` + `journal_id`, N baris, `decimal` | 1 |
| Periode fiskal | — | `fiscal_years`, `fiscal_periods` | 1 (dasar), 6 (penutupan) |
| Status posting | `gl_posting_statuses` | dipertahankan; ditautkan ke `journals` | 1–2 |
| Pemetaan akun | hardcode `account_type` | `posting_profiles` (global), `posting_profile_accounts`, `posting_profile_rules` (aturan bersyarat), enum `AccountRole` | 2 |
| Pajak | `taxes` (name, rate) | `taxes` + `tax_rule_versions` + `tax_calculations` | 3 |
| Mata uang | `currencies` (code, name, symbol) | + `minor_unit`, `numeric_code` | 1 |
| Kurs | `exchange_rate` per dokumen | `exchange_rates` (tipe, tanggal, sumber) | 4 |
| Alokasi bayar | `payment_entries` 1:1 ke invoice | `payment_allocations` N:M | 4 |
| Saldo | `accounts.balance_amount` (sumber) | `account_balances` (cache turunan) | 5 |
| Penutupan | — | `period_closings`, `fx_revaluations` | 6 |

### 6.2 Skema inti (ringkas)

`journals`: `id` (ulid), `code` (series), `transaction_date`, `fiscal_period_id`, `branch_id`, `status` (`posted`/`reversed`), `source_type`/`source_id` (morph dokumen sumber), `reverses_journal_id` (nullable), `reversed_by_journal_id` (nullable), `currency_code`, `description`, `posted_at`, `posted_by_id`, `legacy_unbalanced` (bool, hanya hasil backfill), timestamps.

`general_ledgers` (baris jurnal), tambahan: `journal_id`, `line_no`, `foreign_currency_code`, `foreign_debit`, `foreign_credit`, `exchange_rate` (kolom `tax_rule_version_id` ditambahkan di Fase 3), `against_account_id` menjadi **nullable** (ditinggalkan untuk jurnal N-baris), `debit`/`credit` baru bertipe `decimal(20,4)`. Detail ada di spec Fase 1.

> Pengganti `double` hanya diterapkan pada tabel jurnal baru. Kolom uang dokumen operasional tetap `double` pada program ini (lihat D-3 dan Risiko R-5).

## 7. Keputusan Arsitektur (ADR Ringkas)

Status: **DECIDED** = sudah ditetapkan (mis. dari spec terdahulu); **PROPOSED** = rekomendasi, dapat dijalankan tanpa menunggu karena risikonya rendah/dapat dibalik; **PENDING** = butuh konfirmasi pemilik produk sebelum fase terkait dikerjakan; **DITUNDA** = pemilik produk menunda secara eksplisit dengan alasan tertulis; wajib diputuskan sebelum fase yang disebut.

| ID | Keputusan | Status | Fase |
|---|---|---|---|
| D-1 | Mode posting: antrian vs sinkron | **DECIDED 2026-11-21: opsi C** (semua sinkron; sakelar per jenis tetap ada) | 2 |
| D-2 | Perluas `general_ledgers` (tambah `journal_id`) alih-alih tabel jurnal baru | PROPOSED | 1 |
| D-3 | `decimal(20,4)` untuk tabel jurnal; pembulatan HALF_UP di batas posting | **DECIDED** (2026-11-04) | 1 |
| D-4 | Satu perusahaan + dimensi cabang (multi-company di luar cakupan); profil dan setting bersifat global | **DECIDED** (2026-10-18) | 1 |
| D-5 | Hanya Indonesia; titik ekstensi `jurisdiction_code` | PROPOSED | 3 |
| D-6 | Struktur kode `{Domain}/{Feature}` di domain `Finances` | DECIDED (konvensi project) | semua |
| D-7 | Immutability di level aplikasi (guard model + service); trigger DB ditunda | PROPOSED | 1 |
| D-8 | Backfill: kelompokkan GL lama per dokumen (`referenceable_type` + `referenceable_id`), dipecah per tanggal hanya bila dokumen punya posting di hari berbeda (alasan N-3); yang tak seimbang ditandai, tidak dipaksa | **DECIDED** (2026-11-04; mengubah rumusan lama) | 1 |
| D-9 | Valuasi persediaan & COGS memakai stock ledger existing | DECIDED (di luar cakupan) | — |
| D-10 | IFRS 15/16, impairment di luar cakupan | DECIDED (di luar cakupan) | — |
| D-11 | Standar akuntansi acuan (SAK/PSAK vs IFRS penuh) | **DISETUJUI SEBAGIAN 4 Desember 2026 (pemilik produk):** laporan versi dasar bersusunan umum, disesuaikan akuntan nanti; pilihan standar tetap menunggu akuntan (Q2) | 0 |
| D-12 | Penanganan pajak dalam jurnal: PPN Masukan/Keluaran sebagai akun terpisah, PPh sebagai utang/piutang pajak | **DISETUJUI pemilik produk 22 November 2026 sebagai usulan PRD (implementasi di Fase 3, tax engine; tanpa implementasi di Fase 2)** | 3 |
| D-13 | Perilaku pembatalan dokumen: ganti soft-delete GL (perilaku sekarang) dengan jurnal pembalik | **DECIDED 2026-11-21: opsi A**, pembatalan menghapus jurnal (soft-delete dipertahankan) | 2 |
| D-14 | Jurnal manual (Journal Voucher) oleh pengguna: masuk Fase 1 sebagai task opsional | **DECIDED** (2026-11-04) | 1 |
| D-15 | Konversi kolom hitung item invoice (generated → kolom biasa) dan penyerapan Requirement 4 spec `dpp-discount-and-tax-compliance` oleh Fase 3 | **DISETUJUI 2026-11-15 (pemilik produk; belum ada data asli, semua data uji)** | 3 (Bagian B) |
| D-16 | Kebijakan tipe kurs: invoice/pembayaran (`transaction`), akhir periode (`closing`), kurs pajak | **DISETUJUI 2026-11-28 (pemilik produk; Q-P4-D): `transaction` dan `closing`; `spot` tidak dipakai di Fase 4** | 4 |
| D-17 | Pengakuan selisih kurs terealisasi saat pelunasan dan toleransi selisih kecil | **DISETUJUI 2026-11-28 (pemilik produk; Q-P4-D): toleransi `finance_payment_tolerance` default 0**; dilengkapi 4 Desember 2026: kelebihan receh (≤ 0,005) selalu menjadi selisih, toleransi maksimum 1.000 | 4 |
| D-18 | Granularitas alokasi pembayaran: per invoice (termin tetap dipelihara jalur existing) | **DISETUJUI 2026-11-28 (pemilik produk; Q-P4-D)** | 4 |
| D-19 | Proyeksi saldo `account_balances` diperbarui dalam transaksi posting | **DISETUJUI 4 Desember 2026 (pemilik produk)**, dengan perintah hitung ulang | 5 |
| D-20 | Klasifikasi arus kas per akun: siapa mengisi, metode tidak langsung saja atau juga langsung | **DISETUJUI 4 Desember 2026 (pemilik produk):** metode tidak langsung saja; `cash_flow_category` diisi pengguna; akun tanpa kategori menjadi peringatan | 5 |
| D-21 | **Tanggal pembukuan**: tanggal dokumen vs tanggal approve (perilaku sekarang) | **DISETUJUI 4 Desember 2026 (pemilik produk): tanggal dokumen**; diterapkan pada Sales Invoice dan Purchase Invoice di Fase 6 putaran 1; **diperluas 12 Desember 2026 (pemilik produk)** ke Delivery Note, Purchase Receipt, Stock Entry, penyusutan (`schedule_date`), scrap, dan penyesuaian aset | 6 (berdampak ke 1–6) |
| D-22 | Kebijakan soft close vs hard close dan pemegang izin | **DISETUJUI 4 Desember 2026 (pemilik produk): tutup bertahap soft lalu hard; buka kembali dengan alasan wajib; izin diberikan manual lewat peran** | 6 |
| D-23 | Penutupan/pembukaan periode wajib berurutan | **DISETUJUI 4 Desember 2026 (pemilik produk): berurutan; buka kembali dari yang terakhir** | 6 |
| D-24 | Akun laba ditahan untuk jurnal penutup tahun (akun "Laba" pada seeder) | **Diubah 24 Desember 2026 (pemilik produk): profil bawaan memetakannya ke 3210 Laba Ditahan; semula (4 Desember 2026) dipilih operator atau akuntan** (akun "Laba" seeder adalah akun grup) | 6 |
| D-25 | Setting keuangan (sakelar eksekusi posting, tanggal cutover, toggle periode, dll.; flag mode posting `off/shadow/on` dihapus 22 November 2026, Q-P2-23) dan setting umum yang dibaca engine disimpan di tabel setting modul bertipe dari spec `module-settings-foundation`, bukan tabel `preferences` | **DECIDED** (2026-10-18) | S, 1–6 |
| D-26 | Akun transaksi ditentukan oleh konfigurasi saja; field akun dihapus dari form per jenis dokumen yang `on`; kolom DB dipertahankan sebagai catatan audit; kolom `accounts.is_contra` dihapus | **DECIDED** (2026-10-18) | 2 |
| D-27 | Posting diskon ke akun terpisah, aktif lewat tanggal cutover per jenis dokumen; pembulatan di Fase 3, selisih kurs di Fase 4/6 | DECIDED 2026-11-21 (pemilik produk; perlakuan diskon pembelian stok mengikuti praktik umum ERP, Q-P2-5) | 2 |
| D-28 | `TaxEngine` tidak mengasumsikan satu pajak per baris (`TaxInput` per pasangan baris–pajak); multi-pajak per baris dokumen (pola Odoo) menjadi spec masa depan `multi-tax-per-line` | PROPOSED | 3 |

### D-1 — Mode posting (DECIDED 2026-11-21)

**Konteks.** Spec Fase 3 event-listener memindahkan GL ke queue karena posting GL bercampur dengan mutasi stok/SLE, dan menetapkannya sebagai keputusan kunci. Konsekuensinya: dokumen dapat berstatus `UNPAID`/`APPROVED` sementara GL-nya masih `pending`/`failed`. Payment Entry masih sinkron (F-05).

**Opsi.**

| Opsi | Deskripsi | Plus | Minus |
|---|---|---|---|
| A | Pertahankan queue untuk semua; jadikan `JournalService::post()` atomik di dalam job | Menghormati keputusan lama; perubahan kecil | GL bisa tertinggal dari dokumen |
| B (rekomendasi) | A + pengamanan: penutupan periode diblokir selama ada posting `pending`/`failed`; laporan menampilkan indikator *posting lag*; Payment/Asset boleh sinkron | Menjamin konsistensi pada titik yang penting (laporan & closing) tanpa membalik keputusan lama | Dua mode hidup berdampingan |
| C | Semua sinkron dalam satu transaksi dengan dokumen | Konsistensi terkuat | Membalik keputusan lama; berisiko pada alur stok/FIFO yang terjalin; perubahan besar |

**Catatan.** Invarian "jurnal seimbang" ditegakkan di `JournalService` dan **tidak bergantung** pada pilihan ini, sehingga Fase 1 tidak terblokir. Keputusan baru mengikat pada Fase 2.

**Keputusan pemilik produk (2026-11-03): ditunda.** Alasan: keputusan baru mengikat pada Fase 2, sedangkan Fase 1 tidak terblokir oleh D-1. Rekomendasi tetap opsi B; keputusan wajib sebelum Fase 2.

**Keputusan pemilik produk (2026-11-21): opsi C, semua dokumen sinkron.** Posting GL berjalan inline dalam transaksi dokumen untuk semua jenis; kegagalan posting membatalkan dokumen. Risiko pada alur stok/FIFO yang terjalin diterima. Antrean dipertahankan sebagai sakelar per jenis dokumen (default inline). Payment Entry dan Stock Entry memang sudah sinkron.

### D-13 — Perilaku pembatalan (DECIDED 2026-11-21)

**Keputusan pemilik produk (2026-11-21): opsi A.** "Jika dibatalkan maka dihapus": pembatalan dokumen menghapus jurnalnya (soft-delete GL, jurnal `voided`) untuk semua jenis dokumen; jurnal pembalik tidak dibangun. Konsekuensi yang diterima: opsi A bertentangan dengan tujuan G1/G2 (immutability) sebagaimana tertulis di bawah, jejak pembatalan hanya lewat status `voided` dan audit log, dan angka periode tertutup dapat berubah bila dokumen di dalamnya dibatalkan (penegakan lewat penutupan periode Fase 6, bukan lewat reversal). FR-P3 bagian reversal dan Requirement 10/Task 11 spec Fase 2 dikeluarkan; guard balapan F-16 tetap berlaku. Dikonfirmasi di staging pada uji mode `on` (Payment Entry).

**Konteks.** Saat ini cancel men-soft-delete GL (F-04). Dengan prinsip immutability, pembatalan seharusnya menghasilkan jurnal pembalik yang tertaut. Konsekuensi yang terlihat pengguna: (1) halaman General Ledger menampilkan jurnal asli *dan* pembalik (net nol), bukan baris yang menghilang; (2) pembatalan dokumen pada periode yang sudah ditutup tidak lagi mengubah angka periode itu — pembalik diposting pada tanggal pembatalan (periode terbuka); (3) laporan lama yang memfilter `deleted_at IS NULL` harus diaudit. Data lama yang sudah soft-deleted tetap apa adanya (tidak dibackfill menjadi jurnal).

**Opsi.** A: pertahankan soft-delete (bertentangan dengan G1/G2). B (rekomendasi): reversal untuk semua dokumen berjurnal, dimulai Fase 2 per jenis dokumen di balik feature flag. C: reversal hanya untuk periode tertutup, soft-delete untuk periode terbuka (dua perilaku, rumit; tidak direkomendasikan).

### D-14 — Jurnal manual (DECIDED 2026-11-04)

Akuntan umumnya membutuhkan jurnal manual untuk penyesuaian dan koreksi pasca-reversal. Dokumen sumber tidak memuatnya, dan saat ini tidak ada fitur sejenis di ERP. **Keputusan pemilik produk (2026-11-04): disetujui sebagai tugas opsional Fase 1** (form Journal Voucher sederhana, wajib seimbang, memakai `JournalService`). Alasan (usulan PRD/implementer; tidak dinyatakan pemilik produk): tanpa itu koreksi pasca-reversal harus lewat dokumen bisnis. Requirement 12 spec Fase 1 menjadi requirement opsional (bukan lagi menunggu konfirmasi) dan Task 11 bertanda `- [ ]*`; cakupannya tetap dikonfirmasi sebelum dikerjakan.

### D-3 — Tipe kolom uang tabel jurnal (DECIDED 2026-11-04)

`decimal(20,4)` untuk tabel jurnal baru (`journals.total_*`, kolom `foreign_*`) dan, lewat Task 8 Fase 1 yang dikunci pra-pemeriksaan presisi, `general_ledgers.debit`/`credit`; pembulatan **HALF_UP** ke minor unit mata uang dasar di batas posting (`JournalService`). Kolom uang dokumen operasional tetap `double` (Risiko R-5). **Keputusan pemilik produk (2026-11-04): disetujui.** Alasan (usulan PRD/implementer; tidak dinyatakan pemilik produk): menghilangkan galat floating point di ledger sebelum laporan Fase 5 dibangun di atasnya. Dampak: Fase 1 Requirement 2.5, 7, 13.

### D-8 — Granularitas pengelompokan backfill (DECIDED 2026-11-04; mengubah rumusan lama)

Backfill GL lama mengelompokkan per **dokumen sumber** (`referenceable_type` + `referenceable_id`); kelompok dipecah per **tanggal** (hari kalender) hanya bila dokumen punya posting di hari berbeda. **Keputusan pemilik produk (2026-11-04): disetujui.** Alasan: temuan N-3 (laporan audit Bagian 3.7) — `StockEntryService` dan `PostAssetDisposalGainLoss` memanggil `now()` per baris, sehingga pasangan baris satu dokumen dapat berbeda detik; pada rumusan lama (per `transaction_date` penuh) pasangan itu menjadi dua kelompok yang tampak tak seimbang. Rumusan lama (per `referenceable_type`, `referenceable_id`, `transaction_date`) tidak berlaku lagi. Detail yang juga disetujui pemilik produk 2026-11-04: `transaction_date` jurnal legacy = nilai terkecil di kelompok; dokumen yang posting-nya melintasi tengah malam terpecah per tanggal dan, bila tiap bagiannya tak seimbang, ditandai `legacy_unbalanced`. Basis "hari kalender" = hari dalam zona waktu perusahaan (`CoreSetting.timezone`, default `Asia/Jakarta`), **diputuskan pemilik produk 2026-11-04 (Q-P1-5; semula hari UTC sebagai detail desain implementer)**; alasan tidak dinyatakan, konsekuensi: pada dini hari WIB, bulan WIB mendahului bulan UTC, dan backfill mengonversi zona di PHP (`design.md` Fase 1). Aturan lain D-8 tidak berubah (kelompok tak seimbang ditandai, tidak dipaksa; backfill idempoten; angka lama tidak diubah). Detail: decision log D-8.

### D-21 — Tanggal pembukuan (DISETUJUI 4 Desember 2026)

**Konteks.** Posting invoice memakai `now()` saat approve sebagai `transaction_date` GL (F-19), bukan `date` pada dokumen. Faktur bertanggal 30 September yang disetujui 2 Oktober masuk periode Oktober di ledger, sementara pajak (versi aturan, Faktur Pajak) cenderung mengikuti tanggal dokumen. Penutupan periode (Fase 6) dan laporan per periode (Fase 5) baru bermakna bila kebijakan ini jelas.

**Opsi.** A: tetap tanggal approve (tanpa perubahan; tambahkan peringatan ketidaksesuaian pada checklist). B (umum pada praktik akuntansi): tanggal pembukuan = tanggal dokumen; dokumen bertanggal pada periode tertutup ditolak saat approve; data historis tidak dibukukan ulang. Fase 1–5 tidak menunggu keputusan ini; Fase 6 menyiapkan titik ekstensi `bookingDate()` dan menunda perubahan perilaku.

**Keputusan pemilik produk (4 Desember 2026): opsi B**, tanggal pembukuan = tanggal dokumen; periode tertutup menolak approve dokumen bertanggal di periode itu; data lama tidak dibukukan ulang. Alasan singkat: sejalan praktik akuntansi, dan pajak serta kurs invoice sudah memakai tanggal dokumen. Diterapkan pada Sales Invoice dan Purchase Invoice (termasuk retur) di Fase 6 putaran 1; jurnal pelepasan aset lewat invoice ikut tanggal dokumen (keputusan 6 Desember 2026), sedangkan titik posting lain (Delivery Note, Purchase Receipt, Stock Entry, depresiasi, scrap, penyesuaian aset) semula tetap tanggal approve sebagai tugas lanjutan (Task 11) menunggu akuntan. **Diperluas 12 Desember 2026 (pemilik produk, jawaban langsung "Kerjakan sekarang"):** penahanan itu dicabut karena produksi kosong (tidak ada data lama yang terdampak; data staging hanya uji coba) dan praktik umum ERP (Odoo, ERPNext, SAP) menjurnal pada tanggal dokumen dan menyusutkan pada tanggal jadwal; semua titik itu kini memakai tanggal dokumen (penyusutan: `schedule_date`), akuntan tetap meninjau di staging, dan jadwal penyusutan pada periode tertutup dikejar ke periode terbuka pertama (catch-up, SAP/Odoo). Risiko terbuka: jadwal terlambat di bulan soft close dikejar ke bulan berikutnya; stock ledger PR/SE tetap `now()`; `gl_posting_statuses` tanpa unique index (dua jalan manual paralel dapat menyusutkan dua kali). Hari kurs dan versi aturan pajak dibaca dari hari dokumen dalam zona waktu perusahaan (termasuk hari kurs Payment Entry dini hari 00.00 sampai 06.59 WIB, karena pemilih kurs dokumennya sama; draft invoice lama berjam dini hari tepat di tanggal mulai berlaku versi pajak dapat ditolak saat approve, jarang). Putaran perbaikan r2 (6 Desember 2026, pemilik produk menyetujui): approve Sales Invoice yang menjual aset ditolak bila aset punya penyusutan terposting bertanggal sesudah tanggal faktur (agar tidak ada saldo akumulasi tertinggal pada aset terjual); pengguna nonaktif diperlakukan sebagai tanpa pengguna pada job antrean; mengubah `finance_enforce_fiscal_period` memerlukan izin `close_period` seperti `close_sequential`. **Catatan rilis:** tombol "Tutup" kini soft close; System Manager otomatis memegang `post_in_soft_closed`; periode hasil migrasi yang dibuka kembali belum dapat di-hard-close sampai Task 4. Rincian: `.kiro/specs/finance-p6-closing-revaluation/task-1-findings.md`.

### D-4 — Satu perusahaan (DECIDED)

Diputuskan pemilik produk (2026-10-18): satu entitas hukum; cabang (`branches`) hanyalah dimensi, bukan perusahaan terpisah. Akibatnya, **Posting Profile, aturan akun, dan setting keuangan bersifat global** (tanpa varian per cabang). Cabang tetap menjadi dimensi pada jurnal (`journals.branch_id`) dan laporan. `AssetCategoryAccount` yang sudah per cabang tidak diubah. Pengecualian multi-company tetap di luar cakupan (Non-Tujuan 3.2).

### D-25 — Penyimpanan setting (DECIDED)

Tabel `preferences` (key/value JSON) tidak dipakai untuk setting baru karena tidak mendukung foreign key (akun, pajak, gudang) dan validasi bertipe. Setting keuangan dibaca lewat service setting Finances dari spec `module-settings-foundation`. Nama logis kunci (~~`finance_posting_mode.{type}`~~ [dihapus 22 November 2026, Q-P2-23, disetujui pemilik produk: mode posting dihapus, engine selalu aktif], `finance_enforce_fiscal_period`, `finance_tax_split_from.*`, `finance_discount_split_from.*`, dan seterusnya) pada spec fase dipertahankan; bentuk kolom/tabelnya ditetapkan spec fondasi. Spec tersebut harus tersedia sebelum Fase 1.

### D-26 — Akun hanya dari konfigurasi (DECIDED)

Pemilih akun pada form Sales Invoice, Purchase Invoice, Payment Entry, Stock Entry, Additional Cost, dan Asset Value Adjustment dihapus untuk semua jenis dokumen (semula setelah jenis itu berada pada mode `on`; mode dihapus 22 November 2026, Q-P2-23; update draft tidak wajib mempertahankan akun lama, Q-P2-24) (Fase 2 Requirement 13; **pengecualian:** Payment Entry `internal_transfer` memakai akun kas/bank asal dan tujuan pilihan pengguna, diputuskan 13 Desember 2026 oleh pemilik produk, lihat decision log). Akun dicatat engine pada kolom dokumen yang sudah ada dan pada kolom baru per baris item. Retur memakai varian aturan sendiri dengan fallback ke aturan normal. Kolom `accounts.is_contra` (non-standar; ERPNext tidak memilikinya) **dihapus** setelah pemakaiannya dibersihkan (Fase 2 Task 14.2). Penyajian akun bersaldo berlawanan (Retur/Potongan Penjualan) pada Fase 5 memakai saldo bertanda menurut `balance_type`, sehingga spec Fase 5 sudah disesuaikan.

### D-27 — Posting diskon (DECIDED 2026-11-21)

Diskon belum diposting ke GL (hanya dipakai sebagai pengurang basis pajak). Fase 2 Requirement 14 menambah jurnal terpisah (`discount`) di balik tanggal cutover per jenis dokumen sehingga dokumen lama tidak berubah. Pembulatan pajak tetap di Fase 3 (Requirement 8); selisih kurs terealisasi di Fase 4 dan revaluasi di Fase 6.

### D-11 — Standar akuntansi (DITUNDA 2026-11-03)

Dokumen sumber merujuk IAS/IFRS. Perusahaan di Indonesia umumnya mengikuti SAK/PSAK. Pilihan memengaruhi struktur laporan (Fase 5), kebijakan FX (Fase 4/6), dan penyajian pajak. Dibutuhkan masukan dari akuntan sebelum desain Fase 5 difinalkan.

**Keputusan pemilik produk (2026-11-03): ditunda.** Alasan: menunggu akuntan (Q2); paling lambat sebelum desain Fase 5 difinalkan (PRD); berdampak juga ke Fase 4/6.

**Keputusan pemilik produk (4 Desember 2026):** laporan Fase 5 dibuat versi dasar dengan susunan umum, disesuaikan nanti oleh akuntan. Alasan: pemilik produk bukan akuntan dan menyetujui rekomendasi; produksi belum punya data. Pilihan SAK/PSAK vs IFRS tetap menunggu akuntan (Q2).

## 8. Persyaratan Fungsional

ID bersifat ringkas; kriteria penerimaan terperinci ada di `requirements.md` tiap spec fase.

### 8.1 Ledger dan Jurnal (Fase 1)

- **FR-L1** Sistem menyimpan jurnal sebagai header + N baris; setiap jurnal terposting memenuhi Σdebit = Σkredit (pada mata uang dasar).
- **FR-L2** Jurnal dengan <2 baris, baris bernilai negatif, atau baris bernilai nol pada kedua sisi ditolak.
- **FR-L3** Jurnal terposting tidak dapat diubah atau dihapus (termasuk soft delete); upaya mengubah ditolak dan dicatat.
- **FR-L4** Koreksi dilakukan melalui `reverse()` yang menghasilkan jurnal pembalik tertaut dua arah.
- **FR-L5** Jurnal hanya dapat diposting pada periode fiskal berstatus terbuka.
- **FR-L6** Setiap jurnal tercatat `source` (dokumen sumber), `posted_by`, `posted_at`, `transaction_date`.
- **FR-L7** Data GL lama dimigrasikan menjadi jurnal tanpa mengubah total per akun; selisih dilaporkan.

### 8.2 Posting Engine (Fase 2)

- **FR-P1** Setiap jenis dokumen memiliki *posting rule* yang menghasilkan baris jurnal dari `PostingContext`.
- **FR-P2** Akun ditentukan oleh *account role* (mis. `receivable`, `revenue`, `tax_output`, `stock`) melalui rantai tetap: akun master (metode pembayaran, kategori aset) → aturan akun bersyarat (jenis dokumen × varian retur × tipe/kategori/status stok barang) → akun default profil global → *legacy fallback* selama transisi.
- **FR-P3** ~~Pembatalan/amend dokumen yang sudah diposting memicu reversal otomatis, menggantikan soft-delete GL di hook `Submitable`~~ (dikeluarkan: D-13 diputuskan 2026-11-21, pembatalan menghapus jurnal) dan menangani balapan cancel vs posting asinkron (F-16): job posting yang menemukan dokumen `canceled` tidak memposting.
- **FR-P4** Migrasi per jenis dokumen dilindungi feature flag dan *parity test* terhadap perilaku lama.
- **FR-P5** Dokumen transaksi tidak menerima input akun; kolom akun di DB dipertahankan dan diisi engine sebagai catatan audit (per baris untuk peran peka-barang). Pengecualian: baris Jurnal Manual.
- **FR-P6** Diskon penjualan/pembelian dapat diposting ke akun diskon tersendiri, aktif per jenis dokumen lewat tanggal cutover (Q-P2-5 diputuskan 2026-11-21; aktif lewat tanggal cutover).

### 8.3 Tax Engine (Fase 3)

- **FR-T1** Aturan pajak berversi: tarif, faktor DPP (mis. 11/12), arah (tambah/potong), akun GL, `effective_from/to`.
- **FR-T2** Perhitungan pajak menggunakan versi yang berlaku pada tanggal transaksi dan menyimpan snapshot versi pada dokumen/baris.
- **FR-T3** Jurnal memisahkan baris pajak (PPN Keluaran/Masukan, PPh) ke akun masing-masing.
- **FR-T4** Hasil perhitungan dapat dijelaskan (`TaxResult` dengan komponen, basis, tarif, pembulatan).
- **FR-T5** Tax Engine tidak mengetahui akun; ia mengembalikan komponen yang dipetakan Posting Engine.

### 8.4 AR/AP, Pembayaran, dan FX (Fase 4)

- **FR-A1** Saldo piutang/utang per pihak dan per dokumen dapat diturunkan dari journal lines.
- **FR-A2** Satu pembayaran dapat dialokasikan ke banyak invoice (dan sebaliknya), termasuk uang muka dan sisa tak teralokasi.
- **FR-A3** Credit/debit note (retur) dialokasikan terhadap invoice asal.
- **FR-A4** Master kurs menyimpan tipe kurs (`spot`, `transaction`, `closing`, `contract`, `historical`), tanggal, dan sumber.
- **FR-A5** Pelunasan mata uang asing mencatat realized FX gain/loss ke akun yang dikonfigurasi.
- **FR-A6** Dokumen dan jurnal menyimpan jumlah asing, kurs, jumlah dasar, serta tipe/tanggal/sumber kurs.

### 8.5 Pelaporan (Fase 5)

- **FR-R1** Trial Balance, GL detail, Laba Rugi, Neraca, Arus Kas, AR/AP Aging, dan rekap pajak dibangun dari journal lines.
- **FR-R2** `account_balances` adalah cache turunan yang dapat dibangun ulang dan direkonsiliasi; `accounts.balance_amount` dipensiunkan sebagai sumber.
- **FR-R3** Laporan menampilkan indikator *posting lag* jika terdapat posting `pending`/`failed` (selaras D-1).

### 8.6 Penutupan Periode dan Revaluasi (Fase 6)

- **FR-C1** Periode dapat di-*soft close* (hanya peran tertentu yang boleh memposting) dan *hard close* (tidak ada posting).
- **FR-C2** Penutupan tahun buku menghasilkan jurnal penutup ke laba ditahan.
- **FR-C3** Revaluasi unrealized FX menghasilkan jurnal yang otomatis dibalik di periode berikutnya.
- **FR-C4** Penutupan diblokir bila ada posting `pending`/`failed`, jurnal draft, atau checklist cut-off yang belum lengkap.
- **FR-C5** Pembukaan kembali periode memerlukan alasan, izin khusus, dan tercatat di audit.

## 9. Persyaratan Non-Fungsional

| ID | Persyaratan |
|---|---|
| NFR-1 Konsistensi | Pembuatan jurnal (header + semua baris + status posting) terjadi dalam **satu transaksi DB**; tidak pernah ada jurnal setengah jadi. |
| NFR-2 Konkurensi | Penomoran jurnal dan pembaruan saldo cache aman terhadap posting paralel (`lockForUpdate` / unique constraint); pola kunci akun mengikuti listener existing. |
| NFR-3 Audit | Setiap jurnal, reversal, perubahan periode, dan perubahan aturan pajak/profil tercatat (siapa, kapan, sebelum/sesudah) memakai mekanisme `Log`/`Changelog` yang ada. |
| NFR-4 Izin | Izin baru mengikuti sistem `permissions()` model yang ada (mis. `post`, `reverse`, `close_period`, `reopen_period`); halaman admin Finance di balik izin. |
| NFR-5 Kinerja | Posting satu dokumen ≤ 500 ms (p95) pada data uji; Trial Balance 1 tahun ≤ 3 detik pada ≥1 juta baris jurnal (target, divalidasi di Fase 5). |
| NFR-6 Kompatibilitas | Halaman dan API existing (`GeneralLedgerController`, `GlPostingStatusController`, laporan) tetap berfungsi selama transisi. |
| NFR-7 I18n | Setiap kunci terjemahan baru tersedia di `lang/id` dan `lang/en` (dijaga `LocaleKeysTest`). |
| NFR-8 Pengujian | PHPUnit (bukan Pest); setiap fase memiliki test invarian akuntansi. Frontend: Vitest, `.rtl.test.jsx` untuk komponen. |
| NFR-9 Observabilitas | Kegagalan posting terlihat di halaman `GlPostingStatuses`; ada perintah rekonsiliasi terjadwal yang melaporkan ketidaksesuaian. |
| NFR-10 Pemulihan | Setiap fase memiliki rencana rollback (feature flag off, migrasi reversible, atau backfill idempoten). |

## 10. Roadmap Fase

Estimasi dalam minggu-orang untuk **satu developer senior** yang paham codebase; ketidakpastian ±40%. Percepatan dari bantuan AI hanya berlaku pada penulisan kode/test, bukan pada keputusan akuntansi, migrasi data, dan UAT.

| Fase | Spec | Tujuan | Bergantung pada | Estimasi |
|---|---|---|---|---|
| S | `module-settings-foundation` | Tabel setting modul bertipe (menggantikan `preferences`), halaman setting bertab, menu item multi-desk; menampung setting keuangan fase 1–6 (D-25) | — (paralel dengan Fase 0) | belum diestimasi (spec ditulis terpisah) |
| 0 | `finance-p0-foundation-audit` | Audit, characterization test, decision log, baseline data | — | 2–3 |
| 1 | `finance-p1-journal-core` | Journal header+lines, immutability, reversal, fiscal period dasar, backfill | 0, S | 6–10 |
| 2 | `finance-p2-posting-engine` | Posting profile global, aturan akun bersyarat + varian retur, resolver akun, akun tanpa input pengguna, refactor listener bertahap, reversal saat cancel, posting diskon (Q-P2-5 diputuskan 2026-11-21; aktif lewat tanggal cutover) | 1, D-1 | 5–8 |
| 3 | `finance-p3-tax-engine` | Aturan pajak berversi, baris pajak di jurnal, TaxResult. **Bagian A** (aman, tanpa mengubah angka dokumen) dan **Bagian B** (konversi kolom hitung, GATED D-15) | 2; menyerap Requirement 4 spec `dpp-discount-and-tax-compliance` (belum diimplementasi) | 4–6 (A) + 2–3 (B) |
| 4 | `finance-p4-ar-ap-fx` | Sub-ledger, alokasi pembayaran, master kurs, realized FX | 2 (3 untuk pajak pada alokasi) | 6–9 |
| 5 | `finance-p5-reporting` | Laporan keuangan dari ledger, `account_balances` | 1–4 | 4–6 |
| 6 | `finance-p6-closing-revaluation` | Penutupan periode, jurnal penutup, revaluasi FX | 1, 4, 5 | 3–5 |

Total: **MVP (Fase 0–5) 27–42 minggu-orang**; dengan Fase 6 **30–47**. Fase 3 dan 4 dapat dikerjakan paralel setelah Fase 2 bila ada dua developer (±4–6 bulan kalender).

### Indeks spec

Setiap spec berisi `requirements.md`, `design.md`, `tasks.md`, dan `.config.kiro` di `.kiro/specs/<nama>/`. Pertanyaan terbuka per fase tercantum di bagian akhir `requirements.md` masing-masing dan dirangkum pada decision log Fase 0.

| Fase | Folder spec | Status dokumen |
|---|---|---|
| S | [`module-settings-foundation`](../../.kiro/specs/module-settings-foundation/requirements.md) | Draft lengkap; spec lintas modul, prasyarat Fase 1. Program induknya: [`module-settings-prd.md`](module-settings-prd.md) |
| 0 | [`finance-p0-foundation-audit`](../../.kiro/specs/finance-p0-foundation-audit/requirements.md) | **Selesai 2026-11-04** — Task 1–6.4 (PR #271); 6.5 (pemilik produk, staging, 2026-11-03); draft Task 7 (PR #272); laporan audit dan decision log disetujui 2026-11-03 (PR #273/#274); Task 2.6 selesai 2026-11-04 (PR #275); skema staging Req 6.2 dan `APP_ENV` diterima 2026-11-04 (Task 7.1); checkpoint akhir Task 8 lulus 2026-11-04 |
| H | [`finance-payment-entry-hotfix`](../../.kiro/specs/finance-payment-entry-hotfix/requirements.md) | Requirements, design, dan tasks selesai; implementasi selesai (Task 1–10, 2026-11-04); PR ke `feat/finance-engine` menyusul. Mencakup N-4, F-10, bagian `paid_amount` F-04, N-10, N-11, Q2, Q9b, dan N-12 (Q12); dikerjakan sebelum Fase 1; tidak mengoreksi data GL staging secara otomatis |
| 1 | [`finance-p1-journal-core`](../../.kiro/specs/finance-p1-journal-core/requirements.md) | Draft lengkap; Fase 0 selesai 2026-11-04 sehingga siap dieksekusi. Keputusan 2026-11-04 sudah diterapkan ke spec: D-3, D-8 (per dokumen), D-14 (task opsional), Q-P1-1 (tanpa jendela pemeliharaan), Q-P1-2 (penegakan periode nonaktif dulu), Q-P1-3 s.d. Q-P1-6 (`against_account_id` nullable di migration Fase 1; `minor_unit` ISO 4217 lengkap; zona waktu hari/periode = `CoreSetting.timezone`; `posting_key` Asset: scrap `Asset:{id}:write_off`, disposal per baris invoice `Asset:{id}:disposal:{sales_invoice_item_id}`; semuanya disetujui pemilik produk 2026-11-04), BR-7 (dua rilis: Rilis 1 tabel jurnal + `journal_id` nullable + backfill; Rilis 2 migration NOT NULL di PR/tahapan terpisah). **Status 7 Desember 2026:** seluruh task kode selesai, termasuk Task 9 (Rilis 2) dan Task 11 opsional; backfill staging dan `finance:reconcile-ledger` hijau 2026-11-21; Task 12 (checkpoint akhir) belum dicentang |
| 2 | [`finance-p2-posting-engine`](../../.kiro/specs/finance-p2-posting-engine/requirements.md) | **Status 7 Desember 2026: selesai di kode** (semua task dicentang kecuali Task 1.3, menunggu COA produksi). Riwayat: Sprint A–D selesai (peta rule `[TODO]` sudah dilengkapi, Task 1.1); semua 10 jenis dokumen dinyalakan ke `on` di staging 2026-11-21 dan Task 7.4/8.5 dinyatakan selesai oleh pemilik produk (Q-P2-1); D-13 diputuskan 2026-11-21 (opsi A, Task 11 dikeluarkan). Task 1.3 tidak berlaku sekarang (2026-12-02, pemilik produk: produksi belum punya data; dijalankan saat COA produksi dibuat, sebelum Posting Profile produksi diaktifkan) |
| 3 | [`finance-p3-tax-engine`](../../.kiro/specs/finance-p3-tax-engine/requirements.md) | **Status 7 Desember 2026: selesai di kode** (Bagian A dan Bagian B; checkpoint Task 10 dicentang 2026-11-28, PR #334); Task 6.6 dicentang lewat simulasi SQLite (keputusan pemilik produk 2026-11-28); tersisa verifikasi di staging nyata, tinjauan akuntan, dan uji migrasi pada data nyata di staging. D-12 disetujui 22 November 2026, D-15 disetujui 2026-11-15 |
| 4 | [`finance-p4-ar-ap-fx`](../../.kiro/specs/finance-p4-ar-ap-fx/requirements.md) | **Status 12 Desember 2026: kode Task 1–10 ada; checkpoint Task 11 DITUTUP DENGAN CATATAN (pemilik produk, produksi kosong); Task 9.4 tetap terbuka sebagai daftar periksa pascadeploy (18.6).** Riwayat 8 Desember 2026: Task 11 (checkpoint) dikerjakan sebatas dokumen dan pemeriksaan per berkas (`tasks.md` Task 11.1 sampai 11.3): properti P-1 sampai P-9 dipetakan ke tes dan hijau per berkas di SQLite; Task 11 kemudian dicentang 12 Desember 2026 dengan catatan. Belum terpenuhi: rekonsiliasi sub-ledger hijau di staging (Task 9.4, manual), tinjauan akuntan atas golden G1 sampai G6, verifikasi browser dan MySQL untuk antarmuka dan migration (Task 10.1 dan 10.2 tetap bertanda berjalan), serta suite penuh pada CI untuk PR checkpoint. Sakelar `finance_payment_allocation_enabled` tetap `false`. Rincian tugas lanjutan yang selesai dan yang tertunda ada di 18.1 dan 18.3 butir 19. D-16, D-17, D-18 disetujui 28 November 2026 |
| 5 | [`finance-p5-reporting`](../../.kiro/specs/finance-p5-reporting/requirements.md) | **Status 12 Desember 2026: laporan dan proyeksi saldo selesai di kode; checkpoint Task 12 ditutup dengan catatan (18.6).** Riwayat 7 Desember 2026: Task 1.4 ditutup dan Task 10.3 selesai 12 Desember 2026 atas keputusan pemilik produk (produksi kosong; syarat dua siklus tutup bulan hijau dicabut). **Diperbarui 14 Desember 2026:** Task 5.4, 6.3, 6.4 selesai (PR 413; Arus Kas: hasil pelepasan aset di investasi, pengaruh kurs terhadap kas), Task 4.5 tidak berlaku sekarang (produksi kosong). Terbuka: Task 9.1, 9.2 (ukur dan optimasi kinerja di MySQL); peninjauan akuntan disarankan; checkpoint Task 12 ditutup dengan catatan 12 Desember 2026 dan tugas lanjutan 13 sampai 16 sudah selesai. D-11 (versi dasar), D-19, D-20 disetujui 4 Desember 2026. **Diperbarui 12 Desember 2026:** U-5-57 (Task 15, sisi pembelian, butir (a) sampai (e)) disetujui pemilik produk dan final; Task 15 dan 16 selesai (PR 391 dan 390) |
| 6 | [`finance-p6-closing-revaluation`](../../.kiro/specs/finance-p6-closing-revaluation/requirements.md) | **Status 7 Desember 2026: Task 1–6, 8, dan 9 selesai di kode** (**diperbarui 17 Desember 2026:** Task 12 kunci masa pajak PPN terpisah dan Task 13 pemeriksaan akun penampung saat tutup bulan selesai, PR 416, disetujui pemilik produk 14 Desember 2026 merujuk praktik Odoo/ERPNext; PR 415 menambah tes otomatis siklus tutup bulan dan memperbaiki urutan Task 7.1; rekonsiliasi bank belum ada modulnya, ide lanjutan); Task 10 (checkpoint) ditutup dengan catatan 12 Desember 2026 (suite penuh dijalankan CI; bukti staging dialihkan ke 18.6); Task 7 (satu siklus tutup bulan di staging bersama akuntan) belum dilakukan; Task 11 (tanggal pembukuan titik posting lain) dikerjakan 12 Desember 2026. D-21…D-24 disetujui 4 Desember 2026. **12 Desember 2026:** usulan U-6-x diputuskan (U-6-28 diubah: kurs `closing` revaluasi = kurs terbaru pada atau sebelum akhir periode dalam batas umur kurs); hanya U-6-17 ditunda |

> Spec fase yang lebih jauh ditulis berdasarkan keadaan kode hari ini dan akan **divalidasi ulang** (Task 1 setiap spec) setelah fase sebelumnya selesai; temuan baru dapat mengubah desain. Jangan memperlakukan `design.md` Fase 3–6 sebagai final.

### Kriteria keluar (exit criteria) per fase

| Fase | Selesai bila |
|---|---|
| 0 | Laporan audit disetujui; test pengunci perilaku lulus; D-1, D-4, D-11 terjawab atau ditunda dengan alasan tertulis. _**Terpenuhi, Fase 0 selesai 2026-11-04:** laporan audit dan decision log disetujui (2026-11-03); D-4 sudah diputuskan; D-1 dan D-11 ditunda dengan alasan tertulis; F-04, F-10, F-11 terkonfirmasi; keputusan penanganan per bug disetujui; Task 2.6 (DV-D) selesai (PR #275); skema staging Req 6.2 dan `APP_ENV` diterima 2026-11-04; test pengunci diverifikasi ulang pada tahap penutupan: `tests/Feature/Finances` 270 test, 1096 assertion, OK (2026-11-04, branch `docs/finance-p0-closure`); Pint `--dirty` lulus tanpa perubahan._ |
| 1 | Tidak ada jalur menulis jurnal tak seimbang; backfill selesai dengan laporan selisih nol atau terdokumentasi; reversal berfungsi; test invarian lulus |
| 2 | Semua jenis dokumen yang ada diposting lewat `PostingService` dengan parity terbukti; cancel membalik jurnal; query `latest()->first()` untuk akun hilang |
| 3 | PPN/PPh terpisah di jurnal; perubahan tarif cukup dengan menambah versi aturan; golden test tarif lama/baru lulus |
| 4 | Saldo AR/AP per pihak cocok dengan ledger; alokasi N:M berfungsi; realized FX tercatat. _**Status 8 Desember 2026 (Task 11):** bagian "alokasi N:M berfungsi" dan "realized FX tercatat" terpenuhi di tes (properti P-1 sampai P-9 dipetakan ke tes di `tasks.md` Task 11.1; golden G1 sampai G6 hijau per berkas); "saldo per pihak cocok dengan ledger" terbukti di tes P-5 pada SQLite. **Diubah 12 Desember 2026 (pemilik produk, produksi kosong):** rekonsiliasi sub-ledger hijau di staging (Task 9.4, manual) dan tinjauan akuntan atas golden G1 sampai G6 tidak lagi menahan checkpoint; keduanya menjadi daftar periksa pascadeploy (18.6) yang wajib selesai sebelum penegakan periode dihidupkan di produksi; suite penuh sudah dijalankan CI. Sakelar `finance_payment_allocation_enabled` tetap `false`._ |
| 5 | Neraca seimbang dan cocok dengan Trial Balance; rekonsiliasi `account_balances` nol selisih. _**Diubah 12 Desember 2026 (pemilik produk, produksi kosong):** bagian "nol selisih", perbandingan TB dengan baseline, dan peninjauan akuntan atas laporan terbukti di tes SQLite dan CI, belum di staging; pembuktian staging dialihkan ke daftar periksa pascadeploy 18.6 butir 6 dan tidak lagi menahan checkpoint._ |
| 6 | Periode dapat ditutup/dibuka dengan audit; jurnal penutup & revaluasi benar pada skenario uji. _**Status 7 Desember 2026 (Task 10):** bagian "skenario uji" terpenuhi di tes (properti P-1 sampai P-10 dipetakan ke tes di `tasks.md` Task 10.1, golden G1 sampai G5 hijau per berkas). **Diubah 12 Desember 2026 (pemilik produk, produksi kosong):** satu siklus tutup bulan penuh di staging bersama akuntan (Task 7, manual) tidak lagi menahan checkpoint; menjadi syarat pascadeploy 18.6 butir 7 sebelum penegakan periode dihidupkan di produksi; suite penuh sudah dijalankan CI._ |

### Aturan branch per tahapan

Sumber keputusan proses (BR-1 s.d. BR-7) dan pertanyaan terkait: [`finance-decision-log.md`](finance-decision-log.md).

**Diputuskan pemilik produk (2026-11-03):** setiap tahapan dikerjakan di branch baru yang dibuat dari `origin/dev-1` terbaru, bukan melanjutkan branch tahapan sebelumnya (termasuk yang sudah di-merge). **Diubah 2026-11-04 (BR-6):** dari `origin/feat/finance-engine` terbaru; basis tahapan dan base PR adalah `feat/finance-engine`, bukan `dev-1`, agar `dev-1` tidak terganggu. `feat/finance-engine` dibuat dari `origin/dev-1` pada 2026-11-04; CI tetap berjalan untuk PR ke branch ini dan merge ke sana tidak memicu deploy staging. Kapan `feat/finance-engine` digabung ke `dev-1` belum diputuskan.

**Alasan.** Branch tahapan yang lama tertinggal dari `dev-1` setelah PR-nya di-merge. Contoh nyata: setelah PR #271 di-merge, branch `feat/finance-p0-foundation-audit` tertinggal 3 commit dari `dev-1` (perbaikan template cetak PR #270 beserta merge #270 dan #271). Tahapan berikutnya yang berangkat dari basis basi memicu konflik atau push yang ditolak.

**Konvensi turunan (diputuskan pemilik produk, 2026-11-03).** Butir di bawah ini diturunkan dari keputusan di atas dan disahkan pada tanggal yang sama dengan alasan yang sama:

1. Cara membuat branch (diubah 2026-11-04, BR-6; semula `origin/dev-1`): `git fetch origin`, pastikan working tree bersih, lalu `git switch --no-track -c <branch> origin/feat/finance-engine`.
2. Pola nama `<tipe>/finance-p<N>-<nama>` dengan `<tipe>` = `feat`, `docs`, atau `fix` sesuai isi tahapan (mis. `docs/finance-p0-audit-report` untuk sisa Fase 0).
3. PR ber-base `feat/finance-engine` (diubah 2026-11-04, BR-6; semula `dev-1`); bila `feat/finance-engine` bergerak, gabungkan `origin/feat/finance-engine` ke branch sebelum PR dibuka atau diperbarui.
4. Definisi satu tahapan: satu fase, atau satu bagian fase yang dikirim sebagai PR tersendiri (mis. sisa Fase 0 setelah PR #271).

**Urutan rilis Fase 1 (BR-7, diputuskan pemilik produk 2026-11-04).** Dua rilis terpisah: **Rilis 1** = tabel jurnal, `journal_id` nullable, dan perintah backfill (backfill dijalankan di staging dan produksi); **Rilis 2** = migration NOT NULL, di PR/tahapan terpisah yang digabung ke `feat/finance-engine` dan kemudian ke `dev-1` hanya setelah backfill dijalankan dan diverifikasi di staging dan produksi. Alasan: skrip deploy memakai `set -e` dan `migrate --force` sebelum release diaktifkan, sehingga migration NOT NULL yang mendahului backfill menggagalkan deploy. Rilis 1 dan Rilis 2 adalah dua penggabungan berbeda ke `dev-1` (Q-BR-1). Merge PR ke `dev-1` memicu deploy staging; deploy produksi: tag `v*` mendeploy produksi, sedangkan `workflow_dispatch` punya input `environment` (staging atau produksi, default produksi; `deploy-cpanel.yml:15-28`) dan dapat dijalankan dari ref mana pun, sehingga urutan BR-7 juga berlaku untuk deploy manual (`deploy-cpanel.yml`), bukan oleh `dev-1`.

## 11. Strategi Migrasi dan Cutover

**Pola strangler, per jenis dokumen.**

1. Fase 1 menambahkan struktur baru **tanpa** mengubah perilaku listener: listener existing memanggil `JournalService` (adapter) sehingga setiap pasangan debit/kredit lama menjadi jurnal 2-baris yang valid.
2. Fase 2 memindahkan satu jenis dokumen sekali waktu ke `PostingService` di balik *feature flag* (setting Finances/config). Urutan yang disarankan, dari risiko terendah: Asset (depresiasi, scrap, penyesuaian) → Payment → Purchase Receipt → Delivery Note → Sales Invoice → Purchase Invoice → Stock Entry.
3. Untuk tiap jenis dokumen: jalankan mode *shadow* (hitung jurnal engine, bandingkan dengan jurnal lama, jangan tulis), lalu *cutover* ketika parity 100% pada seluruh fixture dan sampel data staging. (Riwayat: seluruh jenis sudah dinyalakan 2026-11-21 dan jalur lama dihapus di Task 14.1; mode `off/shadow/on` dihapus 22 November 2026 oleh keputusan pemilik produk, Q-P2-23, sehingga engine selalu aktif.)
4. Struktur lama (`accounts.balance_amount` sebagai sumber, pencarian akun hardcode) dipensiunkan hanya setelah Fase 5 membuktikan rekonsiliasi.

**Backfill GL lama (D-8, diubah 2026-11-04).** Kelompokkan baris `general_ledgers` per dokumen sumber (`referenceable_type`, `referenceable_id`) menjadi satu `journal`; kelompok dipecah per **tanggal** (hari kalender) hanya bila dokumen punya posting di hari berbeda, sehingga pasangan baris yang hanya berbeda detik (N-3) tetap satu jurnal. Kelompok seimbang → `posted`. Kelompok tak seimbang → `legacy_unbalanced = true` dan masuk laporan rekonsiliasi; **tidak** dikoreksi otomatis. Backfill idempoten, dapat dijalankan ulang, dan tidak mengubah `debit`/`credit` lama.

**Q1 (dijawab 2026-11-03).** Belum ada data sama sekali (GL produksi kosong); backfill di produksi karenanya tidak diperlukan saat ini, sehingga beban backfill produksi per 2026-11-03 nol (GL produksi kosong). Estimasi di laporan audit Bagian 4 berlaku untuk staging sebagai uji coba migrasi.

**Rollback.** Migrasi bersifat aditif (kolom/tabel baru, `nullable`); feature flag per jenis dokumen dapat dimatikan untuk kembali ke jalur lama; backfill dapat dihapus ulang karena hanya mengisi `journal_id`.

## 12. Strategi Pengujian

| Lapisan | Isi |
|---|---|
| Characterization (Fase 0) | Test yang mengunci perilaku posting saat ini per jenis dokumen sebelum refactor — termasuk kasus yang dicurigai salah (F-10), ditandai agar perbedaan disengaja |
| Invarian akuntansi | Σdebit = Σkredit; jurnal terposting tak dapat diubah; reversal bersih (net 0); periode tertutup menolak posting |
| Golden scenarios | Skenario input → jurnal & pajak & FX yang diharapkan (tarif lama vs baru, partial payment, retur, mata uang asing) |
| Parity | Output engine baru = output listener lama untuk fixture yang sama |
| Rekonsiliasi | Perintah terjadwal membandingkan Σ journal lines per akun vs `account_balances` vs laporan; selisih → peringatan |
| Frontend | Vitest + RTL untuk halaman Journal, Fiscal Period, Posting Profile, Tax Rule, Allocation, Closing |

Catatan lingkungan: test suite memakai SQLite `:memory:` sedangkan dev DB MySQL dan beberapa kolom dokumen adalah *stored generated column*; migrasi yang bergantung pada fitur khusus MySQL harus diberi pengaman atau diuji terpisah.

## 13. Risiko dan Mitigasi

| ID | Risiko | Dampak | Mitigasi |
|---|---|---|---|
| R-1 | Backfill GL lama menemukan banyak kelompok tak seimbang | Laporan awal tidak cocok; untuk produksi saat ini tidak berlaku, karena GL produksi belum berisi data nyata (Q1 dijawab 2026-11-03) | Audit Fase 0 mengukur ukuran masalah lebih dulu; flag `legacy_unbalanced`; tidak memaksa koreksi |
| R-2 | Kesalahan kebijakan pajak (DPP Nilai Lain, PPN 12%) | Kewajiban pajak salah | Aturan berversi; golden test; validasi akuntan; ikuti spec DPP yang berjalan |
| R-3 | Dua pola posting hidup bersamaan saat transisi | Duplikasi/ketidakcocokan | Feature flag per dokumen; mode shadow; satu jalur aktif per jenis dokumen (riwayat; sejak 22 November 2026 jalur lama dihapus dan hanya engine yang aktif, Q-P2-23) |
| R-4 | Tidak ada akuntan sebagai pengambil keputusan | Kebijakan ditebak | Jadikan prasyarat Fase 0; D-11 butuh persetujuan akuntan. D-12 disetujui pemilik produk 22 November 2026 sebagai usulan PRD (implementasi di Fase 3); risiko ini tetap terbuka karena kebijakan belum divalidasi akuntan |
| R-5 | Konversi `double`→`decimal` di puluhan tabel operasional | Regresi luas | Terapkan `decimal` hanya di tabel jurnal; pembulatan di batas posting; konversi tabel operasional program terpisah |
| R-6 | Requirement 4 spec `dpp-discount-and-tax-compliance` (kolom klasifikasi di `taxes`) **belum diimplementasi** (Task 11 opsional dan dilewati), dan perhitungan pajak invoice terkunci pada kolom generated berfaktor 11/12 (F-17) | Konflik skema/ruang lingkup ganda; tarif efektif data lama tidak jelas | Fase 3 menyerap Requirement 4 (D-15); dibagi Bagian A (aman) dan Bagian B (gated); audit semantik `rate` data produksi (Q-P3-1) |
| R-7 | Scope creep (IFRS 15/16, multi-company, multi-negara) | Jadwal molor | Non-tujuan Bagian 3.2; perubahan scope masuk spec lebih dulu |
| R-8 | Posting asinkron membuat GL tertinggal | Laporan/penutupan tidak akurat | D-1 opsi B: blokir closing, indikator lag |
| R-9 | Checkpoint akhir Fase 4, 5, dan 6 ditutup dengan catatan tanpa bukti staging (keputusan pemilik produk 12 Desember 2026, produksi kosong) | Bug yang hanya tampak di MySQL, pada data nyata, atau pada peninjauan akuntan baru ketahuan setelah produksi berisi | Penegakan periode dan sakelar alokasi tetap `false` di produksi sampai daftar periksa pascadeploy 18.6 selesai dan dicatat; staging di-deploy dengan semua perbaikan lebih dulu; bukti yang belum ada tidak dinyatakan terpenuhi di dokumen mana pun |

## 14. Estimasi Biaya dan Sumber Daya

- **Tenaga developer:** angka minggu-orang pada Bagian 10. Biaya = minggu-orang × biaya penuh per minggu tim Anda. Tidak ada kebutuhan infrastruktur baru yang wajib (queue, DB, dan stack existing cukup); pertumbuhan tabel jurnal perlu dipantau.
- **Akuntan/konsultan:** wajib, paruh waktu 3–6 bulan, terutama Fase 0, 3, dan 5 (kebijakan posting, pajak, struktur laporan).
- **QA/UAT dengan data nyata:** ±15–20% dari total waktu; rekonsiliasi saldo lama vs baru memakan waktu manusia.
- **Bantuan AI:** mempercepat ±30–40% pada penulisan kode/test; tidak mengurangi waktu keputusan, migrasi, dan UAT.

## 15. Metrik Keberhasilan

- 100% jurnal terposting seimbang (invarian dipantau terjadwal).
- 0 jalur penulisan GL di luar `JournalService` (dicek dengan test arsitektur/grep CI).
- Selisih rekonsiliasi Σ journal lines vs `account_balances` = 0.
- Waktu menambah tarif pajak baru: ≤ 1 jam, tanpa perubahan kode.
- Waktu tutup buku bulanan menurun secara terukur setelah Fase 6.
- 0 posting `failed` yang tidak terselesaikan lebih dari 1 hari kerja.

_Status pengukuran per 7 Desember 2026: lihat Bagian 18.2. Yang belum bisa dibuktikan dari repo ditulis "belum diukur"._

## 16. Pertanyaan Terbuka

| # | Pertanyaan | Dibutuhkan sebelum |
|---|---|---|
| Q1 | Apakah GL sudah berisi data **produksi** nyata (hanya staging yang terlihat)? Ini menentukan beban backfill dan kehati-hatian migrasi. **Status: Dijawab 2026-11-03** oleh pemilik produk: belum ada data sama sekali (GL produksi kosong). Konsekuensi: beban backfill produksi per 2026-11-03 nol (GL produksi kosong). | Fase 1 |
| Q2 | Siapa penanggung jawab akuntansi yang menyetujui kebijakan (D-11, D-12)? (D-12 disetujui pemilik produk 22 November 2026 sebagai usulan PRD, implementasi di Fase 3; D-11 tetap menunggu) | Fase 0 |
| Q3 | Berapa developer yang tersedia, dan apakah ada tenggat bisnis (mis. audit/pajak tertentu)? | Fase 0 |
| Q4 | ~~Apakah multi-company direncanakan dalam 12 bulan (D-4)?~~ Dijawab 2026-10-18: satu perusahaan | — |
| Q5 | D-1: opsi A, B, atau C? | Fase 2 |
| Q6 | Format laporan resmi yang dibutuhkan (SAK/PSAK, format e-Faktur/SPT)? | Fase 5 |
| Q7 | ~~Apakah ada laporan keuangan eksternal yang saat ini dibuat manual di luar ERP dan harus direplikasi?~~ Dijawab pemilik produk 4 Desember 2026: tidak meniru laporan eksternal | Fase 5 |
| Q-BR-1 | Kapan `feat/finance-engine` digabung ke `dev-1`? **Dijawab pemilik produk 2026-11-07: hingga semua tahapan Finance Engine selesai.** Konsekuensi untuk urutan dua rilis BR-7 dicatat sebagai Q-BR-2 (lihat decision log) | Dijawab |
| Q-BR-2 | Akibat Q-BR-1 terhadap BR-7: bagaimana backfill dan verifikasinya di staging dan produksi dipenuhi bila merge ke `dev-1` baru setelah semua fase selesai. **Dijawab pemilik produk 2026-11-07: opsi (c)**, yaitu backfill dan verifikasi per fase lewat `workflow_dispatch` dari `feat/finance-engine`, dan Rilis 2 (NOT NULL) dikeluarkan dari penggabungan akhir ke `dev-1` serta dikirim terpisah setelah backfill produksi terverifikasi | Dijawab |

## 17. Glosarium

- **Journal / Jurnal:** satu kesatuan pencatatan akuntansi seimbang yang terdiri dari ≥2 baris.
- **Journal Line:** satu baris debit atau kredit pada satu akun; di codebase diwakili `GeneralLedger`.
- **Posting:** menjadikan jurnal permanen di ledger (tidak dapat diubah).
- **Reversal:** jurnal pembalik yang membatalkan efek jurnal sebelumnya.
- **Account Role:** peran logis akun (mis. `receivable`) yang di-resolve menjadi akun nyata oleh Posting Engine.
- **Effective dating:** aturan berlaku pada rentang tanggal tertentu.
- **Realized / Unrealized FX:** selisih kurs yang sudah terjadi saat pelunasan / yang diakui saat revaluasi akhir periode.
- **DPP (Dasar Pengenaan Pajak):** basis perhitungan PPN; **DPP Nilai Lain** = 11/12 × harga jual untuk skema tertentu.
- **Strangler:** pola migrasi menggantikan sistem lama bagian demi bagian.
- **Parity test:** test yang membuktikan output sistem baru identik dengan sistem lama.

## 18. Penutupan Program (status 7 Desember 2026)

Bagian ini menutup dokumen dengan status yang jujur, berdasarkan isi repo pada branch `feat/finance-p6-checkpoint` (7 Desember 2026). **"Selesai di kode"** berarti tugas kode dan tesnya ada dan hijau di SQLite/CI. **"Belum"** berarti masih butuh staging, akuntan, pemilik produk, atau pengukuran. **Program belum dinyatakan selesai penuh:** satu siklus tutup bulan di staging bersama akuntan (Fase 6 Task 7), suite penuh pada CI untuk PR checkpoint, dan checkpoint akhir Fase 1 masih terbuka (checkpoint akhir Fase 4, 5, dan 6 ditutup dengan catatan pada 12 Desember 2026, lihat 18.6). Dokumen ini tidak menambah keputusan baru; keputusan ada di [`finance-decision-log.md`](finance-decision-log.md) dan spec tiap fase. **Pembaruan 8 Desember 2026 (checkpoint Fase 4, branch `feat/finance-p4-checkpoint`):** baris Fase 4 di 18.1, butir 12 dan 19 di 18.3, langkah deploy khusus Fase 4 di 18.4.1, dan butir 6 di 18.5 diperbarui; bagian lain tidak diubah. **Pembaruan 10 Desember 2026:** PR #377 sudah merged dan branch checkpoint memuatnya; tulisan "terbuka" untuk PR itu diganti "merged" di 18.1, butir 19, dan langkah deploy 18.4.1 (migration `2026_12_08_100002` ditambahkan). **Pembaruan 10 Desember 2026 (G1b, branch `feat/finance-g1b-reports`, Task 8.1 spek `finance-g1b-journal-branch`):** baris G1b ditambahkan di 18.1, butir 4 di 18.3 diperbarui, dan langkah deploy khusus G1b ditambahkan sebagai 18.4.2 (urutan Requirement 10.1, termasuk catatan efek visibilitas Requirement 8.2); bagian lain tidak diubah. **Pembaruan 12 Desember 2026 (checkpoint akhir Fase 4, 5, dan 6 ditutup dengan catatan, branch `chore/finance-close-checkpoints`):** keputusan pemilik produk (produksi kosong, tidak ada data nyata untuk direkonsiliasi); baris Fase 4, 5, dan 6 di 18.1, kriteria keluar dan indeks spec di Bagian 10, butir 12 di 18.3, langkah 12 di 18.4, butir 3 dan 6 di 18.5, risiko R-9 di Bagian 13, dan bagian baru 18.6 (daftar periksa pascadeploy gabungan) diperbarui atau ditambahkan; bagian lain tidak diubah. Bukti staging dan tinjauan akuntan tidak dianggap terpenuhi, hanya dialihkan.

### 18.1 Status per fase

| Fase | Selesai di kode | Tertunda dan alasannya |
|---|---|---|
| 0 | Selesai 2026-11-04 (audit, characterization test, decision log, baseline) | Tidak ada; query SQL tambahan paparan bersifat opsional |
| H (hotfix Payment Entry) | Task 1–10 selesai 2026-11-04 (PR #277) | Tidak ada |
| 1 | Journal header + baris, `JournalService`, immutability, reversal, periode fiskal dasar, backfill, `journal_id` NOT NULL (Rilis 2), Journal Voucher opsional | Task 12 (checkpoint akhir) belum dicentang; backfill dan `finance:reconcile-ledger` hijau di staging 2026-11-21; GL produksi masih kosong (Q1) |
| 2 | Posting Profile global, aturan akun bersyarat, semua jenis dokumen lewat engine (mode dihapus 22 November 2026), posting diskon, pembersihan jalur legacy | Task 1.3 (audit COA produksi) menunggu COA produksi dibuat |
| 3 | Aturan pajak berversi, pemisahan baris pajak di jurnal, Faktur Pajak, konversi kolom hitung (Bagian B); checkpoint Task 10 dicentang 2026-11-28 | Task 6.6 dicentang lewat simulasi SQLite (keputusan pemilik produk 2026-11-28); verifikasi di staging nyata dan tinjauan akuntan belum; uji migrasi pada data nyata di staging; klasifikasi pajak `unclassified` menunggu akuntan |
| 4 | Master kurs dan `FxEngine`, jejak kurs pada dokumen, pihak pada baris jurnal, `PartyLedgerService`, alokasi pembayaran N:M, realized FX, retur dan uang muka, rekonsiliasi sub-ledger, backfill, antarmuka (kode Task 1 sampai 10 ada; Task 9.4 manual dan Task 10.1 sampai 10.2 menunggu verifikasi). Tugas lanjutan yang sudah masuk: perbaikan empat bug lama (B-1 sampai B-4; PR #375), penolakan pembatalan retur yang melewati toleransi kelebihan tagih, dan SEC-19 (PR #376). Batas cabang daftar/rincian faktur (P3), kurs ketikan faktur (U-10-2), dan cek cabang ulang posting GL (M-7) dikerjakan di PR #377 (merged; pemeriksaan C-1 diulang pada keadaan gabungan, 10 Desember 2026) | Sakelar `finance_payment_allocation_enabled` tetap `false`; Task 9.4 (manual di staging); Task 10.1 dan 10.2 (verifikasi browser dan MySQL); Task 11 (checkpoint DITUTUP DENGAN CATATAN 12 Desember 2026; rekonsiliasi hijau di staging dan tinjauan akuntan atas G1 sampai G6 dialihkan ke 18.6; suite penuh sudah dijalankan CI); U-7-8; daftar tugas lanjutan dan penundaan di 18.3 butir 19 |
| 5 | Proyeksi saldo `account_balances`, Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Umur Piutang/Utang, buku besar pihak, Rekap Pajak, pensiun `balance_amount` tahap 10.1 sampai 10.3 | Task 4.5, 9.1, 9.2 (ukur kinerja pada data besar); peninjauan akuntan atas 5.4 dan 6.3; 6.4 (susunan penjualan aset pada Arus Kas); 12 (checkpoint ditutup dengan catatan 12 Desember 2026; bukti staging dan tinjauan akuntan dialihkan ke 18.6); tugas lanjutan 13 sampai 16 sudah selesai |
| 6 | Status periode tiga nilai dan penegakan, checklist pra-penutupan (12 pemeriksaan), halaman Tutup Periode, revaluasi unrealized FX dengan pembalikan otomatis, penutupan tahun buku, penyesuaian pelaporan jurnal penutup | Task 7 (satu siklus tutup bulan di staging bersama akuntan, manual); Task 10 (checkpoint ditutup dengan catatan 12 Desember 2026; suite penuh sudah dijalankan CI; bukti staging dialihkan ke 18.6); Task 11 (tanggal pembukuan titik posting lain, menunggu akuntan); penegakan periode tetap `false` di produksi sampai Task 7 berhasil dan daftar periksa 18.6 selesai |
| G1b | Cabang pada jurnal posting otomatis (spek `finance-g1b-journal-branch`; semua usulan disetujui pemilik produk 10 Desember 2026): penentu cabang bersama posting dan backfill, posting baru bercabang, cabang per baris untuk revaluasi dan pembalikan, backfill `finance:backfill-journal-branches`, peringatan laporan per cabang bersyarat, Rekap Pajak dan buku besar pihak menurut cabang baris (kode Task 1 sampai 7 dan dokumen Task 8.1 ada; Fase 5 G1, Requirement 9.5, U-5-27, dan U-5-39 diperbarui) | **G1b DITUTUP atas keputusan pemilik produk 11 Desember 2026 ("tutup G1b setelah PR merge"), berlaku efektif saat PR yang memuat catatan ini merge.** Tidak dikerjakan sengaja (keputusan 11 Desember 2026): backfill dan langkah staging pendampingnya (Task 1.2, 8.2 butir 1 sampai 7), karena data staging hanya uji coba dan produksi belum punya data; perintah dan kodenya tetap ada untuk data nyata kelak, dan sikap backfill terhadap `soft_closed` ditutup (tidak relevan). Opsional bila staging di-deploy: uji tampilan laporan per cabang. TETAP SYARAT RILIS sebelum produksi berisi data nyata (bukan syarat menutup G1b): biaya query peringatan diukur di MySQL (18.4.2 langkah 8); peninjauan ulang aturan baris tanpa cabang (SEC-3/SEC-17, U-G1b-15) sesudah staging |

### 18.2 Metrik keberhasilan: yang terbukti dan yang belum diukur

Hanya hal yang dapat dibuktikan dari repo, tes, atau ukuran yang tertulis. Angka lain sengaja tidak diisi.

| Metrik (Bagian 15) | Yang dapat dibuktikan sekarang | Status |
|---|---|---|
| 100% jurnal terposting seimbang | Satu pintu `JournalService::post()` menolak jurnal tak seimbang (`JournalServiceTest`, `JournalDraftValidatorTest`); rekonsiliasi `finance:reconcile-ledger` dijadwalkan harian 03:00 WIB; `TrialBalanceCheck` dan `LedgerIntegrityCheck` menahan penutupan periode | Mekanisme terbukti di tes; **angka di staging/produksi belum diukur** (GL produksi kosong; staging sudah hijau 2026-11-21) |
| 0 jalur penulisan GL di luar `JournalService` | `LedgerWriteAllowlistTest` (tes arsitektur) mengunci daftar penulis; `LedgerImmutabilityTest` menolak ubah/hapus jurnal terposting lewat model | Terbukti di tes |
| Selisih Σ journal lines vs `account_balances` = 0 | `finance:reconcile-balances` (harian 03:15 WIB) dan `AccountBalanceReconciler`; proyeksi diuji (`AccountBalanceProjectorTest`, termasuk 120 langkah acak dengan seed tetap) | Mekanisme terbukti di tes; **hasil di staging/produksi belum diukur** (butuh `finance:rebuild-balances` lebih dulu, lihat 18.4) |
| Waktu menambah tarif pajak baru ≤ 1 jam tanpa perubahan kode | Tarif berversi (`tax_rule_versions`); golden test tarif lama dan baru (Fase 3) | **Belum diukur** (waktu nyata butuh pengguna di staging) |
| Waktu tutup buku bulanan menurun | Alur tutup bulan dan checklist tersedia (`finance:run-close-checks`, halaman Tutup Periode, revaluasi) | **Belum diukur**; baseline tidak ada dan menunggu Fase 6 Task 7 |
| 0 posting `failed` yang tidak terselesaikan lebih dari 1 hari kerja | Halaman monitoring `GlPostingStatuses`; `PostingQueueCheck` menahan penutupan selama ada posting `pending`/`failed` | Alat ada; **belum diukur** (sejak D-1 opsi C posting berjalan sinkron) |
| NFR-5 dan Requirement 12 Fase 5 (kinerja laporan pada ≥1 juta baris) | Diukur sebagian pada MySQL sementara lokal dengan 1,1 juta baris, bukan staging (Fase 5 Task 9.1 putaran 8): target 12.1 (bacaan hangat), 12.2, 12.3, dan 12.4 terpenuhi; Buku Besar setahun penuh 7,0 sampai 16,1 detik, Rekap Pajak 5,8 sampai 7,4 detik, Umur Piutang/Utang 77 sampai 139 detik | **Diukur sebagian**; Buku Besar setahun, Rekap Pajak, dan Umur belum memenuhi target kerja (Task 9.2 terbuka, Umur ditunda); belum diukur di staging |
| Requirement 10.1 Fase 6 (checklist pra-penutupan ≤ 60 detik) | Tidak ada pengukuran | **Belum diukur** |
| Ukuran basis tes (hitungan statis per 7 Desember 2026: metode `test_*` ditambah atribut `#[Test]`) | `tests/Feature/Finances`: 174 berkas, 2.053 metode `test_*` dan 162 metode `#[Test]`; `tests/Feature/Report/Finance`: 21 berkas, 275 metode `test_*`; `tests/Unit/Finances`: 21 berkas, 147 metode `test_*` dan 3 `#[Test]`; seluruh `tests`: 665 berkas `*Test.php` (baseline Fase 0 tertulis 389 berkas; cara hitung baseline tidak tercatat, jadi perbandingannya hanya perkiraan) | Hitungan metode, bukan hasil lari; hasil lari ada di CI |

### 18.3 Utang teknis dan tugas lanjutan yang tersisa

| # | Butir | Keadaan dan rujukan |
|---|---|---|
| 1 | Kolom uang `double` pada tabel operasional | Hanya tabel jurnal yang `decimal(20,4)` (D-3, R-5). Konversi tabel operasional adalah program terpisah dan belum direncanakan; pembulatan dilakukan di batas posting |
| 2 | Penghapusan `balance_amount` sebagai sumber | Fase 5 Task 10.3 selesai 12 Desember 2026 (keputusan pemilik produk: syarat dua siklus tutup bulan hijau dicabut): kolom deprecated sebagai sumber angka dan tidak ada pembaca tampilan tersisa; cermin internal tersembunyi (U-5-48) tetap ditulis, kolom tidak dihapus |
| 3 | `legacy_account_fallback` | Lapis terakhir `AccountRoleResolver`; bawaan `false` (`config/finance.php`, env `FINANCE_POSTING_LEGACY_ACCOUNT_FALLBACK`); kode dan `AccountRole::legacyPair()` masih ada. Hapus bila tidak dibutuhkan lagi (Fase 2 Task 14) |
| 4 | G1b: isi cabang pada jurnal posting otomatis | **SELESAI dan DITUTUP atas keputusan pemilik produk 11 Desember 2026, berlaku efektif saat PR yang memuat catatan ini merge (kode dan dokumen selesai 10 Desember 2026)** (spek `finance-g1b-journal-branch`, semua usulan U-G1b-1 sampai U-G1b-18 disetujui pemilik produk 10 Desember 2026): posting baru membawa cabang dokumen (Task 3, 4), backfill jurnal lama lewat `finance:backfill-journal-branches` (Task 6), peringatan laporan per cabang bersyarat dengan jumlah jurnal serta peringatan alokasi lintas cabang (Task 7.1, 7.2), Rekap Pajak bagian jurnal menurut cabang baris jurnal (Task 7.3; U-5-39 diperbarui), dan Fase 5 G1, Requirement 9.5, U-5-27, U-5-39 ditandai diperbarui (Task 8.1). Tidak dikerjakan sengaja (keputusan 11 Desember 2026): Task 1.2 dan Task 8.2 butir 1 sampai 7 (backfill tidak perlu dijalankan karena data staging hanya uji coba dan produksi belum punya data). Opsional bila staging di-deploy: uji tampilan laporan per cabang. Tugas lanjutan TERBUKA dan syarat rilis sebelum produksi berisi data nyata: pengukuran query peringatan di MySQL (18.4.2 langkah 8) dan pertanyaan terbuka bentuk query bila MySQL lambat. Peringatan laporan per cabang hilang sendiri sesudah backfill dan rebuild proyeksi (langkah 18.4.2), yaitu bila backfill kelak dijalankan pada data nyata. Risiko dan keputusan yang dicatat: akun antarcabang dan pencocokan akun kontrol per cabang pada Umur ditunda ke akuntan (U-G1b-3, U-G1b-17), visibilitas jurnal tanpa cabang ditinjau ulang sesudah staging (U-G1b-15), FK `nullOnDelete` tidak diubah (U-G1b-18), jurnal revaluasi multi-cabang berheader kosong (risiko 5 di spek) |
| 5 | Fase 5 Task 13 sampai 16 | 13 termin otomatis dari tanggal faktur (U-5-29; selesai 10 Desember 2026); 14 pencarian pihak di server pada buku besar pihak (U-5-37, selesai 10 Desember 2026); 15 rekonsiliasi Faktur Pajak Masukan pada Rekap Pajak (U-5-44 dan U-5-57; semula ditunda pemilik produk, dikerjakan 11 Desember 2026 sesudah spek penerbitan Faktur Pajak selesai; butir (a) sampai (e) U-5-57 diputuskan pemilik produk 12 Desember 2026, selesai); 16 aksi penerbitan Faktur Pajak di antarmuka (selesai 12 Desember 2026; keputusan pemilik produk 11 Desember 2026: buat; spek `finance-tax-invoice-issue` disusun; U-FP-1 sampai U-FP-17 diputuskan pemilik produk 11 Desember 2026: nomor diketik dari Coretax, pembatalan dan penggantian dicatat mengikuti Coretax, cabang aktif; U-FP-18 tanggal dan nomor pengganti menunggu akuntan) |
| 6 | Kinerja laporan | Fase 5 Task 9.1 (ukur ≥1 juta baris di MySQL staging), 9.2 (Buku Besar dan Rekap Pajak ≤ 5 detik), tugas lanjutan Umur Piutang/Utang ≤ 15 detik (U-5-54, ditunda), Task 1.4 (ukuran `general_ledgers`) |
| 7 | Fase 6 Task 11 | ~~11.1 Delivery Note, Purchase Receipt, Stock Entry ikut tanggal dokumen; 11.2 depresiasi pada `schedule_date`, scrap dan penyesuaian aset~~ **dikerjakan 12 Desember 2026** (pemilik produk mencabut penahanan "tunggu akuntan"; akuntan meninjau di staging); ~~11.3 tanggal Faktur Pajak~~ ditutup 11 Desember 2026 di spek `finance-tax-invoice-issue` (U-FP-3; U-FP-18 menunggu akuntan) |
| 8 | Pemetaan akun COA nyata | `unrealized_fx_gain`, `unrealized_fx_loss`, `retained_earnings` dipilih akuntan (D-24; akun "Laba" seeder adalah akun grup); peran `tax_*` dan `withholding_*` juga belum dipetakan di COA produksi. **Ditutup 24 Desember 2026** untuk pemasangan tanpa profil: dipetakan `PostingProfileSeeder` (spec `finance-default-seeders`) |
| 9 | U-7-8 (Fase 4): jejak jumlah asing pada baris kas/bank pelunasan valas | Baris kas/bank pada jurnal pelunasan valas belum mengisi `foreign_*`; akibatnya banyak akun bank valas tercatat "tidak dapat direvaluasi" (U-6-30). Harus dibahas sebelum revaluasi kas/bank valas dipakai sungguhan; kueri audit Fase 6 Task 1.2 juga belum dijalankan di staging |
| 10 | `StockValuationCheck` (U-6-17) | Pemeriksaan warning opsional belum dibuat (butuh pemetaan akun `stock` per cabang dan nilai stock ledger) |
| 11 | ~~Usulan U-6-x yang belum disetujui pemilik produk~~ **DITUTUP 12 Desember 2026** (pemilik produk mendelegasikan keputusan dengan arahan mengikuti praktik ERP umum dan aturan internasional serta nasional Indonesia) | U-6-27, 29, 31, 32, 34, 35, 36 disetujui apa adanya; **U-6-28 DIUBAH**: kurs `closing` revaluasi = kurs terbaru bertanggal pada atau sebelum akhir periode dalam batas `finance_fx_max_age_days` (IAS 21 / PSAK 10; Odoo, ERPNext, SAP), tanggal kurs dicatat dan ditampilkan dengan peringatan, sehingga akhir bulan di hari libur tidak lagi menahan penutupan. Hanya U-6-17 (`StockValuationCheck`, opsional) yang ditunda (butir 10) |
| 12 | Pekerjaan manual di staging (tetap terbuka walau tiga checkpoint ditutup; daftar periksa pascadeploy ada di 18.6) | Fase 6 Task 7 dan 1.2; Fase 4 Task 9.4, rekonsiliasi sub-ledger hijau di staging, dan tinjauan akuntan atas golden G1 sampai G6 (Task 11); Fase 3 Task 6.6 (verifikasi di staging nyata dan tinjauan akuntan; simulasi SQLite sudah dicentang); Fase 5 Task 4.5; peninjauan akuntan atas golden test laporan (Fase 5 Task 5.4 dan 6.3) |
| 13 | Keputusan akuntan yang masih menunggu | D-11 (SAK/PSAK atau IFRS, Q2), klasifikasi pajak `unclassified`, kategori arus kas dan klasifikasi akun (D-20, Q-P5-3) |
| 14 | Batas yang diketahui pada Fase 6 | Tes konkurensi MySQL dua koneksi tidak ada di suite (SQLite tanpa snapshot REPEATABLE READ); batas sisa kedaluwarsa putaran (U-6-16); penutupan tahun dijalankan di luar jam sibuk |
| 15 | Tugas lanjutan keamanan | Decision log, bagian "Keputusan Keamanan Endpoint Lookup": SEC-10 (pembatasan daftar dan rincian per cabang di luar finance) dikerjakan 12 Desember 2026 atas keputusan pemilik produk ("Kerjakan sekarang"; aturan cabang final: rincian lewat tautan atas cabang lain yang boleh dipakai menampilkan halaman konfirmasi pindah cabang (tanpa perpindahan otomatis; diubah 12 Desember 2026), aksi ubah data wajib cabang aktif sama, selebihnya 404, berlaku juga untuk finance; baris anak non-finance dan scope `HasBranch` ikut dikerjakan; Ticket Helpdesk dikecualikan (lintas cabang, keputusan 12 Desember 2026); pengaman multi-tab (`X-Branch-Id`, 409) ditambahkan 12 Desember 2026, sedangkan perpindahan otomatis dan pengaman `Sec-Fetch-Site` digantikan konfirmasi pindah cabang; rincian di decision log dan CLAUDE.md); "kebocoran data lewat dropdown/id" (SEC-4) dikerjakan 10 Desember 2026 untuk baris anak faktur dan jadwal pembayaran, route General Ledger per baris, daftar status posting GL, dan preview filter bersama; bagian E diputuskan pemilik produk dan dikerjakan 11 Desember 2026 (kolom pengambilan satu record dengan `id` disaring seperti daftar; `model.datatable` wajib `select` untuk semua model; ulang posting status Purchase Receipt, Delivery Note, dan Asset lintas cabang dibatasi menurut cabang dokumen, cabang aset dari lokasi aset), dan pemilih faktur (Sales Invoice dan Purchase Invoice) kini wajib izin `select` atas faktur itu, izin "hanya milik sendiri" membatasi hasil ke faktur buatan pengguna (keputusan pemilik produk 11 Desember 2026, "Wajibkan izin select"; peran buatan sendiri yang memuat pemilih faktur diberi `select` faktur manual, lihat 18.4.1 langkah 10); keputusan baru 11 Desember 2026 (pemilik produk): cabang dokumen turunan (Purchase Receipt, Delivery Note, Sales Invoice, Purchase Invoice, dan Payment Entry) SELALU mengikuti cabang dokumen referensinya/faktur yang dibayar, bukan cabang aktif; boleh bila pengguna dapat menjangkau cabang itu (cabang utama dari mana pun); lintas cabang ditolak 422; ubah draft menurunkan ulang cabang; ini mengubah U-G1b-3 (jurnal pembayaran faktur di cabang faktur); penegasan putaran kedua 11 Desember 2026 (pemilik produk): aturan "dapat menjangkau" berlaku juga untuk Payment Entry dan kurs sumber SO/PO, setelah simpan cabang aktif TIDAK dipindah otomatis: pengguna diberi pemberitahuan "Dokumen disimpan di cabang X" dan membuka dokumen lewat konfirmasi pindah cabang (diubah 12 Desember 2026; pertanyaan aksi lanjutan ditutup), dan cabang nonaktif ditolak untuk semua pengguna; pertanyaan terbuka lain dicatat di decision log; jadwal SO/PO pada form faktur (Finance Officer bawaan mendapat `select` SO/PO otomatis lewat seeder saat deploy, butir 17), `GlPostingStatus` di lookup umum, dan izin hanya-pembuat untuk baris anak ditutup 10 Desember 2026 |
| 16 | `SoftDeletes` pada `general_ledgers` (F-02) | Tetap ada karena D-13 opsi A mempertahankan soft-delete untuk pembatalan dokumen; belum ada rencana mengubahnya |
| 17 | Izin pada peran bawaan seeder tertimpa saat deploy | **Ditutup 17 Desember 2026** (audit menyeluruh D-1, disetujui pemilik produk; rincian di `finance-decision-log.md`). Dahulu `db:seed --force` jalan di setiap deploy dan menyelaraskan ulang izin peran bawaan dengan profil seeder. Sejak 17 Desember 2026 deploy berikutnya tidak lagi menjalankan `db:seed --force`; `AdministratorSeeder` bersifat buat-bila-belum-ada (menambah aturan dan kunci aksi baru, tidak menimpa izin, peran, atau akun yang diatur admin). Seeder referensi yang dulu menimpa (AccountSeeder, UnitSeeder, DeskSeeder, templat cetak, ErrorLens) kini juga buat-bila-belum-ada (R-I1, 17 Desember 2026), sehingga tidak ada lagi jalur deploy yang menimpa data yang diubah admin. Izin penutupan (D-22) untuk peran selain System Manager tetap diberikan lewat peran custom |
| 18 | `code` per baris pada `general_ledgers` (F-15) | `GeneralLedger::creating` masih membuat `code` series per baris; kode jurnal bermakna ada di `journals.code`. Belum dijadwalkan dan belum ada keputusan pemilik produk |
| 19 | Fase 4: tugas lanjutan dan penundaan (checkpoint 8 Desember 2026) | **Sudah masuk:** empat bug lama (B-1 sampai B-4), penolakan pembatalan retur yang melewati toleransi kelebihan tagih, dan SEC-19. **Dikerjakan di PR #377 (merged; sebelumnya "terbuka saat ditulis", diperbarui 10 Desember 2026):** P3 (batas cabang daftar dan rincian SI/PI/PE), U-10-2 (kurs ketikan faktur), M-7 (cek cabang ulang posting GL). **Diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk; sebelumnya ditunda sejak 7 Desember 2026):** DN dan PR yang sudah disetujui boleh dibatalkan dan semua efeknya dibalik (stok, layer FIFO, reservasi/incomings, delivered/received_quantity, status SO/PO, jurnal GL); pembatalan ditolak bila ada faktur aktif (SI untuk DN, PI untuk PR, termasuk yang menunggu approval), retur aktif, barang PR sudah terpakai, atau periode tertutup, dan juga bila DN memuat baris sewa aset (atau retur memuat baris aset/jasa) atau PR sudah menghasilkan aset tetap aktif (keputusan pemilik produk 13 Desember 2026: hentikan sewa/nonaktifkan aset dulu). Dokumen retur DN/PR boleh dibatalkan dengan jejak penerapan (`stock_return_applications`, mirip B-2). Bug retur diperbaiki: batas jumlah dicek di server, `returned_quantity` dalam satuan baris asal, retur sebagian DN hanya memasukkan porsi layer yang diretur, FIFO DN melintasi layer, tanggal SLE retur PR memakai tanggal dokumen. **Diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk; sebelumnya ditunda):** kolom "dibayar" (`paid_total`) dan `last_payment_date` laporan faktur kini dibaca dari `payment_allocations` aktif berjenis `invoice` dan `advance_application` (migration `2026_12_13_100001`), sehingga Payment Entry yang melunasi banyak faktur muncul di tiap faktur sebesar bagian yang dialokasikan; pembayaran lama tanpa baris alokasi tetap dihitung dari `paid_amount` Payment Entry terposting sampai dipindahkan backfill (tidak dihitung dua kali). Batas kecil: view tidak menghitung Payment Entry lama yang soft-deleted, sedangkan backfill (`legacyPaymentsQuery`, tidak diubah) memindahkannya menjadi alokasi aktif; periksa saat uji pascadeploy. **Diputuskan dan dikerjakan 12 Desember 2026 (pemilik produk):** pemeriksaan nilai tagihan saat pembatalan retur (kini kuantitas dan nilai) dan B-2 (jalur dan selisih yang diterapkan disimpan saat retur disetujui dan dibalik persis saat pembatalan). **Dikerjakan 13 Desember 2026 (disetujui pemilik produk):** `canBeDefault` menolak cabang nonaktif dan pengecekan cabang utama disatukan di `BranchAccess` (lanjutan SEC-19); route warisan `resourceDetail` kartu dan chart tunduk izin baca model sumber; muat ulang props dasbor setelah simpan; indeks unik satu Desk satu Dashboard (`desks.dashboard_id`; semula tertulis `dashboards.desk_id`), lihat decision log. **Diputuskan 13 Desember 2026 (pemilik produk):** cabang utama perusahaan dilarang dinonaktifkan (guard di model Branch, migration mengaktifkan kembali data lama; checkbox di form dinonaktifkan), sehingga `isMainBranchUser` tidak perlu memeriksa `is_disabled`; login SSO akun `pre_registered` dipertahankan tanpa perubahan (seragam dengan login biasa dan Google), pengguna yang semua cabangnya nonaktif atau terhapus ditolak penuh di semua modul (sisa SEC-19; profil sendiri dan keluar tetap bisa); lihat SEC-15 dan SEC-19 (SEC-10 dikerjakan 12 Desember 2026, lihat butir 15 dan aturan cabang baru di CLAUDE.md). **Dikerjakan 13 Desember 2026 (lanjutan SEC-10, temuan review PR 408, disetujui pemilik produk karena sesuai aturan cabang final):** pencarian command dan daftar "terakhir dibuka" kini memakai aturan daftar per cabang aktif, jadi judul dan kode dokumen cabang lain tidak tampil; lihat decision log. **Diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk; sebelumnya T-4 menunggu dan submit ditolak sementara sejak 3 Desember 2026):** aturan jurnal pemindahan dana antar rekening (T-4): Payment Entry `internal_transfer` kini dapat diajukan dan disetujui; jurnalnya debit akun tujuan dan kredit akun asal (kas/bank pilihan pengguna), tanpa pihak, alokasi, atau selisih kurs, lihat decision log. **T-4a (transfer lintas mata uang) diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk, jawaban langsung; sebelumnya terbuka):** kolom jumlah diterima rekening tujuan, jurnal tetap satu dengan selisih nilai dasar ke `fx_gain`/`fx_loss`. **Diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk, jawaban langsung):** pembatalan Payment Entry semua jenis ditolak bila jurnalnya di periode tutup keras (`hard_closed`); soft close tidak dihalangi. Lihat decision log. **Menunggu keputusan pemilik produk (lanjutan):** kebocoran data lewat dropdown/`id` (SEC-4; sebagian besar dikerjakan 10 Desember 2026, bagian E dikerjakan 11 Desember 2026 termasuk butir pemilih faktur yang kini wajib `select` (keputusan pemilik produk 11 Desember 2026), lihat decision log). **Diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk, jawaban langsung; K6, sebelumnya menunggu):** Journal Voucher manual dilarang memakai akun kontrol piutang/utang/uang muka dan invoice tanpa pelanggan/pemasok ditolak saat simpan dan submit; alasan: buku piutang/utang selalu cocok dengan sub-ledger; jurnal sistem dan pembalikannya tidak terkena, lihat decision log. **Diputuskan 13 Desember 2026 (pemilik produk, jawaban langsung di chat):** butir "Pertanyaan Terbuka" Task 2, 3, 4, dan 5 di `tasks.md` yang semula diterapkan sementara (lima tipe kurs, kurs kebalikan disimpan `1/kurs`, konversi nilai dasar invoice valas aktif tanpa sakelar, `exchange_rate_id` sejak draft, retensi berkas log backfill pihak, dan lainnya) disetujui apa adanya sebagai keputusan final; `stock_total` (nilai persediaan) dan nilai aset Purchase Invoice valas diputuskan DIKONVERSI ke mata uang dasar pada kurs faktur dan sudah dikerjakan, sehingga jurnal faktur, stok, SRNB, dan aset cocok (lihat decision log). **Masih terbuka:** akun terpakai dengan `account_type` salah tidak dapat dikoreksi. Butir "update faktur tidak dijaga status draft" TERBUKTI benar dan DITUTUP 13 Desember 2026 (update dan submit Sales/Purchase Invoice kini hanya untuk draft; lihat decision log). Rincian dan rujukan: `tasks.md` Fase 4 Task 11.2 |

### 18.4 Daftar langkah deploy gabungan Fase 4 sampai 6

Disusun dari catatan deploy di spec dan decision log. Skrip deploy (`.scripts/deploy-staging.sh`, `.scripts/deploy-production.sh`) menjalankan `migrate --force`. Seed penuh (`db:seed --force`) hanya pada deploy pertama, yaitu bila belum ada release sebelumnya atau `php artisan deploy:is-fresh-database` sukses (tabel `users` kosong). Deploy berikutnya menjalankan daftar seeder per kelas yang bersifat buat-bila-belum-ada: ErrorLensConfigurationSeeder, PermissionSeeder, UnitSeeder, PreferenceSeeder, AdministratorSeeder, ModuleSettingPermissionSeeder, GlPostingStatusPermissionSeeder, AccountSeeder, TaxSeeder, DeskSeeder, QuotationSectionTemplateSeeder, QuotationPrintTemplateSeeder, StandardPrintTemplateSeeder; CountrySeeder dijalankan manual. Sandi awal `admin` di non-lokal: isi `ADMIN_INITIAL_PASSWORD` (minimal 12 karakter) di `.env` server sebelum deploy pertama, atau biarkan kosong lalu jalankan `php artisan users:set-password admin` di server setelah deploy; sandi tidak pernah dicetak ke log deploy, dan setelah login pertama sandi diganti, `ADMIN_INITIAL_PASSWORD` dihapus dari `.env`, lalu `php artisan optimize` dijalankan (sandi dari env ikut tersimpan di cache config). Sandi bawaan `admin` hanya berlaku di lingkungan `local` atau `testing`, tidak bergantung pada `APP_DEBUG`. Langkah artisan lain dikerjakan manual. Langkah bertanda (M) dijalankan pada jendela pemeliharaan atau di luar jam sibuk. Rincian dan urutan lengkap ada pada bagian Rollout `design.md` tiap fase.

1. **Persiapan.** Pastikan prasyarat Fase 1 sampai 3 terpenuhi (backfill jurnal dan `finance:reconcile-ledger` hijau; `finance:init-tax-rules` sudah dijalankan sebelum kode Fase 3 Task 5). Jalankan lebih dulu kueri baca "Daftar periksa sebelum deploy Task 10" di `design.md` Fase 4 (pengguna finance tanpa cabang yang sah, dokumen terbuka tanpa `branch_id`, izin `override_exchange_rate`), karena batas cabang berlaku begitu rilis terpasang. Bila perlu jendela pemeliharaan (migration Fase 4 `2026_12_04_100003` dan indeks `gl_party_account_date_index` pada data besar; migrasi Fase 4 Task 10 dan Fase 6 `2026_12_08_100001`), cara menahan deploy berbeda per lingkungan (`.github/workflows/deploy-cpanel.yml`, `.github/workflows/release-please.yml`). **Staging** dideploy otomatis saat PR di-merge ke `dev-1`; label `skip-deploy` menahannya, lalu jalankan di jendela pemeliharaan lewat `workflow_dispatch` dengan `environment=staging`. **Produksi** dideploy saat tag `v*` didorong (tag dibuat lewat release-please setelah PR rilis di-merge) atau lewat `workflow_dispatch` dengan `environment=production`; kedua jalur ini tidak memeriksa label `skip-deploy`, jadi tahan dengan menunda merge PR rilis atau pembuatan tag sampai jendela pemeliharaan.
2. **`php artisan migrate`** (otomatis oleh skrip). Migrasi Fase 6 mengubah status periode `closed` menjadi `hard_closed` dan menambah kolom `is_closing` pada view laporan.
3. **Seeder per kelas** (otomatis oleh skrip, lihat pengantar 18.4.1): `PermissionSeeder` (`initPermissions`), `AdministratorSeeder`, `DeskSeeder`, dan seeder referensi lain berjalan tiap deploy dengan sifat buat-bila-belum-ada. Hasilnya izin baru (`FiscalPeriod`, `FxRevaluation`, `YearEndClosing`, `PaymentAllocation`, dan `override_exchange_rate` pada Payment Entry) ditambahkan ke peran bawaan oleh `AdministratorSeeder` (hanya menambah kunci aksi yang belum ada, tidak menimpa yang diatur admin), serta menu (Period Close, FX Revaluations, Year End Closing, laporan Fase 5) dibuat bila belum ada. Peran System Manager memperoleh izin penutupan otomatis; **peran lain diberi manual** (D-22) lewat peran custom. Izin manual pada peran bawaan tidak lagi tertimpa (18.3 butir 17, ditutup 17 Desember 2026). Perubahan bawaan pada item yang sudah ada (mis. markup templat cetak, label menu, nama akun) tidak otomatis: hapus item itu lalu jalankan `php artisan db:seed --class=<Seeder> --force`.
4. **`php artisan finance:rebuild-balances`, lalu `finance:reconcile-balances` sampai hijau** (Fase 5; sebelum itu cermin `balance_amount` bercampur dua konvensi dan rekonsiliasi malam gagal). Ulangi bila `finance:backfill-journals` dijalankan lagi. Jalankan juga `finance:reconcile-ledger` sampai hijau. `finance:reconcile-subledger` dijalankan di akhir langkah 5, sesudah backfill (sebelum itu pelanggaran memang diharapkan).
5. **Data lama Fase 4 (M)** bila ada: `finance:backfill-party-lines --dry-run` lalu nyata; `finance:backfill-allocations` (dry-run, lalu nyata, dua kali sesuai urutan; batalkan pembayaran yang tidak dapat dipindahkan); `finance:reconcile-subledger` hijau; `finance:payment-allocation status` tanpa penghalang; baru `finance:payment-allocation enable`. Ikuti "Urutan perintah operator (Task 9)" di `design.md` Fase 4; daftar periksa Task 10 sudah dikerjakan di langkah 1. Sakelar tetap `false` sampai diputuskan.
6. **Pemetaan peran akun** di Posting Profile aktif, dipilih akuntan: `unrealized_fx_gain`, `unrealized_fx_loss`, `retained_earnings` (akun ekuitas neraca yang dapat diposting; D-24), serta peran `tax_*` dan `withholding_*`. `finance:init-posting-profile` hanya melaporkan, tidak memetakan. Pemasangan tanpa profil mendapat pemetaan lengkap dari `PostingProfileSeeder` (24 Desember 2026, spec `finance-default-seeders`); langkah ini hanya untuk profil yang sudah ada.
7. **Bagan akun (Fase 5):** periksa kategori arus kas (`cash_flow_category`, D-20; akun bawaan sudah diisi `AccountSeeder`) dan periksa klasifikasi akun laba rugi dan neraca; selama kosong perubahan tampil sebagai "belum terklasifikasi". Isi cutover pemisahan pajak (`finance_tax_split_from.*`) bila Rekap Pajak akan dipakai.
8. **Periode dan kurs (Fase 6):** buat tahun fiskal dan periodenya (termasuk periode historis), isi kurs `closing` di halaman Kurs (sumber dicatat, mis. BI) sebelum revaluasi; yang dipakai kurs terbaru pada atau sebelum akhir bulan dalam batas umur kurs (bawaan 7 hari), jadi akhir bulan di akhir pekan atau hari libur tidak menuntut kurs bertanggal tepat hari itu (U-6-28 diubah 12 Desember 2026), dan isi kurs historis penting bila perlu.
9. **Scheduler dan antrean:** cron `schedule:run` tiap menit dan queue worker harus jalan. Jadwal (WIB, lengkapnya di `routes/console.php`): `finance:auto-reverse-revaluations` 00.30, `assets:post-depreciation` 02.30, `finance:reconcile-ledger` 03.00, `finance:reconcile-balances` 03.15, `finance:prune-parity-logs` 03.30, `finance:reconcile-subledger` 04.00, dan `queue:work --stop-when-empty`. Pemeriksaan penutupan besar: sesuaikan `FINANCE_CLOSING_RUN_LOCK_SECONDS` dan timeout web server, atau jalankan `finance:run-close-checks`.
10. **Konfigurasi dan rilis keamanan yang berjalan bersamaan:** `APP_URL` sama persis dengan alamat publik (tautan undangan ditandatangani atas URL itu); build frontend, `optimize`, dan `model:cache` sudah otomatis oleh workflow dan skrip deploy, tidak perlu diulang; yang manual hanya `users:backfill-branches` (dry-run lalu nyata) dan kirim ulang undangan sesuai "Langkah deploy SEC-8 dan SEC-9" serta "SEC-12 dan SEC-13" di decision log.
11. **Pemeriksaan data lama sebelum tutup tahun:** `SELECT name FROM fiscal_years WHERE status = 'closed' AND closing_journal_id IS NULL`; tahun seperti itu perlu diperiksa dengan akuntan: bila akun laba rugi tahun itu masih bersaldo, pembukaan kembalinya ditolak (`closed_without_journal`); bila tidak bersaldo, tetap dapat dibuka kembali.
12. **Mengaktifkan penegakan periode (`finance_enforce_fiscal_period`)** di produksi hanya setelah periode historis terisi dan satu siklus tutup bulan berhasil di staging bersama akuntan (Fase 6 Task 7), dan seluruh butir wajib daftar periksa 18.6 selesai. Mulai dengan soft close periode terkini; hard close sesudah satu siklus berjalan baik; penutupan tahun pertama (M) dengan pendampingan akuntan dan cadangan basis data. Mengubah setting ini memerlukan izin `close_period`, dan penegakan tidak dapat dimatikan selama ada tahun yang ditutup (U-6-43).

#### 18.4.1 Langkah deploy khusus Fase 4 (checkpoint 8 Desember 2026)

Ringkasan untuk operator yang hanya memasang Fase 4; urutan dan rincian lengkap ada di `design.md` Fase 4, bagian Rollout ("Urutan perintah operator (Task 9)" dan "Daftar periksa sebelum deploy Task 10") dan catatan deploy di `tasks.md` Fase 4 (Task 3, 5, 8, dan 10). Hal yang belum terukur ditulis apa adanya.

1. **Sebelum deploy.** Jalankan kueri baca "Daftar periksa sebelum deploy Task 10": pengguna finance tanpa cabang atau tanpa cabang bawaan yang sah, serta Payment Entry, Sales Invoice, dan Purchase Invoice terbuka atau draft tanpa `branch_id` (batas cabang berlaku begitu rilis terpasang, tanpa menunggu sakelar). Jalankan `php artisan users:backfill-branches --dry-run`, tinjau, lalu nyata (SEC-8), supaya pengguna berbatas cabang tidak ditolak (SEC-16). Kueri itu sudah dicoba pada skema tes SQLite dan belum pada MySQL.
2. **Migration (otomatis oleh skrip deploy).** Berurutan: `2026_11_28_100001_create_exchange_rates_table`, `2026_11_28_100002_add_fx_settings_to_finance_settings_table`, `2026_11_29_100001_add_exchange_rate_trace_to_documents` dan `2026_11_29_100002_add_exchange_rate_id_to_general_ledgers_table` (jejak kurs), `2026_11_29_100003_add_party_account_date_index_to_general_ledgers_table` (indeks `gl_party_account_date_index`), `2026_12_04_100001_create_payment_allocations_table`, `2026_12_04_100002_add_payment_settlement_settings_to_finance_settings_table` (sakelar dan toleransi), `2026_12_04_100003_add_return_credit_and_allocation_sources` (sumber alokasi retur), `2026_12_04_100010_add_allocation_inputs_to_payment_entries_table`, `2026_12_05_100001_add_exchange_rate_override_actor_to_payment_entries_table`, `2026_12_08_100002_add_exchange_rate_override_to_invoice_tables` (alasan dan pelaku kurs ketikan faktur; PR #377), dan `2026_12_09_100001_count_only_posted_payments_in_report_invoice_views` dan `2026_12_13_100001_count_paid_total_from_payment_allocations_in_report_invoice_views` (view laporan faktur; wajib diuji naik dan turun di MySQL 8 serta `EXPLAIN` sebelum deploy). Beberapa nama berawalan sama dengan migration Fase 3 atau 5, jadi pakai nama lengkap. Menambah FK pada `general_ledgers`, `sales_invoices`, dan `purchase_invoices` di MySQL 8 dapat membangun ulang tabel dan memblokir tulis; jadwalkan pada jendela pemeliharaan dan tahan deploy otomatis (label `skip-deploy`, lihat 18.4 langkah 1) bila datanya sudah besar. `2026_12_04_100003` sudah diuji di MySQL 8.0.45 lokal sementara pada 4 Desember 2026 (naik dari kosong, naik pada tabel berisi, turun saat kosong; turun saat sudah ada kredit retur ditolak oleh rancangan); konkurensi dan versi produksi belum diuji.
3. **Seeder (otomatis).** Mendaftarkan izin `ExchangeRate` (`select`, `read`, `write`, `import`, `delete`), `PaymentAllocation`, dan `override_exchange_rate` pada Payment Entry, serta menu Exchange Rates. Berikan `override_exchange_rate` kepada peran yang berwenang (peran custom, 18.3 butir 17) SEBELUM sakelar dinyalakan: selagi sakelar nyala, kurs ketikan tanpa izin itu dan alasan ditolak.
4. **Kurs.** Isi kurs tipe `transaction` lewat halaman Kurs atau `finance:import-exchange-rates` sebelum membuat dokumen valas; tanpa kurs master dan tanpa kurs ketikan, dokumen valas gagal tertutup.
5. **Pemetaan peran akun** di Posting Profile aktif, dipilih akuntan: `customer_advance`, `supplier_advance`, `payment_difference`, `fx_gain`, dan `fx_loss`. Peran yang belum dipetakan menggagalkan persetujuan dengan galat yang menyebut perannya; `finance:init-posting-profile` hanya melaporkan, tidak memetakan. Pemasangan tanpa profil mendapat pemetaan lengkap dari `PostingProfileSeeder` (24 Desember 2026, spec `finance-default-seeders`); langkah ini hanya untuk profil yang sudah ada.
6. **Data lama (M), bila ada.** `finance:backfill-party-lines` (dry-run, lalu nyata, simpan berkas log), `finance:backfill-allocations` (dry-run, lalu nyata, dua kali), batalkan pembayaran yang tidak dapat dipindahkan, `finance:reconcile-subledger` hijau, `finance:payment-allocation status` tanpa penghalang, baru `finance:payment-allocation enable` dalam jendela pemeliharaan (perintah menahan kunci baris `finance_settings`). Produksi belum punya data (keputusan 2 Desember 2026), jadi langkah ini baru berlaku bila data sudah masuk.
7. **Sakelar** `finance_payment_allocation_enabled` tetap `false` di produksi sampai Task 9.4 (manual di staging) selesai dan pemilik produk memutuskan; merge dan deploy tanpa sakelar tetap memberlakukan perubahan yang diputuskan berlaku langsung (antara lain penolakan K-1 dan K-5, pengisian pihak K-2, arah pengembalian dana retur R2, batas cabang UI-1 dan P2, aturan pihak Payment Entry, konversi nilai dasar invoice valas, serta perbaikan bug lama dan SEC-19); daftar lengkapnya di spek Fase 4 (Requirement 12.5 dan properti P-9).
8. **Terjadwal.** `finance:reconcile-subledger` berjalan harian 04.00 WIB (lihat 18.4 langkah 9).
9. **PR #377** (P3, U-10-2, M-7; merged): migration `2026_12_08_100002` sudah ada di daftar langkah 2 (kolom aditif dan nullable pada `sales_invoices` dan `purchase_invoices`). Catatan deploy PR itu ada di "Tugas lanjutan sesudah Fase 4" di `tasks.md` Fase 4 ("Catatan perubahan perilaku dan deploy (review P3, 8 Desember 2026)"): beri izin `override_exchange_rate` sebelum sakelar nyala (langkah 3) dan jalankan backfill cabang pengguna (langkah 1), karena batas cabang daftar dan rincian faktur berlaku begitu rilis terpasang.
10. **Pemilih faktur wajib izin `select` (keputusan pemilik produk 11 Desember 2026, SEC-4 butir E(3)).** Pemilih Sales Invoice dan Purchase Invoice (kotak Faktur form Payment Entry, faktur yang diretur pada form Sales Invoice dan Purchase Invoice) kini dijawab 403 bagi pengguna tanpa izin `select` atas faktur itu; izin "hanya milik sendiri" membatasi hasil ke faktur buatannya. Peran bawaan pemakainya (System Manager, Finance Officer, Approver, Auditor) sudah memegang izin itu dan terisi oleh `AdministratorSeeder` (hanya menambah yang belum ada; butir 17 di 18.3). Peran buatan sendiri juga butuh `read` atas Sales Invoice dan Purchase Invoice agar halaman buat retur atau pembayaran dari faktur terbuka (A-3, 17 Desember 2026); `select` saja tidak cukup. Peran buatan sendiri yang memuat pemilih faktur (mis. peran kasir) perlu diberi `select` atas Sales Invoice dan Purchase Invoice secara manual sebelum atau saat deploy, sama dengan catatan `select` SO/PO.

#### 18.4.2 Langkah deploy khusus G1b (cabang pada jurnal posting otomatis; 10 Desember 2026)

**Diubah 11 Desember 2026 (keputusan pemilik produk, jawaban langsung di chat): langkah 2 sampai 7 yang terkait backfill (menunggu antrean, dry-run, backfill, rebuild dan reconcile, pembanding laporan, pemeriksaan peringatan) OPSIONAL dan hanya dijalankan bila ada data nyata yang perlu diisi cabangnya.** Alasan: data di staging hanya data uji coba dan produksi belum punya data. Perintah `finance:backfill-journal-branches` dan kodenya tetap ada. Untuk deploy sekarang cukup langkah 1 (deploy kode); langkah 8 (ukur query peringatan di MySQL) TETAP SYARAT RILIS (keputusan 11 Desember 2026 hanya menggugurkan backfill) dan harus selesai sebelum produksi berisi data nyata, walau bukan syarat menutup G1b. Staging berdata uji lama tetap menampilkan peringatan laporan per cabang; itu diharapkan.

Urutan mengikuti Requirement 10.1 spek `finance-g1b-journal-branch`. Tanpa migration baru dan tanpa sakelar (U-G1b-16): posting baru langsung bercabang begitu kode terpasang, dan rollback cukup dengan revert kode (jurnal yang sudah bercabang tetap benar dan tidak mengubah angka gabungan). Staging semula menjalankan urutan ini lebih dulu (Task 8.2; tidak diperlukan sekarang, lihat catatan 11 Desember 2026 di atas). Yang belum terbukti ditulis apa adanya: uji MySQL 8 untuk perintah backfill, EXPLAIN dan dua sesi paralel untuk `lockForUpdate`, ukuran waktu jalan per jenis sumber, dan biaya query peringatan pada data besar hanya diukur di SQLite sampai Task 8.2.

1. **Deploy kode.** Posting baru langsung membawa cabang dokumen. Jalankan lebih dulu langkah 18.4 yang berlaku bila rilis ini digabung dengan Fase 4 sampai 6.
2. **Tunggu antrean posting kosong** (`queue:work` selesai; tidak ada `GlPostingStatus` `pending` yang lama). Job yang dibuat sebelum deploy tetap aman karena cabang ditentukan saat job berjalan.
3. **`php artisan finance:backfill-journal-branches --dry-run`**, simpan keluarannya, dan tinjau alasan cabang tak tentu bersama pemilik produk (dokumen tanpa cabang, bukan cabang perusahaan, aset tanpa lokasi atau riwayat tidak jelas, gudang campuran, jurnal manual, jurnal penutup, revaluasi, tidak konsisten). Dry-run tidak dapat membedakan kolom `branch_id` dokumen yang tidak ada dari dokumen yang memang tanpa cabang; pembedanya baris log peringatan pembaca dokumen. Laporan juga memuat jumlah pelepasan aset berbeda cabang dan alokasi lintas cabang.
4. **`php artisan finance:backfill-journal-branches`** (hanya bila ada data nyata; dapat diulang; jalan kedua mengubah 0 baris). Jalankan SEBELUM memulai putaran pemeriksaan tutup periode: backfill mengubah `updated_at` jurnal sehingga putaran pemeriksaan yang sedang berjalan kedaluwarsa (`hasLedgerActivitySince`). Sikap backfill terhadap periode `soft_closed` ditutup 11 Desember 2026 (tidak relevan sekarang); bila kelak dijalankan, perintah hanya mencetak peringatan. Backfill menghapus status proyeksi saldo, sehingga laporan membaca langsung dari jurnal (lebih lambat, dengan peringatan proyeksi) sampai langkah 5 selesai. Hanya dari konsol server; tidak ada rute HTTP.
5. **`php artisan finance:rebuild-balances`, lalu `finance:reconcile-balances` sampai hijau.** `BalanceProjectionCheck` pada tutup periode akan gagal untuk periode yang barisnya dipindah cabang sampai rebuild dijalankan, jadi langkah ini mendahului tutup periode di staging.
6. **Bandingkan Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Umur Piutang dan Utang, Buku Besar Pelanggan dan Pemasok, dan Rekap Pajak (bagian jurnal) semua cabang** (snapshot sebelum langkah 3) dengan hasil sesudah langkah 5. Angkanya harus identik (Requirement 4.2); hanya laporan per cabang yang berubah.
7. **Periksa peringatan laporan per cabang.** Peringatan `branch_incomplete` dan `branch_opening` (saldo awal; ditambah 10 Desember 2026 atas keputusan pemilik produk) hilang sendiri untuk rentang yang tidak lagi punya jurnal otomatis tanpa cabang. Yang tersisa adalah jurnal cabang tak tentu yang dilaporkan dry-run, keterangan tetap revaluasi (revaluasi lama sama sekali tanpa cabang), dan peringatan alokasi pembayaran lintas cabang, termasuk alokasi nota kredit (piutang atau utang cabang pemilik faktur tampil belum berkurang di laporan cabangnya sampai akun antarcabang dirancang akuntan).
8. **Ukur peringatan cakupan cabang di MySQL staging (syarat rilis).** EXPLAIN dan waktu kedua bentuk query (jurnal dulu menurut tanggal, dan baris tanpa cabang dulu lewat indeks FK), sebelum dan sesudah backfill, untuk Neraca per cabang (rentang tanpa tanggal mulai, biaya normal setiap pembukaan), Buku Besar satu bulan, hitungan saldo awal, dan query alokasi lintas cabang. Di SQLite bentuk yang dipilih memakan 0,3 sampai 1,8 detik pada 400 ribu jurnal, di atas target desain 100 ms. Tanpa indeks baru; keputusan bentuk query atau indeks menunggu angka MySQL dan dipilih pemilik produk bila di atas target (terima biaya, ganti bentuk query, batasi rentang, simpan hitungan di proyeksi, atau tambah indeks yang berbenturan dengan U-5-55).

**Efek visibilitas yang disengaja (Requirement 8.2, U-G1b-15).** Aturan baris tanpa cabang (SEC-3, SEC-17) tidak diubah, tetapi jurnal otomatis yang kini bercabang hanya terlihat oleh cabangnya (dan cabang utama) pada daftar Jurnal, Buku Besar, lookup, dan halaman rincian; sebelumnya jurnal itu terlihat oleh semua cabang. Jurnal yang tetap tanpa cabang masih terlihat semua cabang. Sampaikan ini ke pengguna cabang sebelum rilis. Jurnal revaluasi multi-cabang berheader kosong diperlakukan filter tingkat header seperti jurnal tanpa cabang (risiko 5 di spek). Peninjauan ulang aturan baris tanpa cabang menjadi butir terbuka sesudah backfill di staging.
### 18.5 Pertanyaan yang masih terbuka bagi pemilik produk

1. ~~Konfirmasi usulan U-6-17, U-6-27, U-6-28, U-6-29, U-6-31, U-6-32, U-6-34, U-6-35, U-6-36 (18.3 butir 11)~~ **DITUTUP 12 Desember 2026** kecuali U-6-17 yang ditunda (opsional); U-6-28 diubah (kurs `closing` terbaru pada atau sebelum akhir periode, lihat 18.3 butir 11).
2. ~~Tanggal Faktur Pajak (`tax_invoice_date`)~~ **DITUTUP 11 Desember 2026 (disetujui pemilik produk, U-FP-3 spek `finance-tax-invoice-issue`):** tanggal dipilih pengguna (diketik dari Coretax), bawaan tanggal faktur, tidak sebelum tanggal faktur dan tidak di masa depan. Tanggal Faktur Pajak pengganti masih terbuka (U-FP-18, akuntan).
3. Jadwal Task 7 (siklus tutup bulan di staging bersama akuntan) dan penunjukan akuntan (Q2). Dicatat sebagai butir 7 daftar periksa 18.6; checkpoint Fase 6 sudah ditutup dengan catatan (12 Desember 2026).
4. Pembahasan U-7-8 sebelum revaluasi kas/bank valas dipakai di produksi.
5. Apakah peran bawaan seeder boleh diberi izin manual yang bertahan antar deploy, atau cukup memakai peran custom (18.3 butir 17).
6. Fase 4: butir yang masih menunggu keputusan pemilik produk (18.3 butir 19; butir yang diterapkan sementara ditutup 13 Desember 2026), terutama jadwal Task 9.4 (rekonsiliasi di staging) beserta tinjauan akuntan atas golden G1 sampai G6 (keduanya sekarang butir 5 daftar periksa 18.6; checkpoint Fase 4 sudah ditutup dengan catatan 12 Desember 2026, butir lain di sini bukan syaratnya).

### 18.6 Daftar periksa pascadeploy gabungan (checkpoint Fase 4, 5, dan 6 ditutup dengan catatan, 12 Desember 2026)

**Keputusan pemilik produk (12 Desember 2026, jawaban langsung di chat "Tutup dengan catatan"; alasan: produksi kosong dan tidak ada data nyata untuk direkonsiliasi):** checkpoint akhir Fase 4 (Task 11 dan 11.5), Fase 5 (Task 12), dan Fase 6 (Task 10, 10.4, 10.5) ditutup. Yang terbukti: properti dan golden test hijau di tes otomatis (SQLite) dan suite penuh hijau di CI pada PR yang merged. **Yang BELUM terbukti dan tidak dianggap terpenuhi:** staging yang memuat semua perbaikan, uji MySQL (konkurensi, migration, kinerja query), angka ukur nyata, verifikasi tampilan di browser, dan peninjauan akuntan. Task 9.4 (Fase 4), 4.5 (Fase 5), dan 7 (Fase 6) tetap `[ ]`; yang dicentang hanya checkpoint-nya. Bukti yang belum ada dialihkan menjadi daftar di bawah.

**Syarat sebelum penegakan periode (`finance_enforce_fiscal_period`) dihidupkan di produksi:** semua butir bertanda Wajib selesai, hasilnya (tanggal, pelaksana, hasil, temuan) dicatat di decision log, dan tidak ada temuan blocking yang terbuka. Sampai itu, `finance_enforce_fiscal_period` tetap `false` di produksi dan `finance_payment_allocation_enabled` tetap `false`. Daftar ini melengkapi, bukan menggantikan, langkah deploy 18.4 (terutama langkah 6, 7, 8, dan 12) dan 18.4.1.

| # | Langkah | Pemilik | Asal | Wajib |
|---|---|---|---|---|
| 1 | **Deploy staging dengan semua perbaikan keamanan.** Staging belum di-deploy dengan perbaikan keamanan (SEC-8 sampai SEC-19, batas cabang P3, pemilih faktur wajib `select`, G1b); tanpa ini semua butir di bawah menguji kode lama | Operator | Sorotan | Ya, mendahului butir lain |
| 2 | **Migration dan izin baru.** Jalankan `migrate` dan `db:seed` di staging lalu pastikan semua migration Fase 4 sampai 6 dan spek `finance-tax-invoice-issue` naik tanpa galat (daftar di 18.4.1 langkah 2). Pastikan izin baru terdaftar dan diberi ke peran yang benar: `issue_tax_invoice` (penerbitan Faktur Pajak Keluaran), `record_tax_invoice` (pencatatan Faktur Pajak Masukan), izin `select` atas Sales Invoice dan Purchase Invoice untuk peran buatan sendiri yang memakai pemilih faktur, `post_in_soft_closed`, `lock_tax_period` (kunci masa pajak PPN, PR 416; tanpa izin ini tanggal kunci tidak dapat diubah), `override_exchange_rate`, serta izin `FiscalPeriod`, `FxRevaluation`, `YearEndClosing`, `PaymentAllocation`. Peran bawaan seeder tertimpa saat deploy (18.3 butir 17), jadi izin untuk peran lain lewat peran custom | Operator, pemilik produk (menentukan peran) | Sorotan | Ya |
| 3 | **Uji migration view `paid_total` di MySQL 8** (`2026_12_09_100001_count_only_posted_payments_in_report_invoice_views` dan `2026_12_13_100001_count_paid_total_from_payment_allocations_in_report_invoice_views`): naik, turun, naik lagi, serta `EXPLAIN` view `report_sales_invoices` dan `report_purchase_invoices` pada data berukuran produksi (tabel turunan `payment_allocations` harus memakai indeks `payment_allocations_allocatable_status_index`), lalu `SalesInvoiceReport` dan `PurchaseInvoiceReport` tetap tampil. Sekaligus uji migration lain yang membuat ulang view atau menambah FK di MySQL 8 (18.4.1 langkah 2) | Operator | Sorotan, Fase 4 B-3 | Ya |
| 4 | **Ukur query peringatan laporan per cabang di MySQL staging** (18.4.2 langkah 8; EXPLAIN dan waktu untuk Neraca per cabang, Buku Besar satu bulan, hitungan saldo awal, alokasi lintas cabang) dan ulangi ukur kinerja laporan pada data besar (Fase 5 Task 9.1; target 5 detik, Umur Piutang/Utang 15 detik). Bila di atas target desain, pemilik produk memilih jalan keluar (terima, ganti bentuk query, batasi rentang, simpan hitungan, atau tambah indeks) | Operator, pemilik produk | Sorotan, G1b, Fase 5 | Ya |
| 5 | **Fase 4 Task 9.4.** Ikuti "Urutan perintah operator (Task 9)" di `design.md` Fase 4: `finance:backfill-party-lines` (dry-run lalu nyata), `finance:backfill-allocations` (dry-run, nyata, dua kali), batalkan pembayaran yang tidak dapat dipindahkan, `finance:reconcile-subledger` hijau, `finance:payment-allocation status` tanpa penghalang. Skenario valas dan peninjauan golden G1 sampai G6 bersama akuntan; uji konkurensi alokasi pada MySQL dua koneksi; verifikasi browser form dan panel alokasi (Task 10.1 dan 10.2). Bila staging hanya berisi data uji dan tidak ada data lama, cukup catat bahwa backfill kosong dan rekonsiliasi hijau pada data skenario | Operator, akuntan | Fase 4 Task 9.4 dan 11.2 | Ya |
| 6 | **Fase 5 Task 4.5 dan peninjauan akuntan.** `finance:rebuild-balances` lalu `finance:reconcile-balances` nol selisih; bandingkan Neraca Saldo dengan baseline `finance:snapshot-balances` (selisih diklasifikasi); isi kategori arus kas dan klasifikasi akun (D-20; **wajib** agar penyajian ulang hasil pelepasan aset di Arus Kas berlaku, keputusan 17 Desember 2026). **Diperbarui 14 dan 17 Desember 2026 (PR 413):** susunan penjualan aset pada Arus Kas (6.4) dan peninjauan golden (5.4, 6.3) diputuskan pemilik produk merujuk IAS 7/PSAK 2 dan IAS 1/PSAK 1 (hasil pelepasan di investasi, pengaruh kurs terhadap kas terpisah, hanya bila akun berkategori); butir ini tidak lagi menunggu akuntan, tetapi peninjauan akuntan tetap disarankan. Task 4.5 (banding dengan baseline) **tidak berlaku sekarang karena produksi kosong** (keputusan pemilik produk 14 Desember 2026; preseden Fase 2 Task 1.3): dikerjakan bila produksi sudah berisi data | Operator, akuntan | Fase 5 Task 4.5, checkpoint 12 | Ya untuk pengisian kategori; peninjauan akuntan disarankan |
| 7 | **Fase 6 Task 7.** Satu siklus tutup bulan penuh di staging bersama akuntan: isi kurs `closing`, pemeriksaan, revaluasi, soft close, hard close, buka kembali, tutup lagi; petakan peran `unrealized_fx_gain`, `unrealized_fx_loss`, `retained_earnings` (D-24); ukur waktu pemeriksaan penutupan (Requirement 10.1, target 60 detik). Termasuk **Task 11 dampak harga pokok**: akuntan meninjau di staging jurnal Delivery Note, Purchase Receipt, dan Stock Entry pada tanggal dokumen serta penyusutan pada `schedule_date` (catch-up, scrap, penyesuaian aset), terutama efeknya pada harga pokok dan periode yang sudah ditutup | Operator, akuntan | Fase 6 Task 7 dan 11 | Ya |
| 8 | ~~**U-FP-18:** tanggal dan nomor Faktur Pajak pengganti~~ **DITUTUP 14 Desember 2026 (PR 412):** diputuskan pemilik produk dengan merujuk aturan DJP (PER-11/PJ/2025, dari sumber sekunder DDTC/Ortax; teks resmi belum dibaca langsung) dan praktik Odoo: tanggal pengganti = tanggal pembuatan (bawaan hari ini, tidak sebelum tanggal Faktur Pajak yang diganti, tidak sesudah hari ini); nomor unik dipertahankan dengan peringatan format NSFP di klien; batas waktu tidak divalidasi; masa pajak ikut tanggal faktur (U-FP-19 ditutup). Peninjauan konsultan pajak tetap disarankan sebelum produksi berisi data | Pemilik produk (selesai) | Spek `finance-tax-invoice-issue` | Tidak |
| 9 | **Verifikasi tampilan layar Faktur Pajak di browser** (penerbitan Faktur Pajak Keluaran pada Sales Invoice, pencatatan Faktur Pajak Masukan pada Purchase Invoice, pembatalan dan penggantian, serta Rekap Pajak sisi keluaran dan masukan) dengan izin `issue_tax_invoice` dan `record_tax_invoice`, dan tanpa izin | Operator, pemilik produk | Fase 5 Task 15 dan 16 | Ya |
| 10 | **Kartu, grafik, dan filter tersimpan yang memakai `balance_amount`.** Kolom itu sudah dilepas dari daftar dan penyaring Akun (U-5-48) dan hanya cermin internal; cari Number Card, Chart, dan filter tersimpan yang masih merujuknya (mis. lewat kueri baca pada tabel kartu dan filter) lalu alihkan ke laporan buku besar atau Neraca Saldo, atau catat bahwa tidak ada | Operator | Fase 5 Task 10.3 | Ya |
| 11 | Langkah 18.4 yang berlaku: pemetaan peran akun (langkah 6), kategori arus kas dan cutover pajak (langkah 7), periode dan kurs (langkah 8), scheduler (langkah 9), pemeriksaan tahun `closed` tanpa jurnal (langkah 11), lalu penegakan bertahap (langkah 12: soft close periode terkini dulu, hard close sesudah satu siklus baik) | Operator, akuntan | 18.4 | Ya |

**Keputusan pemilik produk 14 Desember 2026 (jawaban langsung di chat; alasan: produksi tidak berisi data, butir yang menggantung diputuskan merujuk sistem ERP serupa dan standar, bukan menunggu orang):** (a) Fase 4 Task 9.4 (backfill) dan butir 5 di atas **tidak berlaku sekarang** karena tidak ada data lama; dikerjakan bila produksi berisi data; (b) Fase 5 Task 4.5 tidak berlaku sekarang (butir 6); (c) Fase 3 Task 6.6 cukup simulasi yang sudah ada; (d) checkpoint Fase 1 Task 12 ditutup dengan catatan, sama dengan Fase 4 sampai 6 pada 12 Desember (bagian kode terbukti lewat tes dan CI; staging dialihkan ke daftar ini); (e) butir 8 ditutup. Validasi akuntan tetap disarankan sebelum produksi berisi data. Yang tetap nyata: uji MySQL 8 (butir 3 dan 4) dan verifikasi tampilan (butir 9).

Butir 5 sampai 7 dapat dikerjakan satu sesi bersama akuntan. Hasil tiap butir dicatat di decision log sebagai catatan "pascadeploy" bertanggal, bukan menimpa catatan penutupan ini.

---

## Lampiran A — Temuan Audit Kode

Setiap temuan diverifikasi dengan membaca file yang disebut pada 2026-10-18. Temuan bertanda **(verifikasi)** adalah dugaan kuat dari pembacaan kode yang harus dikonfirmasi lewat test pada Fase 0 sebelum dijadikan dasar perubahan.

| ID | Temuan | Bukti |
|---|---|---|
| F-01 | Tidak ada header jurnal; baris GL berpasangan via `against_account_id` (NOT NULL); tidak ada validasi keseimbangan; jurnal ≥3 baris tidak terwakili | `database/migrations/2025_10_26_064210_create_general_ledgers_table.php`; `app/Listeners/Finances/Ledger/PostSalesInvoiceGeneralLedger.php` |
| F-02 | `general_ledgers` memakai `SoftDeletes`; FK `account_id`/`against_account_id` `cascadeOnDelete` (hapus akun menghapus GL); `canDelete()=false` hanya perlindungan UI | migration yang sama; `app/Models/Finances/GeneralLedger.php` |
| F-03 | Pajak tidak dipisah di GL: event membawa satu `totalAmount` (= dasar + pajak) dan sepasang akun | `app/Services/Finances/SalesInvoiceService.php` (~baris 316–335); listener Sales/Purchase Invoice |
| F-04 | Pembatalan dokumen **menghapus-lunak** (soft delete) baris GL dan SLE-nya lewat `update(['deleted_at' => now()])` massal di hook `saving` trait `Submitable`, bukan lewat jurnal pembalik. Update massal via Eloquent builder (`GeneralLedger::where()->update()`) tetap melewati event model, sehingga guard immutability di level model tidak akan menangkapnya. `cancel()` di service (mis. `SalesInvoiceService::cancel`, `PaymentEntryService::cancel`) hanya mengubah status. Jejak audit riwayat hilang dari laporan standar, dan penyesuaian `accounts.balance_amount` saat cancel. **TERKONFIRMASI 2026-11-01** oleh `KnownIssues/CancelSoftDeletesLedgerTest`: Sales Invoice, Payment Entry, dan Stock Entry yang dibatalkan hanya di-soft-delete (tanpa jurnal pembalik); SLE Stock Entry ikut di-soft-delete; `accounts.balance_amount` **tidak** dikoreksi (menyimpang dari GL aktif); `GlPostingStatus` tetap `posted`; `paid_amount` faktur tidak dikembalikan saat Payment Entry dibatalkan (sebelum hotfix; asersi kini di `PaymentEntryCancelTest`). **Koreksi 2026-11-03:** rujukan `SalesInvoiceService::cancel` sebelumnya tertulis ~386; posisi aktual ~604. **Diperbaiki 2026-11-04** untuk bagian `paid_amount` (hotfix `finance-payment-entry-hotfix`); bagian GL (soft-delete tanpa pembalik, Fase 2, D-13) dan `balance_amount` (Fase 2/5) tetap terbuka. | `app/Traits/Submitable.php:98-106`; `SalesInvoiceService::cancel` (~604) |
| F-16 | **TERKONFIRMASI 2026-11-01; DIPERBAIKI Fase 2 Sprint D 2026-11-14** (guard cancel `PostingGateway`, Req 10.5; test kini `Characterization/CancelBeforeQueuedPostingTest`) (bukti awal: `KnownIssues/CancelBeforeQueuedPostingTest`; auditor `finance:audit-gl` mendeteksinya sebagai `canceled_active_gl`). Balapan cancel vs posting asinkron: bila dokumen dibatalkan sebelum job GL di queue dieksekusi, `update` soft-delete di F-04 tidak menemukan baris apa pun, lalu job kemudian memposting GL **aktif** untuk dokumen berstatus `canceled` | `Submitable.php:98-106` + listener queued (`Post*GeneralLedger`) |
| F-05 | Posting tidak seragam: invoice/receipt/DN/aset via queue + `GlPostingStatus`; Payment sinkron dengan `DB::beginTransaction`; Stock Entry sinkron dan mengubah saldo langsung | `app/Providers/EventServiceProvider.php`; `PaymentEntryService::onApproved`; `StockEntryService` (~555–640) |
| F-06 | Akun dipilih dengan `where('account_type', …)->latest()->first()` (stock, SRNB) | `PostPurchaseReceiptGeneralLedger`, `PostPurchaseInvoiceGeneralLedger`, `StockEntryService` |
| F-07 | Kolom uang `double`; banyak *stored generated column* (`*_base_currency`, `basic_amount`, `tax_amount`) | migrations `sales_orders`, `purchase_orders`, `*_items`, `general_ledgers` |
| F-08 | Tidak ada fiscal year/period/penguncian | pencarian `fiscal`, `period_clos`, `is_locked` di `database/migrations` dan `app/` tanpa hasil |
| F-09 | `accounts.balance_amount` diubah langsung (cache dijadikan sumber) | `StockEntryService` (~572–639) |
| F-10 | **TERKONFIRMASI 2026-11-01** (sebelum hotfix, `KnownIssues/PartialPaymentPostsCumulativeAmountTest::test_f10_second_partial_payment_posts_cumulative_amount_instead_of_its_own`; kini dikonversi menjadi test regresi `tests/Feature/Finances/PaymentEntryPartialPaymentTest.php::test_each_partial_payment_posts_its_own_amount`, yang menegaskan 300.000): pembayaran 400.000 lalu 300.000 menghasilkan GL pembayaran kedua 700.000 (total debit kas 1.100.000 untuk pembayaran 700.000); saldo faktur benar, hanya GL yang berlebih. GL Payment memposting `$paymentable->paid_amount` setelah event `PaymentApplied` mengisinya dengan total kumulatif, bukan jumlah pembayaran ini → pembayaran parsial kedua berpotensi mem-posting jumlah kumulatif. **Diperbaiki 2026-11-04** (hotfix `finance-payment-entry-hotfix`). F-11 (FX, temuan terpisah) tetap terbuka (Fase 4). | `PaymentEntryService::onApproved`; `app/Listeners/Finances/Payment/UpdatePaymentableStatus.php` |
| F-11 | Payment Entry 1:1 ke satu dokumen (`paymentable_*`); GL pembayaran tidak memperhitungkan `exchange_rate` / selisih kurs. **Bagian FX TERKONFIRMASI 2026-11-01** (`KnownIssues/ForeignCurrencyPaymentPostingTest`): pembayaran 100 pada kurs 15.000 memposting 100 (mata uang dokumen), bukan `base_paid_amount` 1.500.000, dan tidak ada baris selisih kurs | `PaymentEntryService`; migration `payment_entries` |
| F-12 | Skema tabel model `DataTable` sebagian **dibentuk saat runtime**: `initPermissions()` (dipanggil `PermissionSeeder`) menambah kolom `is_example`, `code`, `have_transactions`, kolom Submitable, dan kolom tree (`parent_id`, `lft`, `rgt`, `depth`) bila belum ada — dan di lingkungan lokal **menghapus** kolom Submitable pada model non-submitable serta kolom tree pada model non-tree. Jadi `accounts.parent_id/lft/rgt/depth/have_transactions` tidak ada di migration `create_accounts_table`; demikian pula `general_ledgers.is_example`, `code` (unik), dan `have_transactions` tidak ada di migration `create_general_ledgers_table`. Konsekuensi: kolom wajib untuk tabel jurnal harus dideklarasikan eksplisit di migration (jangan bergantung pada `initPermissions`), dan Fase 1 harus menguji perilaku `initPermissions` terhadap model jurnal baru. **Koreksi 2026-11-03** (uraian sebelumnya menyatakan semua penghapusan hanya terjadi di lokal): penghapusan `have_transactions` pada model **submitable** berlaku di **semua lingkungan** (`DataTable.php:648-652`); hanya dua penghapusan lainnya yang dibatasi `app()->isLocal()`. `initPermissions()` juga **diperiksa pada setiap deploy** staging dan produksi (kolom dihapus bila ada, jadi penghapusan efektif sekali; mengandaikan `APP_ENV` di sana bukan `local`: staging dikonfirmasi `staging` pada 2026-11-04, produksi belum dikonfirmasi) karena `PermissionSeeder` tetap dijalankan tiap deploy lewat daftar seeder per kelas di skrip deploy (sejak 17 Desember 2026 seed penuh `db:seed --force` hanya pada deploy pertama atau database kosong; bagian seed kini sekitar baris 57-77 di `.scripts/deploy-staging.sh` dan `.scripts/deploy-production.sh`; dipanggil dari `.github/workflows/deploy-cpanel.yml` lewat `.scripts/deploy.sh`), dan `database/seeders/DatabaseSeeder.php:13` memanggil `PermissionSeeder`. Rincian: `finance-audit-report.md` Bagian 1 | `app/Traits/DataTable.php` (~546–753), `database/seeders/PermissionSeeder.php:139`, `app/Traits/TreeView.php` |
| F-13 | `currencies` tanpa minor unit/numeric code; `Currency::convertMoney` hanya perkalian | `0001_01_01_000000_create_currencies_table.php`; `app/Models/Core/Currency.php` |
| F-14 | `taxes` hanya `name`+`rate` (sudah dibahas spec DPP, Requirement 4) | `2025_07_27_092413_create_taxes_table.php`; `.kiro/specs/dpp-discount-and-tax-compliance` |
| F-15 | `GeneralLedger::creating` membuat `code` series (`GL-@[iiii]/@[yy]`) **per baris**, bukan per jurnal | `app/Models/Finances/GeneralLedger.php` |
| F-17 | Kolom hitung pajak item invoice adalah *stored generated column* dengan faktor DPP `11/12` **tetap untuk semua jenis pajak**: `dpp_amount = (basic_amount − discount_amount) × 11/12`, `tax_amount = dpp_amount × tax_rate / 100` (Purchase Invoice menambah `amount = basic_amount + tax_amount`). PPh atau pajak lain ikut dikalikan 11/12 dan ditambahkan ke total. Data contoh memakai PPN `rate = 11`, sehingga tarif efektif ≈ 10,08%. Requirement 4 spec DPP (kolom `category`/`behavior`/`use_dpp_nilai_lain`) belum diimplementasi | `database/migrations/2026_07_18_121525_*`, `2026_07_18_122005_*`, `2026_08_18_155751_*`, `2026_08_18_155754_*`; `database/seeders/ExampleDataSeeder.php`; `.kiro/specs/dpp-discount-and-tax-compliance/tasks.md` (Task 11) |
| F-18 | Listener posting invoice tidak mengisi `partyable_*` pada baris GL, sehingga buku besar pembantu per pihak tidak dapat diturunkan dari ledger | `PostSalesInvoiceGeneralLedger`, `PostPurchaseInvoiceGeneralLedger` |
| F-19 | `transaction_date` GL invoice = `now()` saat approve, bukan tanggal dokumen (`date`); periode ledger dapat berbeda dari periode dokumen (diperbaiki untuk invoice 4 Desember 2026 dan untuk Delivery Note, Purchase Receipt, Stock Entry, penyusutan, scrap, dan penyesuaian aset 12 Desember 2026) | `SalesInvoiceService` (~327), `PurchaseInvoiceService` (~351) |

## Lampiran B — Titik Posting GL yang Ada (cakupan refactor Fase 2)

| # | Dokumen | Pemicu | Mode saat ini |
|---|---|---|---|
| 1 | Sales Invoice | `SalesInvoiceService::onApproved` → `SalesInvoiceGeneralLedgerPostingRequested` | Queue |
| 2 | Purchase Invoice | `PurchaseInvoiceService` → `PurchaseInvoiceGeneralLedgerPostingRequested` | Queue |
| 3 | Purchase Receipt | `PurchaseReceiptService` → `PurchaseReceiptGeneralLedgerPostingRequested` | Queue |
| 4 | Delivery Note | `DeliveryNoteService` → `DeliveryNoteGeneralLedgerPostingRequested` | Queue |
| 5 | Payment Entry | `PaymentEntryService::onApproved` | Sinkron inline |
| 6 | Stock Entry | `StockEntryService` | Sinkron inline + ubah `balance_amount` |
| 7 | Depresiasi aset | `AssetDepreciationDue` → `PostDepreciationEntry` | Queue |
| 8 | Scrap aset | `AssetScrapped` → `PostScrapWriteOff` | Queue |
| 9 | Penyesuaian nilai aset | `AssetValueAdjustmentApproved` → `PostValueAdjustmentEntry` | Queue |
| 10 | Disposal gain/loss aset (rental) | `PostAssetDisposalGainLoss` | Queue |

Retry manual untuk titik 1–4 dan 7–9 melalui `GlPostingStatusController::retry`.
