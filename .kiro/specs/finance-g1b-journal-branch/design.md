# Design Document: Finance G1b — Cabang pada Jurnal Posting Otomatis

## Overview

Jalur data cabang sudah lengkap dari `PostingContext` sampai baris `general_ledgers` (lihat "Kondisi nyata" di `requirements.md`). Pekerjaan G1b karena itu kecil di engine dan besar di aturan. Ada empat bagian:

1. **Penentu cabang (branch source)**: satu aturan per jenis sumber jurnal. Posting baru dan backfill memakai aturan yang sama.
2. **Pabrik konteks** mengoper hasil penentu cabang ke `PostingContext::$branchId`, menggantikan `null`.
3. **Cabang per baris (opsional)** pada `JournalLineDraft` khusus untuk revaluasi dan pembalikan, dengan validasi keseimbangan per cabang.
4. **Backfill** jurnal lama lewat satu service dan perintah. Polanya meniru `PartyLineBackfillService` (K4): UPDATE query builder `WHERE branch_id IS NULL`, hanya `branch_id` dan `updated_at`, log, `--dry-run`, terdaftar di allowlist. Sesudahnya proyeksi saldo dibangun ulang.

Laporan tidak perlu diubah cara menyaringnya, karena semuanya sudah menyaring menurut cabang baris. Yang berubah hanya peringatan G1 (menjadi bersyarat), Rekap Pajak (U-G1b-14, disetujui 10 Desember 2026), dan test yang menegaskan perilaku lama.

## Keadaan sekarang

```mermaid
flowchart LR
    subgraph Pabrik konteks
        SI[SalesInvoicePostingContextFactory]
        PI[PurchaseInvoicePostingContextFactory]
        PE[PaymentEntryPostingContextFactory]
        DN[DeliveryNotePostingContextFactory]
        PR[PurchaseReceiptPostingContextFactory]
        SE[StockEntryPostingContextFactory]
        AS[AssetPostingContextFactory x4]
        AR[AllocationReclassPoster x2]
    end
    SI & PI & PE & DN & PR & SE & AS & AR -->|"branchId: null"| CTX[PostingContext]
    CTX --> PS["PostingService::resolveDrafts<br/>branchId: ctx->branchId"]
    PS --> JD[JournalDraft]
    JV[JournalVoucherService] -->|"voucher->branch_id"| JD
    RV[JournalReversalService] -->|"original->branch_id (header)"| JD
    FX[FxRevaluationService] -->|tanpa cabang| JD
    YE[YearEndClosingService] -->|tanpa cabang| JD
    JD --> JS["JournalService::post<br/>header.branch_id = draft.branchId<br/>setiap baris.branch_id = draft.branchId"]
    JS --> J[(journals)]
    JS --> GL[(general_ledgers)]
    JS --> AB[("account_balances<br/>akun x periode x cabang")]
    GL --> V[report_ledger_line_view<br/>branch_id = gl.branch_id]
```

## Architecture

```mermaid
flowchart TD
    subgraph BS["Penentu cabang (app/Services/Finances/Ledger/Branch)"]
        REG[SourceBranchRegistry]
        SUB["BranchSubject<br/>sourceType, sourceId, postingKey, tanggal"]
        RES["BranchResolution<br/>branchId atau null + alasan"]
        DOC[DocumentBranchSource<br/>SI, PI, PE, JV]
        STK[StockDocumentBranchSource<br/>DN, PR, SE + cadangan gudang]
        AST[AssetBranchSource<br/>jadwal, aset, penyesuaian, pelepasan]
        NON[NoBranchSource<br/>FiscalYear, FxRevaluation, tanpa sumber]
        REG --> DOC & STK & AST & NON
    end
    F["Pabrik konteks / listener"] -->|forDocument| REG
    REG --> RES
    RES -->|branchId| CTX[PostingContext]
    CTX --> PS[PostingService] --> JS[JournalService]
    FX[FxRevaluationService] -->|"per posisi: forDocument"| REG
    FX -->|"JournalLineDraft.branchId"| JS
    RV[JournalReversalService] -->|"salin branch_id per baris"| JS
    CMD["finance:backfill-journal-branches"] --> BF[JournalBranchBackfillService]
    BF -->|"muat dokumen per jendela, lalu forDocument"| REG
    BF -->|"UPDATE ... WHERE branch_id IS NULL"| J[(journals)] & GL[(general_ledgers)]
    BF -->|forget| STAT[BalanceProjectionStatus]
    BF --> LOG[JournalBranchBackfillLog]
```

**Aturan ketergantungan.** Posting Engine (`app/Services/Finances/Posting`) tetap tidak mengenal model dokumen (P-8). Registry dan sumber generik berada di `app/Services/Finances/Ledger/Branch`, lapisan yang sudah boleh mengenal model Finances (preseden: `JournalBackfillService`, `PartyLineBackfillService`). Sumber yang mengenal model Inventory atau Asset hidup di domain pemiliknya (`app/Services/Inventory/Accounting`, `app/Services/Asset/Accounting`) dan didaftarkan ke registry di service provider. Polanya sama dengan `PostedAccountRecorderRegistry` dan `PanelSourceRegistry`.

## Components and Interfaces

### `BranchSubject` dan `BranchResolution`

```php
final readonly class BranchSubject {
    public function __construct(
        public string $sourceType,          // morph class sumber jurnal
        public string $sourceId,
        public ?string $postingKey,         // membedakan pelepasan aset (purpose `disposal:{sales_invoice_item_id}`) dari scrap
        public CarbonInterface $date,       // tanggal jurnal; dipakai sumber aset saat backfill (lokasi pada tanggal itu)
        public bool $historical = false,    // true pada backfill: lokasi aset direkonstruksi dari riwayat
    ) {}
}

final readonly class BranchResolution {
    public const DOCUMENT_MISSING      = 'document_missing';
    public const DOCUMENT_WITHOUT_BRANCH = 'document_without_branch';
    public const NOT_COMPANY_BRANCH    = 'not_company_branch';
    public const ASSET_WITHOUT_LOCATION = 'asset_without_location';
    public const ASSET_HISTORY_UNCLEAR = 'asset_history_unclear';
    public const MIXED_WAREHOUSES      = 'mixed_warehouses';
    public const MANUAL_WITHOUT_SOURCE = 'manual_without_source';
    public const CLOSING               = 'closing';
    public const REVALUATION           = 'revaluation';
    public const UNKNOWN_SOURCE        = 'unknown_source';

    public function __construct(public ?string $branchId, public ?string $reason = null, public array $notes = []) {}
}
```

`notes` membawa catatan yang tidak menghalangi pengisian. Contohnya `disposal_branch_differs` (U-G1b-6) dan `warehouse_fallback` (U-G1b-7), yang dihitung laporan backfill.

### `SourceBranchSource` (antarmuka) dan `SourceBranchRegistry`

```php
interface SourceBranchSource {
    /** @return list<string> morph class sumber jurnal yang ditangani */
    public function sourceTypes(): array;

    /** Petunjuk kinerja: memuat dokumen (tanpa global scope, termasuk soft-deleted) untuk banyak subjek sekaligus; dipakai backfill. Hasil `resolve` tidak boleh berbeda dengan atau tanpa pemanggilan ini. */
    public function preload(array $subjects): void;

    /** Satu titik aturan. Selalu membaca dokumen dari database lewat `DocumentBranchReader`; tidak menerima model dari pemanggil. */
    public function resolve(BranchSubject $subject): BranchResolution;

    /** Membuang cache dalam memori; dipanggil backfill sesudah tiap jendela. */
    public function flush(): void;
}
```

`SourceBranchRegistry::resolve(BranchSubject)` memilih sumber menurut `sourceType`. Pilihan implementer (dicatat 10 Desember 2026): `resolve` tidak punya parameter `?Model`, karena membaca ulang dokumen lewat `DocumentBranchReader` (cache satu request/job, didaftarkan `scoped`) lebih sederhana dan menjamin pabrik konteks serta backfill memakai jalur baca yang sama; pemanggil yang memegang model memakai pembantu `branchIdFor(Model, CarbonInterface, ?postingKey)`. Kolom `branch_id` dokumen yang tidak ada (skema uji, atau kolom runtime belum dibuat) dibaca sebagai "dokumen ada, tanpa cabang" (`document_without_branch`), bukan galat, dan pembaca menulis satu baris log peringatan per tabel per instance. Akibat untuk Task 6: dry-run tidak dapat membedakan masalah skema dari dokumen yang memang tanpa cabang, dan daftar alasan tidak ditambah karena dikunci Requirement 5.10; operator memeriksa log peringatan itu. Aturan untuk pemanggil batch: cache dokumen `DocumentBranchReader` hidup selama satu scope (satu request atau job) dan tumbuh tanpa batas pada proses konsol yang panjang, karena scope konsol tidak pernah diatur ulang. Setiap perintah artisan atau job batch yang memposting atau menentukan cabang banyak dokumen WAJIB memanggil `SourceBranchRegistry::flush()` per batch, termasuk backfill Task 6 (per jendela). Tes yang mengubah cabang dokumen di tengah satu scope juga harus memanggil `flush()`. Tipe yang tidak terdaftar menghasilkan `UNKNOWN_SOURCE`, tidak melempar. Semua sumber memvalidasi hasil akhirnya lewat satu pemeriksa, `CompanyBranchCheck`. Pemeriksa ini menerima baris `branches` yang ada (termasuk yang di-soft-delete, karena cabang historis tetap sah untuk jurnal lama) **dan** tidak punya `branchable_type`/`branchable_id` (cabang perusahaan, SEC-11). Selain itu hasilnya `NOT_COMPANY_BRANCH`. Pemeriksa dibandingkan dengan `BranchAccess::companyBranches()` lewat test supaya definisi "cabang perusahaan" tidak bercabang dua.

### Sumber per domain

| Sumber | Lokasi | Tipe | Aturan |
|---|---|---|---|
| `DocumentBranchSource` | `Finances/Ledger/Branch` | `SalesInvoice`, `PurchaseInvoice`, `PaymentEntry`, `JournalVoucher` | Kolom `branch_id` dokumen (U-G1b-1, U-G1b-3, U-G1b-4). Untuk Journal Voucher hasilnya sama dengan perilaku sekarang |
| `StockDocumentBranchSource` | `Inventory/Accounting` | `DeliveryNote`, `PurchaseReceipt`, `StockEntry` | Kolom `branch_id` dokumen. Bila kosong, cabang gudang semua baris bernilai (baris item tidak dihapus dengan `quantity` bukan nol; DN: `delivery_note_items.source_warehouse_id`; PR: `purchase_receipt_items.target_warehouse_id`; SE: `source_warehouse_id`/`target_warehouse_id` baris) bila tepat satu cabang; selain itu `MIXED_WAREHOUSES` (U-G1b-7) |
| `AssetBranchSource` | `Asset/Accounting` | `AssetDepreciationSchedule`, `Asset`, `AssetValueAdjustment` | Jadwal dan penyesuaian: aset terkait. Aset: purpose `disposal:{item}` → cabang Sales Invoice baris itu, dengan catatan bila lokasi aset beda cabang (U-G1b-6); selain itu (scrap) lokasi aset. Lokasi: `assetLocation.branch_id` saat posting. Pada backfill (`historical`), lokasi pada tanggal jurnal direkonstruksi dari riwayat hanya bila perpindahannya jelas (lihat "Lokasi aset historis"). Tanpa lokasi: `ASSET_WITHOUT_LOCATION` (U-G1b-5, U-G1b-11) |
| `NoBranchSource` | `Finances/Ledger/Branch` | `FiscalYear` (penutup), `FxRevaluation`, sumber kosong | Selalu null dengan alasan `CLOSING`, `REVALUATION`, atau `MANUAL_WITHOUT_SOURCE` (U-G1b-9, U-G1b-12) |

Kolom runtime `assets.branch_id` sengaja tidak dibaca. `AssetService` tidak pernah mengisinya, sehingga nilainya tidak bermakna.

### Pemakaian di pabrik konteks dan listener

Setiap pabrik mengganti `branchId: null` dengan:

```php
branchId: $this->branches->branchIdFor($doc, $transactionDate),
```

Ketentuan per titik:

- `SalesInvoicePostingContextFactory::forPosting`, `PurchaseInvoicePostingContextFactory`, `DeliveryNotePostingContextFactory::forPosting`, `PurchaseReceiptPostingContextFactory`, dan `StockEntryPostingContextFactory::forApproval` memakai dokumen yang sudah dipegang.
- `PaymentEntryPostingContextFactory::forApproval` mengisi `'branchId'` pada array konteks. Konteks pelunasan (`settlementContext`) mewarisinya. `forGuard` boleh tetap null, karena konteks guard tidak memposting.
- **Pembaruan 11 Desember 2026 (pemilik produk):** cabang Payment Entry pada pembayaran faktur diturunkan dari faktur yang dibayar (`DerivedDocumentBranch::forPaymentEntry`), sehingga jurnal pelunasan jatuh di cabang faktur; penentu cabang jurnal tidak berubah (tetap membaca `branch_id` dokumen).
- `AllocationReclassPoster::advanceApplication` memakai cabang Payment Entry. `creditNoteContext` memakai cabang dokumen retur. `assertCreditNoteAccount` tidak terpengaruh, karena resolusi akun tidak peka cabang.
- `AssetPostingContextFactory` menentukan cabang jurnal sendiri lewat `SourceBranchRegistry::branchIdFor` (disetujui pemilik produk 10 Desember 2026; menggantikan rancangan awal "listener mengoper `?string $branchId`"). Keempat listener (`PostDepreciationEntry`, `PostScrapWriteOff`, `PostValueAdjustmentEntry`, `PostAssetDisposalGainLoss`) tidak berubah dalam hal cabang: mereka tetap memilih `AssetCategoryAccount` dari lokasi aset (`$asset->branch()`), nilai yang sama dengan yang dibaca `AssetBranchSource` untuk cabang jurnal, sehingga akun dan cabang tidak berbeda sumber (Requirement 2.4). Untuk pelepasan, `AssetCategoryAccount` tetap dicari dengan cabang lokasi aset (perilaku sekarang), sedangkan cabang jurnal adalah cabang faktur (U-G1b-6). Kunci posting pelepasan dibangun ulang di pabrik dengan bentuk `{sourceType}:{sourceId}:{purpose}` (purpose dari `AssetDisposalRule::purpose($lineId)`), menyalin `PostingService::postingKey()`; `AutomaticJournalBranchTest` mengunci kunci itu terhadap kunci jurnal yang benar-benar ditulis.
- `DiscountSplitMappingValidator` (konteks uji tanpa posting) tetap null.

### Cabang per baris

- `JournalLineDraft` mendapat `public ?string $branchId = null` (parameter terakhir, bernama, sehingga pemanggil lama tidak berubah).
- `JournalService::insertLines` menulis `$line->draft->branchId ?? $draft->branchId`.
- `JournalService::insertJournal` menulis header `draft->branchId` bila tidak ada baris yang menimpa cabang. Bila baris memakai cabang sendiri, header diisi cabang itu bila semua baris sama; selain itu null.
- `JournalDraftValidator::validate` menambah pemeriksaan: bila ada baris dengan `branchId` sendiri, kelompokkan baris menurut cabang efektif dan tolak (`InvalidJournalException`, pesan baru) bila suatu kelompok tidak seimbang dalam minor unit.
- `NormalizedLine` dan `NormalizedJournal` membawa cabang efektif per baris supaya `AccountBalanceProjector::apply` membaca nilai baris yang tersimpan (projector sudah membaca `$line->branch_id` dari model tersimpan, jadi tidak berubah).
- `JournalReversalService::reverse` mengisi `branchId: $line->branch_id` pada setiap `JournalLineDraft` dan tetap mengisi header dari `$original->branch_id`. Untuk jurnal satu cabang hasilnya sama dengan sekarang. Pengecualian jurnal legacy (disetujui pemilik produk 10 Desember 2026, Requirement 3.3): bila cabang baris jurnal asal tidak seimbang per kelompok (`JournalDraftValidator::branchGroupsBalanced`), semua baris pembalik memakai cabang header asal seperti sebelum G1b; akibatnya baris asal tanpa cabang pada jurnal semacam itu ikut cabang header. Jurnal sesudah G1b selalu seimbang per kelompok, jadi pengecualian ini hanya mengenai data lama.

### Revaluasi (Fase 6, U-G1b-8 disetujui 10 Desember 2026)

`FxRevaluationService::postUnderLock`:

1. Untuk setiap posisi berdokumen (`document_type`/`document_id`), cabang diambil dari `SourceBranchRegistry` (sekali per dokumen, dimuat per batch). Posisi kas/bank: null.
2. Baris posisi mendapat `branchId`.
3. Akumulasi `$debit`/`$credit` lawan dipisah per cabang. Untuk setiap cabang ditulis satu baris laba (`$gain`) dan/atau rugi (`$loss`) bercabang itu, sehingga setiap kelompok seimbang (divalidasi Requirement 3.2).
4. `posting_key`, `fx_revaluations`, dan `fx_revaluation_lines` tidak berubah bentuk. Jumlah baris lawan bertambah dari paling banyak 2 menjadi paling banyak 2 × jumlah cabang. Total laba dan rugi tetap sama.
5. Pembalikan terjadwal (`AutoReverseRevaluationsCommand` → `JournalReversalService`) menyalin cabang per baris.
6. `RevaluationPreview` dan halaman revaluasi tidak berubah, karena pratinjau menampilkan posisi, bukan baris lawan.
7. Urutan baris: baris posisi tetap dalam urutan pratinjau; baris lawan per cabang (laba lalu rugi, kelompok cabang terurut, tanpa cabang lebih dulu) ditulis sesudahnya. Untuk satu kelompok urutannya sama dengan sebelum G1b.
8. Risiko yang dicatat (10 Desember 2026, `requirements.md` risiko 5): revaluasi multi-cabang berheader kosong diperlakukan filter tingkat header sebagai jurnal tanpa cabang. Dampak lain: halaman rincian jurnal (`JournalController::lines`) memuat semua baris, termasuk baris bertanda cabang lain, dan pengguna cabang mana pun yang punya izin pembalikan dapat membalik jurnal itu (`JournalReverseRequest` memakai `isInActiveBranch`, yang menganggap header kosong sebagai milik semua cabang). Tidak diubah; dibahas pada peninjauan U-G1b-15 sesudah staging.

### Jurnal penutup tahun

Tidak berubah (U-G1b-9). Alasannya ada di temuan 11: `FinancialStatementBuilder::balanceSheet` menghitung "laba ditahan" per kolom dari saldo awal akun laba rugi (`sections[$id] === null`), sehingga laba tahun lalu cabang A muncul di Neraca cabang A walau baris penutupnya tanpa cabang. Kelompok tanpa cabang (baris penutup dan akun laba ditahan) hanya terbaca di laporan semua cabang dan tetap seimbang di sana. Test pada Task 6 membuktikannya.

### Backfill: `JournalBranchBackfillService`

Lokasi: `app/Services/Finances/Ledger/JournalBranchBackfillService.php`. Log: `JournalBranchBackfillLog`, meniru `PartyLineBackfillLog`. Perintah: `app/Console/Commands/Finances/BackfillJournalBranchesCommand.php`.

```
run(bool $dryRun = false, int $chunk = 500, ?int $limit = null, ?JournalBranchBackfillLog $log = null): array
```

Alur per jendela (`journals.id > kursor ORDER BY id LIMIT chunk`, tanpa saringan lain, mengikuti alasan kinerja `PartyLineBackfillService`):

1. Baca kolom `id, source_type, source_id, posting_key, transaction_date, branch_id, is_closing, is_revaluation, reverses_journal_id, status` tanpa global scope.
2. Jurnal `is_closing` atau `is_revaluation`, termasuk pembaliknya: hitung pada `unresolved.closing` atau `unresolved.revaluation` dan jangan periksa konsistensinya. Revaluasi sesudah deploy sah berheader kosong dengan baris bercabang (Requirement 3.2, 5.6).
3. Jurnal lain yang headernya terisi: hitung `already_assigned`. Bila barisnya masih ada yang kosong, hitung `inconsistent` dan jangan tulis.
4. Jurnal lain yang headernya kosong: baca cabang barisnya (satu query per jendela, `GROUP BY journal_id`). Bila ada baris bercabang, hitung `inconsistent` dan jangan tulis.
5. Pembalik (`reverses_journal_id` terisi) memakai subjek jurnal **asal** (sumber, `posting_key` asal, tanggal asal), sehingga pembalik dan asalnya selalu bercabang sama.
6. `preload` sumber per tipe, lalu `resolve` (`historical = true`).
7. Dalam satu transaksi per jendela, untuk setiap jurnal yang punya cabang:
   - `UPDATE journals SET branch_id = ?, updated_at = ? WHERE id = ? AND branch_id IS NULL`. Bila 0 baris terpengaruh, jurnal dihitung `concurrent` dan barisnya dilewati.
   - `UPDATE general_ledgers SET branch_id = ?, updated_at = ? WHERE journal_id = ? AND branch_id IS NULL`. Termasuk baris soft-deleted, karena tidak ada saringan `deleted_at`.
   - Catat ke log sebelum commit.
8. Sebelum UPDATE pertama pada jalan sungguhan: `BalanceProjectionStatus::forget()` (Requirement 6.1).

Baris tanpa jurnal (`journal_id` null, data pra-Fase 1) tidak disentuh. `general_ledgers.journal_id` sudah NOT NULL (`2026_11_21_100002`), jadi baris semacam itu hanya ada bila backfill Fase 1 belum dijalankan. Laporan backfill menghitungnya sebagai `lines_without_journal`.

Keluaran `run()` mengikuti bentuk `PartyLineBackfillService`:

```
{
  dry_run, examined, filled_journals, filled_lines,
  filled_by_source: {<morph>: int},
  already_assigned, concurrent, inconsistent, lines_without_journal,
  unresolved: {document_missing, document_without_branch, not_company_branch, asset_without_location,
               asset_history_unclear, mixed_warehouses, manual_without_source, closing, revaluation, unknown_source},
  notes: {disposal_branch_differs, warehouse_fallback, cross_branch_allocations},
  log_path, limit_reached
}
```

`cross_branch_allocations` dihitung dari `payment_allocations` aktif (`status = active`) yang cabang Payment Entry-nya (`payment_entries.branch_id`) berbeda dari cabang dokumen `allocatable` (Sales/Purchase Invoice), keduanya terisi. Sejak 11 Desember 2026 Payment Entry pembayaran faktur mengikuti cabang faktur, jadi angka ini terutama menghitung Payment Entry lama, nota kredit, dan uang muka. Pilihan implementer (Task 6): cabang dokumen dipakai, bukan cabang jurnal, karena jurnal pelunasan memang mengikuti cabang Payment Entry (U-G1b-3); hasilnya sama sebelum dan sesudah backfill, dan dry-run melaporkan angka yang sama dengan jalan sungguhan. Angka ini memberi gambaran besarnya U-G1b-3 di staging.

#### Lokasi aset historis (U-G1b-11)

Untuk aset pada tanggal `D`:

1. Ambil baris `asset_movement_items` milik aset dari `asset_movements` yang disetujui (status submitted, tidak dihapus, bertujuan terisi), urut `transaction_date`, `created_at`, lalu `id`.
2. Bila tidak ada perpindahan sesudah `D`: lokasi sekarang.
3. Bila ada: lokasi = `source_location_id` dari perpindahan pertama sesudah `D`.
4. Bila rantai tidak konsisten (lokasi tujuan perpindahan sebelumnya tidak sama dengan lokasi asal berikutnya) atau `source_location_id` kosong: `ASSET_HISTORY_UNCLEAR`.
5. Dua syarat ketat tambahan (disetujui pemilik produk 10 Desember 2026): tujuan perpindahan terakhir harus sama dengan lokasi aset sekarang (bila tidak, lokasi diubah di luar perpindahan), dan perpindahan berstatus `canceled` bertujuan terisi sesudah `D` membuat lokasi tak tentu (pembatalan tidak mengembalikan lokasi dan statusnya tidak menunjukkan apakah pernah berlaku). Keduanya menghasilkan `ASSET_HISTORY_UNCLEAR`.

Zona waktu (dikerjakan di Task 6.1; `JournalBranchBackfillService` mengubah tanggal jurnal ke hari kalender perusahaan, diuji pada hari yang sama dan dekat tengah malam): `asset_movements.transaction_date` bertipe `date` dalam hari kalender perusahaan, sedangkan `journals.transaction_date` memakai konvensi hari penyimpanan. Sebelum `BranchSubject` historis dibangun, tanggal jurnal HARUS diubah ke hari kalender perusahaan; kalau tidak, perpindahan pada hari yang sama atau dekat tengah malam dapat dibaca sebelum/sesudah jurnal secara keliru. Task 6 menambah test untuk perpindahan pada hari yang sama dan dekat tengah malam.

Posting baru tidak memakai ini (`historical = false`), karena lokasi sekarang memang lokasi saat posting. Ketepatan arti "disetujui" pada `asset_movements` (bentuk kolom `status` JSON `Submitable`) diverifikasi pada Task 1.

### Peringatan laporan

- `FinanceReportNotices` mengganti peringatan tetap `branch_incomplete` dengan query bersyarat. Query menghitung `COUNT(DISTINCT gl.journal_id)` dari baris `general_ledgers` yang:
  - aktif (`deleted_at IS NULL`) dan `gl.branch_id IS NULL`;
  - bertanggal dalam rentang, dengan batas `storageDayStart` yang sama dengan `BalanceReader`;
  - di-join ke `journals` dengan `status IN ('posted','reversed')`, `is_closing = 0`, dan `source_type` bukan `JournalVoucher` dan tidak null;
  - bukan bagian jurnal `is_revaluation`.
  
  Pengecualian revaluasi dipakai karena satu-satunya baris tanpa cabang yang sah di sana adalah baris kas/bank (U-G1b-8). **Bentuk final (Task 7.4, 10 Desember 2026):** jurnal dibaca lebih dulu menurut `journals.transaction_date` (berindeks) dengan `EXISTS` baris aktif tanpa cabang (indeks `(journal_id, line_no)`), karena bentuk baris-dulu memindai seluruh jurnal pada SQLite; hitungan memakai tanggal jurnal, yang sama dengan tanggal barisnya. Keterangan revaluasi dibaca dengan satu query `exists` terpisah. Revaluasi lama hasil backfill (U-G1b-12) ikut terkecualikan dan disebut di keterangan tetap.
  
  Hitungan dibaca dari cabang baris, bukan header, karena header revaluasi multi-cabang sah kosong. Bila rentang memuat jurnal revaluasi, laporan per cabang menambah keterangan tetap: "baris kas/bank revaluasi tidak bercabang". Teks baru memuat jumlah jurnal. Kunci `branch_incomplete` dipertahankan supaya penanganan halaman/PDF/CSV yang ada tidak berubah. Indeks `(account_id, transaction_date)` tidak membantu query ini, jadi kinerjanya diukur pada Task 7.4. Bila lambat, pilihannya membaca `journals` dulu menurut `transaction_date` (berindeks) lalu memeriksa barisnya per jurnal.
- Peringatan baru `branch_cross_allocation`: tampil pada laporan per cabang bila `payment_allocations` aktif bertanggal dalam rentang punya salah satu sisi di cabang filter dan sisi lain di cabang berbeda. Definisinya satu tempat, `Ledger\Branch\CrossBranchAllocations`, dipakai peringatan dan hitungan backfill: cabang sisi pemberi = `COALESCE(payment_entries.branch_id, faktur retur.branch_id)` (alokasi nota kredit tanpa Payment Entry memakai faktur retur pada `source_type`/`source_id`; review putaran 3, I-1), cabang sisi dokumen = cabang faktur yang dilunasi.
- Peringatan baru `branch_opening` (U-G1b-19, review putaran 3, I-3): hitungan jurnal dengan kriteria `branch_incomplete` yang bertanggal SEBELUM tanggal mulai rentang; hanya untuk laporan bersaldo awal (`FinanceReportNotices::for(..., openingBalance: true)` pada Neraca Saldo, Buku Besar, Arus Kas; kunci `BRANCH_OPENING` pada Buku Besar Pihak). Biayanya satu query tambahan berbentuk sama dengan hitungan utama tanpa batas bawah tanggal; masuk daftar ukur MySQL Task 8.2.
- `PartyStatementReport`: `statement_branch` dihapus dan diganti peringatan `branch_cross_allocation` (Requirement 7.3), bersama `branch_incomplete` bersyarat dan `branch_opening`; keterangan revaluasi tidak dipakai karena buku besar pihak tidak memuat jurnal revaluasi. Disetujui pemilik produk 10 Desember 2026 (U-G1b-20; rumusan design sebelumnya "teks baru yang merujuk dua peringatan" diganti rumusan Requirement 7.3 yang lebih tegas). Hitungan alokasinya disaring ke faktur sisi laporan dan pihak yang dipilih (U-G1b-21, M-4).
- Catatan implementasi laporan (Task 7, 10 Desember 2026; pilihan implementer, alasan dirumuskan implementer): (a) `FinanceReportNotices::branchNotices()` dipakai kelima laporan lewat `for()` dan buku besar pihak; rentang pembanding (Laba Rugi, Neraca, Arus Kas) ikut diperiksa dengan kunci berawalan `compare_` bila tidak tercakup rentang laporan, seperti catatan kualitas data. (b) CSV Arus Kas membawa semua kunci cakupan cabang (`branch_incomplete`, `branch_opening`, `branch_revaluation`, `branch_cross_allocation`, juga yang berawalan `compare_`); CSV laporan lain tidak berubah. (c) `branch_cross_allocation` menghitung `payment_allocations` aktif SEKARANG menurut `allocated_at`, dengan cabang dari dokumen (Payment Entry, atau faktur retur pada nota kredit, dan faktur yang dilunasi) di kedua sisi, sama dengan hitungan backfill; pada buku besar pihak dipersempit ke faktur sisi laporan dan pihak yang dipilih. Tafsiran (a) sampai (c) dan penyaringan `journals.transaction_date` DISETUJUI pemilik produk 10 Desember 2026 (U-G1b-20, U-G1b-21). (d) Pemeriksaan skema kolom runtime `branch_id` dilakukan sekali per instance (empat query metadata). (e) Rekap Pajak: dengan filter cabang, id faktur ber-PPN dibaca dari baris pajak TANPA filter cabang baris (rencana cepat yang sama dengan laporan semua cabang, Task 9.2 Fase 5; review putaran 3, I-2) karena populasi faktur menurut cabang FAKTUR (`fakturCandidates` menyaring `si.branch_id`); angkanya tidak berubah. Selisih terhadap PPN bagian jurnal (yang menurut cabang BARIS) tampil sebagai sebab yang sudah ada (`other`).
- **Menunggu keputusan pemilik produk (N-1, review perbaikan putaran 3):** Buku Besar Pihak: hitungan jurnal tanpa cabang (rentang dan saldo awal) tetap global, sedangkan hitungan alokasi sudah disaring per sisi dan pihak (U-G1b-21). Akibatnya angka "N jurnal" pada buku besar satu pelanggan bisa memuat jurnal pelanggan atau akun lain. Sesuai U-G1b-19 (kriteria sama dengan `branch_incomplete`). **Menunggu keputusan pemilik produk (bahasa awam: apakah peringatan jurnal tanpa cabang di buku besar satu pelanggan sebaiknya hanya menghitung jurnal pelanggan itu?). Rekomendasi: ya, kelak, dengan menyaring baris menurut pihak pada `general_ledgers`; tidak mendesak, karena peringatan yang berlebih lebih aman daripada yang kurang.**
- `TaxSummaryBuilder` (U-G1b-14, disetujui 10 Desember 2026): bagian jurnal menyaring `gl.branch_id`, bagian faktur tetap `si.branch_id`/`d.branch_id`. `tax_summary_branch` diganti teks baru.
- Kinerja: query peringatan memakai indeks `journals.transaction_date` yang ada. Targetnya tidak menambah lebih dari 100 ms pada data 1 juta baris (dicatat pada Task 7, mengikuti U-5-52).

## Data Models

Tidak ada tabel atau kolom baru. Perubahan data hanya pengisian `journals.branch_id` dan `general_ledgers.branch_id` yang kosong. `account_balances` dibangun ulang dari ledger.

U-G1b-18 diputuskan 10 Desember 2026: FK tidak diubah. Bila kelak FK diubah menjadi `restrictOnDelete`, migration-nya mengubah FK pada `journals` dan `general_ledgers` dan mempertahankan `nullable`. Spek ini tidak merencanakannya.

## Correctness Properties

| # | Properti | Diuji oleh |
|---|---|---|
| B-1 | Posting bercabang tidak mengubah multiset (akun, debit, kredit, pihak, asing, kurs, versi pajak, tanggal, `posting_key`) per dokumen dibanding posting tanpa cabang | golden per jenis posting (revaluasi: total per akun, karena baris dipecah per cabang menurut Requirement 9.1): `AutomaticJournalBranchTest` (sepuluh jenis dokumen) dan `CrossPostingBranchParityTest` (retur, pelunasan, uang muka, revaluasi) |
| B-2 | Partisi: Σ laporan per cabang + kelompok tanpa cabang = laporan semua cabang, per akun per periode | property test dataset acak: `BranchPartitionPropertyTest` (jalur view dan proyeksi) |
| B-3 | Setiap jurnal seimbang per kelompok cabang barisnya | property test (`BranchPartitionPropertyTest`) + validator |
| B-4 | Backfill idempoten; dry-run tanpa tulis; tidak menimpa nilai; tidak mengubah debit/kredit | test backfill |
| B-5 | Hasil backfill = hasil posting baru untuk dokumen yang sama (satu penentu cabang) | test pembanding |
| B-6 | Pembalik bercabang sama dengan asalnya per baris | test reversal dan backfill |
| B-7 | Proyeksi setelah rebuild = agregasi view per cabang (P-3 Fase 5 tetap hijau) | test proyeksi yang ada + kasus backfill |
| B-8 | Neraca per cabang seimbang sesudah jurnal penutup tahun tanpa cabang | test Fase 6 |

## Error Handling

- Penentu cabang tidak pernah melempar karena data tidak lengkap; ia mengembalikan alasan. Galat database tetap dilempar seperti biasa.
- `JournalDraftValidator` melempar `InvalidJournalException` baru (`branchGroupUnbalanced`) hanya pada jalur cabang per baris. Jalur dokumen satu cabang tidak dapat memicunya.
- Backfill yang gagal di tengah jendela membatalkan transaksi jendela itu saja. Log ditulis (dan di-fsync) sebelum commit; jendela yang gagal tidak punya penanda `committed_chunk`, sehingga pembaca log tahu bahwa catatan jendela itu tidak berlaku. Menjalankan ulang aman (B-4).

## Testing Strategy

- **Golden per jenis posting** (Task 3): memakai fixture yang ada (`BuildsFinanceFixtures`, `BuildsAssetFixtures`, `EnablesEnginePosting`). Untuk setiap jenis, posting dokumen bercabang dan tanpa cabang, lalu bandingkan baris jurnal tanpa kolom cabang.
- **Property** (Task 5): dataset acak dengan seed tetap di PHPUnit (pola P-3 Fase 5) yang mencampur dokumen dari 2–3 cabang, dokumen tanpa cabang, pembalikan, pembatalan, alokasi lintas cabang, dan revaluasi.
- **Backfill** (Task 6): menyiapkan jurnal tanpa cabang dengan memposting lewat engine lalu mengosongkan cabangnya dengan query builder di test, kemudian menjalankan service.
- **Arsitektur**: `LedgerWriteAllowlistTest` diperluas ke `journals`.
- **Laporan**: peringatan bersyarat, Rekap Pajak, Neraca per cabang sesudah penutupan.
- **Staging** (Task 8): dry-run, backfill, rebuild, reconcile, dan pembanding laporan semua cabang sebelum/sesudah. Hasilnya dilampirkan ke PR. **Diubah 11 Desember 2026 (pemilik produk): tidak diperlukan sekarang (data staging hanya uji coba, produksi belum punya data); backfill tidak perlu dijalankan. Pengukuran query peringatan di MySQL tetap SYARAT RILIS sebelum produksi berisi data nyata (bukan syarat menutup G1b), sama dengan requirements 10.2; uji tampilan laporan dengan pengguna cabang biasa opsional.**

Tidak menjalankan test ke MySQL dev. Test berjalan di SQLite seperti biasa. Verifikasi MySQL dilakukan di staging.

## Rollout

**Diubah 11 Desember 2026 (pemilik produk, jawaban langsung di chat): langkah 2 sampai 7 yang terkait backfill (menunggu antrean, dry-run, backfill, rebuild dan reconcile, pembanding laporan) TIDAK PERLU dijalankan di staging maupun produksi, karena data staging hanya data uji coba dan produksi belum punya data; langkah ini dijalankan hanya bila kelak ada data nyata.** Perintah dan kodenya tetap ada untuk dipakai bila kelak ada data nyata; urutan di bawah dipertahankan sebagai prosedur untuk saat itu.

1. **Deploy kode.** Tanpa migration. Tanpa sakelar (U-G1b-16). `db:seed` otomatis tidak menambah izin baru.
2. **Tunggu antrean posting kosong** (`queue:work` selesai; `GlPostingStatus` tidak ada yang `pending` lama). Job yang dibuat sebelum deploy tetap aman: konteks dibangun saat job berjalan.
3. **`php artisan finance:backfill-journal-branches --dry-run`**, simpan keluarannya, dan tinjau alasan cabang tak tentu bersama pemilik produk.
4. **`php artisan finance:backfill-journal-branches`** (dapat diulang).
5. **`php artisan finance:rebuild-balances`**, lalu **`php artisan finance:reconcile-balances`** sampai hijau.
6. Bandingkan Neraca Saldo, Laba Rugi, Neraca, dan Arus Kas semua cabang (snapshot sebelum langkah 3) dengan hasil sesudah langkah 5. Angkanya harus identik.
7. Peringatan G1 hilang sendiri untuk rentang yang sudah lengkap.

Rollback: revert kode. Jurnal yang sudah bercabang tetap benar dan tidak mengubah angka gabungan. Sesudah revert, posting baru kembali tanpa cabang. Bila peringatan bersyarat masih terpasang, peringatan itu menghitung jurnal baru tersebut. Bila peringatan ikut di-revert, peringatan tetap G1 yang lama kembali tampil.

## Berkas yang disentuh (perkiraan)

- Baru:
  - `app/Services/Finances/Ledger/Branch/{BranchSubject,BranchResolution,SourceBranchSource,SourceBranchRegistry,CompanyBranchCheck,DocumentBranchSource,NoBranchSource}.php`
  - `app/Services/Inventory/Accounting/StockDocumentBranchSource.php`
  - `app/Services/Asset/Accounting/AssetBranchSource.php`
  - `app/Services/Finances/Ledger/{JournalBranchBackfillService,JournalBranchBackfillLog}.php`
  - `app/Console/Commands/Finances/BackfillJournalBranchesCommand.php`
- Diubah:
  - Pabrik konteks:
    - `SalesInvoicePostingContextFactory`
    - `PurchaseInvoicePostingContextFactory`
    - `PaymentEntryPostingContextFactory`
    - `DeliveryNotePostingContextFactory`
    - `PurchaseReceiptPostingContextFactory`
    - `StockEntryPostingContextFactory`
    - `AssetPostingContextFactory`
    - `AllocationReclassPoster`
  - Listener aset: empat berkas
  - Ledger:
    - `JournalLineDraft`
    - `JournalService`
    - `JournalDraftValidator`
    - `NormalizedLine`
    - `JournalReversalService`
  - Fase 6: `FxRevaluationService`
  - Laporan:
    - `FinanceReportNotices`
    - `PartyStatementReport`
    - `TaxSummaryBuilder`/`TaxSummaryReport` (U-G1b-14)
  - `lang/{id,en}/report.php`
  - Service provider: registrasi registry
- Test diubah:
  - `AutomaticJournalBranchTest`
  - `ReturnCreditAllocationTest`
  - `LedgerWriteAllowlistTest`
  - test notice laporan yang menegaskan teks lama
- Dokumen:
  - `docs/prd/finance-engine-prd.md` (18.3 #4, 18.4)
  - `docs/prd/finance-decision-log.md`
  - `.kiro/specs/finance-p5-reporting/{requirements,design,tasks}.md` (G1, Requirement 9.5, U-5-27, U-5-39)

### Catatan implementasi backfill (Task 6, 10 Desember 2026)

- `JournalBranchBackfillLog` berupa berkas JSON Lines seperti `PartyLineBackfillLog`; tidak ada tabel atau migration baru (spek tidak memintanya), jadi tidak ada uji naik/turun migration. Uji MySQL 8 untuk perintah ini dilakukan di staging sebelum deploy (Task 8.2), sama seperti jalur SQL lain.
- Kedua UPDATE (`journals` lalu `general_ledgers`) bersyarat `branch_id IS NULL`. Baris Buku Besar hanya diisi untuk jurnal yang kini membawa cabang yang ditulis (daftar id jurnal yang benar-benar berubah; lihat butir penyempurnaan di bawah), sehingga jurnal yang headernya keburu diisi proses lain tidak pernah berakhir dengan header dan baris berbeda cabang. Jurnal seperti itu dihitung `concurrent`.
- `updated_at` jurnal ikut berubah (syarat Requirement 5.3), sehingga putaran pemeriksaan penutupan periode yang sedang berjalan kedaluwarsa (`FiscalPeriodService::hasLedgerActivitySince`). Jalankan backfill sebelum memulai putaran pemeriksaan.
- `examined` menghitung semua jurnal yang dibaca; `already_assigned` dan `inconsistent` dapat tumpang tindih (header terisi tetapi ada baris kosong), mengikuti langkah 3 di atas. `unresolved_total` ditambahkan pada laporan sebagai jumlah semua alasan cabang tak tentu.
- Penyempurnaan sesudah review (10 Desember 2026):
    - Subquery pada UPDATE baris diganti `whereIn('journal_id', ...)` atas id jurnal yang benar-benar berubah. Jurnal sudah dikunci `FOR UPDATE` di transaksi yang sama; bila UPDATE header ternyata mengubah lebih sedikit dari yang dikunci (basis data tanpa kunci baris), hanya jurnal yang kini membawa cabang tulisan ini dan `updated_at` penanda ini yang barisnya diisi. Syarat `branch_id IS NULL` pada UPDATE baris tetap menjaga baris yang keburu terisi. Perilaku `lockForUpdate` tidak dapat diuji di SQLite (uji hanya mensimulasikan balapan sebelum kunci dan antar-UPDATE); pemeriksaan kunci (EXPLAIN dan dua sesi paralel) menjadi butir uji MySQL di staging pada Task 8.2.
    - `updated_at` diambil sesudah kunci dan penulisan log, tepat sebelum UPDATE pertama, supaya putaran cek tutup periode yang mulai sebelum commit tetap ditandai kedaluwarsa.
    - Status proyeksi saldo dihapus lagi sesudah setiap jendela yang di-commit dan di akhir jalan (preseden `JournalBackfillService`), supaya rekonsiliasi terjadwal yang selesai di tengah jalan tidak meninggalkan status hijau yang basi.
    - Pembalik hanya diisi bila jurnal asalnya konsisten dan bercabang sama dengan hasil penentu (atau asalnya sendiri ikut diisi); bila tidak, pembalik dilewati dan dihitung `inconsistent`, supaya pasangan asal-pembalik tidak berbeda cabang.
    - Laporan memuat `filled_lines_by_source` (jumlah baris per tipe sumber) di samping `filled_by_source`; keduanya dihitung dari jurnal yang benar-benar berubah.
    - **DITUTUP 11 Desember 2026 (pemilik produk): tidak relevan, backfill tidak dijalankan sekarang; sikap terhadap `soft_closed` baru perlu diputuskan bila backfill kelak dijalankan pada data nyata. Usulan semula:** bagaimana backfill bersikap bila ada periode `soft_closed` atau putaran cek tutup buku yang sedang berjalan. Sementara perintah hanya mencetak peringatan (tidak menolak jalan) bahwa hasil putaran cek yang ada menjadi kedaluwarsa. Rekomendasi: tetap hanya peringatan, dan jalankan backfill sebagai langkah tersendiri di PRD 18.4 sebelum putaran cek dimulai; menolak jalan hanya bila pemilik produk memintanya.
    - `AssetBranchSource` membaca riwayat perpindahan per aset (satu query per jurnal aset) dan `preload`-nya kosong. Belum dioptimalkan: ukur waktu jalan bila kelak backfill dijalankan pada data nyata (Task 8.2 tidak diperlukan sekarang, keputusan 11 Desember 2026) dan bangun `preload` per jendela hanya bila terbukti lambat.
    - Status proyeksi juga dihapus sekali lagi sesudah loop bila ada jendela yang menulis, supaya ekor jalan yang hanya berisi jurnal tanpa perubahan tidak membiarkan rekonsiliasi yang selesai di sela meninggalkan status hijau basi.
    - Catatan baca laporan: pembalik yang jurnal asalnya punya baris soft-deleted kosong dianggap tidak berpasangan (baris soft-deleted ikut dihitung, konsisten dengan Requirement 5.6), sehingga pembaliknya dilewati dan tampil sebagai `inconsistent`; kenali kasus ini saat meninjau angka `inconsistent` di staging.
