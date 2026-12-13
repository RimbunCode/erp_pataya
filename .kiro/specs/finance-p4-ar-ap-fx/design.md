# Design Document: Finance P4 — AR/AP, Payment Allocation, FX

## Overview

Fase 4 menambah tiga kemampuan di atas ledger Fase 1–3:

1. **FX Engine**: `exchange_rates` bertipe + `ExchangeRateService`/`FxEngine` yang mengembalikan konversi *beserta penjelasannya*.
2. **Sub-ledger AR/AP**: baris jurnal piutang/utang membawa pihak (F-18) sehingga saldo per pihak/dokumen diturunkan dari ledger, bukan tabel terpisah.
3. **Payment Allocation N:M** + rule `payment_settlement` yang menghasilkan jurnal pelunasan dari alokasi *pembayaran ini* dan mengakui **realized FX**.

Prinsip: alokasi adalah *catatan pencocokan* (matching), bukan sumber uang; sumber uang tetap jurnal. Kolom `paid_amount` pada invoice dipertahankan sebagai turunan yang direkonsiliasi agar laporan/UI lama tidak berubah. Perubahan perilaku jurnal pembayaran dilindungi sakelar `finance_payment_allocation_enabled` (default mati) di atas mode Posting Engine Fase 2.

Fakta kode yang mendasari desain:

| Fakta | Dampak desain |
|---|---|
| `PaymentEntryService::onApproved` mengunci `paymentable`, membagi `paid_amount` ke `payment_schedules` (loop), memicu `PaymentApplied`, lalu memposting GL sinkron dengan `$paymentable->paid_amount` setelah listener memperbaruinya | Distribusi termin dipertahankan; sumber jumlah jurnal dipindah ke alokasi (menghilangkan F-10 secara struktural) |
| `UpdatePaymentableStatus` (listener sinkron) mengubah `paid_amount` dan status invoice | Tetap dipakai; dipanggil per alokasi |
| Invoice: `outstanding_amount` & `*_base_currency` adalah kolom generated berbasis kurs invoice | Tidak diubah; nilai dasar kas aktual disimpan pada alokasi |
| `payment_entries.exchange_rate` default 0 dan `PaymentEntryService::fillRelations` memaksa 1 bila mata uang = dasar | Jejak kurs baru menambah tipe/tanggal/sumber; default 0 ditangani |
| Mata uang dasar = setting umum `default_currency_id` | `FxEngine` membaca setting yang sama |
| Retur = invoice dengan `return_against_id` | Alokasi `credit_note` menggunakan hubungan ini |

## Architecture

```mermaid
flowchart TD
    UI["Form Payment Entry<br/>(pilih pihak → invoice terbuka → alokasi)"] --> PES
    subgraph PAY["Payment (Finances)"]
        PES["PaymentEntryService<br/>onApproved()"]
        PAS["PaymentAllocationService<br/>validasi • buat • balik"]
        PES --> PAS
        PAS -->|per alokasi| EVT["PaymentApplied → UpdatePaymentableStatus<br/>(paid_amount, status, termin) — EXISTING"]
    end
    PAS --> CTX["PaymentPostingContextFactory<br/>PostingContext{allocations, fx}"]
    subgraph FX["FX Engine"]
        ERS["ExchangeRateService"]
        FXE["FxEngine"]
        ER[("exchange_rates")]
        PRV["ExchangeRateProvider<br/>Manual / CSV"]
        ERS --> ER
        FXE --> ERS
        PRV --> ER
    end
    PES --> FXE
    CTX --> PE["Posting Engine (Fase 2)<br/>rule payment_settlement"]
    PE --> JS["JournalService"]
    JS --> GL[("general_ledgers<br/>+ partyable + foreign_*")]
    GL --> PLS["PartyLedgerService<br/>balance / statement (Task 5)<br/>openItems (Task 6)"]
    PA[("payment_allocations")] -->|openItems| PLS
    REC["finance:reconcile-subledger"] --> PLS
    REC --> GL
```

## Components and Interfaces

### Struktur file

```text
app/Services/Finances/Currency/
├── ExchangeRateService.php          get(from,to,date,type)
├── FxEngine.php                     convert(...) → FxConversion
├── FxConversion.php                 (readonly DTO)
├── Providers/{ExchangeRateProvider.php (interface), ManualProvider.php, CsvImportProvider.php}
└── Exceptions/NoExchangeRateException.php
app/Services/Finances/Settlement/
├── PaymentAllocationService.php     allocate / reverse / applyAdvance / allocateCredit / autoAllocateCreditNote / reverseAllocation
├── PartyLedgerService.php           balance / statement (Task 5); openItems (Task 6)
├── ControlAccountSet.php            himpunan akun kontrol (satu titik kode; dipakai PartyLedgerService dan backfill party)
└── SettlementCalculator.php         murni: hitung base & realized FX per alokasi (DTO SettlementAmounts)
app/Services/Finances/Settlement/{AllocationBackfillService,SubledgerReconciliationService}.php   pemindahan data lama dan rekonsiliasi (Task 9)
app/Services/Finances/Settlement/{ReturnCreditAudit,ReturnCreditAssessment}.php                 daftar dan hasil penilaian retur tanpa nota kredit (Task 9)
app/Services/Finances/Settlement/{SettlementReadiness,VerifiedSettlementReadiness}.php          syarat aktivasi sakelar (Task 9)
app/Services/Finances/Settlement/AllocationInput.php          satu baris permintaan alokasi
app/Services/Finances/Settlement/PartyLineBackfillService.php   satu-satunya jalur tulis backfill partyable_* pada general_ledgers
app/Services/Finances/Settlement/PartyLineBackfillLog.php       berkas catatan baris yang diubah backfill (keputusan D)
app/Services/Finances/Settlement/PaymentPartyOwnership.php      aturan pihak Payment Entry = pemilik invoice dan pengisian pihak (keputusan B, R-1, R-2, K-2)
app/Services/Finances/AccountTypeLock.php                        kunci account_type akun yang sudah dipakai (keputusan R-4)
app/Services/Finances/Accounting/PaymentEntryPostingContextFactory.php   (diperluas dari Fase 2)
app/Services/Finances/Posting/Rules/PaymentSettlementRule.php
app/Services/Finances/Posting/Rules/AllocationReclassRule.php      jurnal pemakaian uang muka dan selisih kurs nota kredit (Task 8)
app/Services/Finances/Accounting/AllocationReclassPoster.php       posting dan posting key jurnal reklasifikasi (Task 8)
app/Models/Finances/{ExchangeRate.php, PaymentAllocation.php}
app/Console/Commands/Finances/{ReconcileSubledgerCommand,BackfillAllocationsCommand,BackfillPartyLinesCommand,ImportExchangeRatesCommand}.php
resources/js/Pages/Finances/{ExchangeRates/*, PaymentEntries/* (diubah)}
```

### `ExchangeRateService` dan `FxEngine`

```php
final class ExchangeRateService {
    public function get(string $from, string $to, CarbonInterface $date, RateType $type): ExchangeRate; // throws NoExchangeRateException
}

final readonly class FxConversion {
    public function __construct(
        public string $amount,            // hasil, desimal string, dibulatkan ke minor unit tujuan
        public string $rate,              // desimal string
        public RateType $rateType,
        public CarbonInterface $rateDate,
        public string $source,
        public bool $inverse,
        public string $from, public string $to,
    ) {}
}

final class FxEngine {
    public function convert(float|string $amount, string $from, string $to, CarbonInterface $date, RateType $type): FxConversion;
    public function baseCurrency(): string;   // setting umum default_currency_id
}
```

Aturan pencarian: tanggal tepat → kurs ≤ tanggal terdekat dalam `finance_fx_max_age_days` → `NoExchangeRateException`. Kebalikan (`1/rate`) bila `finance_fx_allow_inverse`; bilangan dihitung dengan skala 8 digit dan ditandai `inverse`. Aritmetika perkalian/pembagian memakai bilangan bulat skala (rate × 10⁸) untuk menghindari drift `float`.

### `SettlementCalculator` (murni)

Input per alokasi: `allocated_invoice_amount` (mata uang invoice), `invoice_rate`, `payment_amount`, `payment_rate`, mata uang invoice/pembayaran/dasar, arah (`receive`/`pay`), `minorUnit`. Output: `base_at_invoice_rate`, `base_at_payment_rate`, `realized_fx` bertanda.

Kasus yang didukung (tiga mata uang berbeda ditolak). Kurs sisi mata uang dasar selalu disimpan 1; bila mata uang invoice dan pembayaran sama, `payment_amount` wajib sama dengan `allocated`; `base_at_*` dibulatkan HALF_UP ke minor unit dasar (maksimum 4) dan `realized_fx` adalah selisih keduanya sesudah dibulatkan:

| Invoice | Pembayaran | `base_at_invoice` | `base_at_payment` |
|---|---|---|---|
| Dasar | Dasar | `allocated` | `payment_amount` (= `allocated`) |
| USD | USD | `allocated × invoice_rate` | `allocated × payment_rate` |
| USD | Dasar (bank mengonversi) | `allocated × invoice_rate` | `payment_amount` (kas dasar aktual alokasi ini) |
| Dasar | USD | **ditolak** (mata uang invoice dasar, pembayaran asing — Q-P4-1) | |

`realized_fx = base_at_payment − base_at_invoice` untuk `receive` (positif = untung); untuk `pay` tanda dibalik (utang bernilai dasar lebih besar dari yang dibayar = untung): `realized_fx = base_at_invoice − base_at_payment`. Keduanya dibulatkan ke minor unit dasar.

### `PaymentAllocationService`

Diimplementasikan di Task 6 (4 Desember 2026):

```php
final class PaymentAllocationService {
    public function allocatePaymentable(PaymentEntry $payment, Closure $approve): Collection; // alur satu-paymentable (Req. 5.4)
    /** @param list<AllocationInput> $inputs */
    public function allocate(PaymentEntry $payment, array $inputs, Closure $approve): Collection; // PE tanpa paymentable (Req. 5.2)
    public function reverse(PaymentEntry $payment, ?CarbonInterface $effectiveDate = null, ?array $documents = null): void; // saat cancel; $documents = hasil lockDocuments()
    public function lockDocuments(PaymentEntry $payment): array;                  // dokumen dikunci sebelum PE
    public function assertDocumentNotAllocated(Model $document): void;            // dipakai cancel invoice (K-1)
    public function reverseReturnCredits(Model $return): void;                     // cancel retur, sebelum pemeriksaan di atas (D1)
    public function assertReturnCreditNotRefused(Model $return): void;             // sebelum efek persetujuan retur (D3)
    // Task 8
    public function autoAllocateCreditNote(Model $return): ?PaymentAllocation;     // saat retur disetujui (Req. 6.1)
    public function allocateCredit(Model $creditNote, array $inputs): Collection;  // kredit terbuka retur (Req. 6.2)
    public function applyAdvance(PaymentEntry $payment, array $inputs): Collection; // uang muka (Req. 5.8)
    public function reverseAllocation(PaymentAllocation $allocation, ?CarbonInterface $effectiveDate = null): void;
}
```

Kedua jalur alokasi hanya berlaku sebagai bagian persetujuan (Req. 5.7, 12.4): pemanggil menyerahkan langkah persetujuannya (`$approve`) yang dijalankan di transaksi yang sama sesudah alokasi diterapkan, dan wajib menjadikan Payment Entry `paid` (satu-satunya keadaan yang punya jalur pembalikan lewat `cancel`); bila tidak, `LogicException` menggulung seluruhnya. `paid_amount` dokumen hanya bertambah sebesar yang dialokasikan dan dikurangi sebesar itu saat dibalik, sehingga `paid_amount` = Σ alokasi aktif `invoice` dan `advance_application` untuk data baru, dan `credited_amount` = Σ alokasi aktif `credit_note` pada faktur tujuan maupun retur sumbernya (Req. 5.6, 9.1b). Distribusi termin dan `PaymentApplied` dipindahkan dari `PaymentEntryService`. `onApproved` memakai `allocate()` dengan daftar kosong untuk pembayaran tanpa dokumen (uang muka murni); baris alokasi dari form (Task 10) disimpan pada draft dan diterapkan lewat jalur yang sama (lihat "Antarmuka (Task 10)").

- **Kunci:** dokumen lebih dulu (urut jenis lalu id), baru Payment Entry dan baris alokasi; berlaku juga untuk pembatalan Payment Entry dan pembatalan invoice. Sisa dokumen = `amount − max(paid_amount, Σ alokasi aktif selain credit_note) − credited_amount`, tidak pernah negatif; `paid_amount` dan `credited_amount` dibaca dari baris terkunci, jumlah alokasi dibaca tanpa kunci (pembacaan berkunci atas rentang kosong memasang gap lock yang membuat persetujuan dokumen berbeda saling deadlock di MySQL). Sejak Task 8 nota kredit tidak dibaca dari tabel alokasi untuk menghitung sisa: nilainya ada di `credited_amount` baris terkunci, sehingga dua transaksi tidak dapat memakai sisa yang sama (menutup syarat M-2 tanpa gap lock). Tes konkurensi MySQL belum dijalankan. Pada pembatalan Payment Entry tanpa `paymentable`, daftar dokumen dibaca tanpa kunci, dokumen dikunci, lalu baris alokasi dibaca berkunci; bila muncul dokumen yang belum terkunci pembatalan ditolak (`allocations_changed`). Jadwal pembayaran dibaca berkunci karena snapshot transaksi dapat lebih tua daripada kunci dokumen. `reverseReturnCredits()` membaca berkunci `payment_allocations` menurut sumber walau retur itu tidak punya kredit (kasus yang paling umum), yaitu pembacaan berkunci atas rentang kosong dengan pola gap lock yang diperingatkan di atas; belum diuji di MySQL.
- **Alur satu-`paymentable`:** menolak PE yang bukan draft/menunggu persetujuan atau sudah punya alokasi aktif; dokumen draft/menunggu persetujuan/ditolak/dibatalkan; arah salah (tagihan maupun pengembalian dana retur, R2); pihak yang bukan pemilik (aturan keputusan B; pihak kosong sudah diisi `onApproved` lebih dulu bila aman, K-2); mata uang berbeda dari invoice (K-1); jumlah tidak positif; jumlah di atas sisa (toleransi 0,005 seperti form; juga refund di atas nilai retur); dan dokumen tanpa sisa (K-1, K-5). Penolakan ini berlaku langsung tanpa sakelar (K-1). Alokasi = `min(paid_amount, sisa)`; kelebihan dalam toleransi tetap tak teralokasi pada PE. `UpdatePaymentableStatus` membandingkan total terbayar dengan `amount` pada 4 desimal (skala alokasi). `allocated_at` = hari perusahaan dari tanggal PE; `journal_id` diisi sesudah jurnal pembayaran diposting (Task 7).
- **Alokasi eksplisit:** hanya selagi sakelar nyala (D2, 4 Desember 2026; selagi mati `allocate()` menolak dengan galat validasi). `PaymentEntryService::onApproved` menyerahkan pembayaran tanpa dokumen ke `allocate()` dengan daftar kosong, sesudah mengunci Payment Entry, memastikannya masih draft atau menunggu persetujuan (selain itu diabaikan) dan dokumennya tidak berubah (`paymentable_changed`); daftar kosong menyetujui pembayaran seluruhnya sebagai uang muka dengan jurnal `settlement` (keputusan 4 Desember 2026). Pihak kosong atau tidak serasi ditolak (`advance_party_required`, `advance_party_direction`). Seluruh baris divalidasi sebelum ada yang ditulis; jumlah > 0, maksimum 4 desimal, tanpa notasi ilmiah; dokumen tidak ganda; pihak wajib terbukti sama; dokumen retur ditolak; Σ `payment_amount` (termasuk alokasi yang sudah ada) ≤ `paid_amount`; invoice valas yang dibayar mata uang dasar wajib mengisi `payment_amount`.
- **Pembalikan:** `reverse()` mengurangi tiap dokumen persis sebesar Σ alokasi aktifnya dan menandainya `reversed` dengan `reversed_at` = hari pembatalan. Status dokumen sesudahnya memakai `PaymentStatusResolver` (4 desimal, K-5), aturan yang sama dengan `UpdatePaymentableStatus`. Payment Entry lama berstatus `paid` tanpa baris alokasi (sebelum backfill) dibalik dari `paid_amount`-nya. Payment Entry yang tidak pernah diterapkan tidak mengubah apa pun.
- **Immutability (Req. 5.7):** model `PaymentAllocation` menolak mass assignment (`$guarded = ['*']`), penghapusan, dan update apa pun selain `active` → `reversed` beserta `reversed_at`, dan (Task 7) pengisian `journal_id` yang masih kosong pada alokasi aktif. Hanya `PaymentAllocationService` yang menulis tabelnya (tes arsitektur `PaymentAllocationWriteAllowlistTest`). Payment Entry dan invoice sengaja tidak punya relasi `hasMany`/`morphMany` ke model ini agar `amend()` tidak menyalin alokasi.

### Konteks dan rule `payment_settlement`

`PostingContext` untuk Payment membawa `allocations: list<AllocationLine>` (ekstensi opsional kompatibel mundur seperti `taxComponents`), tiap baris: `documentType`, `documentId`, `controlRole`, `baseAtInvoice`, `baseAtPayment`, `realizedFx`, `roundingAdjustment`, `foreign` (`ForeignAmount` pada kurs invoice), `party`, `reference`. Rule:

| Arah | Debit | Kredit |
|---|---|---|
| `receive` | kas/bank (`payment.debit`, override akun pembayaran) = Σ `base_at_payment` + uang muka; `fx_loss` bila rugi | `receivable` per alokasi = `base_at_invoice` (party + referensi invoice, kolom asing terisi); `customer_advance` = uang muka; `fx_gain` bila untung |
| `pay` | `payable` per alokasi = `base_at_invoice`; `supplier_advance` = uang muka; `fx_loss` bila rugi | kas/bank (`payment.credit`) = Σ `base_at_payment` + uang muka; `fx_gain` bila untung |

Kelebihan bayar tak teralokasi pada pembayaran beralokasi dialihkan ke `payment_difference` bila receh (≤ 0,005 mata uang pembayaran) atau nilai dasarnya ≤ `finance_payment_tolerance` (default 0, maks 1.000; keputusan 4 Desember 2026: A4, A5). Jurnal dikirim sebagai satu `RoleJournalDraft` `purpose = settlement`; seimbang karena `realized_fx` adalah selisih tepat.

**Implementasi Task 7 (4 Desember 2026).**

- **Jalur:** `PaymentEntryService::onApproved` → `PaymentAllocationService` (membaca sakelar sekali per persetujuan dan meneruskannya ke `$approve`) → `PaymentEntryLedgerPoster::post($payment, $settlement)` → `PostingGateway` → `PaymentEntryPostingContextFactory::forApproval` → `PaymentEntryRule`; konteks berbendera `settlement` diteruskan ke `PaymentSettlementRule`. Sakelar mati: konteks dan jurnal Fase 2 (`purpose = default`). Poster menolak pembayaran yang sudah punya jurnal dengan `purpose` yang lain (P-6 lintas posisi sakelar). Pembatalan tetap mengikuti Fase 2 (D-13).
- **Sumber angka:** hanya alokasi `invoice` aktif milik pembayaran itu; pratinjau draft ber-`paymentable` memakai `previewPaymentable()` (tanpa menulis), dan penolakannya tampil sebagai pesan di panel akun.
- **Baris:** satu baris akun kontrol per alokasi (`RoleLine::$groupKey` mencegah penggabungan), berpihak, keterangan = kode dokumen (U-7-4); baris valas = `allocated × invoice_rate` dengan `foreign_*`. `fx_gain` = Σ untung dan `fx_loss` = Σ rugi, tidak saling dihapuskan. Baris kas = Σ `base_at_payment` + uang muka + selisih kecil, tanpa `foreign_*` (U-7-8; dibahas lagi sebagai prasyarat Fase 6).
- **Tak teralokasi:** `paid_amount − Σ payment_amount` pada kurs pembayaran. Bila ada alokasi dan sisanya ≤ `PaymentAllocationService::ROUNDING_TOLERANCE` (0,005, diukur dalam mata uang pembayaran, tanpa melihat toleransi dan pihak; A4) atau nilai dasarnya ≤ `finance_payment_tolerance`: `payment_difference` (tanpa pihak; hanya kelebihan bayar, U-7-2). Selain itu uang muka pada akun `customer_advance`/`supplier_advance` (berpihak, `foreign_*` pada kurs pembayaran); ditolak bila tanpa pihak atau jenis pihak tidak serasi dengan arah (U-7-7). Sisa bernilai dasar nol tidak dibuatkan baris.
- **Penyerapan pelunasan terakhir (Requirement 7.9):** berlaku saat sakelar nyala, invoice valas, dan alokasi menghabiskan sisa. `base_at_invoice` = nilai dasar invoice di buku besar (`PartyLedgerService::documentBalance`, dengan tanda arah) dikurangi Σ `base_at_invoice` alokasi aktif sebelumnya; `realized_fx` dihitung ulang darinya dan keduanya disimpan pada alokasi. Di jurnal, selisih terhadap `allocated × invoice_rate` menjadi baris tersendiri tanpa `foreign_*` pada akun yang sama, sehingga validasi asing × kurs (Requirement 3.4) tidak dilonggarkan. Ditolak bila riwayat alokasi tidak sama dengan total terbayar, atau selisihnya lebih dari (jumlah alokasi sebelumnya + 3) minor unit (U-7-9).
- **Riwayat campuran (Requirement 7.10, A1):** `Settlement\MixedSettlementHistory::invoices(?Model $document, ?string $exceptPaymentId, bool $locked)` adalah satu-satunya pemeriksaan: invoice valas (mata uang terisi dan berbeda dari dasar) dengan alokasi aktif yang `journal_id`-nya tidak menunjuk jurnal ber-`posting_key` persis `{PaymentEntry}:{id pembayaran alokasi}:settlement`. Hasilnya `type`, `id`, `code`, `payments` per invoice, termasuk yang sudah lunas (Q-T7-1). Tanpa `$document`, alokasi dibaca per 500 baris (`chunkById`) sehingga yang ditahan di memori hanya hasilnya. `PaymentAllocationService::assertHistoryNotMixed()` memanggilnya pada kedua jalur alokasi (dan pratinjau) hanya saat sakelar nyala, sebelum nilai dihitung; galat `settlement_history_mixed` pada `paymentable` atau `allocations.{n}.document`. Dibaca tanpa kunci; diulang berkunci hanya bila Σ alokasi aktif ≠ `paid_amount` dokumen terkunci (alasan gap lock sama seperti penyerapan). Pembacaan berkunci hanya mengunci baris `payment_allocations` invoice itu (urutan: dokumen, Payment Entry, alokasi), tanpa join dan tanpa `ORDER BY`; mata uang dan kode invoice diambil dari model terkunci, kode pembayaran dan `posting_key` dibaca tanpa kunci. Satu pengecualian: jurnal yang ditunjuk alokasi tetapi belum terlihat di snapshot dibaca berkunci lewat primary key, supaya alokasi sah tidak terbaca campuran (`posting_key` tidak pernah berubah, jadi jurnal yang terlihat selalu cukup). SQLite tidak punya kunci baris dan snapshot MySQL, jadi tes hanya membuktikan bentuk query dan cabang pengecualiannya; perilaku kunci di MySQL belum diverifikasi. Celah sempit yang tersisa: snapshot lama dengan jumlah yang kebetulan sama (pembatalan dan pencatatan ulang senilai sama di antara awal snapshot dan kunci dokumen). Pembayaran lama tanpa baris alokasi tidak terlihat sampai backfill (Task 9); selama itu pelunasan terakhirnya tetap ditolak `settlement_history_incomplete`, dan aktivasi sakelar wajib dihalangi lebih dulu oleh pemeriksaan pembayaran belum dipindahkan (Requirement 12.2c), sebelum hasil fungsi ini dipakai. Jalan keluar (batalkan lalu catat ulang) mengikuti aturan periode fiskal biasa: bila `enforce_fiscal_period` aktif dan periode tanggal lama sudah ditutup, pencatatan ulang pada tanggal itu ditolak.
- **Sakelar:** `finance_settings.payment_allocation_enabled` dan `payment_tolerance` (kolom internal), `PaymentSettlementSwitch`, perintah `finance:payment-allocation` (satu-satunya jalur operator, U-7-3). Batas toleransi 0 s.d. 1.000 dijaga hook `saving` model `FinanceSetting` (A5); update lewat query builder melewati penjaga itu dan tidak dipakai. Menyalakan diperiksa `SettingsService::updateInternal()` terhadap `SettlementReadiness`; implementasinya `VerifiedSettlementReadiness` (Task 9, lihat "Backfill, rekonsiliasi, dan kesiapan sakelar") yang memeriksa rekonsiliasi, backfill, pembayaran belum dipindahkan, riwayat campuran, dan retur (Requirement 12.2).
- **Alokasi:** `journal_id` diisi `PaymentAllocationService::attachJournal()` sesudah posting (kedua posisi sakelar, U-7-5); jurnal yang `source_type`/`source_id`-nya bukan Payment Entry itu ditolak (`LogicException`).
- **Pencatatan akun:** `PaymentEntryPostedAccountRecorder` mencatat akun uang muka sebagai akun sisi pihak bila jurnal pelunasan tidak punya alokasi; pembayaran beralokasi (termasuk yang sebagian uang muka) tetap mencatat piutang/utang.

Retur: alokasi `credit_note` hanya menghasilkan baris `fx_*` bila kurs retur ≠ kurs invoice asal; jurnal retur tetap dari Fase 2.

Uang muka dialokasikan kemudian: jurnal reklasifikasi `purpose = advance_application`: Debit `customer_advance`, Kredit `receivable` (penjualan); Debit `payable`, Kredit `supplier_advance` (pembelian).

### Retur, uang muka, dan pengembalian dana (Task 8; 4 Desember 2026)

- **Arah pengembalian dana (R2, kedua posisi sakelar).** Akar masalah T-3: `PaymentEntryService::partyColumns` menurunkan jenis pihak dan jenis dokumen dari `payment_type`, sehingga refund retur penjualan (`pay`) disimpan sebagai Supplier/Purchase Invoice. Sekarang jenis dokumen ditentukan `party_type` (`PaymentPartyOwnership::invoiceClass()`, cadangan dari `payment_type` bila kosong), arah yang sah per dokumen dari `paymentTypeFor(class, isReturn)` dan jenis pihaknya dari `partyClassFor()`. `planPaymentable` memeriksa arah untuk semua dokumen. Pengisian pihak otomatis K-2 mencakup refund. Nilai awal form refund dibatasi sisa retur. Jurnal Fase 2 (sakelar mati) tidak diubah rule-nya; saat nyala jurnal pelunasan memakai akun kontrol mengikuti dokumen.
- **Nilai selesai tanpa uang.** Kolom `credited_amount` pada `sales_invoices`, `purchase_invoices`, `payment_schedules`; `outstanding_amount = amount − paid_amount − credited_amount`. Alasan kolom terpisah: Requirement 5.6 dan 9.1(b) melarang kredit masuk `paid_amount`. `PaymentStatusResolver` dan `UpdatePaymentableStatus` menjumlahkan keduanya; view laporan menandai faktur berkredit saja sebagai `sebagian`; `amend` tidak menyalin `credited_amount`.
- **Termin.** `allocateToSchedules` membagikan total uang dari termin tertua, lalu total kredit ke sisa ruang dari yang tertua, dan hanya menulis kolom yang berubah. Dihitung dari total, sehingga pembalikan deterministik (U-8-3).
- **Nota kredit otomatis (Req. 6.1).** Dipanggil dari `onApproved` kedua service invoice sesudah status retur faktur asal ditetapkan, dan dari listener posting GL bila posting masuk antrean (jurnal retur wajib sudah ada). `assertReturnCreditNotRefused()` dipanggil di awal `onApproved` (mengunci retur dan faktur asal, hanya membaca riwayat faktur asal) sehingga retur atas faktur beriwayat campuran juga ditolak saat posting lewat antrean. Di listener, kredit dibuat sesudah transaksi posting disimpan supaya kredit yang ditolak tidak membuang jurnal retur; job gagal (status posting `failed` beserta pesannya) dan aman diulang karena posting idempoten. Tombol ulang di layar belum mendukung Sales Invoice (`GlPostingStatusController::resolveRetryEvent` tidak punya cabangnya; masalah lama). Syarat: sakelar nyala, retur berstatus `returned` dan tercatat di buku besar, faktur asal tagihan terbuka, pihak sama dan tidak kosong, mata uang sama (U-8-4). `assertReturnCreditNotRefused()` juga merencanakan nilai nota kredit dengan fungsi yang sama dengan penulisannya (`creditAmounts()`) dan, bila selisih kursnya tidak nol, me-resolve akun peran yang dipakai (`fx_gain` bila untung, `fx_loss` bila rugi) dengan konteks jurnal nota kredit (D3, Q-T8-1), termasuk selisih receh pembulatan yang diserap sisi faktur asal pada kurs yang sama. Bila kredit menghabiskan faktur asal tetapi tidak menghabiskan retur, nilai sisi faktur asal dibaca dari buku besarnya, sehingga riwayat atau nilai yang tidak cocok (`settlement_history_incomplete`, `invoice_base_mismatch`) juga ditolak saat disetujui pada posting lewat antrean. Keterbatasan: bila kredit menghabiskan retur, pembulatan sisi retur dibaca dari saldo jurnal retur yang belum ada, sehingga yang diperiksa di depan hanya selisih akibat beda kurs. Pada posting langsung kredit dibuat di transaksi persetujuan sehingga akun yang kurang tetap menggulung persetujuan; pada posting lewat antrean job gagal tanpa kredit dan retur itu tertangkap rekonsiliasi serta readiness (D3b). Satu kali per pasangan: ada baris alokasi sumber-retur itu (walau sudah dibalik) berarti dilewati (U-8-5).
- **Kredit ke faktur lain (Req. 6.2).** `allocateCredit()`: pihak dan mata uang sama, tidak melebihi kredit terbuka maupun sisa tujuan. Riwayat campuran diperiksa pada kedua dokumen; faktur valas menyerap selisih pembulatan di kedua ujung bila habis.
- **Jurnal nota kredit.** Hanya bila `realized_fx` ≠ 0: satu baris akun kontrol tanpa nilai asing dan satu baris `fx_gain`/`fx_loss`; sumber jurnal = dokumen retur; posting key `{ReturnClass}:{returnId}:credit_note:{allocationId}`.
- **Pemakaian uang muka (Req. 5.8).** `applyAdvance()`: sakelar nyala, Payment Entry paid berjurnal `settlement`. Uang muka tersedia = saldo akun berperan uang muka pada baris jurnal pembayaran itu dikurangi yang sudah direklasifikasi (selisih `payment_difference` tidak terhitung; uang muka Fase 2 tidak direklasifikasi). Akun dipin ke akun buku besar lewat `PostingContext::$pinnedAccounts` (lapisan resolver `pinned`), sehingga perubahan Posting Profile tidak memindahkan akun. Pemakaian terakhir menghabiskan seluruh sisa nilai dasar uang muka. Baris pembulatan terpisah tanpa nilai asing. Sumber jurnal = Payment Entry, posting key `{PaymentEntry}:{id}:advance_application:{allocationId}`, sehingga pembatalan Payment Entry (D-13) menghapusnya bersama jurnal pelunasan. Akun ambigu ditolak; tanggal = paling akhir di antara hari ini, tanggal pembayaran, tanggal dokumen (U-8-6).
- **Pembalikan.** `reverseAllocation()` untuk `advance_application` dan `credit_note` (bukan `invoice`), pada kedua posisi sakelar: jurnal dibalik lewat `JournalReversalService`, `paid_amount`/`credited_amount`, termin, dan status dipulihkan. Pembatalan retur (D1) memanggil `reverseReturnCredits()` sebelum `assertDocumentNotAllocated()`: dokumen (retur dan faktur tujuan) dikunci urut jenis lalu id, alokasi sumber-retur dibaca berkunci, `credited_amount`, termin, dan status faktur tujuan dipulihkan; jurnal selisih kursnya bersumber retur sehingga di-void hook D-13 (tanpa jurnal pembalik, sama dengan pembatalan pembayaran). Retur yang sudah dikembalikan dananya tetap ditolak sebelum apa pun dibalik. Pembatalan Payment Entry membalik seluruh alokasinya termasuk uang muka (U-8-2). `reverseAllocation()` atas dokumen yang hilang atau terhapus ditolak (`reverse_document_missing`).
- **Sub-ledger.** `openItems` mengurangi faktur tujuan dan kredit terbuka retur dengan nilai alokasi `credit_note` yang berlaku pada `asOf`; `documentBalancesByAccount()` dipakai membaca uang muka. `MixedSettlementHistory` mengenali tautan jurnal per `kind`.
- **Tanpa pemanggil HTTP (keadaan saat Task 8; rutenya ditambahkan Task 10, lihat "Antarmuka (Task 10)").** `allocateCredit`, `applyAdvance`, dan `reverseAllocation` waktu itu belum punya rute. Task 10 wajib memeriksa izin `PaymentAllocation` dan cabang dokumen; alokasi tanpa Payment Entry mengikuti cabang dokumen sumber.
- **Migration `2026_12_04_100003`.** `payment_entry_id` nullable, `source_type`/`source_id` + indeks, `credited_amount`, kolom turunan didefinisikan ulang, view laporan dibuat ulang. Diuji di SQLite dan pada instance MySQL 8.0.45 lokal sementara (lihat Rollout); tetap wajib diuji di MySQL dengan salinan data sebelum deploy, dalam jendela pemeliharaan.

### Backfill, rekonsiliasi, dan kesiapan sakelar (Task 9; 4 Desember 2026)

- **Satu penulis.** Pemindahan data lama menulis hanya lewat `PaymentAllocationService` (`backfillLegacyPayments`, `backfillPaymentJournal`, `backfillReturnCredit`); `AllocationBackfillService` mengatur urutan dan laporan saja. Allowlist `PaymentAllocationWriteAllowlistTest` tidak berubah.
- **`finance:backfill-allocations {--dry-run} {--chunk=500} {--restore-reversed-credits}`.** Urutan: (1) menautkan jurnal pada alokasi `invoice` aktif yang `journal_id`-nya kosong, (2) pembayaran lama per dokumen, (3) retur. Dibaca per kelompok dengan kursor keyset; satu transaksi per dokumen atau retur, sehingga aman diulang sesudah gagal di tengah. Kunci: dokumen urut jenis lalu id, lalu Payment Entry urut id, dibaca ulang sesudah kunci. Berlaku pada kedua posisi sakelar. Data yang tidak dapat dipindahkan tidak membuat perintah gagal; galat tak terduga membuatnya gagal.
- **Pembayaran lama** = Payment Entry paid/approved yang menunjuk dokumen dan tidak punya satu pun baris alokasi (termasuk data contoh, semua cabang). Baris: `legacy = true`, `realized_fx` 0, `allocated_amount` = `payment_amount` = `paid_amount` Payment Entry (jumlah yang dulu ditambahkan ke dokumen, tanpa dipotong). Total terbayar, status, jadwal, dan jurnal tidak disentuh (P-7). Tidak dipindahkan dan dilaporkan: jenis dokumen tidak didukung, dokumen hilang, pembayaran terhapus, jumlah tidak di atas nol, mata uang berbeda (U-9-4), dan jumlah pembayaran melebihi total terbayar dokumen (seluruh dokumen itu). Pesan per alasan menyebut total terbayar dan jumlah pembayaran bila relevan, serta apakah pembatalan menolong. Peringatan (tetap dipindahkan): total terbayar lebih besar dari pembayaran, distribusi termin tidak sama, melebihi nilai dokumen, dokumen terhapus, kurs kosong (U-9-5), jurnal tidak ada atau lebih dari satu, pihak berbeda.
- **`journal_id` dan `allocated_at` baris pindahan** (diminta `tasks.md` agar ditetapkan saat mengerjakan): `journal_id` = jurnal posting milik pembayaran itu sendiri bila tepat satu, sehingga 9.1(c) bisa hijau dan baris `legacy` tetap terhitung "riwayat campuran"; `allocated_at` = hari jurnal itu, cadangan tanggal pembayaran. Alokasi `invoice` yang sudah ada tetapi belum bertaut jurnal ditautkan dengan aturan yang sama (Requirement 5.7).
- **Retur.** Penilaian (`assessReturnCredit`, read-only): sudah punya nota kredit aktif atau belum terposting = bukan urusan; faktur asal hilang/terhapus atau bukan tagihan terbuka = menghalangi; faktur asal tidak bersisa = tidak ada yang perlu; pembayaran lama pada salah satu dokumen belum dipindahkan = menghalangi; pihak atau mata uang berbeda = tidak mungkin (J2); pihak kosong = menghalangi; kredit retur habis = tidak mungkin hanya bila pengembalian dananya terbukti dari alokasi yang masih berlaku, selain itu menghalangi; nota kredit pernah dibalik = menghalangi kecuali J1; riwayat campuran, akun selisih kurs belum dipetakan, atau nilai tidak cocok = menghalangi dengan pesan penolakannya; selain itu dapat dipindahkan sebesar yang terkecil dari sisa faktur asal dan sisa kredit. Penulisannya memakai fungsi yang sama dengan nota kredit otomatis, termasuk jurnal selisih kurs, sehingga `allocated_at` dan tanggal jurnalnya yang paling akhir di antara hari ini dan tanggal faktur asal: `openItems` tanggal lampau tidak berubah. Dry-run mengurangi sendiri nota kredit yang direncanakan dari sisa faktur asal. Keterbatasan dry-run (M-2): untuk retur kedua dan seterusnya atas faktur valas yang sama, bila retur itu menghabiskan sisa faktur asal hanya sesudah nota kredit yang direncanakan, dry-run tidak menyerap selisih pembulatannya; selisih kurs yang diperkirakan bisa berbeda beberapa minor unit, dan penolakan yang bergantung padanya (peran `fx_*` belum dipetakan, nilai buku besar tidak cocok) baru muncul pada jalan nyata, yang hasilnya tetap benar. Simulasi yang tepat harus meneruskan jumlah dan nilai dasar yang direncanakan ke fungsi penulisan nota kredit yang juga dipakai persetujuan, sehingga tidak dikerjakan. Galat tak terduga pada satu retur menyebut retur dan faktur asalnya (M-1).
- **`finance:reconcile-subledger {--as-of=} {--limit=100}`** (read-only; `--limit` 1 s.d. 10.000): (a) per akun kontrol, saldo sub-ledger (K7: seluruh pihak + "tanpa pihak") = seluruh baris aktif buku besar; himpunan akun kontrol yang kosong padahal ada invoice terposting juga pelanggaran (M-5); per pihak, Σ open items = saldo pihak dikurangi bagian di luar sub-ledger (U-9-2). **Bagian di luar sub-ledger** = baris yang jurnalnya bersumber bukan dari Sales Invoice, Purchase Invoice, atau Payment Entry DAN merujuk sumber jurnalnya sendiri (jurnal tanpa sumber: merujuk jurnal itu); baris jurnal faktur/pembayaran yang rujukannya menyimpang, dan baris jurnal lain yang merujuk dokumen lain, tetap dibandingkan. Dihitung satu query berkelompok per pihak untuk semua pihak, dilaporkan pada baris INFO tersendiri, tidak menggagalkan perintah, dan tidak menghalangi aktivasi; (b) `paid_amount` dan `credited_amount` = Σ alokasi aktif, dan alokasi aktif tanpa dokumen tujuan; (c) alokasi aktif berjurnal `posted` milik sumbernya, kecuali nota kredit tanpa selisih kurs; (d) `paid_amount + credited_amount ≤ amount`; (e) retur, dengan yang tidak mungkin dan yang belum terposting sebagai informasi. `--as-of` hanya berlaku untuk (a); yang lain selalu keadaan sekarang. **Toleransi:** dua angka berbeda bila selisih mutlaknya satu minor unit atau lebih (paling halus 4 desimal), dihitung dengan `BigDecimal`; (a) memakai minor unit mata uang dasar, (b) dan (d) memakai minor unit mata uang dokumen. Pelanggaran: kode keluar non-nol dan satu `Log::warning` berisi jumlah saja (U-9-1). Selisih (b) menyebut keadaan dokumen (batal/terhapus) dan, untuk total terbayar yang lebih besar dari alokasinya, apakah masih ada pembayaran lama yang belum dipindahkan; pelanggaran (c) menyebut jalan keluarnya (batalkan pembayaran, atau batalkan retur untuk nota kredit). Teks pelanggaran beserta query labelnya hanya dibentuk untuk contoh yang disimpan (M-3), dan nama pihak hanya dibaca untuk Customer dan Supplier (M-4). Dijadwalkan harian 04.00 `Asia/Jakarta` dengan `withoutOverlapping()`, mengikuti pola jadwal proyek (tidak memakai `onOneServer`). Tidak ada rute HTTP.
- **Readiness** (`VerifiedSettlementReadiness`, menggantikan `UnverifiedSettlementReadiness`): mata uang dasar terisi; rekonsiliasi (a)-(d) hijau sampai tanggal jurnal atau alokasi terjauh; backfill pihak tidak lagi akan mengisi baris (U-9-6); tidak ada pembayaran lama tanpa baris alokasi; `MixedSettlementHistory::invoices()` kosong; tidak ada retur yang menghalangi. Setiap pemeriksaan yang galat menjadi penghalang (gagal-tertutup), tanpa opsi paksa. `notices()` memuat retur yang tidak mungkin (J2); `finance:payment-allocation status` dan `enable` menampilkannya.

### Party pada baris jurnal (Task 5; keputusan 2 Desember 2026, pemilik produk menyetujui)

- **Sumber party (K1):** `SalesInvoicePostingContextFactory` mengisi `PostingContext::$party` dari `customer_id` (`Customer`), `PurchaseInvoicePostingContextFactory` dari `supplier_id` (`Supplier`), dan `PaymentEntryPostingContextFactory` dari `payment_entries.partyable_type`/`partyable_id`. Pabrik membaca kolom, bukan relasi. `RoleLine` mendapat field `party` (parameter opsional terakhir agar `new RoleLine(...)` posisional tetap aman); `SalesInvoiceRule`, `PurchaseInvoiceRule`, termasuk blok retur yang membangun ulang `RoleLine`, WAJIB menyalinnya. `PaymentEntryRule` menempelkan party pada baris lawan kas (`receivable`/`payable`) saja, bukan pada `cash_or_bank`. Tes karakterisasi F-18 (`SalesInvoicePostingTest`, semua baris tanpa `partyable`) dan `PaymentEntryPostingTest` (`partyable` null) bertentangan dengan Requirement 4.1 dan diubah.
- **Penentuan party pada grup baris (K3):** `PostingService::resolveLines` menggabungkan baris berkunci `sisi|akun|versi pajak|fx` (`PostingService.php`, sekitar baris 255-258). Kunci grup TIDAK diubah dan party tidak masuk kunci. Grup yang memuat minimal satu baris berperan `receivable`/`payable` membawa party seluruhnya, tidak bergantung urutan baris (tidak boleh memakai "baris pertama menentukan"). Alasan: hasil posting baru harus sama dengan hasil backfill berbasis akun (K8) agar P-5 benar. Jurnal tanpa party tidak boleh berubah perilakunya (kunci dan jumlah baris identik).
- **Himpunan akun kontrol (K5):** satu kelas tunggal (`App\Services\Finances\Settlement\ControlAccountSet`, method `ids()`: id akun unik terurut, memo per instance) menyediakan himpunan akun kontrol untuk `PartyLedgerService` dan `PartyLineBackfillService`. Isi: gabungan (a) akun peran `receivable`/`payable` (sejak Task 7 juga `customer_advance`/`supplier_advance`, akibat K-4; saldo pihak menjadi neto terhadap uang mukanya) dari semua versi Posting Profile (aktif dan pensiun; peta akun dan aturan bersyarat) dan (b) akun yang tercatat pada dokumen: `sales_invoices.debit_account_id`, `purchase_invoices.credit_account_id` (ditulis `PostedAccountRecorder` dengan peran `receivable`/`payable`), dan untuk `payment_entries` hanya kolom sisi pihak: `receive` = `account_paid_from_id`, `pay` = `account_paid_to_id` (arah mengikuti `PaymentEntryPostedAccountRecorder`: `receive` kas = `account_paid_to_id`, `pay` kas = `account_paid_from_id`). **Saringan jenis akun (keputusan A, 3 Desember 2026, pemilik produk menyetujui):** akun dari (b) hanya ikut bila `accounts.account_type` = `receivable` atau `payable` (nilai yang dipakai `AccountSeeder`, form akun, dan `AccountRole::legacyPair()`); jenis lain atau kosong dikeluarkan dan dilaporkan lewat `excludedDocumentAccounts()` (id, nomor, nama, `account_type`, asal kolom). Alasan: form lama mengizinkan akun kas/bank sebagai akun debit Sales Invoice (penjualan tunai) dan menyalinnya ke kolom sisi pihak Payment Entry. Akun dari (a) masuk apa adanya. Tanpa fallback `legacyPair`: jenis akun hanya menyaring, tidak menambah. Akun soft-deleted atau nonaktif ikut bila memenuhi syarat itu. Profil berstatus `draft` tidak ikut (belum pernah dipakai posting); dokumen yang di-soft-delete atau dibatalkan tetap ikut karena akunnya pernah dipakai posting; `payment_type = internal_transfer` tidak ikut.

### `PartyLedgerService`

Sumber: `general_ledgers` pada akun kontrol (`ControlAccountSet`) dengan `partyable_*`.

- **Definisi saldo (K7):** mengikuti rekonsiliasi Fase 1 (`LedgerReconciliationService`): `DB::table('general_ledgers')` TANPA scope `exclude_example_data`, hanya baris aktif (`deleted_at IS NULL`), digabung ke `journals` dengan status `posted`/`reversed` (jurnal `reversed` dan pembaliknya saling meniadakan; jurnal `voided` tidak ikut; jurnal `legacy_unbalanced` ikut). `balance(party, asOf)` = Σ`debit` − Σ`credit` baris kontrol pihak dengan tanda mentah (saldo pemasok negatif; tampilan positif urusan presentasi). Penjumlahan memakai `Decimal`/normalisasi 4 desimal, bukan atribut model (cast float). Definisi yang sama dipakai Task 9 dan tes P-5.
- **Baris tanpa pihak (K6):** baris akun kontrol dengan `partyable_*` null (Journal Voucher manual, dokumen tanpa customer/supplier, data legacy belum ter-backfill) dilaporkan sebagai saldo "tanpa pihak" terpisah (mis. `balanceUnassigned(asOf)`). P-5: Σ saldo pihak + saldo tanpa pihak = saldo GL akun kontrol. Sejak 13 Desember 2026 (pemilik produk) JV manual dilarang memakai akun kontrol (`ControlAccountSet`, ditolak di `JournalVoucherRequest`, pra-pemeriksaan submit, dan persetujuan akhir) dan invoice tanpa pelanggan/pemasok ditolak saat simpan dan submit; baris tanpa pihak kini hanya berasal dari data legacy. Batas yang diketahui: himpunan akun kontrol mengikuti K5, jadi akun yang baru dipetakan di Posting Profile `draft` atau akun piutang/utang baru yang belum dipakai dokumen masih lolos di JV; bila kemudian menjadi akun kontrol, baris JV itu muncul sebagai saldo tanpa pihak dan dikoreksi lewat profil/jurnal koreksi, bukan lewat JV baru ke akun itu. Pilihan akun form JV menyaring akun kontrol sejak awal.
- **Himpunan akun penuh, semua jenis pihak (Task 5.2):** `balance`/`statement`/`balanceUnassigned` memakai SELURUH `ControlAccountSet` untuk setiap jenis pihak (Customer tidak dibatasi ke akun piutang, Supplier tidak dibatasi ke akun utang), supaya setiap baris akun kontrol jatuh ke tepat satu wadah (satu pihak atau "tanpa pihak") dan P-5 berlaku. Parameter opsional `accountIds` menyempitkan ke irisan dengan himpunan itu (untuk rekonsiliasi per akun kontrol di Task 9). Baris dengan `partyable_type` ATAU `partyable_id` kosong dihitung sebagai "tanpa pihak".
- **Batas tanggal dan mata uang (Task 5.2):** `asOf`/`from`/`to` berupa string `Y-m-d` atau instan (dipetakan ke hari kalender zona waktu perusahaan lewat `FiscalPeriodService::businessDay`); baris hari itu ikut sampai awal hari berikutnya (eksklusif), dikonversi ke zona penyimpanan. Semua jumlah dalam mata uang dasar (kolom `debit`/`credit`), dikembalikan sebagai string 4 desimal (`BigDecimal`); tidak ada tampilan jumlah valas (`foreign_*`) pada saldo maupun statement (keputusan 3 Desember 2026, pemilik produk menyetujui; tampilan valas per pihak dibahas di Task 10).
- **`balanceUnassigned(asOf, accountIds = null)`:** saldo baris akun kontrol tanpa pihak, satu query dengan `partyable_type IS NULL OR partyable_id IS NULL`. Temuan review S-5 (agar `OR` memakai indeks) diperiksa 3 Desember 2026 dengan `EXPLAIN QUERY PLAN` SQLite (20.000 baris, 10% tanpa pihak, tanpa baris berpihak setengah): query `OR` sudah memakai indeks `(account_id, transaction_date)`. Memecahnya tidak mengurangi kerja, karena cabang "terisi tipe, id kosong" tidak punya awalan indeks pihak dan tetap membaca rentang akun yang sama (sebelum `ANALYZE`: `OR` 4,5 ms; dua query "keduanya kosong" 2,0 ms + "tepat satu kosong" 3,2 ms; sesudah `ANALYZE`: 6,7 ms banding 2,5 ms + 4,2 ms; waktu berfluktuasi karena mesin sedang menjalankan tes). Karena itu query tidak diubah. MySQL belum diukur; periksa ulang rencananya bila data sudah besar.
- **`statement(party, from, to)`** = baris jurnal berurutan + saldo awal + saldo berjalan. Mengembalikan `opening`, `closing`, `total_debit`, `total_credit`, dan `rows` (urut `transaction_date`, `journal_id`, `line_no`, `id`; tiap baris memuat `running_balance`); `closing` = `balance(party, to)`; `from` sesudah `to` ditolak. Baris dibaca dalam dua langkah (id terurut, lalu isi per 500 id) agar hasil query mentah tidak ditahan di memori bersama hasil akhirnya (temuan review S-5). Saldo awal, daftar id, dan isi baris dibaca dalam satu `DB::transaction`, dan langkah isi mengulang saringan keaktifan (baris tidak soft-deleted, jurnal `posted`/`reversed`) serta melewati id yang tidak lagi memenuhinya (temuan review R-3, 3 Desember 2026). `closing` selalu `opening` + mutasi baris yang dikembalikan. `closing` = `balance(party, to)` pada snapshot yang sama bergantung pada isolasi bawaan MySQL REPEATABLE READ (`config/database.php` tidak menimpanya; setelan server belum diperiksa); pada isolasi yang lebih longgar hanya dijamin bahwa baris yang sudah tidak aktif saat isinya dibaca tidak tampil. Tes di SQLite membuktikan saringan ulang dan pembungkusan transaksi, bukan snapshot MySQL. Pemanggil yang mengekspos statement (Task 10/11) tetap perlu membatasi rentang.
- **`balancesOutsideSubledger(asOf)` (Task 9, U-9-2, 4 Desember 2026):** saldo tiap pihak dari jurnal di luar sub-ledger (definisi pada bagian `finance:reconcile-subledger`), satu query berkelompok; dipakai rekonsiliasi (a) per pihak dan dilaporkan sebagai informasi.
- **Syarat saat diekspos (Task 9/11):** `PartyLedgerService` memakai `DB::table` (K7), jadi melewati scope cabang dan izin model. Setiap pemanggil HTTP, laporan, atau ekspor WAJIB memeriksa izin dan menerapkan filter cabang; saat Task 5 belum ada pemanggil seperti itu.
- **Pilihan implementasi Task 5.2/5.3 yang disetujui (3 Desember 2026, pemilik produk menyetujui a–g; disengaja):** (a) `balance`/`statement`/`balanceUnassigned` memakai seluruh himpunan akun kontrol untuk semua jenis pihak (butir "Himpunan akun penuh" di atas), agar P-5 berlaku. (b) Saldo dan statement hanya dalam mata uang dasar; tampilan valas per pihak dibahas di Task 10. (c) Posting Profile berstatus draft tidak masuk himpunan akun kontrol karena belum berlaku. (d) Baris yang hanya salah satu kolom pihaknya terisi dihitung "tanpa pihak" dan tidak diisi backfill, agar data meragukan tidak tertimpa. (e) Backfill ikut memperbarui `updated_at` agar perubahan terlacak. (f) Berkas log backfill tidak dihapus otomatis; disimpan sampai hasil pengisian di produksi diperiksa. (g) `internal_transfer` lama yang menunggu persetujuan tidak dipindahkan otomatis; ia ditolak saat disetujui.
- **`openItems(party, asOf)` dipindahkan ke Task 6 (K2):** = invoice dengan `amount − Σ alokasi aktif per asOf > 0` (alokasi aktif pada `asOf` = `allocated_at ≤ asOf` dan (`reversed_at` null atau `reversed_at > asOf`)), digabung dengan uang muka tak teralokasi dan kredit terbuka. Task 5 tidak mengimplementasikannya (tidak ada `payment_allocations` dan tidak ada implementasi sementara berbasis `paid_amount`).

**`openItems(party, asOf)` (Task 6.5, diimplementasikan 4 Desember 2026):** dokumen yang ditinjau = Sales Invoice, Purchase Invoice, dan Payment Entry yang pada `asOf` bersaldo tidak nol pada baris akun kontrol pihak itu (titik kode K5/K7 yang sama), sehingga draft, dokumen batal, dan yang belum diposting tidak muncul. Baris dikembalikan sebagai `kind` = `invoice` / `credit` (retur) / `advance` (Payment Entry), dengan `amount`, `allocated`, `outstanding` dalam mata uang dokumen dan `outstanding_base` bertanda (debit − kredit). Invoice/retur: `outstanding_base` = saldo jurnal dokumen dikurangi bagian teralokasi pada kurs invoice. Uang muka: sisa `paid_amount − Σ payment_amount` alokasi aktif. `outstanding_base`-nya menurut jurnal pembayaran (keputusan 4 Desember 2026: K-4, A3): berjurnal `settlement` diturunkan dari buku besar (saldo baris akun kontrol pembayaran itu, termasuk akun uang muka, tanpa Σ `base_at_invoice` alokasi yang dihitung; baris bersaldo dasar nol, yaitu selisih kecil, tidak ditampilkan); selain itu (jurnal default Fase 2 atau data lama) rumus Task 6, sisa × kurs pembayaran, negatif untuk penerimaan. **Alokasi yang dihitung (K-3, 4 Desember 2026):** hanya yang invoice DAN Payment Entry-nya sama-sama bersaldo di sub-ledger pihak itu pada `asOf`, sehingga tanggal lampau sesudah pembatalan D-13 cocok dengan `balance()` walau `reversed_at` tetap hari pembatalan. Σ `outstanding_base` = `balance()` atas ketiga jenis dokumen itu bila seluruhnya mata uang dasar dan alokasi sudah di-backfill (Task 9). Batasan: pembayaran tanpa jurnal berpihak (diterapkan tanpa posting, atau pembayaran lama tanpa pihak sebelum baris pihaknya di-backfill) tidak mengurangi invoice; kredit retur tanpa Payment Entry diperiksa terhadap dokumen retur sumbernya karena `payment_entry_id`-nya kosong (Task 8). K-2 tidak menjamin semua pembayaran baru berpihak: invoice tanpa pemilik dapat dibayar tanpa pihak (lewat service). Sejak Task 8 pengembalian dana retur ikut diisi pihaknya (R2); pada data lama yang pengembalian dananya tanpa pihak, kredit retur tampil terbuka penuh walau uangnya sudah dikembalikan; angkanya cocok dengan `balance()` karena baris pembayarannya masuk saldo "tanpa pihak", tetapi tidak mencerminkan keadaan sebenarnya. Sebelum backfill, invoice yang dibayar lewat alur lama tampil terbuka penuh berdampingan dengan pembayarannya sebagai uang muka. Seperti `balance()`, belum memeriksa izin dan cabang (syarat saat diekspos).

Query memakai indeks `gl_party_account_date_index` pada `(partyable_type, partyable_id, account_id, transaction_date)` (ditambah di Fase 4).

### Pengecualian jalur tulis: backfill `partyable_*` (K4)

Guard `GeneralLedger` (`updating`, `app/Models/Finances/GeneralLedger.php`) menolak setiap update model pada baris ber-`journal_id`; `BACKFILL_ASSIGNABLE` hanya `journal_id`, `line_no`, `updated_at` untuk baris yang asalnya tanpa jurnal. Karena `journal_id` kini wajib, backfill lewat model tidak mungkin. Keputusan 2 Desember 2026 (pemilik produk menyetujui): `PartyLineBackfillService` (satu-satunya) menulis lewat `DB::table('general_ledgers')->whereIn('id', …)->whereNull('partyable_type')->update(['partyable_type' => …, 'partyable_id' => …])` (ditambah `updated_at` bila berlaku). Syarat `whereNull('partyable_type')` berada di dalam UPDATE itu sendiri (aman terhadap jalan ulang dan balapan dengan posting baru). Guard model TIDAK dilonggarkan. Kolom `debit`/`credit` dan kolom lain TIDAK BOLEH disentuh. Service ditambahkan ke `ALLOWED_BULK_MUTATIONS` di `LedgerWriteAllowlistTest` (daftar terurut `assertSame` diperbarui; docblock tes dan nama tes yang menyebut "hanya hook cancel" disesuaikan) sebagai pengecualian bersama `Traits/Submitable.php` dan `SalesInvoiceService.php`.

**Kriteria backfill (K8):** baris dipilih bila `account_id` ∈ `ControlAccountSet` dan `referenceable` adalah Sales Invoice, Purchase Invoice, atau Payment Entry; pihak dari dokumen sumber (`customer_id`, `supplier_id`, `partyable_*` Payment Entry; dokumen dibaca `withTrashed` dan tanpa global scope). Tidak ada syarat sisi debit/kredit (retur dan pembalik menukar sisi). Baris soft-deleted ikut diisi (tidak memengaruhi saldo karena saldo hanya baris aktif, dan menjaga konsistensi pembalik). Baris tanpa dokumen sumber di atas, dokumen tanpa pihak, atau tanpa akun dokumen tidak diisi dan dilaporkan "tak teratribusi". Command `finance:backfill-party-lines {--dry-run}` (idempoten, chunking, laporan: diisi, dilewati, tak teratribusi) meniru pola command `finance:*` yang ada.

**Rincian implementasi (Task 5.3):** `finance:backfill-party-lines {--dry-run} {--chunk=1000} {--limit=}`; `--chunk` 1 s.d. 10.000 dan `--limit` 1 s.d. 10.000.000, harus berupa digit saja (selain itu exit 2). `general_ledgers` dibaca per jendela `--chunk` baris murni menurut primary key (`id > kursor ORDER BY id LIMIT chunk`, tanpa saringan lain) dan kriteria baris (`partyable_type`/`partyable_id` kosong, akun ∈ `ControlAccountSet`, sumber SI/PI/PE; soft-deleted ikut) disaring di PHP, sehingga biaya sebanding dengan ukuran tabel dan tidak bergantung pada indeks yang dipilih optimizer (temuan review S-4). Pihak dokumen dicari per jendela (3 query). Tiap jendela yang punya baris untuk diisi diproses dalam satu transaksi: baris dikunci dan dibaca ulang (`lockForUpdate`, masih tanpa pihak), dicatat ke berkas log, lalu satu UPDATE per pihak dengan `whereNull('partyable_type')` dan `whereNull('partyable_id')` di dalam UPDATE; kolom yang ditulis hanya `partyable_type`, `partyable_id`, `updated_at` (dijaga tes arsitektur per kolom, keputusan E, 3 Desember 2026). Pihak dokumen: SI = `customer_id` (`Customer`), PI = `supplier_id` (`Supplier`), PE = `partyable_type`/`partyable_id`. Akun pihak dokumen (SI `debit_account_id`, PI `credit_account_id`, PE sisi pihak menurut `payment_type`) harus terisi; baris tidak dipaksa sama dengan akun dokumen itu (kriteria berbasis akun, sama dengan hasil posting baru, K3). Laporan: `examined`, `filled` (termasuk `soft_deleted_filled`), `skipped` (`already_assigned` = baris akun kontrol bersumber invoice/pembayaran yang kedua kolom pihaknya terisi dan tidak ditimpa; `concurrent` = keburu diisi proses lain antara baca dan UPDATE), `inconsistent_party` (baris akun kontrol yang hanya salah satu kolom pihaknya kosong, sumber apa pun; tidak diisi otomatis, tetap masuk saldo "tanpa pihak"), `unattributed` per alasan (`document_missing`, `party_missing`, `account_missing` termasuk Payment Entry `internal_transfer`, `other_source` = baris akun kontrol bersumber dokumen lain seperti Journal Voucher manual), `excluded_document_accounts` (keputusan A), `mismatched_payment_entries` (keputusan B), dan `log_path`. Baris tak teratribusi tidak membuat command gagal; hasilnya tetap saldo "tanpa pihak" pada `PartyLedgerService` dan perlu ditinjau akuntan. `--limit` membatasi jumlah baris yang diisi; pada batas itu jumlah tak teratribusi dari jendela terakhir belum lengkap.

**Batas waktu backfill (keputusan C, 3 Desember 2026, pemilik produk menyetujui):** backfill tetap berbasis akun tanpa batas waktu atau asal jurnal. Baris posting baru pada akun kontrol yang sengaja tanpa pihak (mis. peran pajak potong atau `stock` yang dipetakan ke akun yang sama dengan piutang/utang tetapi berada di kelompok lain) dapat ikut diisi. Perilaku ini disengaja; alasannya konsistensi dengan K8, dan risiko utamanya (akun kas) sudah ditutup keputusan A.

**Berkas log backfill (keputusan D, 3 Desember 2026, pemilik produk menyetujui):** `PartyLineBackfillLog` menulis JSON Lines ke `storage/logs/finance/backfill-party-lines-<waktu>-<ulid>.jsonl`: satu objek `{id, partyable_type, partyable_id, chunk}` per baris yang diubah, dan `{committed_chunk}` sesudah transaksi jendela disimpan. Tidak ada data lain. Urutan: catatan ditulis dan `fsync` di dalam transaksi SEBELUM UPDATE; bila gagal ditulis, transaksi digulung. Jadi tidak ada baris berubah yang tidak tercatat, sedangkan catatan bisa berlebih (transaksi gagal sesudah dicatat; kelompok itu tidak bertanda `committed_chunk`, dan penanda juga bisa hilang bila proses mati tepat sesudah disimpan). Cara membatalkan aman untuk catatan berlebih: `UPDATE general_ledgers SET partyable_type = NULL, partyable_id = NULL WHERE id = ? AND partyable_type = ? AND partyable_id = ?` (lewat query builder, bukan model). Berkas dibuat hanya bila ada baris yang diubah; `--dry-run` tidak menulis berkas. Alasan: satu-satunya jalur yang menulis ulang baris jurnal yang sudah diposting harus dapat dibatalkan. Berkas harus disimpan sampai hasil backfill diterima akuntan.

**Pihak Payment Entry = pemilik invoice (keputusan B, 3 Desember 2026, pemilik produk menyetujui):** `PaymentPartyOwnership` dipakai `PaymentEntryRequest` (galat pada field `partyable`) dan `PaymentEntryService::create`/`update` (jaring pengaman, sebelum penulisan apa pun). Saat keputusan B diterapkan jenis invoice diturunkan dari `payment_type`. `internal_transfer` (diatur R-2 di bawah), invoice yang tidak ditemukan pada jenis itu, dan invoice tanpa pemilik (kolom kosong) tidak ditolak oleh aturan pemilik; id invoice atau id pihak yang terisi tetapi bukan string (mis. array, yang oleh Query Builder diratakan pada aturan exists dan pada binding UPDATE) ditolak; ini rincian implementasi dari syarat keputusan B bahwa aturan tidak dapat dilewati lewat input pengguna, bukan keputusan tersendiri. Sejak Task 8 jenis invoice ditentukan `party_type` (cadangan dari `payment_type`), dan pasangan yang arahnya salah ditolak saat disetujui (R2, menutup T-3). Alasan: sejak K1 nilai pihak ditulis ke buku besar, sehingga salah pilih pihak membuat sub-ledger dua pihak salah.

**Pengisian pihak otomatis (keputusan K-2, 4 Desember 2026, pemilik produk menyetujui; mengubah B):** Payment Entry `receive`/`pay` yang tidak mengisi pihak mengambilnya dari pemilik invoice (`party_type`, `partyable_type`, `partyable_id`). Titiknya: `PaymentEntryRequest::prepareForValidation` (sebelum aturan wajib dan `exists` dijalankan), `PaymentEntryService::partyColumns` (create/update tanpa request), dan `PaymentEntryService::onApproved` untuk draft lama (sesudah dokumen dan PE dikunci, sebelum pemeriksaan pemilik, alokasi, dan jurnal; tergulung bila persetujuan ditolak). Aturannya satu titik di `PaymentPartyOwnership` (`ownerFor`, `ownerForEntry`). Tidak diisi: `internal_transfer`; invoice tidak ditemukan pada jenis menurut `payment_type`; invoice tanpa pemilik (form/HTTP tetap mewajibkan pihak, draft lamanya tetap dapat disetujui tanpa pihak); dan `party_type` yang dikirim tidak serasi dengan dokumen dan `payment_type`. Draft pengembalian dana retur ikut diisi sejak Task 8 (R2). Form React tidak diubah: pihak sudah diisi dari invoice yang dipilih dan isiannya hanya baca, sehingga validasi bawaan browser tidak menahan kiriman kosong. **Masalah lama (diperbaiki di Task 8):** menyimpan pengembalian dana retur dari nilai awal form (retur penjualan, `pay`, `party_type` customer) dulu menghasilkan `partyable_type = Supplier` dan `paymentable_type = PurchaseInvoice`, karena `partyColumns` menurunkan kedua jenis dari `payment_type`; lihat bagian Task 8.

**Pemeriksaan saat persetujuan (keputusan R-1, 3 Desember 2026, pemilik produk menyetujui):** `submit` dan `amend` tidak menerima input pihak, jadi satu-satunya titik yang menutup draft lama, hasil amend, dan invoice yang pemiliknya berubah adalah `PaymentEntryService::onApproved`. Pemeriksaan (`PaymentPartyOwnership::conflictsWithInvoice`, membandingkan id dan jenis pihak entri tersimpan dengan pemilik model invoice) berjalan di dalam transaksi, sesudah dokumen yang dibayar lalu Payment Entry dikunci, sesudah penjaga status dan `paymentable_changed`, dan sebelum termin, `PaymentApplied`, status, atau jurnal ditulis. Gagal = `ValidationException` pada `partyable` (`errors.party_not_invoice_owner_approval`). Tanpa skema persetujuan, `onApproved` berjalan di dalam transaksi submit sehingga submit digulung dan dokumen tetap draft; dengan skema, submit berhasil menjadi menunggu persetujuan dan tindakan setuju yang terakhir digulung (instance persetujuan tidak berubah). `cancel` tidak memanggil `onApproved`, jadi dokumen lama yang sudah disetujui tetap dapat dibatalkan; `amend` atasnya menghasilkan draft yang ditolak saat disetujui sampai pihaknya diperbaiki.

**`internal_transfer` tanpa pihak dan invoice (keputusan R-2, 3 Desember 2026, pemilik produk menyetujui; di luar spek semula):** `PaymentPartyOwnership::INTERNAL_TRANSFER_FIELDS` (`party_type`, `partyable`, `paymentable`) ditolak bila terisi (`isFilled`: null, string kosong, dan array yang seluruh isinya kosong bukan isian) oleh `PaymentEntryRequest` (galat pada tiap field) dan `PaymentEntryService::create`/`update`. Untuk `internal_transfer`, `fillRelations` menulis `party_type`, `partyable_*`, dan `paymentable_*` sebagai null. Form Payment Entry mengosongkan ketiganya saat jenis diganti dan saat draft `internal_transfer` dibuka, kecuali dokumen yang sudah di-submit. Bila draft tersimpan `internal_transfer` berisi sisa, form menampilkan pemberitahuan (`transfer_leftover_cleared`, en/id) sampai dokumen disimpan. Draft lama tidak diubah otomatis.

**`internal_transfer` dijurnal (keputusan T-4, 13 Desember 2026, pemilik produk menyetujui; menggantikan R2-1, 3 Desember 2026):** Payment Entry `internal_transfer` (pemindahan dana antar rekening) kini dapat diajukan dan disetujui. Persetujuan memposting satu jurnal `default`: debit akun tujuan (`account_paid_to_id`), kredit akun asal (`account_paid_from_id`), sebesar jumlah x kurs entri dalam mata uang dasar; tanpa pihak, alokasi, pendapatan, biaya, maupun selisih kurs (kedua sisi memakai kurs entri yang sama; transfer valas membawa jumlah asing dan kurs yang sama pada kedua baris). Kedua akun dipilih pengguna pada form (bukan dipetakan Posting Profile) dan wajib: berbeda, `account_type` `cash` atau `bank`, aktif, bukan akun induk, serta bermata uang sama dengan pembayaran (`currency_code` akun yang kosong berarti mata uang dasar perusahaan, sama dengan revaluasi kurs; transfer valas wajib memakai dua akun bermata uang itu). Aturan itu satu titik (`InternalTransferAccounts`) dan diperiksa di request, service, submit, dan persetujuan di bawah kunci baris; periode tertutup ditolak sebagai galat validasi pada `date` sebelum efek apa pun; cabang mengikuti aturan cabang yang berlaku (cabang aktif, aksi ubah wajib cocok). Pembatalan membatalkan jurnalnya lewat jalur dokumen yang ada (D-13). Kurs ketikan pada transfer tunduk pada izin dan alasan override yang sama dengan `receive`/`pay` selagi sakelar pelunasan nyala. Draft lama yang masih membawa pihak/dokumen, atau tanpa akun, ditolak saat diajukan atau disetujui dan tidak dipindahkan otomatis. Kolom akun dokumen (`account_paid_*`) yang pada `receive`/`pay` diisi engine (Q-P2-23) adalah isian pengguna khusus pada `internal_transfer` (pengecualian disengaja). Implementasi: `PaymentEntryService::approveInternalTransfer` (jalur tersendiri sebelum `approveWithoutDocument`: kunci baris, status, cabang, akun, periode, lalu `markPaidAndPost`), `assertTransferCanBeApplied` pada `submit` dan persetujuan, `PaymentEntryPostingContextFactory::internalTransferContext` (akun dipatok lewat `pinnedAccounts` pada peran dokumen `transfer_source`/`transfer_destination`, bukan bagian `AccountRole` dan tidak muncul di pemetaan profil), `PaymentEntryRule::internalTransfer`, panel akun pencatatan (`PaymentEntryPanelSource`). Pertanyaan terbuka T-4a (pemilik produk): transfer lintas mata uang atau dengan jumlah diterima yang berbeda (selisih kurs sungguhan antara akun asal dan tujuan) belum didukung karena Payment Entry hanya punya satu mata uang, satu jumlah, dan satu kurs; akun yang mata uangnya lain dari pembayaran ditolak (akun tanpa mata uang dihitung mata uang dasar). Rekomendasi: tambah isian "jumlah diterima rekening tujuan" (atau kurs kedua) dan bukukan selisihnya ke `fx_gain`/`fx_loss` pada jurnal yang sama, dikerjakan sebagai spek terpisah bila dibutuhkan.

**Kunci `account_type` (keputusan R-4, 3 Desember 2026, pemilik produk menyetujui):** `AccountTypeLock` memeriksa pemakaian akun lewat `DB::table` (tanpa scope, jadi baris dan dokumen soft-deleted ikut) pada `general_ledgers.account_id`, `sales_invoices.debit_account_id`, `purchase_invoices.credit_account_id`, dan `payment_entries.account_paid_from_id`/`account_paid_to_id`. `AccountRequest` menolak update yang mengirim `account_type` berbeda (null dan string kosong dianggap sama) untuk akun terpakai; halaman akun menerima `account_type_locked` dan menjadikan field itu hanya-baca. Satu-satunya jalur input pengguna yang menulis `account_type` adalah store/update `AccountController` lewat `AccountRequest`; `AccountSeeder` dan migration tidak diperiksa. Karena pemakaian pertama dapat terjadi sesudah validasi, pemeriksaan diulang di dalam transaksi update (`AccountTypeLock::assertAllowedUnderLock`): baris akun dikunci (`lockForUpdate`) sebagai pembacaan pertama transaksi, lalu galat yang sama dilempar pada `account_type`. Ini menutup celah hanya terhadap penulis yang ikut mengunci baris akun: `JournalService::post` menguncinya; penyimpanan dokumen tidak mengunci secara eksplisit dan bergantung pada kunci baca foreign key InnoDB (belum diverifikasi di server MySQL). Terhadap penulis yang tidak mengunci, celahnya hanya menyempit. SQLite tidak punya kunci baris, jadi tes hanya membuktikan pemeriksaan ulang dan urutan bacanya. Jalan koreksi untuk akun terpakai yang jenisnya kosong atau salah sengaja tidak dibuat sekarang (keputusan 3 Desember 2026: produksi belum punya data; dibuat bila benar-benar dibutuhkan).

### Penyimpanan jejak kurs

`exchange_rate_type`, `exchange_rate_date`, `exchange_rate_source` pada `sales_invoices`, `purchase_invoices`, `payment_entries` diisi oleh service dokumen lewat `DocumentExchangeRateResolver` (membungkus `FxEngine`, tipe `transaction`, tanggal dokumen) saat create/update, bersama `exchange_rate_id` (id baris kurs yang dipakai; untuk kurs kebalikan, id baris tersimpan arah sebaliknya). Kolom `exchange_rate` tetap berarti nilai dasar per 1 unit mata uang dokumen: kurs langsung = kurs tersimpan, kurs kebalikan = `1/kurs tersimpan` pada 8 digit (turunan; lihat pertanyaan terbuka Task 4). Baris jurnal akun kontrol invoice valas membawa `foreign_*`, `exchange_rate`, dan `exchange_rate_id` (`ForeignAmount` pada `RoleLine`/`JournalLineDraft`); `JournalDraftValidator` memeriksa `debit/credit dasar ≈ asing × kurs` dalam satu minor unit. Pabrik konteks invoice mengonversi seluruh nilai ke mata uang dasar dengan kurs tersimpan dokumen (`DocumentFxScaler`), bukan pencarian ulang.

## Data Models

### `exchange_rates`

`id` ulid; `from_currency_code`, `to_currency_code` string(10) FK `currencies`; `rate_type` string(16); `rate` decimal(20,8); `rate_date` date; `source` string(16); `source_ref` string nullable; `created_by_id` nullable; timestamps; unik `(from, to, rate_type, rate_date)`; indeks `(from, to, rate_type, rate_date)`. Tanpa soft delete; kurs yang dirujuk tidak boleh diubah/dihapus (penjaga di model, mirip Fase 1). "Dirujuk" = ada baris di `sales_invoices`, `purchase_invoices`, `payment_entries`, atau `general_ledgers` dengan `exchange_rate_id` kurs ini (`ExchangeRate::isReferenced()`; keputusan pemilik produk 28 November 2026); FK `restrictOnDelete` menjaga di tingkat database. Tabel ini tidak masuk `tracked_tables` `have_transactions` (kolom `have_transactions` tetap ada karena F-12 tetapi tidak dipakai).

### `payment_allocations`

| Kolom | Tipe |
|---|---|
| `id` | ulid |
| `payment_entry_id` | FK `payment_entries` `restrictOnDelete`, nullable sejak Task 8 (alokasi `credit_note`) |
| `source_type`,`source_id` | nullable; dokumen retur sumber alokasi `credit_note` (Task 8); indeks `payment_allocations_source_status_index` |
| `allocatable_type`,`allocatable_id` | ulidMorphs (indeks) |
| `kind` | `invoice`/`credit_note`/`advance_application` |
| `allocated_amount` | decimal(20,4) (mata uang invoice) |
| `payment_amount` | decimal(20,4) (mata uang pembayaran) |
| `invoice_rate`,`payment_rate` | decimal(20,8) nullable |
| `base_at_invoice_rate`,`base_at_payment_rate`,`realized_fx` | decimal(20,4) |
| `status` | `active`/`reversed` |
| `allocated_at` | date, tanggal efektif alokasi (sama dengan tanggal transaksi jurnal pelunasan/reklasifikasi); keputusan K2, 2 Desember 2026 |
| `reversed_at` | date nullable, tanggal efektif pembalikan; terisi saat `status` menjadi `reversed`; keputusan K2, 2 Desember 2026 |
| `legacy` | boolean default false |
| `journal_id` | FK nullable → `journals` |
| timestamps | |

Indeks `payment_allocations_allocatable_status_index` `(allocatable_type, allocatable_id, status)`, `payment_allocations_payment_entry_index` `(payment_entry_id, status)`, dan `is_example`; kolom `is_example`/`have_transactions` dideklarasikan eksplisit (F-12). Migration `2026_12_04_100001_create_payment_allocations_table.php`. Kolom `allocated_at` dan `reversed_at` ada sejak migration Task 6.1 agar `PartyLedgerService::openItems(party, asOf)` dengan `asOf` lampau dapat direkonstruksi (K2); tanpa keduanya alokasi yang kemudian dibalik tidak dapat dibedakan menurut tanggal.

### Kolom tambahan

Task 8: `credited_amount` double default 0 pada `sales_invoices`, `purchase_invoices`, `payment_schedules`; `outstanding_amount` (stored generated) = jumlah − `paid_amount` − `credited_amount`.

`sales_invoices`, `purchase_invoices`, `payment_entries`: `exchange_rate_id` ulid nullable FK `exchange_rates` `restrictOnDelete`, `exchange_rate_type` string(16) nullable, `exchange_rate_date` date nullable, `exchange_rate_source` string(16) nullable. `general_ledgers`: `exchange_rate_id` ulid nullable FK `exchange_rates` `restrictOnDelete` (migration terpisah karena tabel terbesar), dan indeks `(partyable_type, partyable_id, account_id, transaction_date)` bernama eksplisit `gl_party_account_date_index` (nama default Laravel 77 karakter, melewati batas 64 MySQL) pada migration terpisah baru bertanggal setelah `2026_11_29_100002`, kompatibel SQLite dan MySQL 8; indeks lama tidak diubah. Setting: `finance_fx_max_age_days` (7), `finance_fx_allow_inverse` (true), `finance_payment_tolerance` (0, maks 1.000), `finance_payment_allocation_enabled` (false). Peran baru di `AccountRole`: `customer_advance`, `supplier_advance`, `payment_difference` (`fx_gain`/`fx_loss` sudah ada sejak Fase 2).

Task 10: `payment_entries.allocation_lines` (JSON nullable) dan `exchange_rate_override_reason` string(500) nullable (migration `2026_12_04_100010`); `exchange_rate_override_by_id` ulid nullable (migration `2026_12_05_100001`, keputusan P1).

## Correctness Properties

- **P-1 Jurnal pelunasan seimbang** untuk semua kombinasi (dasar/asing, receive/pay, banyak alokasi, uang muka, selisih kurs untung/rugi) — diuji dengan generator acak seed tetap.
- **P-2 Realized FX benar:** `Σ debit kas − Σ kredit piutang/utang/uang muka = ±realized_fx`; tanda mengikuti arah; nol bila kurs sama.
- **P-3 Jumlah dari alokasi, bukan kumulatif:** pembayaran parsial kedua memposting hanya jumlahnya sendiri (menutup F-10).
- **P-4 Sisa dokumen:** `amount − paid_amount − credited_amount ≥ 0`; alokasi berlebih ditolak; `paid_amount` = Σ alokasi aktif `invoice` + `advance_application`; `credited_amount` = Σ alokasi aktif `credit_note`.
- **P-5 Sub-ledger = GL:** Σ saldo pihak + saldo "tanpa pihak" = saldo GL akun kontrol per tanggal (rekonsiliasi hijau) pada dataset campuran legacy + baru, dengan definisi saldo K7 (keputusan 2 Desember 2026).
- **P-6 Idempotensi:** posting ulang pembayaran yang sama tidak menggandakan jurnal (posting key) dan backfill alokasi aman dijalankan ulang.
- **P-7 Tidak ada restatement:** backfill tidak mengubah jurnal/angka historis.
- **P-8 Kurs dapat ditelusuri:** setiap jurnal/ dokumen mata uang asing memiliki jejak kurs; kurs yang dirujuk tak dapat diubah.
- **P-9 Kompatibel mundur:** pada `finance_payment_allocation_enabled=false`, hasil identik dengan Fase 2, kecuali perubahan yang diputuskan berlaku langsung: empat penolakan K-1 (beserta K-5), pengisian pihak otomatis K-2, dan arah pengembalian dana retur R2 (4 Desember 2026, pemilik produk menyetujui), serta batas cabang UI-1 dengan cabang bawaan P2 (5 Desember 2026, pemilik produk menyetujui). Aturan kurs ketikan P1 tidak berlaku selagi sakelar mati.

## Error Handling

| Kondisi | Exception / perilaku |
|---|---|
| Kurs tidak ditemukan | `NoExchangeRateException` (form menampilkan pesan dan tautan tambah kurs) |
| Alokasi melebihi sisa / pihak beda / arah salah / status tak valid | `InvalidAllocationException` (422 pada form) |
| Tiga mata uang berbeda | `UnsupportedCurrencyCombinationException` |
| Peran `fx_*`/`*_advance` tak terpetakan | `UnresolvedAccountRoleException` → `GlPostingStatus=failed` |
| Rekonsiliasi sub-ledger gagal saat aktivasi sakelar | Aktivasi ditolak dengan laporan |
| Syarat aktivasi tidak dapat diperiksa (galat) | Aktivasi ditolak; galat dilaporkan ke log |
| Pelunasan invoice valas dengan riwayat campuran (sakelar nyala) | `InvalidAllocationException` (`settlement_history_mixed`), seluruh persetujuan tergulung |
| `finance_payment_tolerance` negatif atau di atas 1.000 | `ValidationException` pada `payment_tolerance` dari model `FinanceSetting` |
| Kurs dirujuk lalu diubah/dihapus | `ImmutableRateException` |
| Pemakaian uang muka/nota kredit ditolak (sakelar mati, melebihi sisa, pihak atau mata uang beda, akun ambigu) | `InvalidAllocationException`, tidak ada yang ditulis |
| Pembayaran tanpa dokumen disetujui selagi sakelar mati (D2) | `ValidationException` terjemahan; tidak ada yang ditulis |
| Kurs ketikan tanpa catatan pelaku berizin diajukan atau disetujui selagi sakelar nyala (P1) | `ValidationException` terjemahan pada `exchange_rate`; tidak ada yang ditulis |
| Pengguna tanpa batas cabang yang sah (P2) | Rute per dokumen Sales Invoice, Purchase Invoice, dan Payment Entry (lihat, ubah, hapus, ajukan, setujui, batalkan, amend): 404 seragam sebelum validasi apa pun, disetujui pemilik produk 8 Desember 2026 (P3; sebelumnya `ValidationException` pada `payment_type`); pengecualian: pengguna yang memiliki cabang dokumen tetapi belum punya cabang terpilih atau bawaan yang sah mendapat pesan "pilih cabang dulu" (`core/form.branchChoose`; 403 pada GET, alert dan galat `branch_id` pada aksi tulis). Form baru dan simpan Payment Entry baru tanpa cabang sah: `ValidationException` pada `payment_type` atau isian dokumen; aksi alokasi 403 |
| Kurs ketikan faktur tanpa izin atau tanpa alasan, atau diajukan/disetujui tanpa catatan pelaku (U-10-2) | `ValidationException` terjemahan pada `exchange_rate` atau `exchange_rate_override_reason`; tidak ada yang ditulis |

## Testing Strategy

- **Unit (tanpa DB):** `SettlementCalculator` (tabel kasus P-2, minor unit 0/2, pembulatan, tanda arah), `FxEngine` (tanggal tepat/terdekat/batas umur, inverse, from=to), aritmetika skala kurs.
- **Feature:** `PaymentAllocationService` (validasi, konkurensi dua pembayaran pada invoice sama, reversal), `PaymentEntryService` end-to-end satu-invoice (kompatibel), banyak invoice, uang muka lalu alokasi, retur otomatis, `PartyLedgerService` (`balance`/`statement`/saldo tanpa pihak di Task 5; `openItems` di Task 6), rekonsiliasi sub-ledger, backfill alokasi dan backfill party (idempoten, tanpa restatement, `debit`/`credit` tidak berubah, "tak teratribusi"), `ExchangeRate` immutability dan impor CSV (baris valid/invalid).
- **Golden:** skenario input → alokasi → jurnal: (G1) invoice USD 1.000 @15.500, bayar USD 1.000 @15.800 → Dr Bank 15.800.000, Cr Piutang 15.500.000, Cr FX gain 300.000; (G2) bayar @15.200 → Dr Bank 15.200.000, Dr FX loss 300.000, Cr Piutang 15.500.000; (G3) pembelian USD arah `pay` (tanda dibalik); (G4) satu pembayaran dua invoice campuran; (G5) uang muka 40% lalu alokasi; (G6) parsial dua kali (P-3).
- **Property:** P-1/P-2 dengan generator acak.
- **Regresi:** `PaymentEntrySubmitTest`, test invoice, characterization Fase 0 (mode/sakelar mati), test Fase 1–3.
- **Frontend:** form Payment Entry (alokasi banyak baris, uang muka, estimasi FX, override kurs), halaman Kurs (impor CSV, validasi), `.rtl.test.jsx`.
- **Staging (manual):** aktifkan sakelar di staging, jalankan skenario valas bersama akuntan, `finance:reconcile-subledger`.

## Rollout

**Wajib sebelum deploy Task 8:** migrasi `2026_12_04_100003` harus diuji di MySQL 8 dengan salinan data dan dijalankan dalam jendela pemeliharaan; tahan deploy otomatis (label `skip-deploy`) sampai uji itu selesai. Sudah diuji 4 Desember 2026 pada instance MySQL 8.0.45 lokal sementara (bukan dev): migrate dari kosong berhasil; `up()` pada tabel berisi data berhasil dan kolom turunannya benar; view laporan ada; `down()` saat kosong berhasil; `down()` saat ada kredit retur ditolak `assertReversible` (disengaja). Belum diuji: konkurensi dan kunci, serta mesin dan versi database produksi.

1. Migration aditif + `FxEngine`/kurs (tidak ada perubahan perilaku). Task 6 mengubah perilaku saat merge: penolakan K-1 dan pengisian pihak K-2 berlaku langsung. Akuntan mengisi kurs historis penting (opsional).
2. Pindahkan data lama dan rekonsiliasi mengikuti "Urutan perintah operator" di bawah.
3. Aktifkan jejak kurs pada dokumen baru; party pada baris receivable/payable (invoice dan Payment Entry) aktif otomatis lewat rule (Fase 2/3; Payment Entry sejak keputusan K1, 2 Desember 2026).
4. Aktifkan `finance_payment_allocation_enabled` di staging → uji → produksi atas persetujuan; mode kembali `false` bila perlu. Transaksi valas baru dipakai sesudah sakelar nyala (A2). Urutan aktivasi: lihat "Urutan perintah operator" di bawah (mencatat ulang pembayaran selagi mati menghasilkan riwayat campuran yang sama).
5. Dokumentasikan perubahan F-10 di decision log.

**Urutan perintah operator (Task 9).** Dijalankan di server dalam jendela pemeliharaan (I-3): dari langkah 2 sampai 7 tidak boleh ada pembayaran, invoice, atau retur yang diajukan, disetujui, atau dibatalkan pengguna (kecuali pembatalan pada langkah 4), dan antrean posting GL sudah kosong sebelum langkah 6. Jalur persetujuan membaca sakelar tanpa kunci yang dipakai aktivasi (tidak ditambah kunci), sehingga transaksi yang berjalan bersamaan dapat lolos dari pemeriksaan.

1. Bila jurnal Fase 1 belum di-backfill: `finance:backfill-journals`, lalu `finance:reconcile-ledger` hijau.
2. `finance:backfill-party-lines --dry-run`, tinjau, lalu jalankan nyata dan simpan berkas log-nya.
3. `finance:backfill-allocations --dry-run`, tinjau daftar yang tidak dapat dipindahkan, lalu `finance:backfill-allocations`.
4. `finance:payment-allocation status`. Batalkan pembayaran yang tidak dapat dipindahkan, pembayaran atas invoice valas beriwayat campuran (termasuk yang sudah lunas), dan pembayaran pindahan tanpa jurnal (`journal_missing` atau `journal_ambiguous`; alokasinya melanggar rekonsiliasi (c) dan pembatalannya menyelesaikannya, sudah diuji). Nota kredit yang jurnalnya bermasalah diselesaikan dengan membatalkan returnya. Catat daftarnya untuk langkah 8. Pembayaran yang tidak dapat dipindahkan maupun dibatalkan tetap menghalangi (R4). **Jalan buntu yang diketahui (I-1):** tetap menghalangi dan dilaporkan; alat koreksi dibuat bila kasusnya muncul di staging.
   1. Total terbayar dokumen lebih besar daripada pembayaran yang ada: pembayarannya dipindahkan dengan peringatan, selisihnya tetap melanggar rekonsiliasi (b), dan membatalkan pembayaran mengurangi kedua sisi sama besar.
   2. Total terbayar tanpa satu pun Payment Entry, termasuk faktur batal atau terhapus yang total terbayarnya tertinggal: tidak ada yang bisa dipindahkan atau dibatalkan.
   3. Jumlah pembayaran melebihi total terbayar dokumen (pembayaran ganda): tidak satu pun dipindahkan; membatalkan salah satunya tidak mengubah selisih, dan pembatalan yang akan membuat total terbayar negatif ditolak.
   4. Pembayaran sudah terhapus tetapi masih berstatus dibayar: tidak dapat dibatalkan dari aplikasi.
   5. Dokumen yang dibayar tidak ditemukan: pembatalan pembayarannya ditolak.
5. `finance:backfill-allocations` sekali lagi: retur atas invoice yang tadi tertahan baru dapat dipindahkan. Tambahkan `--restore-reversed-credits` hanya bila nota kredit yang pernah dibalik memang harus dipasang lagi (lihat dulu dengan `--dry-run`).
6. `finance:reconcile-subledger` hijau dan `finance:payment-allocation status` menyatakan tidak ada penghalang. Baca daftar retur yang tidak mungkin mengurangi faktur asal dan saldo pihak dari jurnal di luar sub-ledger (informasi).
7. `finance:payment-allocation enable`. Aksi balik alokasi tersedia sejak Task 10. Di produksi jalankan hanya sesudah rilis yang memuat Task 10 terpasang beserta prasyaratnya ("Daftar periksa sebelum deploy Task 10", termasuk butir 5 tentang kurs ketikan). Aksi itu belum diverifikasi di browser maupun MySQL.
8. Catat ulang pembayaran yang dibatalkan, termasuk yang dibatalkan karena tanpa jurnal (periksa dulu apakah kasnya sudah dibukukan lewat jurnal lain agar tidak dobel). Bila sisa invoice sudah berkurang oleh nota kredit retur, catat paling banyak sebesar sisanya; kelebihannya menjadi uang muka (butuh pihak).

**Bila ada transaksi yang lolos (I-3).** Gejalanya: `finance:reconcile-subledger` melanggar sesudah aktivasi. Hentikan lagi transaksi, jalankan `finance:payment-allocation disable` (mematikan selalu boleh; `status` hanya menampilkan penghalang selagi mati), lalu `finance:payment-allocation status` dan `finance:reconcile-subledger`. Retur tanpa nota kredit dipindahkan dengan `finance:backfill-allocations`; pembayaran yang membuat riwayat campuran dibatalkan. Sesudah penghalang habis, `finance:payment-allocation enable` lagi, catat ulang, dan rekonsiliasi.

**Nomor seri faktur pajak (I-3).** `enable` menahan kunci baris `finance_settings` selama seluruh pemeriksaan (bisa lama pada data besar). Pengambilan nomor seri faktur pajak (`TaxInvoiceSerialAllocator`) dan penyimpanan pengaturan keuangan menunggu selama itu, dan di MySQL dapat gagal karena batas tunggu kunci (bawaan 50 detik). Karena itu `enable` hanya dijalankan dalam jendela pemeliharaan; jalur kuncinya tidak diubah.

**Indeks `gl_party_account_date_index` dan deploy (keputusan F, 3 Desember 2026, pemilik produk menyetujui):** perilaku deploy tidak diubah. Skrip deploy menjalankan `php artisan migrate --force` otomatis. Di MySQL 8, `ALTER TABLE general_ledgers ... ADD INDEX` berjalan online (INPLACE) tetapi perlu metadata lock sesaat di awal dan akhir; bila ada transaksi panjang pada tabel itu, ALTER menunggu dan query lain pada tabel itu ikut antre. Risiko diterima karena produksi belum punya data saat keputusan ini dibuat. Bila data sudah besar saat migration ini (atau migration indeks serupa) dijalankan, jalankan pada jendela pemeliharaan (tahan deploy otomatis, mis. label `skip-deploy`).

**Menjalankan backfill pihak:** `--dry-run` lebih dulu; tinjau akun dokumen yang dikeluarkan, Payment Entry yang pihaknya tidak cocok, baris berpihak setengah, dan baris tak teratribusi; jalankan nyata; simpan berkas log yang ditampilkan.

### Daftar periksa sebelum deploy Task 10 (keputusan P1 dan P2, 5 Desember 2026)

Batas cabang berlaku begitu rilis terpasang, tanpa menunggu sakelar. Query di bawah hanya membaca (MySQL 8) dan dijalankan pada salinan atau server tujuan; bentuknya sudah dicoba pada skema tes SQLite, belum pada MySQL.

1. Migrasi `2026_12_04_100010` dan `2026_12_05_100001` dijalankan, lalu pembaruan izin supaya `override_exchange_rate` tersedia.
2. Pengguna finance tanpa cabang atau tanpa cabang bawaan yang sah. Bermasalah: `jumlah_cabang = 0`, atau `cabang_utama = 0` dan `bawaan_sah = 0`.

```sql
SELECT u.id, u.username, u.default_branch_id,
  (SELECT COUNT(*) FROM user_branch ub JOIN branches b ON b.id = ub.branch_id AND b.deleted_at IS NULL
    WHERE ub.user_id = u.id) AS jumlah_cabang,
  EXISTS (SELECT 1 FROM user_branch ub JOIN branches b ON b.id = ub.branch_id AND b.deleted_at IS NULL
    WHERE ub.user_id = u.id AND b.is_main_branch = 1 AND b.branchable_type IS NULL) AS cabang_utama,
  EXISTS (SELECT 1 FROM user_branch ub JOIN branches b ON b.id = ub.branch_id AND b.deleted_at IS NULL
    WHERE ub.user_id = u.id AND ub.branch_id = u.default_branch_id) AS bawaan_sah
FROM users u
WHERE u.deleted_at IS NULL
  AND EXISTS (SELECT 1 FROM user_role ur
    JOIN roles r ON r.id = ur.role_id AND r.is_disabled = 0
    JOIN role_permissions rp ON rp.role_id = r.id AND rp.deleted_at IS NULL
    WHERE ur.user_id = u.id AND rp.model = 'App\\Models\\Finances\\PaymentEntry')
ORDER BY bawaan_sah, cabang_utama, u.username;
```

3. Payment Entry, Sales Invoice, dan Purchase Invoice terbuka atau draft tanpa `branch_id` (hanya dapat diproses pengguna tanpa batasan). Isi cabangnya atau pastikan ada pemroses tanpa batasan.

```sql
SELECT 'payment_entries' AS tabel, CAST(status AS CHAR) AS status_dokumen, COUNT(*) AS jumlah FROM payment_entries
  WHERE deleted_at IS NULL AND branch_id IS NULL AND NOT JSON_OVERLAPS(status, JSON_ARRAY('canceled', 'rejected'))
  GROUP BY CAST(status AS CHAR)
UNION ALL
SELECT 'sales_invoices', CAST(status AS CHAR), COUNT(*) FROM sales_invoices
  WHERE deleted_at IS NULL AND branch_id IS NULL AND NOT JSON_OVERLAPS(status, JSON_ARRAY('canceled', 'rejected'))
  GROUP BY CAST(status AS CHAR)
UNION ALL
SELECT 'purchase_invoices', CAST(status AS CHAR), COUNT(*) FROM purchase_invoices
  WHERE deleted_at IS NULL AND branch_id IS NULL AND NOT JSON_OVERLAPS(status, JSON_ARRAY('canceled', 'rejected'))
  GROUP BY CAST(status AS CHAR);
```

4. Izin peran: peran finance perlu `PaymentAllocation` `select`/`read` beserta izin dokumen pemiliknya; `override_exchange_rate` pada Payment Entry hanya untuk yang berwenang mengganti kurs.

```sql
SELECT r.name AS peran, rp.model, rp.level, rp.only_creator, CAST(rp.permissions AS CHAR) AS izin
FROM role_permissions rp
JOIN roles r ON r.id = rp.role_id AND r.is_disabled = 0
WHERE rp.deleted_at IS NULL
  AND rp.model IN ('App\\Models\\Finances\\PaymentEntry', 'App\\Models\\Finances\\PaymentAllocation')
ORDER BY r.name, rp.model;
```

5. Sebelum sakelar dinyalakan: Payment Entry draft atau menunggu persetujuan yang berkurs ketikan (draft disimpan ulang pengguna berizin; yang sudah diajukan disetujui selagi masih mati, atau dibatalkan lalu direvisi) dan draft valas tanpa jejak kurs (U-10-8: tidak ditolak aplikasi, jadi periksa kursnya di sini, lalu simpan ulang).

```sql
SELECT id, code, CAST(status AS CHAR) AS status_dokumen, currency_code, exchange_rate, exchange_rate_source
FROM payment_entries
WHERE deleted_at IS NULL AND JSON_OVERLAPS(status, JSON_ARRAY('draft', 'need_approval'))
  AND (exchange_rate_source = 'manual_input'
    OR (exchange_rate_source IS NULL AND (base_currency_code IS NULL OR currency_code <> base_currency_code)));
```

6. Perubahan perilaku P3 dan U-10-2 pada Sales/Purchase Invoice (8 Desember 2026), jalankan sebelum rilis dan sebelum sakelar nyala:
   - **Izin:** beri `override_exchange_rate` pada Sales Invoice dan Purchase Invoice kepada peran yang berwenang mengganti kurs SEBELUM sakelar pelunasan dinyalakan; tanpa izin itu kurs ketikan (yang berbeda dari kurs master dan dari kurs dokumen sumber) ditolak.
   - **Cabang pengguna:** jalankan backfill cabang pengguna (`users:backfill-branches`, SEC-8) lebih dulu. Pengguna tanpa afiliasi cabang kini tidak dapat membuka atau mengaksi Sales/Purchase Invoice (404, atau pesan "pilih cabang dulu" bila ia memiliki cabang dokumennya tetapi belum punya cabang terpilih atau bawaan yang sah).
   - **Pengguna cabang utama yang memilih cabang biasa** dibatasi ke cabang itu pada Sales/Purchase Invoice dan Payment Entry (U-10-4), kecuali pembuatan faktur dan Payment Entry dari dokumen referensi/faktur yang dibayar (keputusan pemilik produk 11 Desember 2026): cabang dokumen mengikuti cabang referensi, pengguna cabang utama boleh dari cabang mana pun, pengguna berbatas boleh dari cabang miliknya yang aktif, dan sesudah disimpan cabang aktif TIDAK dipindah otomatis (diubah 12 Desember 2026, pemilik produk: pemberitahuan "Dokumen disimpan di cabang X" dan konfirmasi pindah cabang saat membuka dokumen) (Payment Entry mengikuti aturan yang sama, galat `exists` seragam); kembali ke cabang utama membuka semua cabang lagi. Form Payment Entry (daftar faktur terbuka dengan `across_branches`, pratinjau pelunasan, dan kotak "Faktur" tunggal `paymentable` lewat opt-in `includeGlobalBranch` yang hanya berlaku untuk Sales/Purchase Invoice, mensyaratkan izin `select` faktur, dan memuat hanya dokumen buatan pengguna bila izinnya "hanya milik sendiri"; tanpa izin itu 403 sejak butir E(3), 11 Desember 2026) memakai himpunan cabang yang dapat dijangkau (`FinanceBranchAccess::reachableBranchIds`), bukan cabang aktif, sehingga yang ditampilkan sama dengan yang dapat disimpan (keputusan pemilik produk 11 Desember 2026); dialog uang muka dan kredit retur tetap cabang aktif.
   - **Payment Entry dari jadwal pembayaran** menjawab 403 (bukan 404 seperti rute dokumen lain) dan menolak jadwal milik SO/PO bagi semua pengguna; tidak ada pemanggil antarmuka yang ditemukan.
   - **Daftar status posting GL** (`index`) masih menampilkan status dokumen cabang lain; hanya ulang posting (`retry`) yang dibatasi (M-7).

## Risiko Spesifik Fase

| Risiko | Mitigasi |
|---|---|
| Kurs historis tidak tersedia sehingga `FxEngine` menolak | Dokumen legacy tidak dikonversi ulang; hanya dokumen baru yang membutuhkan kurs; impor CSV untuk kurs yang perlu |
| Selisih kurs dihitung dengan kebijakan salah | D-16/D-17 disetujui akuntan; golden test ditinjau akuntan |
| Duplikasi logika distribusi termin | Kode existing dipindah, bukan ditulis ulang; test regresi `PaymentEntrySubmitTest` |
| Konkurensi pembayaran paralel pada invoice sama | Lock dokumen dan test paralel |
| Backfill alokasi tidak cocok (`paid_amount` tidak konsisten historis) | Laporan ketidaksesuaian; tidak dipaksa |
| Journal Voucher berpihak yang melunasi atau menghapus faktur tidak terdeteksi: sejak U-9-2 saldonya hanya dilaporkan sebagai "di luar sub-ledger", sehingga faktur tetap tampil sebagai open item (temuan review Task 9, 4 Desember 2026) | Ditutup 13 Desember 2026 (pemilik produk): JV manual dilarang memakai akun kontrol sama sekali, sehingga tidak ada jalur JV berpihak. Impor saldo awal piutang/utang, bila dirancang, harus memakai jalur sendiri yang membawa pihak, bukan JV |
| Data lama tanpa jalan keluar dari aplikasi menahan aktivasi (Rollout langkah 4) | Diterima (I-1, 4 Desember 2026): dilaporkan; alat koreksi dibuat bila muncul di staging |
| Journal Voucher berpihak yang sah menahan aktivasi | DITUTUP (U-9-2, 4 Desember 2026): dilaporkan tersendiri, tidak menghalangi |
| Retur tanpa nota kredit membuat aktivasi macet permanen | DITUTUP (J1, J2, 4 Desember 2026): kredit yang dibalik dapat dipasang lagi oleh operator; yang tidak mungkin tidak menghalangi. Penghalang lain diselesaikan dengan memperbaiki penyebab atau membatalkan retur |
| Listener `UpdatePaymentableStatus` sinkron memodifikasi objek yang sama dengan yang dipakai jurnal | Jurnal bersumber dari alokasi, bukan dari `paid_amount` objek |
| Kurs ketikan tanpa izin lolos lewat draft yang disimpan selagi sakelar mati atau lewat `amend` | DITUTUP (P1 dan N-1, 5 Desember 2026): catatan pelaku ditulis server, melekat pada transaksinya, dan diperiksa saat diajukan dan disetujui |
| Batas cabang membuat pengguna finance atau dokumen lama tanpa `branch_id` tidak dapat diproses sesudah deploy | Diterima (P2, 5 Desember 2026): jalankan "Daftar periksa sebelum deploy Task 10" pada Rollout |
| Tiga mata uang | Ditolak eksplisit; keputusan Q-P4-1 |
| Backfill `partyable_*` pada baris GL immutable | Update query builder di satu service dengan `whereNull('partyable_type')` di dalam UPDATE, masuk `ALLOWED_BULK_MUTATIONS`; guard model tidak dilonggarkan; `debit`/`credit` tidak disentuh (K4, 2 Desember 2026) |
| Akun kontrol tidak punya sumber tunggal sehingga Σ saldo pihak < saldo GL | `ControlAccountSet` tunggal (profil semua versi + akun tercatat pada dokumen berjenis `receivable`/`payable`, tanpa `legacyPair`); baris tanpa pihak dilaporkan terpisah (K5, K6, A) |
| Akun kas/bank pada kolom akun dokumen lama menjadi akun kontrol sehingga backfill memberi pihak pada baris kas | DITUTUP (A, 3 Desember 2026): akun dokumen disaring menurut `account_type`; dikeluarkan dan dilaporkan pada `--dry-run`. Sisa risiko: akun piutang/utang sah yang jenisnya kosong atau salah ikut dikeluarkan; tinjau daftar dan petakan di Posting Profile sebelum jalan nyata. Jenis akun yang sudah dipakai tidak dapat diperbaiki lewat form (R-4); jalan koreksi sengaja ditunda (3 Desember 2026) |
| Mengubah `account_type` akun terpakai menggeser keanggotaan akun kontrol dan saldo sub-ledger ke belakang | DITUTUP untuk input pengguna (R-4, 3 Desember 2026): `AccountTypeLock` |
| Payment Entry mengatribusikan pembayaran ke pihak yang bukan pemilik invoice | DITUTUP (B dan R-1, 3 Desember 2026): ditolak di request, service, dan saat persetujuan; data lama yang sudah disetujui dilaporkan backfill dan diputuskan akuntan |
| Backfill salah sulit dibatalkan | DITUTUP (D, 3 Desember 2026): berkas log baris yang diubah |
| Update massal lain disisipkan di service yang dikecualikan | DITUTUP (E, 3 Desember 2026): tes arsitektur per kolom |
| Migration indeks pada `general_ledgers` berjalan otomatis saat deploy | Diterima (F, 3 Desember 2026): lihat Rollout |
| Posting baru dan backfill berbeda perilaku pada grup baris dengan akun sama | Party tidak masuk kunci grup; grup yang memuat `receivable`/`payable` membawa party seluruhnya, sama dengan backfill berbasis akun (K3) |

## Pembatalan retur: jejak penerapan dan nilai tagihan (12 Desember 2026, pemilik produk menyetujui)

B-2: `onApproved` Sales/Purchase Invoice retur menulis satu baris `return_billing_applications` per baris retur lewat `ReturnedQuantityRestorer::recordApplication` (`return_type`, `return_id`, `return_item_id`, `target_type` = `order_item`/`receipt_item`/`none`, `target_id`, `requested_quantity`, `applied_quantity`). Selisih untuk baris receipt memakai angka yang benar-benar dikurangi (terpotong di 0 bila `billed_quantity` lebih kecil dari kuantitas retur). Pembatalan memakai catatan itu (`targetsOf`) untuk mengunci, memeriksa toleransi, dan membalik, sehingga PO Item yang di-soft-delete sesudah persetujuan tidak membuat pembatalan jatuh ke baris receipt; retur tanpa catatan (data lama, produksi kosong sehingga tanpa backfill) memakai perhitungan lama dari keadaan saat pembatalan. Migration hanya menambah tabel (aman SQLite dan MySQL 8), tanpa mengubah kolom lama.

Pemeriksaan nilai: `assertCancelWithinBillingValue` dipanggil tepat sesudah pemeriksaan kuantitas dan sebelum penulisan apa pun. Nilai sesudah pembatalan = `InvoiceBilledValueResolver::billedValues` tanpa retur itu (`lock: true`, dibaca sesudah baris SO/PO terkunci, sama dengan pemeriksaan nilai saat faktur disetujui; bukan persis opsi (a) "hanya kuantitas" maupun opsi (b) "kunci faktur penagih lebih dulu" dari usulan awal; faktur penagih tidak dikunci lebih dulu), dibandingkan dengan nilai baris sumber lewat `exceedsValue` dengan toleransi `over_billing_tolerance_percent` yang sama dengan kuantitas. Batas yang diketahui: urutan kunci retur (faktur, item asal, SO/PO/receipt) TIDAK lagi benar-benar global karena `billedValues(lock: true)` mengunci semua faktur penagih sesudah baris SO/PO. Dua kasus terbalik: (1) persetujuan faktur penagih biasa (kunci SO/PO lalu faktur) bersamaan dengan pembatalan retur atas baris yang sama; (2) pembatalan retur R1 bersamaan dengan persetujuan atau pembatalan retur R2 atas faktur penagih X yang sama (R2 mengunci X lebih dulu lewat `lockReturnDocuments`, R1 mengunci X sesudah baris SO/PO). Keduanya membuat InnoDB menggagalkan salah satunya (rollback, tanpa data rusak; ulangi). Penyelesaian penuh (opsi (b), kunci semua faktur penagih di `lockReturnDocuments`) tidak dipilih. Belum diverifikasi di MySQL. Jejak B-2 tidak ditandai sesudah dibalik; status retur (`canceled`, dibaca berkunci) satu-satunya penjaga pembalikan ganda.

## Keputusan Task 6 (4 Desember 2026, pemilik produk menyetujui)

Diberikan lewat pertanyaan langsung; mengikat. ID `U-6-x` adalah usulan semula yang kini diputuskan. Dampak penolakan K-1 pada pemakaian biasa kecil: alur "bayar faktur ini" menyalin mata uang dan kurs faktur (isian mata uang pada form hanya baca) dan membatasi `paid_amount` awal sebesar sisa tagihan (retur tidak dibatasi), sehingga penolakan hanya kena bila jumlah diubah manual, input tidak lewat form, atau draft lama disetujui.

| ID | Keputusan | Alasan singkat |
|---|---|---|
| K-1 (U-6-1, U-6-3, U-6-4, U-6-8) | Empat penolakan berlaku langsung, tanpa sakelar: bayar di atas sisa (termasuk refund di atas nilai retur), mata uang pembayaran berbeda dari invoice pada alur satu-dokumen, invoice draft/menunggu persetujuan/ditolak/batal, pembatalan invoice beralokasi aktif. Pengecualian dari "merge tidak mengubah perilaku", Requirement 12.1/12.5, dan P-9 | Produksi belum punya data; perilaku lama menghasilkan data salah |
| K-2 (mengubah B) | Pihak kosong diisi otomatis dari pemilik invoice saat disimpan dan saat disetujui (lihat "Pengisian pihak otomatis") | Baris ledger harus membawa pihak |
| K-3 (U-6-2) | `openItems` hanya menghitung alokasi yang Payment Entry-nya tercatat di sub-ledger pada `asOf`; `reversed_at` tetap hari pembatalan | Tanggal lampau harus cocok dengan `balance()` |
| K-4 (U-6-5) | Alokasi eksplisit menolak invoice tanpa pemilik dan Payment Entry tanpa pihak | Alokasi eksplisit tidak punya data lama yang perlu dilonggarkan |
| K-4 (U-6-6) | Arah pembayaran retur diputuskan di Task 8 (sudah: R2, lihat Keputusan Task 8); alokasi eksplisit tetap menolak retur | Bergantung pada T-3 |
| K-4 (U-6-7) | Task 8: `payment_allocations.payment_entry_id` menjadi nullable, ditambah `source_type`/`source_id` (diterapkan) | Kredit retur tanpa Payment Entry (Requirement 6.2) butuh dokumen sumber |
| K-4 (U-6-9) | Task 7: akun uang muka ikut menjadi sumber `openItems`; pelunasan valas terakhir menyerap selisih pembulatan (memakai sisa saldo dasar) | Sub-ledger tetap cocok dan saldo dasar invoice lunas menjadi nol |
| K-4 (M-5) | Task 10: daftar alokasi dibatasi per cabang mengikuti cabang Payment Entry | Alokasi tidak punya cabang sendiri |
| K-5 | Dokumen tanpa sisa ditolak walau dalam toleransi 0,005; `UpdatePaymentableStatus` membandingkan pada 4 desimal | Tidak mencatat pembayaran atas tagihan lunas; status mengikuti ketelitian alokasi |

## Keputusan Task 7 (4 Desember 2026, pemilik produk menyetujui)

| ID | Keputusan | Alasan singkat |
|---|---|---|
| A1 | Pelunasan invoice valas yang riwayatnya campuran ditolak saat sakelar nyala; pemeriksaan bersama juga menghalangi aktivasi sakelar | Angka tidak dapat dihitung benar di atas pembayaran tanpa konversi |
| A2 (menutup U-7-1) | Tidak ada penolakan baru saat sakelar mati; valas dipakai sesudah sakelar nyala | Cukup operasional, dengan pengaman A1 |
| A3 | Uang muka dari jurnal default Fase 2 pada `openItems` memakai rumus Task 6 | Buku besar Fase 2 tanpa konversi bukan nilai uang muka |
| A4 | Kelebihan ≤ 0,005 ke `payment_difference` walau toleransi 0; peran itu dibutuhkan selama sakelar nyala | Receh pembulatan bukan uang muka dan tidak boleh menahan pembayaran tanpa pihak |
| A5 | Toleransi maksimum 1.000 mata uang dasar | Mencegah salah isi menelan kelebihan bayar besar |
| A6 | U-7-2 s.d. U-7-9 disetujui apa adanya; U-7-8 dibahas lagi sebagai prasyarat Fase 6 | Pilihan hati-hati yang sudah diterapkan |
| Q-T7-1 | Invoice valas yang sudah lunas dengan riwayat campuran ikut menghalangi aktivasi; jalan keluar: batalkan pembayaran lama, nyalakan sakelar, catat ulang | Pembayarannya tidak dikonversi sehingga buku besar menyisakan selisih; produksi belum punya data |
| Backfill | Aktivasi juga dihalangi selama ada pembayaran lama (paid/approved) tanpa baris alokasi (syarat wajib Task 9) | Pemeriksaan riwayat campuran hanya melihat baris alokasi |

## Keputusan Task 8 (4 Desember 2026, pemilik produk menyetujui)

| ID | Keputusan | Alasan singkat |
|---|---|---|
| R1 | Retur mengurangi sisa faktur asal hanya selagi sakelar nyala (nota kredit otomatis); retur sebelum sakelar nyala dipindahkan backfill Task 9 | Sisa faktur dan sub-ledger sama sesudah nyala tanpa mengubah perilaku selagi mati |
| R2 (menutup T-3) | Pengembalian dana retur berarah terbalik, jenis pihak/dokumen mengikuti retur, kedua posisi sakelar | Alur lama dengan nilai bawaan form tidak dapat disimpan dengan benar |
| R3 (menutup Q-T9-2) | Requirement 12.2(c) hanya pembayaran lama yang menunjuk dokumen | Pembayaran tanpa dokumen tidak dapat diberi baris |
| R4 (menutup Q-T9-1) | Pembayaran lama yang tidak dapat dipindahkan/dibatalkan tetap menghalangi dan dilaporkan; alat koreksi bila kasus muncul | Gagal tertutup; produksi belum punya data |

### Keputusan lanjutan sesudah review (4 Desember 2026, pemilik produk menyetujui D1-D4)

| ID | Keputusan | Alasan singkat |
|---|---|---|
| D1 (mengubah U-8-1) | Pembatalan retur membalik otomatis nota kredit bersumber retur itu; faktur asal baru bisa dibatalkan sesudahnya; retur yang sudah dikembalikan dananya tetap ditolak | Sejalan dengan pembatalan pembayaran; menghindari dokumen macet |
| D2 | Pembayaran tanpa dokumen ditolak selagi sakelar mati, di `onApproved` dan `allocate()` | Perilaku Fase 2 tidak punya akun uang muka |
| D3 | Peran `fx_gain`/`fx_loss` diperiksa saat persetujuan retur berselisih kurs; Task 9 melaporkan retur terposting tanpa kredit aktif yang faktur asalnya masih bersisa | Kegagalan pada posting antrean dicegah di depan dan ketahuan bila terjadi |
| D4 | U-8-2 s.d. U-8-7 disetujui apa adanya; U-8-7 menutup U-7-7 | Pilihan hati-hati yang sudah diterapkan |
| Q-T8-1 | D3(a) hanya mewajibkan peran selisih kurs yang akan dipakai | Persetujuan yang jurnalnya dapat diposting tidak ikut ditolak |
| Q-T9-3 | Retur terposting tanpa kredit aktif, termasuk yang sengaja dibalik, menghalangi aktivasi; Task 9 merancang jalan keluarnya | Tidak disampaikan bersama keputusan |
| Uang muka lewat persetujuan | Selagi sakelar nyala, pembayaran tanpa dokumen yang diajukan atau disetujui menjadi uang muka murni | Tidak boleh ada galat mentah di posisi sakelar mana pun |

## Keputusan Task 9 (4 Desember 2026, pemilik produk menyetujui)

| ID | Keputusan | Alasan singkat |
|---|---|---|
| J1 | Opsi `--restore-reversed-credits` memasang lagi nota kredit retur yang pernah dibalik; hanya bila operator memintanya, boleh pada kedua posisi sakelar (M-6); U-8-5 tetap berlaku di luar opsi itu | Tanpa itu aktivasi bisa macet permanen |
| J2 | Retur yang tidak mungkin mengurangi faktur asalnya (dana sudah dikembalikan penuh dan masih berlaku; pihak atau mata uang berbeda) tidak menghalangi aktivasi, tetapi dilaporkan | Tidak ada yang bisa diperbaiki |
| Task 9.3 | Tes opsional dikerjakan penuh | Persetujuan "lakukan test" |

### Keputusan lanjutan Task 9 sesudah review (4 Desember 2026, pemilik produk menyetujui lewat pertanyaan langsung)

| ID | Keputusan | Alasan singkat |
|---|---|---|
| U-9-1 | Rekonsiliasi selagi sakelar mati: pemeriksaan (a)-(d) tetap dijalankan, membuat perintah keluar non-nol, dan menulis satu peringatan bahwa sebelum aktivasi pelanggaran dapat memang diharapkan; (e) hanya informasi (pilihan A) | Selisih harus terlihat sebelum aktivasi |
| U-9-2 | Saldo pihak dari jurnal di luar faktur, pembayaran, dan retur (mis. Journal Voucher berpihak, saldo awal lewat jurnal) dilaporkan tersendiri, bukan selisih (a), dan tidak menghalangi aktivasi; definisi ketatnya pada bagian `finance:reconcile-subledger` (pilihan B) | Jurnal yang sah tidak boleh dipaksa dibalik |
| U-9-3 | Retur yang sudah punya nota kredit aktif (ke faktur mana pun) tidak dilaporkan, walau masih punya sisa kredit (pilihan A) | Sesuai bunyi 9.1(e) |
| U-9-4 | Pembayaran lama beda mata uang tidak dipindahkan; bila jumlah pembayaran sebuah dokumen melebihi total terbayarnya, tidak satu pun dipindahkan. Keduanya menghalangi (R4); yang melebihi total terbayar adalah jalan buntu (Rollout langkah 4, butir 3-5) (pilihan A) | Alat koreksi menunggu kasusnya |
| U-9-5 | Data lama valas berkurs kosong tetap dipindahkan: kurs baris kosong, nilai dasar = jumlah apa adanya, dengan peringatan (pilihan A) | Sama dengan jurnal lamanya |
| U-9-6 | "Backfill belum selesai" = backfill pihak masih akan mengisi baris, ada pembayaran lama tanpa baris alokasi, atau ada retur yang harus dipindahkan; baris berpihak setengah dan tak teratribusi tidak menghalangi (pilihan A) | Yang tidak bisa diisi backfill tidak ditunggu |
| U-9-7 | Alasan retur selain dua alasan J2 tetap menghalangi: (i) faktur asal hilang atau terhapus; (ii) faktur asal bukan tagihan terbuka (batal, draft, atau retur); (iii) pihak retur atau faktur asal kosong; (iv) kredit retur habis tetapi pengembalian dananya tidak terbukti; (v) yang bisa diperbaiki: pembayaran lama belum dipindahkan, riwayat campuran, peran `fx_*` belum dipetakan, nilai buku besar tidak cocok, nota kredit pernah dibalik (J1). Faktur batal atau terhapus yang total terbayarnya tertinggal juga jalan buntu (Rollout langkah 4, butir 2) (pilihan A) | Gagal tertutup; (i)-(iii) ditinjau lagi bila muncul |
| I-1 | Data lama yang tidak dapat dibereskan dari aplikasi tetap menghalangi dan dilaporkan; alat koreksi dibuat bila kasusnya muncul di staging (memperluas R4) | Produksi belum punya data |
| M-6 | Memasang lagi nota kredit yang pernah dibalik boleh pada kedua posisi sakelar, hanya bila operator memintanya | Memperjelas J1 |

## Antarmuka (Task 10; 5 Desember 2026)

Keputusan pemilik produk 4 Desember 2026 yang mengikat: **UI-1** (batas cabang; cabang utama mengakses semua cabang) dan **UI-2** (tagihan terbuka dalam mata uang faktur beserta nilai dasar; total per pihak dalam mata uang dasar). Latar dan butir kriteria di `requirements.md`.

### Endpoint

Semua di bawah prefix `paymentAllocations`, ditangani `PaymentAllocationController`. Setiap id dari klien diperiksa izin dan cabangnya di server.

| Rute | Guna | Izin | Cabang |
|---|---|---|---|
| `GET open-documents` | tagihan terbuka satu pihak | `PaymentAllocation` select; `PaymentEntry` create/write/submit; select jenis invoice | daftar disaring |
| `GET open-documents/{type}/{document}` | faktur tujuan kredit retur | `PaymentAllocation` select dan read; submit jenis invoice retur; select | cabang retur; daftar disaring |
| `POST preview` | kurs terpakai, estimasi selisih kurs, ringkasan (tidak menulis) | `PaymentAllocation` select; `PaymentEntry` create/write; select tiap faktur | tiap faktur |
| `POST advance/{paymentEntry}` | pakai uang muka | `PaymentAllocation` read; `PaymentEntry` submit; read faktur tujuan | pembayaran dan tiap faktur |
| `POST credit/{type}/{document}` | pakai kredit retur | `PaymentAllocation` read; submit jenis invoice retur; read faktur tujuan | retur dan tiap faktur |
| `POST {paymentAllocation}/reverse` | balik pemakaian uang muka atau nota kredit | `PaymentAllocation` read; cancel pada `PaymentEntry` (uang muka) atau jenis invoice retur (nota kredit) | pemilik dan faktur tujuan |

Selain itu: `PaymentEntryRequest`/`PaymentEntryService` memeriksa cabang pada simpan, ubah, ajukan, setujui (cabang penyetuju), dan batalkan; `paymentEntries.create` dengan acuan invoice menolak invoice di luar cabang; panel alokasi pada halaman detail memeriksa izin dan menyaring baris (kapan didaftarkan: lihat "Putaran perbaikan Task 10").

### Komponen

- `FinanceBranchAccess` (satu titik aturan cabang finance; diterapkan eksplisit karena global scope `HasBranch`, yang ikut terbawa lewat `Submitable`, hanya menyaring menurut cabang yang dipilih di sesi tanpa memeriksa kepemilikan), global scope `financeBranch` pada `PaymentAllocation` (service memakai `withoutGlobalScopes`). Cabang Payment Entry baru = `effectiveBranchId()` (P2).
- `AllocationAccess`, `FinancePermission`, `OpenDocumentList` (paling banyak 200 baris), `PaymentSettlementPreview` (kalkulator yang sama dengan persetujuan; UI tidak menghitung selisih kurs), `PaymentRateOverride`, `AllocationPanel`.
- Frontend: `resources/js/Pages/Finances/Components/Settlement/*` dan `PaymentEntries/PaymentAllocationSection.jsx`.

### Keputusan Task 10 lanjutan (5 Desember 2026, pemilik produk menyetujui lewat pertanyaan langsung)

| ID | Keputusan | Alasan |
|---|---|---|
| P1 (temuan I-1) | Selagi sakelar nyala, pengajuan dan persetujuan Payment Entry hanya menerima kurs ketikan (`manual_input`) bila tercatat pengguna berizin `override_exchange_rate` yang mengetik atau menyimpannya, dan ada alasan. Draft lama (dibuat selagi sakelar mati atau tanpa catatan itu) disimpan ulang pengguna berizin; `amend` tidak membawa catatannya. Selagi mati perilaku persetujuan tidak berubah (P-9). Rinci: "Jejak pelaku kurs ketikan" di bawah | Celah terbukti: kurs yang disimpan selagi mati tanpa izin dapat disetujui sesudah sakelar nyala |
| P2 (temuan I-2/I-3; melengkapi U-10-4) | Batas cabang berlaku langsung pada kedua posisi sakelar. Pengguna yang belum memilih cabang (`currentBranch` kosong) memakai cabang bawaannya bila sah (miliknya); tetap ditolak bila tidak ada. Dokumen lama tanpa `branch_id` hanya dapat diproses pengguna tanpa batasan | Pilihan paling aman, dan produksi belum punya data |
| P3 | Daftar dan rincian faktur serta Payment Entry dibatasi per cabang, dikerjakan 7 Desember 2026: (A) daftar dan pemilih generik lewat hook `constrainFinanceBranch` pada `DataTableScope::constrainToActiveBranch` dan scope `finance_branch_lookup` selagi `LookupGuard` aktif, juga untuk `RelationPanelService::loadRecords`; (B) rute per dokumen lewat penjaga di konstruktor `Controller` (404 seragam sebelum FormRequest); (C) service (`assertBranch`/`assertCanActOn`) karena persetujuan lewat `ApprovalInstanceController` tidak melewati controller dokumen. Laporan invoice (tabel, KPI, ekspor) dibatasi di `SalesInvoiceFilter`/`PurchaseInvoiceFilter::applyTo` lewat subselect `id` pada tabel faktur karena view laporan tidak punya kolom cabang (usulan belum disetujui pemilik produk; alternatifnya kolom cabang pada view lewat migration). Tanpa global scope umum karena service posting membaca faktur lintas cabang. `branch_id` tidak dapat diubah lewat update. Jawaban 404 seragam disetujui pemilik produk 8 Desember 2026, dengan pengecualian pesan "pilih cabang dulu" bagi pengguna yang memiliki cabang dokumen (`FinanceBranchAccess::assertDocumentAccessible`, satu query untuk hapus massal). Langkah keputusan persetujuan diperiksa di `ApprovalInstanceController::decision` pada setiap langkah dari kolom tersimpan, sebelum langkah berubah; `return_against.id` pada request faktur menolak faktur cabang lain (`AccessibleFinanceDocument`, pesan sama dengan id tidak ada); sidebar dokumen terhubung (`connections`) menyaring dokumen finance cabang lain (`accessibleIds`, satu query per jenis); kotak masuk persetujuan (`ApprovalInstanceController::index`) menyaring langkah dokumen finance cabang lain bagi pengguna berbatas (`FinanceBranchAccess::scopeApprovalSteps`, ditemukan pada review putaran perbaikan 8 Desember 2026). Baris anak faktur dan `PaymentSchedule` lewat pemilih generik dibatasi kemudian (10 Desember 2026, tugas lanjutan "Kebocoran data lewat dropdown/`id`"): izin `select` dan batas cabang dokumen induk lewat hook `constrainLookupParent` pada `LookupGuard` dan `LookupParentScope`, aturan cabangnya tetap dari `FinanceBranchAccess`; daftar status posting GL disaring lewat `FinanceBranchAccess::scopeSources` | Satu titik aturan (`FinanceBranchAccess`), tanpa membocorkan keberadaan dokumen |
| U-10-1 | Draft pembayaran tanpa dokumen menyimpan baris alokasinya di `payment_entries.allocation_lines` (JSON); baris `payment_allocations` baru dibuat saat disetujui; `amend` tidak menyalin kolom ini, alasan override, maupun pelakunya | Pilihan paling hati-hati |
| U-10-2 (Sales/Purchase Invoice, 7 Desember 2026) | `InvoiceRateOverride` meniru `PaymentRateOverride`: kurs ketikan (`manual_input`) faktur hanya diterima dari pengguna berizin `override_exchange_rate` pada dokumennya beserta alasan (`exchange_rate_override_reason`), diperiksa `SalesInvoiceRequest`/`PurchaseInvoiceRequest`; pelaku (`exchange_rate_override_by_id`) ditulis server pada `fillRelations` dan wajib saat `submit` dan `onApproved`; tidak terbawa `amend`. Transaksi untuk N-1: pihak, dokumen asal, faktur yang diretur. Berlaku selagi sakelar pelunasan nyala. Usulan belum disetujui pemilik produk: berlaku selagi sakelar nyala, dan definisi transaksi N-1 di atas. Disetujui pemilik produk 8 Desember 2026, dengan ketentuan: kurs yang PERSIS sama dengan kurs dokumen sumber (penjabaran implementer dalam maksud opsi (c), belum dikonfirmasi pemilik produk: SO/PO yang sudah disetujui, tidak dibatalkan atau dihapus, dan cabangnya boleh diakses; faktur asal saja untuk retur; mata uang sama; dibaca dari tabel, bukan dari input) bukan override dan diterima tanpa izin dan alasan (`InvoiceRateOverride::inheritsSourceRate`, juga pada `assertRecorded`); hanya kurs yang diubah dari sumbernya butuh izin dan alasan. Usulan belum disetujui, belum dikerjakan: SO/PO baru dihitung sumber bila minimal satu baris faktur berasal darinya. Catatan: kurs SO/PO sendiri tidak dibatasi oleh aturan ini | Konsisten dengan Payment Entry; selagi mati faktur tidak berubah |
| U-10-2 (Payment Entry, "pembayaran dulu") | Aturan kurs ketikan (izin `override_exchange_rate` dan alasan) untuk Payment Entry selagi sakelar nyala; draft yang override-nya sudah tercatat dan tidak berubah boleh disimpan ulang pengguna lain; selagi sakelar nyala kurs faktur tidak disalin ke form (dipakai kurs master). Sales/Purchase Invoice: baris di atas | Pembayaran didahulukan; faktur dikerjakan terpisah |
| U-10-3 | Pemetaan izin aksi seperti tabel endpoint (`PaymentAllocation` hanya `select`/`read`, jadi aksi juga menuntut izin dokumen pemiliknya) | Pilihan paling hati-hati |
| U-10-4 | Tafsir UI-1: irisan cabang milik pengguna (`user_branch`) dan cabang yang dipilih (`currentBranch`, atau cabang bawaan menurut P2); cabang utama = cabang perusahaan (`is_main_branch` tanpa `branchable`); dokumen tanpa cabang hanya diproses tanpa pembatasan; pengguna tanpa cabang ditolak; berlaku pada kedua posisi sakelar, termasuk ajukan, setujui, dan batalkan; proses tanpa pengguna login tidak dibatasi. Akibat pada tes lama: fixture `BuildsFinanceFixtures` mengaitkan pengguna ke cabang utama, `PaymentEntrySubmitTest` mengaitkan penggunanya ke cabang pembayaran, dan `JournalVoucherFlowTest` (isolasi cabang) memakai cabang biasa | Pilihan paling hati-hati |
| U-10-5 | Saldo buku besar pihak (`PartyLedgerService` tidak mengenal cabang) disembunyikan untuk pengguna yang dibatasi cabang atau berizin "hanya milik sendiri"; total tagihan terbuka tetap tampil dari daftar yang tersaring | Pilihan paling hati-hati |
| U-10-6 | Daftar alokasi juga mensyaratkan cabang faktur tujuan boleh diakses (lebih ketat dari M-5); baris ke faktur cabang lain disembunyikan dengan keterangan | Barisnya memuat nilai faktur itu; pilihan paling hati-hati |
| N-1 (melengkapi P1) | Persetujuan kurs ketikan gugur bila jenis pembayaran, pihak, dokumen yang dibayar, atau faktur tujuan alokasi draft diganti; harus disimpan ulang pengguna berizin. Pihak yang terisi otomatis dari faktur yang sama, urutan baris, dan jumlah bukan penggantian | Kurs dinilai untuk transaksi tertentu |
| U-10-7 (tafsir P2; PENGECUALIAN 11 Desember 2026: daftar faktur terbuka, pratinjau, kotak "Faktur" tunggal pada form, dan simpan Payment Entry memakai aturan "dapat menjangkau", sehingga pengguna ini tetap mendapat faktur cabang miliknya; aksi lain tetap gagal-tertutup) | Pengguna bukan cabang utama yang belum memilih cabang dan tidak punya cabang bawaan yang sah ditolak untuk semua aksi finance berbatas cabang (juga dokumen cabang miliknya); pengguna cabang utama tetap tanpa batasan. Lewat HTTP, middleware (SEC-9) mengisi cabang aktif sesi otomatis bila kosong atau bukan milik pengguna; pengisian itu ditandai di sesi (`fallbackBranch`, `BranchAccess::activate`) dan bagi pengguna bukan cabang utama tidak dihitung sebagai cabang terpilih (`BranchAccess::chosenBranch`), kecuali cabang bawaan yang memang miliknya; `branch.switch` menghapus tanda itu. Cabang utama terpilih yang bukan milik pengguna bukan cabang utama ditolak penuh. Cabang nonaktif tidak bisa menjadi cabang terpilih (ditolak `branch.switch`, tidak dipertahankan middleware, ditolak `FinanceBranchAccess` dan `FinanceBranchScope`), disetujui pemilik produk 8 Desember 2026 (SEC-19). Pengguna yang semua cabangnya nonaktif masih memakai nilai lama di luar finance: menunggu keputusan pemilik produk (SEC-19). Diputuskan pemilik produk 6 Desember 2026 (SEC-16, SEC-17) | Paling hati-hati |
| U-10-8 (cakupan P1) | P1 hanya menilai `manual_input`. Draft valas lama tanpa jejak kurs sama sekali (`exchange_rate_source` null, dibuat sebelum kolom jejak ada) tidak ditolak; cukup dicari lewat daftar periksa sebelum deploy | Produksi belum punya data |

### Jejak pelaku kurs ketikan (P1)

- Kolom `payment_entries.exchange_rate_override_by_id` (ulid nullable, tanpa foreign key; migration `2026_12_05_100001`; `ignore` pada daftar; masuk `amendExcludedColumns`).
- Hanya `PaymentEntryService::fillRelations` yang menulisnya (create dan update draft), dan selalu menimpa nilai dari input. `PaymentRateOverride::recordedActor`: sakelar nyala, jenis `receive`/`pay`, sumber `manual_input`, alasan terisi; nilainya pengguna yang menyimpan bila berizin, atau pelaku tersimpan bila override-nya (mata uang, tanggal, kurs, alasan) dan transaksinya tidak berubah; selain itu null. Disimpan selagi sakelar mati selalu mengosongkannya.
- Transaksi (N-1): `payment_type`, `party_type`, `partyable_id`, `paymentable_id`, dan himpunan faktur tujuan `allocation_lines`, dibandingkan sesudah pengisian pihak otomatis saat disimpan; request dan service memakai pemeriksaan yang sama. Pengisian pihak kosong saat persetujuan (K-2) bukan penggantian draft; keadaan itu tidak dapat dibuat lewat form, yang mewajibkan pihak.
- `PaymentRateOverride::assertRecorded` (galat terjemahan `override_unrecorded` pada `exchange_rate`): di `submit` selagi sakelar nyala (sebelum kode, `DocumentSubmitted`, dan `checkApproval`), dan di `markPaidAndPost`, satu-satunya langkah persetujuan kedua jalur `onApproved` (berdokumen dan tanpa dokumen), memakai posisi sakelar yang sama dengan posting. Penolakan menggulung seluruh persetujuan; pada skema bertahap langkah antara tetap dapat diputuskan dan langkah terakhir yang ditolak.
- Izin dinilai saat disimpan; pencabutan izin sesudahnya tidak membatalkan catatan.
- Dokumen yang sudah `need_approval` tanpa catatan tidak dapat disimpan ulang: batalkan lalu revisi (`amend`), atau tolak.
- Jalur lain yang menanam kurs: hanya create, update draft, dan `amend`; tidak ada impor maupun migrator Payment Entry.
- Form: draft tersimpan berkurs ketikan membuka isian alasan bagi pengguna berizin.

### Putaran perbaikan Task 10 (temuan review, 5 Desember 2026)

- **Galat cabang.** Cabang pembayaran yang tidak boleh diakses selalu dilaporkan pada `payment_type` (tampil untuk semua jenis pembayaran) dengan pesan tersendiri, pada simpan, ubah, ajukan, setujui, dan batalkan. Galat cabang dokumen memakai pesan dokumen pada isiannya. Kapan batas cabang diperiksa tidak berubah pada putaran itu (kemudian dipastikan P2).
- **Panel alokasi** hanya didaftarkan (prop `allocationPanelVisible`, `allocationPanel` deferred) bila pengguna boleh melihat alokasi dan cabang dokumennya, serta sakelar nyala atau dokumennya sudah punya alokasi; selain itu tidak ada yang dirender dan tidak ada request deferred.
- **Baris draft yang tidak terlihat** (sakelar mati, tanpa izin melihat alokasi, atau faktur yang tidak boleh di-`select` penyunting) membuat penyimpanan draft ditolak pada `allocations` tanpa menulis apa pun; baris tidak digabung diam-diam. Akibatnya draft berbaris selagi sakelar mati hanya dapat dihapus, atau diubah sesudah sakelar nyala.
- **Jumlah alokasi** disimpan di form dan dikirim sebagai string desimal (paling banyak 4 desimal, half-up). Keterbatasan: tampilan `NumberInput` (komponen bersama, tidak diubah) masih lewat `Number`, sehingga nilai di atas 15-16 digit dapat tampil tidak persis.
- **Daftar tagihan terbuka** dibatasi di SQL (200 baris); total dihitung satu query agregat dengan pembulatan per faktur. Kolom invoice bertipe `double`; query meng-`CAST` ke `DECIMAL` (eksak di MySQL; SQLite tetap REAL). Belum diuji di MySQL.
- **Pemeriksaan relevansi panel** (`allocationPanelVisible` dan pendaftaran `allocationPanel`) berupa closure, jadi tidak berjalan pada partial reload prop lain; pada panel yang tidak berlaku `allocationPanel` bernilai null dan tidak deferred.
- **`FinanceBranchAccess`** `scoped` dengan hasil disimpan per request, pengguna, dan cabang terpilih; panel memakai record yang sudah dimuat sehingga jumlah query tidak bertambah per baris.

### Belum dicakup (perilaku lama, di luar Task 10)

Nota kredit otomatis saat persetujuan retur tidak memeriksa cabang; pembalikan alokasi tidak mencatat pelakunya. Sudah ditutup sesudah Task 10: pemeriksaan ulang kurs draft yang disimpan selagi sakelar mati (P1); afiliasi dan cabang nonaktif pada `BranchController::switch` (SEC-16 dan SEC-19, lewat `BranchAccess::canSwitchTo`); override kurs faktur dan batas cabang daftar dan rincian faktur (U-10-2 dan P3, PR #377, merged; lihat tabel keputusan di atas). Yang masih di luar cakupan dari bagian P3 dan SEC-19: baris anak faktur dan `PaymentSchedule` lewat pemilih generik, daftar status posting GL (`index`), dan pengguna yang semua cabangnya nonaktif di luar finance (lihat "Tugas lanjutan sesudah Fase 4" di `tasks.md` dan decision log).

## Konfirmasi yang Masih Diperlukan

D-16, D-17, D-18, Q-P4-1…4, Q-T8-1, Q-T9-1…3, U-8-1…7, dan U-9-1…7 sudah diputuskan; jalan keluar retur tanpa kredit (Requirement 12.2(e)) diputuskan lewat J1 dan J2. U-10-1…6, kurs ketikan saat pengajuan/persetujuan (P1), cabang bawaan (P2), pembatasan daftar/detail faktur (P3), gugurnya persetujuan kurs (N-1), U-10-7, dan U-10-8 diputuskan 5 Desember 2026. Disetujui pemilik produk 8 Desember 2026: jawaban 404 seragam untuk dokumen cabang lain dengan pengecualian pesan "pilih cabang dulu" (P3), dan kurs faktur yang persis sama dengan kurs dokumen sumber bukan override (U-10-2, opsi c). Masih menunggu konfirmasi pemilik produk (usulan 7 Desember 2026): (a) pembatasan cabang Laporan Invoice Penjualan/Pembelian lewat subselect pada tabel faktur (P3); (b) U-10-2 pada faktur hanya selagi sakelar nyala; (c) definisi transaksi N-1 faktur (pihak, dokumen asal, faktur yang diretur); (d) SO/PO baru dihitung sebagai sumber kurs bila minimal satu baris faktur berasal darinya (belum dikerjakan); (e) tafsir pengguna multi-cabang: pengguna yang memiliki cabang A dan B dan sedang memilih A mendapat 404 untuk dokumen cabang B (perilaku kode saat ini); (f) usulan syarat tambahan untuk sumber kurs: pelanggan/pemasok pada SO/PO harus sama dengan pelanggan/pemasok faktur (tanpa syarat ini, faktur dapat memakai kurs SO/PO milik pihak lain di cabang yang sama tanpa izin dan alasan; dampaknya kecil karena SO/PO itu sendiri sudah disetujui, tetapi ia melonggarkan kontrol izin).

Butir lain yang masih menunggu pemilik produk atau diterapkan sementara tanpa keputusan eksplisit (dikumpulkan dari `tasks.md` dan decision log pada checkpoint Fase 4, 10 Desember 2026; bukan keputusan baru, rujukan ke butir yang sudah tertulis): (g) butir "Pertanyaan Terbuka" Task 2, 3, 4, dan 5 di `tasks.md` yang belum bertanda dijawab (mis. lima tipe kurs, kurs kebalikan disimpan `1/kurs`, konversi nilai dasar invoice valas yang aktif tanpa sakelar, `stock_total` dan nilai aset Purchase Invoice valas yang belum dikonversi, retensi berkas log backfill pihak); (h) [diputuskan 12 Desember 2026: B-2 dan pemeriksaan NILAI tagihan saat pembatalan retur dikerjakan, lihat "Pembatalan retur: jejak penerapan dan nilai tagihan"]; (i) lanjutan SEC-19: pengguna yang semua cabangnya nonaktif di luar finance (terima sebagai batas sementara atau gagal-tertutup penuh), `canBeDefault` yang masih menerima cabang nonaktif, dan `isMainBranchUser` yang tidak memeriksa `is_disabled` (sisa lanjutan SEC-19; SEC-10 sendiri dikerjakan 12 Desember 2026); (j) [T-4 diputuskan dan dikerjakan 13 Desember 2026: jurnal pemindahan dana antar rekening; sisa T-4a, selisih kurs transfer lintas mata uang, tetap menunggu pemilik produk, lihat decision log], (K6 terjawab 13 Desember 2026, pemilik produk: Journal Voucher dilarang memakai akun kontrol dan invoice tanpa pelanggan/pemasok ditolak; sudah dikerjakan, lihat decision log). Retur Delivery Note dan Purchase Receipt semula ditunda (7 Desember 2026), lalu diputuskan dan dikerjakan 13 Desember 2026 (pemilik produk): pembatalan DN/PR yang disetujui membalik seluruh efeknya lewat `DeliveryNoteCancellation` dan `PurchaseReceiptCancellation`, retur dibalik lewat jejak `stock_return_applications`; rincian dan batas ada di decision log dan `tasks.md` (Pembatalan DN/PR dan retur DN/PR). Kolom "dibayar" laporan faktur dari `payment_allocations` semula ikut ditunda, lalu dikerjakan 13 Desember 2026 atas persetujuan pemilik produk (migration `2026_12_13_100001`; lihat `tasks.md`, B-3).
