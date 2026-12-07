# Design Document: Finance P5 — Reporting

## Overview

Semua laporan keuangan dibaca dari **satu sumber**: baris jurnal aktif. Untuk kinerja, ada **proyeksi** `account_balances` yang diperbarui dalam transaksi posting dan selalu dapat dibangun ulang/diverifikasi; bila proyeksi tidak konsisten, laporan jatuh ke agregasi langsung dan memberi peringatan. Laporan mengikuti pola infrastruktur `modul-laporan` yang sudah ada, dengan dua penyesuaian karena bentuknya:

- **Laporan datar** (Buku Besar, Rekap Pajak, daftar Aging): Row model di atas view DB, `ReportFilter`, `KpiBuilder`, `ReportDefinition` di `ReportCatalog` — pola persis laporan penjualan/invoice.
- **Laporan statement/hierarkis** (Trial Balance, Laba Rugi, Neraca, Arus Kas): dirakit oleh `FinancialStatementBuilder` dari pohon COA + saldo; tidak lewat DataTable berpaginasi. Ekspor tetap memakai `ReportExporter` dengan baris yang sudah diratakan.

> **Hasil verifikasi Task 1.1 (4 Desember 2026):** `ReportExporter::csv/pdf` membaca baris lewat `$row->{$field}`, sehingga koleksi objek biasa (mis. `StatementNode` yang sudah diratakan) dapat dipakai tanpa `RowCollectionExport`; baris berupa array tidak bisa. `ReportDefinition` tetap mewajibkan `rowModel` dan closure KPI. **Yang harus ditangani Task 4/5:** `ReportExporter::cell()` memformat teks bertitik yang tampak seperti angka sebagai angka (nomor akun `1251.1` menjadi `1251.10`).

## Architecture

```mermaid
flowchart TD
    JS["JournalService::post()"] -->|transaksi yang sama| PRJ["AccountBalanceProjector<br/>upsert increment"]
    PRJ --> AB[("account_balances<br/>akun × periode × cabang")]
    JS --> GL[("general_ledgers + journals")]
    GL --> V["report_ledger_line_view"]
    subgraph SRC["Sumber data laporan"]
        AB
        V
        PL["PartyLedgerService (Fase 4)"]
    end
    subgraph SVC["Layanan laporan (app/Services/Report/Finance)"]
        BAL["BalanceReader<br/>proyeksi bila konsisten, else view"]
        FSB["FinancialStatementBuilder<br/>pohon COA + rollup"]
        AGE["AgingBuilder"]
        TAXS["TaxSummaryBuilder"]
        CHK["FinanceConsistencyChecker"]
        LAG["PostingLagIndicator"]
    end
    AB --> BAL
    V --> BAL
    BAL --> FSB
    PL --> AGE
    V --> TAXS
    FSB --> CTRL["Controller /reports/*<br/>ReportAccess • ReportFilterStore"]
    AGE --> CTRL
    TAXS --> CTRL
    V --> CTRL
    CHK --> CTRL
    LAG --> CTRL
    CTRL --> UI["Inertia pages Report/*"]
    CTRL --> EXP["ReportExporter (csv/pdf)"]
    REC["finance:reconcile-balances"] --> AB
    REC --> V
    RB["finance:rebuild-balances"] --> AB
    SUB["Submitable cancel hook (legacy)"] -->|void: kurangi| PRJ
```

## Components and Interfaces

### Struktur file

```text
app/Services/Finances/Ledger/AccountBalanceProjector.php     (dipanggil JournalService)
app/Services/Report/Finance/
├── BalanceReader.php            trialBalance(range, branch) / balanceAsOf(account, date)
├── FinancialStatementBuilder.php  incomeStatement / balanceSheet / cashFlow → StatementTree
├── StatementNode.php            (readonly: account, level, label, amount, comparative, children, isTotal)
├── AgingBuilder.php
├── TaxSummaryBuilder.php, TaxSummaryReport.php
├── FinanceConsistencyChecker.php
├── PostingLagIndicator.php
├── TrialBalanceFilter.php, LedgerFilter.php, AgingFilter.php, TaxSummaryFilter.php  (extends ReportFilter)
└── *KpiBuilder.php
app/Models/Report/LedgerLineRow.php                          (Row model di atas view; `TaxSummaryRow` tidak dibuat, lihat "Catatan Implementasi Putaran 6")
app/Models/Finances/AccountBalance.php
app/Http/Controllers/Report/{TrialBalance,GeneralLedgerDetail,IncomeStatement,BalanceSheet,CashFlow,Aging,PartyStatement,TaxSummary}ReportController.php
app/Console/Commands/Finances/{RebuildBalancesCommand,ReconcileBalancesCommand}.php
resources/js/Pages/Report/{TrialBalance,GeneralLedgerDetail,IncomeStatement,BalanceSheet,CashFlow,Aging,PartyStatement,TaxSummary}.jsx
database/migrations/…create_account_balances_table, …create_report_ledger_line_view, …add_cash_flow_category_to_accounts_table
```

### `report_ledger_line_view`

Join `general_ledgers gl` → `accounts a` → (left) `journals j` dengan filter `gl.deleted_at IS NULL AND (j.id IS NULL OR j.status IN ('posted','reversed'))`. Kolom sesuai Req. 1.1 ditambah `journal_missing` (bool), `legacy_unbalanced`, `journal_status`, `journal_posted_at`, `line_no`, dan `account_type`. `branch_id` berasal dari baris GL, `fiscal_period_id` dari jurnal; `source_type`/`source_id` dari jurnal, dan dari `referenceable_*` baris bila jurnal tidak ada. View tidak merujuk kolom yang baru ditambahkan `initPermissions()` (`is_example`, `parent_id/lft/rgt`), dan seperti `PartyLedgerService` tidak menyaring data contoh. Konsekuensi di SQLite (test): menghapus kolom `general_ledgers`/`journals`/`accounts` yang dirujuk view ditolak selama view ada, sehingga migration sesudahnya yang menghapus kolom itu harus menurunkan dan membuat ulang view (`JournalRelationsTest` dan `TaxSchemaTest` menurunkan view lebih dulu, sama dengan urutan rollback). Di MySQL perintah itu berhasil tetapi view menjadi tidak valid, jadi aturan yang sama berlaku. Pembuatan mengikuti pola migration view yang ada (`2026_10_15_1000xx_create_report_*_view`), termasuk penanganan SQLite untuk test. Indeks pendukung berasal dari tabel dasar (`(account_id, transaction_date)`, `(journal_id, line_no)` Fase 1).

**Aturan untuk migration sesudahnya.** Kolom yang dirujuk view: `general_ledgers` (`id`, `journal_id`, `line_no`, `transaction_date`, `branch_id`, `account_id`, `debit`, `credit`, `partyable_type`, `partyable_id`, `referenceable_type`, `referenceable_id`, `tax_rule_version_id`, `foreign_currency_code`, `foreign_debit`, `foreign_credit`, `exchange_rate`, `description`, `deleted_at`), `journals` (`id`, `code`, `status`, `posted_at`, `fiscal_period_id`, `source_type`, `source_id`, `legacy_unbalanced`), dan `accounts` (`id`, `account_number`, `account_name`, `root_type`, `report_type`, `balance_type`, `account_type`). Migration yang menghapus, mengganti nama, atau mengubah tipe salah satunya harus menurunkan view lebih dulu lalu membuatnya ulang (termasuk di `down()`). Diperiksa 5 Desember 2026: basis terbaru sampai Task 9 tidak membawa migration baru, dan migration Task 10 (`2026_12_04_100010_add_allocation_inputs_to_payment_entries_table`) hanya mengubah `payment_entries`.

### `AccountBalanceProjector`

```php
final class AccountBalanceProjector {
    public function apply(Journal $journal): void;      // dipanggil dalam JournalService::post()
    public function void(Closure $journals, ?Closure $lines, Closure $mutate): void; // legacy cancel: kurangi lalu $mutate
    public function rebuild(?CarbonInterface $from = null, ?CarbonInterface $to = null, bool $dryRun = false, int $chunk = 50): RebuildReport;
    public function compare(array $accountIds, ?array $periodIds = null, bool $lock = false): array; // dipakai rebuild dan reconcile
}
```

`apply()`: baris jurnal dikelompokkan per `(account_id, fiscal_period_id, branch_id)` lalu ditambahkan dengan **satu upsert** per jurnal pada kunci `balance_key` (MySQL `ON DUPLICATE KEY UPDATE … values()`, SQLite `ON CONFLICT … excluded`), tanpa baca-lalu-tulis. Para penulis proyeksi diserialkan lewat kunci `FOR UPDATE` baris akun urut `id` (sudah dipegang `JournalService::post()`).

`void()`: dipanggil di dua titik pembatalan legacy (hook `Submitable` dan `SalesInvoiceService::voidAssetDisposalJournals`). Bentuknya menerima closure karena yang dibatalkan adalah himpunan jurnal/baris, bukan satu jurnal: kunci jurnal, lalu akun, baca terkunci baris yang akan keluar dari ledger, jalankan soft delete dan penandaan `voided`, lalu kurangkan; semuanya dalam satu transaksi.

Urutan kunci `void()` (sama dengan reversal lalu posting): pembacaan awal tanpa kunci menentukan himpunan, lalu **semua** jurnal yang terlibat (yang di-void dan jurnal pemilik baris yang ikut keluar) dikunci sekali urut `id`, kemudian **semua** akun sekali urut `id`, baru current read. Bila current read menemukan jurnal atau akun baru (posting bersamaan), yang baru dikunci dan dibaca ulang sampai tetap, paling banyak 5 putaran; bila tidak kunjung tetap, pembatalan gagal tanpa perubahan. Kunci susulan tidak mengikuti urutan global karena kunci yang sudah dipegang tidak dapat dilepas; sisa risikonya deadlock yang dideteksi database. Di SQLite (test) `FOR UPDATE` diabaikan, jadi test hanya membuktikan urutan dan isi pernyataan pengunci, pengulangan, dan kegagalan tanpa perubahan; pemblokiran antar-transaksi dan ketiadaan deadlock belum terbukti.

`rebuild()`: dikerjakan per potongan **akun** (bukan periode) dalam transaksi sendiri dengan akun terkunci, sehingga posting bersamaan menunggu. Agregasi view dibandingkan dengan proyeksi dan hanya kelompok yang berbeda atau bentuknya tidak wajar yang ditulis ulang; idempoten. `--from`/`--to` membatasi ke periode fiskal yang bersinggungan (kelompok tanpa periode selalu ikut). `--dry-run` membandingkan tanpa menulis.

`finance:reconcile-balances` (harian 03.15 WIB) membandingkan seluruh akun dalam satu transaksi, menghitung baris tanpa periode dan tanpa jurnal, mencatat periode yang barisnya berada di luar batas harinya menurut zona perusahaan, menyimpan status (`BalanceProjectionStatus`, cache tanpa masa kedaluwarsa), dan keluar non-nol bila ada selisih. Status hijau tidak berlaku bila zona waktu perusahaan berubah, dan dihapus oleh `finance:backfill-journals`.

Kelemahan yang diakui: titik panas (hot row) pada akun yang sering diposting (kas, piutang) di bawah beban tulis tinggi. Pada skala ERP ini dapat diterima; mitigasi cadangan (D-19): sakelar `finance_balance_projection=async` yang memproyeksikan lewat job kecil dan menandai laporan "proyeksi tertunda" (tidak diimplementasi kecuali terbukti perlu).

### `BalanceReader`

```php
final class BalanceReader {
    public function trialBalance(DateRange $range, ?string $branchId, bool $includeLegacyUnbalanced = true): array; // rows per akun
    public function closingBalance(string $accountId, CarbonInterface $asOf, ?string $branchId): string;
    public function usesProjection(): bool;  // proyeksi konsisten (cache hasil rekonsiliasi terakhir)
    public function projectionState(): string; // ok | failed | unknown | stale_timezone, untuk peringatan (Task 4)
}
```

Keputusan sumber: bila hasil `reconcile-balances` terakhir hijau dan jurnal legacy tak seimbang disertakan, periode yang utuh di dalam (atau seluruhnya sebelum) rentang dibaca dari `account_balances`; periode yang terpotong rentang, periode yang tidak selaras dengan zona waktu, dan kelompok tanpa periode dihitung dari view. Selain itu seluruhnya dari view. "Hari" adalah hari kalender zona perusahaan. Hasil dari kedua jalur harus identik (P-3). Jumlah dihitung dengan `BigDecimal` skala 4.

### Filter bersama dan cabang

`FinanceReportFilter` (dasar `TrialBalanceFilter` dan `LedgerFilter`): `date_from`, `date_to`, `fiscal_period_id` (menggantikan tanggal), `branch_id`, `currency` (hanya mata uang dasar, U-5-1), `include_legacy`. `FinanceBranchScope::resolve()` menentukan cabang yang boleh dibaca, juga untuk query agregat non-DataTable (U-5-2).

**Tanpa pengguna login `resolve()` selalu menolak (403)**, sehingga membuat filter di antrean, jadwal, atau CLI gagal tertutup (pilihan implementasi 5 Desember 2026). Pekerjaan latar pada Task 4+ harus menentukan cabang saat dibuat (dalam konteks pengguna) lalu memberikannya langsung ke `BalanceReader`, atau menjalankan filter sebagai pengguna pemintanya beserta cabang aktifnya. `BalanceReader` sendiri tidak membatasi cabang.

### Akses lewat endpoint lookup generik

Model dasar membawa `LinkModel`, sehingga `LedgerLineRow` dan `AccountBalance` dapat dipilih lewat `POST /model`, `/model/select-data`, dan `/model/datatable` yang tidak memeriksa izin. Keduanya mewajibkan izin `select` `GeneralLedger` (`lookupRequiresSelectPermission()` dan `lookupPermissionModel()`; `LedgerModelLookupPermissionTest`). Preview template filter menolak keduanya karena tidak terdaftar di registry `Permission`. **Setiap model baru di atas data keuangan harus menambahkan penjaga yang sama.**

### `FinancialStatementBuilder`

Masukan: saldo per akun (dari `BalanceReader`), pohon `accounts` (`parent_id`, `lft`, `rgt`, `depth`), `report_type`, `balance_type`. Langkah:

1. Rollup dihitung dari saldo mentah (`debit − credit`), baru disajikan: Neraca Saldo menurut `balance_type` tiap baris, Laba Rugi dan Neraca menurut sisi bagiannya (U-5-12). Akun yang bersaldo berlawanan (mis. Retur/Potongan Penjualan) otomatis bernilai negatif dan mengurangi induk; tidak ada flag akun kontra (kolom `is_contra` dihapus pada Fase 2 Task 14.2). Catatan: `AccountSeeder` mewariskan `balance_type` anak dari induknya (akun Retur/Potongan di bawah Pendapatan bertipe `credit`), kecuali grup HPP 4200 beserta anaknya yang bersaldo debit pada pemasangan baru.
2. Bangun `StatementNode` rekursif dengan rollup (induk = Σ anak); filter akun nol bila opsi aktif.
3. **Laba Rugi**: akun `profit_and_loss`; bagian pendapatan, HPP (`account_type=cost_of_goods_sold`), beban, lain-lain; laba kotor dan laba bersih; perbandingan satu rentang.
4. **Neraca**: akun `balance_sheet` per as-of; tambahkan node virtual **Laba Berjalan** (Σ P&L sejak awal tahun fiskal tahun berjalan sampai as-of) dan **Laba Ditahan Belum Ditutup** (Σ P&L tahun sebelumnya yang belum memiliki jurnal penutup, Fase 6); cek `Aset − (Liabilitas + Ekuitas)`.
5. **Arus Kas**: lihat bawah.

### Arus Kas (metode tidak langsung)

```text
Laba bersih (dari Laba Rugi periode)
+ Σ perubahan akun cash_flow_category = non_cash_adjustment
+ Σ (−Δ aset operasi) + Σ (Δ liabilitas operasi)       -- akun neraca berkategori operating
= Kas dari aktivitas operasi
± Δ akun investing  -> kas investasi
± Δ akun financing  -> kas pendanaan
= Perubahan kas bersih   ≟ Δ saldo akun kategori cash
```

Akun neraca tanpa kategori masuk daftar peringatan; selisih rekonsiliasi ditampilkan sebagai "belum terklasifikasi". Tanda: kenaikan aset (debit) mengurangi kas; kenaikan liabilitas/ekuitas menambah. `Δ` dihitung dari saldo penutup − saldo pembuka akun (tanpa jurnal penutup, laba berjalan sudah dalam Laba bersih sehingga tidak dihitung dua kali pada ekuitas).

### Aging

`AgingBuilder::parties(...)` (generator, satu pihak pada satu waktu): ambil `PartyLedgerService::openItems`, petakan tiap item ke jatuh tempo (`payment_schedules.due_date` dengan sisa termin; invoice tanpa termin jatuh tempo pada tanggal faktur, Q-P5-1), bagi ke bucket menurut `asOf − dueDate`, agregasi per pihak, tambahkan kolom uang muka/kredit terbuka. Rekonsiliasi: total vs saldo akun kontrol sisi itu (`BalanceReader::trialBalance`). Rinciannya pada catatan putaran 5 di bawah.

### Rekap Pajak

Rancangan awal: `TaxSummaryBuilder::build(month, branchId)` mengelompokkan baris `report_ledger_line_view` ber-`tax_rule_version_id` per `(tax_id, version, sisi)`, DPP dari `tax_breakdown` dokumen sumber, blok rekonsiliasi Faktur Pajak, dan invoice pra-cutover dipisah. Cara mewujudkannya (putaran 6, U-5-38 sampai U-5-46, diputuskan pemilik produk 6 Desember 2026) ada pada "Catatan Implementasi Putaran 6" di bawah; ringkasnya `TaxSummaryBuilder` memuat tiga bagian terpisah (`groups`, `faktur`, `unsplit`) dan `TaxSummaryReport` merakitnya menjadi props halaman dan ekspor.

### Konsistensi dan lag

`FinanceConsistencyChecker` mengeluarkan daftar `Check{name, expected, actual, status}` per laporan (TB: `Σdebit = Σkredit`; Neraca: persamaan akuntansi; Buku Besar: saldo akhir = TB; Aging: = akun kontrol; Arus Kas: Δkas). `PostingLagIndicator::forRange(end)`: hitung `GlPostingStatus` `pending`/`failed` dengan `created_at ≤ end`, kembalikan jumlah dan tautan ke halaman monitoring. Keduanya dikirim ke halaman dan disertakan di PDF.

### Pensiun `balance_amount`

`StockEntryService` berhenti memutasi `accounts.balance_amount` (hapus enam titik `update(['balance_amount' => …])` pada ~572–639); `AccountBalanceProjector::apply/void` memperbarui cermin `balance_amount = Σ saldo semua waktu` per akun (bertanda `balance_type`) dalam transaksi yang sama sehingga tampilan existing tetap bekerja. Setelah dua siklus tutup bulan dengan rekonsiliasi hijau, pembaca `balance_amount` diganti `BalanceReader` dan kolom ditandai deprecated.

**Diterapkan putaran 7 (6 Desember 2026, Task 10.1 dan 10.2).** `StockEntryService::applyBalancesFromJournals` dihapus. `AccountBalanceProjector::increment()` (dipakai `apply` dan `void`, sehingga posting, reversal, void, dan pembatalan dokumen) menutup dengan satu `UPDATE accounts SET balance_amount = ROUND(balance_amount + tanda × selisih, 4)` per akun yang tersentuh (urut `id`; selisih = Σdebit − Σkredit kelompok proyeksi akun itu, literalnya keluaran `BigDecimal`); tanda `credit` = −1, selain itu +1, dengan `LOWER(TRIM(balance_type))` di SQL dan `strtolower(trim())` di PHP (`AccountBalanceBucket::isCreditNormal`). UPDATE membaca versi baris terbaru, bukan snapshot transaksi, sehingga aman di MySQL REPEATABLE READ. Pernyataan itu berjalan di transaksi dan di bawah kunci akun yang sudah dipegang `JournalService::post()` dan `void()`, jadi tidak ada jalur kunci baru, dan rollback ikut membatalkannya. Pembulatan empat desimal pada tiap UPDATE menjaga galat biner kolom double tidak menumpuk; cermin yang basi tidak memperbaiki dirinya sendiri, melainkan dilaporkan rekonsiliasi dan diperbaiki `rebuild`. `rebuild()` membandingkan cermin dengan agregasi seluruh ledger per akun (termasuk akun terhapus dan rentang `--from/--to`, karena cermin selalu Σ semua waktu) dan menulis hanya yang berbeda; `compareMirror()` dipakai bersama `AccountBalanceReconciler`, yang melaporkan `mirror_*` terpisah dari `failed` agar cermin basi tidak memaksa laporan kembali ke agregasi langsung. Perubahan saldo normal akun (`Account` `saving` mencatat, `saved` menjalankan; bukan `updated`, karena `TreeView` memindahkan akun lewat `updateQuietly` sehingga `updated` tidak terpanggil bila induk ikut berubah) memanggil `refreshMirror`: kunci akun, lalu hitung ulang dari agregasi ledger yang sama dengan `rebuild` (bukan dari proyeksi yang dapat basi) dan tulis hanya bila berbeda, tanpa event. `StockEntryService` hanya masih mengisi `have_transactions` akun jurnalnya (tanpa menyentuh saldo): pemeriksaan di uji menunjukkan mekanisme generik tabel terlacak tidak menandainya pada jurnal engine di SQLite, jadi perilaku lama dipertahankan. `BalanceSnapshotService.difference` memakai `net` × tanda − `balance_amount`.

**Cermin internal, tidak ditampilkan (U-5-48, 6 Desember 2026).** Karena cermin kini terisi untuk semua akun, ia memuat saldo buku besar. `Account::$hidden = ['balance_amount']` mengeluarkannya dari `toArray()`/JSON, sehingga tidak terkirim lewat relasi akun yang dimuat pada halaman dokumen lain (Payment Entry, Metode Pembayaran, faktur, Stock Entry), tidak menjadi kolom daftar/penyaring Akun (`LinkModel::computeColumnsFlat` melewati kolom hidden), dan tidak masuk log audit baru (`Account::logableFields` juga mengecualikannya). Kartu dasbor "Total Saldo Account" dihapus dari `DeskSeeder`, dan migration data `remove_total_saldo_account_number_card` menghapus kartu lama beserta widgetnya (cocokkan persis nama, model Akun, fungsi sum, dan kolom `balance_amount`; idempoten, aman bila tidak ada). Daftar cepat dasbor (`DashboardController::quickList`) membuang kolom `getHidden()` model dari kolom, penyaring, dan pengurutan (berlaku untuk semua model). Pembacaan internal (`BalanceSnapshotService`, perintah, proyektor) memakai query langsung atau atribut, bukan `toArray()`. Keterbatasan: salinan `balance_amount` yang sudah ada di log audit lama tidak dapat diperbaiki.

**Checklist deploy WAJIB untuk rilis ini** (`deploy-cpanel.yml` tidak menjalankan artisan, jadi dikerjakan manual, berurutan): (1) `php artisan migrate`; (2) `php artisan finance:rebuild-balances`; (3) `php artisan finance:reconcile-balances` sampai hijau. Sebelum langkah 2, cermin bercampur antara konvensi lama dan baru dan rekonsiliasi malam akan gagal (keluar non-nol; laporan tidak terpengaruh).

## Data Models

### `account_balances`

`id` ulid; `account_id` FK `accounts` `restrictOnDelete`; `fiscal_period_id` FK nullable `restrictOnDelete`; `branch_id` FK nullable `nullOnDelete`; `balance_key` string(100) unik; `debit_total`, `credit_total` decimal(20,4) default 0; `last_journal_at` datetime nullable; timestamps; unik `(account_id, fiscal_period_id, branch_id)`; indeks `(fiscal_period_id)`.

> Unik pada kolom nullable (`fiscal_period_id`, `branch_id`) tidak mencegah duplikasi baris `NULL` di MySQL maupun SQLite; karena itu `balance_key` (`akun|periode atau -|cabang atau -`) tidak-null dan unik menjadi kunci upsert. `branch_id` `nullOnDelete` dapat membuat kuncinya basi bila cabang dihapus permanen (cabang memakai soft delete); `finance:rebuild-balances` memperbaikinya.

### Perubahan lain

`accounts.cash_flow_category` string(24) nullable. Setting: `finance_aging_buckets` (default `[30,60,90]`), `finance_balance_projection` (`sync`). View `report_ledger_line_view`. Entri `ReportCatalog` untuk laporan datar (Buku Besar, Rekap Pajak, Aging) dan definisi ekspor untuk statement.

## Correctness Properties

- **P-1 TB seimbang:** Σdebit = Σkredit untuk seluruh rentang pada jurnal non-legacy-tak-seimbang.
- **P-2 Neraca seimbang:** Aset = Liabilitas + Ekuitas (termasuk Laba Berjalan) dalam satu minor unit pada dataset golden.
- **P-3 Proyeksi = agregasi langsung:** untuk dataset acak (posting, reversal, void legacy), `account_balances` sama dengan agregasi view per akun/periode/cabang.
- **P-4 Buku Besar = TB:** saldo akhir akun pada Buku Besar sama dengan TB untuk rentang sama.
- **P-5 Laba Rugi = Laba Berjalan:** laba bersih LR tahun berjalan sama dengan baris Laba Berjalan di Neraca.
- **P-6 Aging = kontrol:** total Aging sama dengan saldo akun kontrol.
- **P-7 Void legacy:** setelah cancel dokumen (mode `soft_delete`), proyeksi sama dengan agregasi view (baris di-soft-delete tidak terhitung).
- **P-8 Rebuild idempoten:** `rebuild` dua kali menghasilkan tabel identik.
- **P-9 Arus kas:** Σ kategori = Δ kas, atau selisih ditampilkan dan sama dengan "belum terklasifikasi".
- **P-10 Pembatasan cabang:** pengguna terbatas cabang tidak melihat angka cabang lain pada laporan apa pun.

## Error Handling

| Kondisi | Perilaku |
|---|---|
| Proyeksi tidak konsisten | Fallback ke view + banner peringatan; `finance:reconcile-balances` non-nol |
| Akun neraca tanpa kategori arus kas | Daftar peringatan; baris "belum terklasifikasi" |
| Neraca tidak seimbang | Angka tetap ditampilkan + banner selisih + tautan audit |
| Tidak ada periode fiskal | Baris dikelompokkan pada periode sintetis; peringatan |
| Pengguna tanpa izin/cabang | 403 / data difilter sesuai `ReportAccess` dan cabang |
| Timeout agregasi besar | Pesan kinerja; saran memakai proyeksi/rentang lebih kecil |

## Testing Strategy

- **Unit:** `FinancialStatementBuilder` (rollup, kontra, tanda debit/kredit, laba kotor, perbandingan), aritmetika arus kas, bucket aging, rekonsiliasi pajak.
- **Feature:** `AccountBalanceProjector` (**P-3**, **P-7**, **P-8**, transaksi gagal tidak menyisakan proyeksi), view (jurnal voided tak muncul, soft-deleted tak muncul, baris tanpa jurnal tetap muncul), tiap controller laporan (izin, filter, cabang **P-10**, ekspor CSV/PDF), `ReportCatalog` recount (KPI vs baris), rekonsiliasi/rebuild command.
- **Golden:** dataset kecil lengkap (penjualan, pembelian + stok, pembayaran, depresiasi, jurnal dengan pajak terpisah) dengan angka TB/LR/Neraca/Arus Kas yang dihitung manual dan ditinjau akuntan.
- **Property:** **P-1/P-2/P-3** pada dataset acak (seed tetap).
- **Kinerja:** benchmark pada seed 1,1 juta baris di MySQL sementara lokal (Task 9.1, putaran 8); hasil dan asumsinya ada di `tasks.md` dan bagian "Kinerja (Task 9.1)" di bawah.
- **Frontend:** setiap halaman laporan (render, filter, ekspansi pohon, banner lag/konsistensi, ekspor), `.rtl.test.jsx`.
- **Regresi:** `tests/Feature/Report/*`, test Fase 0–4.

## Rollout

1. Migration (`account_balances`, view, kolom kategori kas) — aditif.
2. Rilis kode projector, lalu **segera** jalankan `finance:rebuild-balances` (backfill proyeksi) dan `finance:reconcile-balances` sampai hijau. Sebelum itu pembaca saldo memakai view, dan pembatalan dokumen lama dapat membuat kelompok proyeksi bernilai negatif sampai rebuild dijalankan. Sesudah `finance:backfill-journals` ulangi keduanya.
3. Rilis TB dan Buku Besar (hanya butuh Fase 1) → verifikasi terhadap baseline Fase 0.
4. Rilis Laba Rugi/Neraca setelah akuntan menyetujui struktur (D-11) dan klasifikasi akun (Q-P5-3).
5. Rilis Aging/Pihak setelah rekonsiliasi sub-ledger Fase 4 hijau; Rekap Pajak setelah cutover Fase 3.
6. Arus Kas setelah klasifikasi akun oleh akuntan (D-20).
7. Pensiun `balance_amount` (Req. 10): Task 10.1 (mutasi `StockEntryService` dihapus, cermin oleh proyektor) dan 10.2 selesai pada putaran 7 dan ikut rilis kode proyektor (jalankan `finance:rebuild-balances` lalu `finance:reconcile-balances` sesudahnya); Task 10.3 (pembaca diganti `BalanceReader`, kolom deprecated) tetap setelah dua siklus tutup bulan hijau dan atas persetujuan.
8. Laporan per cabang baru dipakai pengguna sesudah tugas khusus pengisian cabang pada jurnal posting otomatis (spek tersendiri, G1b) selesai; sampai itu laporan menampilkan peringatan (Req. 9.5).

## Risiko Spesifik Fase

| Risiko | Mitigasi |
|---|---|
| Laporan tidak cocok dengan angka manual lama | Golden + dua laporan pembanding berdampingan di staging; selisih diklasifikasikan (drift `balance_amount`, GL tak seimbang) |
| Titik panas tulis pada akun sibuk | Ukur overhead (≤10%); sakelar async cadangan (D-19) |
| Void legacy melewati proyeksi | `void()` di hook + P-7; reconcile harian |
| Struktur COA di produksi tidak rapi (induk salah `report_type`) | Audit COA Task 1; laporan peringatan struktur; tidak menebak |
| View berat pada data besar | Pakai proyeksi untuk TB/LR/Neraca; indeks; paginasi Buku Besar |
| Laporan menyimpulkan lebih dari data (arus kas) | Label "versi dasar", daftar akun belum terklasifikasi, review akuntan |
| Laporan per cabang tidak memuat jurnal otomatis | Peringatan di halaman dan ekspor (Req. 9.5); tugas khusus sebelum dipakai pengguna (Rollout 8) |

## Catatan Implementasi Putaran 1 (disetujui pemilik produk 5 Desember 2026)

D-19 (4 Desember 2026) memutuskan bahwa proyeksi diperbarui dalam transaksi posting dan ada perintah hitung ulang. Cara mewujudkannya berikut berbeda dari sketsa awal desain ini dan disetujui pemilik produk pada 5 Desember 2026 (alasan: pilihan yang paling hati-hati dan lebih tahan kesalahan):

1. Kolom `balance_key` (tidak-null, unik) sebagai kunci upsert, di samping unik tiga kolom.
2. Satu upsert menggantikan `lockForUpdate` pada baris proyeksi lalu `increment`/`create`; serialisasi penulis lewat kunci baris akun.
3. `rebuild()` dipotong per akun, bukan per periode.
4. `void()` menerima closure (himpunan jurnal, baris, dan perubahan), bukan satu `Journal`.
5. View memuat kolom tambahan `journal_status`, `journal_posted_at`, `line_no`, `account_type`, `journal_missing`, `legacy_unbalanced`.

## Catatan Implementasi Putaran 2: Neraca Saldo dan Buku Besar (5 Desember 2026)

Butir yang menyangkut perilaku adalah U-5-3 sampai U-5-9 di requirements, disetujui pemilik produk 5 Desember 2026.

- **Rute:** `/reports/trial-balance` (`reports.trialBalance`) dan `/reports/general-ledger` (`reports.generalLedger`); ekspor lewat `/reports/export/{trial_balance|general_ledger}/{csv|pdf}`. Izin `select` `GeneralLedger` (hanya-pembuat ditolak), cabang lewat `FinanceBranchScope` saat filter dibuat. Hitung ulang KPI (`/reports/recount`) tidak tersedia (404) untuk keduanya.
- **Ekspor:** `ReportDefinition` mendapat `download` (jalur ekspor sendiri, `FinanceReportExport`). Sel ekspor keuangan memakai `ExportValue`: teks tidak ditebak sebagai angka (nomor akun `1251.1` tetap), uang diformat dari string tanpa `float`, teks CSV berawalan karakter rumus diberi tanda petik. CSV ditulis ke berkas sementara (`ExportFileResponse`, agar `LanguageMiddleware::withCookie` tetap jalan); Buku Besar dibaca per 1.000 baris dengan penanda posisi per akun. PDF memuat banner dan hasil pemeriksaan.
- **Rollup Neraca Saldo:** pohon disusun dari `parent_id` (sumber `lft`/`rgt`); hasilnya sama selama pohon konsisten, dan bila tidak ditampilkan peringatan. Yang dijumlahkan saldo mentah (debit - kredit), baru disajikan menurut `balance_type` tiap baris. Akun terhapus tetap muncul bila punya nilai.
- **Buku Besar:** tanpa macro `dataTable()`; dari request hanya dibaca kunci `LedgerFilter` dan `page`. Urutan: nomor akun, id akun, `transaction_date`, `COALESCE(journal_code,'')`, `COALESCE(line_no,0)`, id. Saldo berjalan halaman = saldo awal akun + jumlah baris akun itu sebelum baris pertama halaman.
- **Pemeriksaan "Buku Besar = Neraca Saldo":** saldo awal kedua laporan berasal dari `BalanceReader`, jadi yang dibandingkan secara mandiri adalah mutasi rentang (agregasi view). Selisih proyeksi pada periode sebelum rentang dideteksi `finance:reconcile-balances`, bukan oleh pemeriksaan ini.
- **Laporkan masalah:** endpoint yang sama menerima `check` (kunci `FinanceConsistencyChecker::KEYS`) agar Ticket menyebut pemeriksaan yang gagal. `report` berisi kunci `ReportCatalog` (bukan judul); nama pada Ticket diambil dari katalog, dan pelapor harus lolos `ReportAccess::canRead` pada modul sumbernya (Requirement 11.6, berlaku juga untuk laporan operasional).
- **Baris induk dengan saldo sendiri:** `StatementNode::ownAmounts` diisi hanya untuk baris induk yang akunnya punya nilai sendiri; halaman Neraca Saldo menampilkannya di bawah nama akun beserta tautan ke Buku Besar akun itu (Requirement 2.5). Ekspor Neraca Saldo (CSV dan PDF) menambah baris "(akun ini sendiri)" dari `ownAmounts` tepat di bawah baris induknya (nomor akun induk, setingkat anaknya; label `report.finance.trial_balance.own_row`); baris total dan KPI berasal dari saldo per akun sehingga tidak terhitung dua kali. Disetujui pemilik produk 5 Desember 2026 supaya unduhan dapat dicocokkan dengan Buku Besar. Menjumlahkan kolom ekspor secara manual harus memilih satu tingkat saja, sama seperti baris induk dan anak.
- **Filter bukan teks:** ditolak `ReportFilterStore::resolve` sebelum disimpan, untuk semua laporan.
- **Render di server:** halaman Neraca Saldo dan `ReportLayout` (dipakai semua laporan) memakai `route` global; query string dibaca dari alamat halaman Inertia bila `window` tidak ada.
- **Menu:** `DeskSeeder` mendaftarkan `reports.trialBalance` ("Trial Balance") dan `reports.generalLedger` ("General Ledger Report") pada grup "Laporan" desk Core dengan `visibility_permission` `select` `GeneralLedger`. Muncul sesudah `db:seed` (dijalankan skrip deploy staging).
- **Berkas ekspor sementara:** dibuat `TemporaryExportFile`, yang juga mendaftarkan penghapusan saat proses PHP berakhir; proses yang dimatikan paksa masih dapat meninggalkan berkas.
- **Berbeda dari struktur file di atas:** tidak ada `*KpiBuilder` untuk kedua laporan (KPI dari total eksak); tambahan `TrialBalanceReport`, `GeneralLedgerReport`, `FinanceReportExport`, `FinanceReportNotices`, `FinanceFilterFields`, `LedgerReferenceResolver`.
- **Kinerja** (Requirement 12.1-12.2) diukur pada Task 9.1 (putaran 8, lihat bagian "Kinerja (Task 9.1)"). Buku Besar tetap menjumlahkan seluruh populasi filter pada setiap halaman, tetapi baris halamannya kini diurutkan per akun, bukan atas seluruh populasi.

## Catatan Implementasi Putaran 3: Laba Rugi dan Neraca (5 Desember 2026)

U-5-10 sampai U-5-17 disetujui pemilik produk 5 Desember 2026 (lihat requirements). Dataset golden belum ditinjau akuntan.

- **Rute dan menu:** `/reports/income-statement` (`reports.incomeStatement`), `/reports/balance-sheet` (`reports.balanceSheet`); ekspor `/reports/export/{income_statement|balance_sheet}/{csv|pdf}`; hitung ulang KPI 404. Menu "Income Statement" dan "Balance Sheet" pada grup "Laporan" desk Core (urutan 12 dan 13), muncul sesudah `db:seed`.
- **Penempatan akun** (`StatementSection`) hanya dari `report_type`, `root_type`, dan `account_type`: HPP = akun laba rugi bertipe `cost_of_goods_sold`; Pendapatan/Beban dari `root_type`; Aset/Liabilitas/Ekuitas dari `root_type` akun neraca; selain itu "belum terklasifikasi".
- **Pohon per bagian** (`SectionTree`): tiap nilai dihitung sekali pada bagian akunnya; turunan yang bagiannya berbeda naik di bagiannya sendiri; induk tanpa nilai sendiri yang seluruh turunannya HPP (mis. 4200) ikut pindah ke HPP; induk dengan baris sendiri menampilkan "(akun ini sendiri)". Total bagian dijumlahkan dari saldo per akun, bukan dari baris pohon.
- **Tanda:** seluruh hitungan dari saldo mentah (debit - kredit), baru disajikan menurut sisi bagian. Laba Kotor = Pendapatan - HPP; Laba Bersih = Laba Kotor - Beban + akun laba rugi belum terklasifikasi.
- **Neraca dari satu pembacaan** per tanggal: `BalanceReader::trialBalance(awal tahun fiskal .. tanggal)`; untuk akun laba rugi saldo awal = Laba Ditahan Belum Ditutup dan mutasi = Laba Berjalan. Status tahun fiskal diabaikan. Tahun fiskal tanggal pembanding ditentukan sendiri.
- **Untuk Fase 6:** rumus Neraca tetap benar sesudah ada jurnal penutup, tetapi Laba Rugi harus mengecualikan jurnal penutup; tanpa itu laba tahun yang ditutup terbaca nol (pemeriksaan `pl_earnings` tidak akan mendeteksinya karena memakai baris yang sama). Dicatat sebagai syarat di `finance-p6-closing-revaluation` (Requirement 6.10).
- **Pemeriksaan** (`FinanceConsistencyChecker`): `bs_balanced`, `bs_current_earnings` (P-5), `pl_earnings` (laba bersih laporan = jumlah langsung baris jurnal akun laba rugi pada rentang itu, boleh melintasi tahun fiskal; Neraca tidak dibaca, dan nama pemeriksaannya menyebut hal itu). Pembandingnya `LedgerEarnings`, agregasi langsung view tanpa proyeksi dan tanpa pohon. Seperti U-5-8/putaran 2, saldo awal akun neraca tidak punya pembanding mandiri selain `finance:reconcile-balances`.
- **Filter:** Laba Rugi menambah `compare_from`/`compare_to`; Neraca memakai `fiscal_period_id` (= hari terakhir periode), `as_of`, `compare_as_of` dan tidak membaca `date_from`/`date_to`. `only_active` hanya menyembunyikan baris.
- **Pembanding:** selisih = laporan - pembanding; persen = selisih / nilai mutlak pembanding (2 desimal), kosong bila pembanding nol. Banner posting lag dihitung sampai akhir yang paling jauh; catatan kualitas data rentang pembanding ditambahkan bila tidak tercakup rentang laporan.
- **Cabang:** Neraca per cabang seimbang selama baris tiap jurnal berada pada satu cabang (jurnal mesin posting memakai satu cabang). Data lama yang tidak begitu akan muncul sebagai selisih.
- **Ekspor:** datar dengan kolom nomor, nama (indentasi), level, jumlah, pembanding, selisih, persen; PDF memuat catatan "versi dasar", banner, dan hasil pemeriksaan. `ExportText` kini juga menetralkan rumus yang berada di belakang spasi indentasi (berlaku juga untuk Neraca Saldo).
- **Berbeda dari struktur file di atas:** tidak ada `*KpiBuilder`; tambahan `StatementSection`, `SectionTree`, `StatementLine`, `FinancialStatement`, `IncomeStatementReport`, `BalanceSheetReport`, `LedgerEarnings`, `ReportFiscalYear`; halaman memakai satu komponen `FinancialStatementPage`.
- **Keseimbangan** (U-5-14, U-5-16): selisih tiap kolom yang lebih kecil dari satu satuan terkecil mata uang dasar dinolkan di `FinancialStatementBuilder` sebelum baris dibuat (halaman, KPI, ekspor); pemeriksaan tetap membandingkan total mentah. Bila gagal dan bagian "Akun Neraca Belum Terklasifikasi" bernilai pada kolom itu, pesannya memuat nomor akunnya (`FinancialStatement::unclassifiedAccounts`), ditambah permintaan pemeriksaan jurnal (`finance:audit-gl`) bila selisih tersisa sesudah akun itu dibetulkan.
- **Peringatan** `unknown_report_type` punya teks sendiri untuk Laba Rugi dan Neraca.
- **Isian tanggal bawaan:** filter menyediakan `defaults()` hanya saat rentang bawaan dipakai; `FinanceFilterFields` meneruskannya sebagai `default` pada isian (ditampilkan, tidak dikirim) dan `keeps` (pasangan rentang yang ikut dikirim seperti terlihat saat salah satunya diubah). Nilai tersimpan di sesi tetap kosong sehingga rentang bawaan terus mengikuti hari berjalan.
- **Periode fiskal + tanggal** ditolak di halaman dan ekspor: `as_of` pada Neraca (`BalanceSheetFilter`), `date_from`/`date_to` pada Neraca Saldo, Buku Besar, dan Laba Rugi (`FinanceReportFilter`). `ReportExportController` juga membuang filter yang ditolak dari sesi, sama seperti halaman.
- **Indentasi PDF:** `ExportText` menerima tingkat indentasi; PDF memakai spasi tak terpisah (4 per tingkat), CSV tetap 2 spasi per tingkat.
- **Belum:** verifikasi browser. Kinerja diukur pada putaran 8 (Task 9.1).

## Catatan Implementasi Putaran 4: Arus Kas (5 Desember 2026)

Butir yang menyangkut perilaku adalah U-5-18 sampai U-5-25 di requirements, diputuskan pemilik produk 5 Desember 2026 (U-5-25 sebagai versi dasar; susunan penjualan aset menunggu akuntan, Q6). Dataset golden belum ditinjau akuntan.

- **Rute dan menu:** `/reports/cash-flow` (`reports.cashFlow`); ekspor `/reports/export/cash_flow/{csv|pdf}`; hitung ulang KPI 404. Menu "Cash Flow" pada grup "Laporan" desk Core (urutan 14), muncul sesudah `db:seed`.
- **Kolom:** migration `2026_12_05_100001_add_cash_flow_category_to_accounts_table` (`string(24)` nullable, tanpa isian awal). `report_ledger_line_view` tidak merujuknya sehingga tidak dibuat ulang; laporan membacanya dari `accounts`. Nilai yang sah ada di `App\Enums\CashFlowCategory`.
- **Pengisian:** `AccountRequest` menerima kolom itu (form Akun yang masih dapat diubah). `PUT /accounts/{account}/cash-flow-category` (`accounts.cashFlowCategory`, `AccountCashFlowCategoryRequest`, izin `write` Akun) hanya mengubah kolom itu, untuk akun yang form-nya terkunci karena sudah punya transaksi. Saran `cash` untuk akun bertipe kas atau bank hanya berupa teks dan tombol "Pakai saran".
- **Penempatan akun** (`CashFlowPlacement`) hanya dari `report_type` dan `cash_flow_category`. Tiap akun masuk tepat satu tempat: laba rugi, kas, non-kas, modal kerja, investasi, pendanaan, atau belum terklasifikasi.
- **Hitungan** (`FinancialStatementBuilder::cashFlow`): dari satu pembacaan `BalanceReader::trialBalance` per kolom. Laba bersih = -(jumlah mutasi akun laba rugi); pengaruh akun neraca bukan kas = -(mutasi); perubahan kas = saldo akhir - saldo awal akun kas. "Belum terklasifikasi" = perubahan kas - tiga aktivitas, tidak pernah dipaksa nol; rinciannya (akun penyebab dan selisih debit-kredit jurnal tidak seimbang) dihitung terpisah dan kesamaannya diuji (P-9). Uang memakai `BigDecimal`.
- **Pemeriksaan:** `cf_cash_change` (jumlah aktivitas = perubahan saldo kas, persis) dan `cf_net_profit` (laba bersih = jumlah langsung baris jurnal akun laba rugi, `LedgerEarnings`). `cf_unclassified_detail` (jumlah baris akun penyebab + selisih jurnal = total "belum terklasifikasi", persis) dijalankan tiap laporan dibuka. Ketiganya dapat dilaporkan lewat "Laporkan masalah ini".
- **Log:** `cf_cash_change` yang gagal hanya karena akun belum berkategori (tanpa selisih debit-kredit, rincian cocok, pada semua kolom yang gagal) dicatat `info` paling sering sekali sehari (penanda cache); selain itu `warning` tiap kali. Status di layar tidak berubah. Level tidak sekadar diturunkan karena `LOG_LEVEL` bawaan `debug`.
- **Jurnal lintas cabang** (diselidiki 6 Desember 2026): `JournalService` memberi semua baris satu jurnal cabang yang sama, pembalikan menyalin cabang jurnal asal, dan kode posting lama tidak mengisi `branch_id`. Backfill mengelompokkan baris lama per dokumen dan hari tanpa memisahkan cabang, jadi jurnal lintas cabang hanya mungkin bila data lama atau data yang diubah di luar aplikasi memuat cabang berbeda. Pada laporan per cabang, label baris selisih dan keterangan pemeriksaan menyebut kemungkinan itu.
- **Banner:** daftar akun belum berkategori dan "Akun penyebab" pada `cf_cash_change` di halaman dibatasi `CashFlowReport::BANNER_ACCOUNT_LIMIT` (20); PDF memuat semuanya. `logCashChange()` (log dan penanda cache) dipanggil `CashFlowReport::build()` sesudah `DB::transaction`.
- **Peringatan laporan per cabang** (G1, 6 Desember 2026): `FinanceReportNotices::for()` menambah notice `branch_incomplete` bila filter punya cabang, sehingga berlaku pada kelima laporan keuangan, halaman dan PDF; CSV hanya Arus Kas. Diverifikasi: faktur penjualan dan pembelian, pembayaran, pengiriman dan penerimaan barang, stock entry, penyusutan, penyesuaian nilai, scrap, pelepasan aset, dan reklasifikasi alokasi memposting jurnal tanpa cabang (pabrik konteks mengirim `branchId` null demi kesamaan dengan jalur lama, design Fase 2). Yang membawa cabang hanya Journal Voucher dan pembalikannya. Pengguna yang dibatasi ke cabang non-utama tidak dapat membuka laporan gabungan.
- **Peringatan:** `cash_flow_no_cash_account`, `cash_flow_uncategorized`, `cash_flow_cash_suggested`, `cash_flow_category_ignored`, `unknown_report_type`, `deleted_account`; empat yang pertama bertautan ke bagan akun bila pengguna punya izin `select` Akun. Banner posting lag dan kualitas data sama dengan Laba Rugi.
- **Filter:** `CashFlowFilter` dan `IncomeStatementFilter` kini berbagi `ComparativePeriodFilter` (rentang bawaan, pembanding, judul kolom). Arus Kas tidak punya opsi "hanya akun bertransaksi" karena hanya akun bergerak yang ditampilkan.
- **Tampilan dan ekspor:** memakai `FinancialStatementPage` dan ekspor datar laporan hierarkis; keterangan versi dasar tersendiri (Requirement 6.5, termasuk bahwa penjualan aset belum dipisah) di halaman, PDF, dan CSV.
- **Untuk Fase 6:** jurnal penutup memindahkan laba ke akun ekuitas, sehingga Arus Kas, seperti Laba Rugi, harus mengecualikan jurnal `is_closing` (ditambahkan pada `finance-p6-closing-revaluation`, Requirement 6.10; disetujui pemilik produk 5 Desember 2026).
- **Berbeda dari struktur file di atas:** tidak ada `*KpiBuilder`; tambahan `CashFlowPlacement`, `CashFlowFilter`, `ComparativePeriodFilter`, `CashFlowReport`.
- **Belum:** verifikasi browser. Kinerja diukur pada putaran 8 (Task 9.1).

## Catatan Implementasi Putaran 5: Umur Piutang/Utang dan Buku Besar Pihak (6 Desember 2026)

Butir yang menyangkut perilaku adalah U-5-26 sampai U-5-37 di requirements, diputuskan pemilik produk 6 Desember 2026 (U-5-28, U-5-30, dan U-5-36 diubah; putaran perbaikan 5 dan 6).

- **Rute, katalog, menu:** `/reports/receivable-aging`, `/reports/payable-aging`, `/reports/customer-statement`, `/reports/supplier-statement`; kunci katalog `receivable_aging`, `payable_aging`, `customer_statement`, `supplier_statement` (satu per sisi, karena `ReportExportController` dan pelaporan masalah hanya memeriksa `permissionModel` entrinya). Menu urutan 15 sampai 18 pada grup "Laporan", muncul sesudah `db:seed`. Sisi berasal dari rute (`PartySide`), tidak pernah dari request. Tidak ada Row model atau view baru.
- **Tambahan pada layanan Fase 4** (query sub-ledger tetap di satu tempat): `PartyLedgerService::{balanceOfPartyType, statementTotals, statementPage, statementCursor}`, parameter jenis pada `partiesWithEntries`, parameter akun pada `balancesOutsideSubledger`; `statement()` tidak berubah perilakunya. `ControlAccountSet::idsForParty()` (akun kontrol per sisi) dan `ReturnCreditAudit::query()`.
- **Umur:** dihitung per kelompok `AgingBuilder::GROUP` (100) pihak lewat `PartyLedgerService::openItemsByParty()`: saldo dokumen, alokasi, baris dokumen, cabang dokumen, dan termin dibaca sekali per kelompok (daftar id dipotong per 5.000), sehingga jumlah query tetap per kelompok dan tidak sebanding dengan jumlah pihak; memori sebanding dengan dokumen satu kelompok dan tidak ada cache. `openItems()` memakai jalur yang sama untuk satu pihak; saringan alokasi (K-3) tetap memakai saldo dokumen milik pihak itu sendiri. Halaman hanya menahan 50 barisnya (ditambah daftar id dan nama pihak untuk pengurutan), total dan pencocokan mencakup semua pihak. Ekspor (CSV dan PDF) menahan satu baris teragregasi per pihak beserta baris mata uang asingnya, di samping daftar id dan nama; baris jurnal tidak pernah ditahan. Ekspor umur tidak dialirkan karena CSV menulis KPI dan hasil pencocokan SEBELUM baris. Sisa per termin dibagikan dari `allocated` open item (U-5-28): termin tersimpan diisi dulu (U-5-35), kelebihan jumlah termin dipangkas dari termin terakhir, bagian tak tercakup berjatuh tempo pada tanggal faktur, kecuali sisa pembulatan di bawah `AgingBuilder::TERM_ROUNDING_LIMIT` (0,01) yang masuk termin terakhir (U-5-36); nilai dasar dibagi sebanding dengan pecahan terakhir menerima sisa. Cabang dokumen disaring SESUDAH open item dihitung, agar alokasi lintas cabang tetap dihitung (U-5-26).
- **Pencocokan** (`FinanceConsistencyChecker::AGING_CONTROL`): saldo akun kontrol sisi (`BalanceReader`, angka yang sama dengan Neraca) dikurangi total umur = tanpa pihak + jurnal berpihak di luar dokumen + (buku besar - sub-ledger) + pihak jenis lain - dokumen pihak ini pada akun sisi lain + belum terjelaskan. Sisa terakhir tidak pernah dipaksa nol; bila bernilai, dicatat `warning`.
- **Izin buku besar (U-5-30):** satu aturan, `ReportAccess::allows($permissions, GeneralLedger::class)`. Tanpa itu `AgingReport` tidak menjalankan pencocokan (tidak ada `reconciliation`, KPI saldo dan selisih, maupun peringatan `aging_no_control`; pemeriksaan `aging_control` berstatus tidak diperiksa), `PartyStatementReport` mengirim `ledgerDetail = false` tanpa kunci nomor/nama akun, kode dan tautan jurnal, dan deskripsi (nomor dan tautan dokumen sumber berjenis Journal ikut dikosongkan karena itu kode jurnal), ekspornya tanpa kolom kode jurnal, nomor akun, dan deskripsi (label saldo awal dan total pindah ke kolom sumber), dan `ReportIssueController` menolak (403) pemeriksaan `aging_control`.
- **Pengenalan pihak:** `PartyDirectory::exists` menerima pihak yang punya baris buku besar; pihak tanpa transaksi hanya dikenali bagi yang boleh `select` modul pihaknya, sehingga filter tidak dapat dipakai menebak keberadaan data master.
- **Buku besar pihak:** dibaca per halaman dan, untuk ekspor, per potongan 1.000 baris dengan penanda posisi; urutan `transaction_date`, `journal_id`, `line_no`, id (sama dengan `statement()`). Cabang menyaring `general_ledgers.branch_id` (U-5-27). Tautan jurnal dan dokumen sumber lewat `LedgerReferenceResolver` (izin `read` modulnya).
- **Setting:** migration `2026_12_06_100001_add_aging_buckets_to_finance_settings_table` (`aging_buckets` json nullable; null = 30/60/90); satu aturan validasi untuk seluruh array.
- **Peringatan:** `aging_branch`, `aging_no_control`, `legacy_payments`, `returns_without_credit` (ditambah keterangan bila sakelar jurnal pelunasan mati), `statement_branch`, `branch_incomplete` (hanya buku besar pihak), dan posting lag (U-5-6), dan `aging_terms_current` (umur bertanggal sebelum hari ini). Pilihan pihak yang dipotong pada `FinanceFilterFields::PARTY_OPTION_LIMIT` ditandai pada judul isiannya. Peringatan proyeksi dan kualitas data jurnal tidak dipakai kedua laporan.
- **Ekspor:** `ExportText`/`ExportAmount` (anti rumus, uang tanpa `float`); judul kolom umur mengikuti batas yang berlaku.
- **Kinerja:** jumlah query umur diuji tidak tumbuh bersama jumlah pihak (`AgingGroupingTest`). Waktu pada data besar diukur pada Task 9.1: satu sampai dua menit pada 4.000 pelanggan dan 97 ribu faktur; perbaikannya ditunda sebagai tugas lanjutan (U-5-54, keputusan pemilik produk 6 Desember 2026).
- **Belum:** verifikasi browser; uji pada MySQL.
- **Masalah lama, tidak diubah:** `SalesInvoiceService::submit` dan `PurchaseInvoiceService::submit` membuat termin otomatis 30 hari sejak waktu pengajuan, bukan dari tanggal faktur (U-5-29; perbaikannya Task 13).
## Hasil Verifikasi Task 1 (4 Desember 2026)

### Audit bagan akun (Task 1.2)

Produksi belum punya data, jadi yang diaudit adalah `AccountSeeder` dan struktur. Pada hasil seeder setiap akun mewarisi `root_type`, `report_type`, dan `balance_type` induknya, kecuali saldo normal grup HPP (4200 dan anaknya) sejak keputusan 5 Desember 2026. Anomali berikut dilaporkan untuk akuntan (dikunci `AccountSeederClassificationAuditTest`):

| Akun | Anomali | Dampak laporan |
|---|---|---|
| 4200/4210 HPP | Berada di bawah root `income`; saldo normal kredit pada pemasangan lama, debit pada pemasangan baru (U-5-12, 5 Desember 2026) | Builder memisahkan HPP lewat `account_type = cost_of_goods_sold` (Q-P5-3), bukan `root_type`; pemasangan lama tetap mendapat peringatan saldo normal kredit |
| 3110 Pembukaan Stock | `account_type = stock` di bawah Ekuitas | Penyaringan persediaan menurut `account_type` akan ikut mengambil akun ekuitas |
| 3200 Laba, 2110 Hutang pada Bank | Grup tanpa akun daun | Selalu nol; Laba Berjalan tetap baris virtual |
| 2230 Hutang Pajak | `account_type = payable` | Dapat dianggap akun kontrol utang usaha pada rekonsiliasi Aging |
| 1120 Akumulasi Penyusutan | Di bawah induk bersaldo normal debit | Tampil negatif sebagai pengurang aset (sesuai Requirement 5.4) |
| 1221 Bank Rupiah | Tanpa `currency_code` | Diperlakukan mata uang dasar |
| 4300, 5300 "Lain-Lain" | Tidak ada `account_type` penanda | Bagian "lain-lain" harus dikenali dari posisi pohon |

**Saldo normal HPP pada seeder** (U-5-12): `AccountSeeder` hanya menetapkan `balance_type` grup 4200 dan anaknya saat akun dibuat; pada akun yang sudah ada, kolom itu tidak ikut diperbarui, karena `db:seed` dijalankan lagi saat deploy. Anak HPP yang baru dibuat mengikuti induk yang ada. Pemakai `balance_type`: penyajian Neraca Saldo dan Buku Besar, peringatan Laba Rugi, salinan snapshot audit, dan form Akun (anak baru menyalin dari induk). Posting, `balance_amount` (debit - kredit tanpa memandang `balance_type`), dan proyeksi saldo tidak membacanya. Untuk Task 10.1 (diterapkan 6 Desember 2026, U-5-47 disetujui pemilik produk): cermin `balance_amount` bertanda menurut `balance_type` (Requirement 10.1), sehingga akun bersaldo normal kredit (termasuk HPP pemasangan lama) berbalik tanda dibanding nilai sebelum Task 10.1.

Di luar seeder: `AccountController` (simpan/ubah) mewariskan `root_type` dan `report_type` dari induk, tetapi tidak `balance_type`, sehingga akun buatan pengguna dapat berbeda dari induknya.

### Pembatasan cabang (Task 1.3)

- `DataTableScope::applyBranchFilter` memakai cabang aktif di session (cabang utama berarti semua) dan hanya berlaku pada model yang memakai `HasBranch`; sebagian besar Row model laporan operasional tidak memakainya (hanya `StockBalanceRow` dan `StockMutationRow`).
- Global scope `HasBranch` membatasi menurut afiliasi cabang pengguna; `LedgerLineRow` memakainya.
- Query agregat non-DataTable (`BalanceReader`) tidak terkena keduanya, jadi cabang harus diberikan eksplisit dari `FinanceBranchScope::resolve()` (lewat filter).
- Masalah lama di luar scope: `BranchController::switch` tidak memeriksa bahwa pengguna anggota cabang yang dipilih; `FinanceBranchScope` memeriksa ulang keanggotaan.

## Catatan Implementasi Putaran 6: Rekap Pajak (6 Desember 2026)

Butir yang menyangkut perilaku adalah U-5-38 sampai U-5-46 di requirements, diputuskan pemilik produk 6 Desember 2026.

- **Penyimpangan dari rancangan awal (disetujui bersama U-5-38 sampai U-5-46):** tidak ada Row model dan view baru (`TaxSummaryRow`); laporan memakai `LedgerLineRow` lewat `ReportCatalog::ledgerReport()` (kunci `tax_summary`, izin `GeneralLedger`), dengan query langsung pada `report_ledger_line_view` dan tabel dasar. Alasan: model baru di atas data keuangan wajib memasang penjaga lookup generik (`lookupRequiresSelectPermission`), dan pekerjaan itu berdekatan dengan perbaikan keamanan yang sedang digabung di branch lain; data yang dibaca sama persis. Rute `/reports/tax-summary` (`reports.taxSummary`), ekspor lewat `/reports/export/tax_summary/{csv|pdf}`.
- **Filter:** `TaxSummaryFilter` (turunan `FinanceReportFilter`) menerima `month` (`^(19|20|21)\d{2}-(0[1-9]|1[0-2])$`), `branch_id`, `currency`; `date_from`/`date_to` diturunkan ke parent seperti `AgingFilter`, `fiscal_period_id` dan `include_legacy` selalu kosong. Batas bulan memakai `FiscalPeriodService::storageDayStart` (hari kalender zona perusahaan). Halaman memakai input `type="month"` (`ReportFilterBar` mendapat tipe `month`).
- **Bagian 1, `TaxSummaryBuilder::groups()`:** jumlah ledger = `SUM(debit)`/`SUM(credit)` baris berversi pajak pada masa pajak, digabung `tax_rule_versions` dan `taxes`, dikelompokkan per (sisi, pajak, versi). Sisi ditentukan dari join ke `sales_invoices`/`purchase_invoices` menurut `source_type` dan `source_id` view; cabang `COALESCE(si.branch_id, pi.branch_id)` (U-5-39). Sisi alami: penjualan penambah = kredit, penjualan potong = debit, pembelian penambah = debit, pembelian potong = kredit, sumber lain = debit. Bagian dokumen dibaca per potongan 500 jurnal (keyset pada `journal_id`): per potongan tepat satu query jurnal-kelompok, satu query dokumen per sisi; jumlah query tidak bergantung pada jumlah dokumen (diuji, `test_the_number_of_queries_does_not_grow_with_the_number_of_documents`). Per (jurnal, kelompok): jumlah jurnal dibandingkan dengan jumlah komponen `tax_breakdown` (dikali tanda: retur `return_against_id` negatif, jurnal pembalik `reverses_journal_id` negatif) dalam mata uang dasar; komponen yang tidak punya baris di jurnal itu menjadi "tidak dipisah", baris jurnal yang dokumennya tanpa komponen itu menjadi "tanpa rincian". Populasi sisi dokumen selalu jurnal yang memuat baris pajak pada masa itu, bukan semua jurnal dengan `source_type` faktur (faktur pembelian juga punya jurnal stok, dan `AllocationReclassPoster` memakai faktur retur sebagai sumber).
- **Bagian 2, `faktur()`:** populasi faktur penjualan yang (a) bertanggal pada masa pajak dan punya nomor seri Faktur Pajak, atau (b) jurnalnya memuat baris PPN pada masa pajak; status pasca-persetujuan dan tidak dibatalkan diperiksa di PHP (daftar status sama dengan `DocumentCoverageMatrix`), karena jurnal faktur yang dibatalkan memang sudah `voided`. Per faktur: Faktur Pajak (dikali kurs dokumen, retur negatif) dikurangi PPN jurnal masa itu menjadi tepat satu dari empat sebab (`FAKTUR_*`).
- **Bagian 3, `unsplit()`:** faktur bertanggal pada masa pajak dengan jurnal `posted` bukan pembalikan, tanpa baris pajak `additive` di jurnal mana pun (`taxes.behavior`), dan `SUM(items.tax_amount) > 0`. Tidak membaca tanggal cutover (retur mengikuti faktur asal, Fase 3 Requirement 7.5); tanggal cutover hanya ditampilkan.
- **Sebab selisih Faktur Pajak (U-5-44, diubah 6 Desember 2026):** `TaxSummaryBuilder::fakturCause()` memberi satu sebab per faktur dengan urutan tetap: `return` (faktur dengan `return_against_id`), `reversal` (hanya bila pembalikan benar-benar mengubah PPN masa itu, diputuskan pemilik produk 6 Desember 2026: masa itu punya baris PPN dari jurnal PEMBALIK (`reversing_lines` > 0) dan bersih pembalik beserta pasangannya pada masa itu tidak nol karena jurnal asalnya di bulan lain (`reversal_net`), atau bersih nol tanpa jurnal aktif lain yang memuat PPN pada masa itu (`active_lines` = 0); dihitung hanya dari jurnal yang memuat baris PPN pada query PPN faktur, dengan `journals.reversed_by_journal_id` di-join untuk tanggal pembaliknya; jurnal berstatus `reversed` yang pembaliknya jatuh di bulan lain dihitung jurnal aktif pada bulan asalnya (dikoreksi 6 Desember 2026); bila satu faktur punya dua sebab sekaligus (mis. pembalik dan selisih lain), jumlahnya masuk satu sebab `reversal`, itu keterbatasan yang diketahui; data lama setengah rusak (jurnal `reversed` tanpa `reversed_by_journal_id`) dihitung jurnal aktif, hanya mungkin pada data lama karena `JournalReversalService` selalu mengisi kedua tautan; faktur yang dibalik lalu dijurnal ulang dalam masa yang sama jatuh ke sebab biasa, mis. `amount`), `not_posted` (tidak punya jurnal apa pun, jenis apa pun, `posted` atau `reversed`; sebab tambahan ini disetujui pemilik produk 6 Desember 2026), lalu `not_issued`, `not_split`, `timing`, `amount`. Populasi dan filter PPN di blok ini sama dengan KPI (kategori PPN dan perilaku `additive`). `TaxSummaryReport` menambah `other` (jumlah faktur terbaca - total PPN keluaran ringkasan) hanya bila tidak nol, sehingga jumlah sebab selalu sama dengan selisih dan angka PPN keluaran blok sama dengan KPI. Faktur dengan komponen `unclassified` yang sudah punya Faktur Pajak selalu gagal pemeriksaan `tax_faktur` (sebab `amount`): `tax_invoice_ppn_amount` memakai perilaku lama (seluruh pajak item, Fase 3 Requirement 9.2) sedangkan jurnal hanya memisahkan PPN terklasifikasi; disengaja, penyelesaiannya mengklasifikasikan pajaknya.
- **Tanda rincian selisih per baris (U-5-43):** jumlah rincian = selisih (jurnal - dokumen): "tanpa rincian" positif, "tidak dipisah di jurnal" negatif, "pembulatan" menurut tandanya (lihat di bawah), sisanya "belum terjelaskan"; diuji pada setiap pemanggilan halaman di `TaxSummaryReportTest`.
- **Pembuktian dengan mesin posting sungguhan:** `TaxSummaryPostingEngineTest` membuat dan menyetujui faktur lewat `SalesInvoiceService`/`PurchaseInvoiceService` (rupiah, valas, banyak pajak potong, nominal pecahan) dan memeriksa rekap terhadap jurnalnya. Hasil: cocok, kecuali faktur valas dengan dua pajak potong atau lebih yang berbeda 0,01 pada pajak potong terakhir (sisa pembulatan `DocumentFxScaler::components`); lihat U-5-43. Mesin posting tidak diubah. Pemeriksaan jatah juga mencakup: komponen potong bernilai nol tidak dihitung pada W (mengikuti `InvoiceTaxComponentsBuilder::withholdingComponents`), retur valas, jurnal pembalik valas (jatah cermin per jurnal), dan faktur pembelian valas dengan dua pajak potong lewat mesin posting. Faktur Pajak diterbitkan lewat `SalesInvoiceService::assignTaxInvoice` dengan rentang nomor seri `FinanceSetting`, jalur yang sama dengan aplikasi.
- **Toleransi pembulatan valas (U-5-43, diputuskan pemilik produk 6 Desember 2026):** `TaxSummaryBuilder::documentPass()` menilai selisih per pasangan (jurnal, kelompok) setelah semua baris jurnal itu terbaca. Untuk dokumen bermata uang asing dengan W >= 2 pajak potong pada rinciannya, jatah satu jurnal = (W - 1) x satuan terkecil mata uang dasar (`roundingAllowance()`); bila jumlah selisih mutlak pasangan PAJAK POTONG yang berbeda tidak melebihi jatah, selisih itu dicatat sebagai `rounding` pada kelompoknya (tampil sebagai "pembulatan" pada rincian baris, tidak masuk hitungan `mismatched`), jika melebihi jatah semua pasangan itu dihitung gagal. Pasangan PPN atau pajak lain, dan dokumen rupiah, tidak pernah mendapat jatah. Dasar jatah: sisa pembulatan itu hasil W + 1 pembulatan setengah satuan, yaitu paling banyak floor((W + 1) / 2) satuan, dan (W - 1) selalu sama atau lebih besar untuk W >= 2. Diuji pada `TaxSummaryReportTest` (batas jatah, dua pajak potong yang masing-masing berbeda 0,01, rupiah, PPN, tiga pajak potong) dan `TaxSummaryPostingEngineTest` (mesin posting sungguhan).
- **Ukuran potongan dapat diatur:** `TaxSummaryBuilder` menerima ukuran potongan lewat konstruktor (bawaan 500) agar batas potongan teruji. Terukur 6 Desember 2026 pada SQLite: 35 query untuk satu potongan (2 maupun 24 dokumen), 73 query untuk potongan berukuran 5 (24 dokumen); bertambah sekitar 8 query per potongan tambahan, tidak bergantung pada jumlah dokumen dalam potongan. Catatan awal putaran 6: `documentPass` menjalankan ulang query view satu bulan untuk tiap potongan 500 jurnal, dan `faktur()` memakai `OR EXISTS` per faktur sehingga seluruh faktur penjualan dibaca. Keduanya diubah pada Task 9.1 (lihat bagian "Kinerja (Task 9.1)"): id jurnal dan id faktur dibaca sekali, lalu diproses per potongan.
- **Pemeriksaan:** `tax_breakdown` dan `tax_faktur` ditambahkan ke `FinanceConsistencyChecker::KEYS`; `ReportIssueController` menolak laporan masalah untuk pemeriksaan itu tanpa izin faktur yang bersangkutan (sama dengan pola `aging_control`).
- **Keterbatasan yang diakui:** (1) rekonsiliasi Faktur Pajak hanya penjualan. (2) `general_ledgers.journal_id` kini NOT NULL, jadi baris tanpa jurnal hanya mungkin pada data lama; bila ada, barisnya ikut jumlah ledger (dan total PPN keluaran blok Faktur Pajak, lewat sebab `other`) tetapi tidak ikut pencocokan per jurnal, dan selisihnya tampil sebagai "belum terjelaskan". (3) Query memakai `EXISTS` pada `journals` dan `general_ledgers` per faktur (memakai indeks `source` dan `journal_id`) dan join pada view; biayanya belum diukur pada data besar dan dicatat pada Task 9.1. (4) Diuji hanya pada SQLite; pengujian MySQL belum dilakukan. (5) Pajak pada dokumen yang belum diposting tidak masuk (banner posting lag).
- **Menu:** `DeskSeeder` mendaftarkan `reports.taxSummary` ("Tax Summary") pada grup "Laporan" desk Core dengan `select` `GeneralLedger`; muncul sesudah `db:seed`.

## Kinerja (Task 9.1, putaran 8, 6 Desember 2026)

Ukuran dan asumsi data ada di `tasks.md` ("Putaran 8"). Perubahan kode di bawah tidak mengubah angka maupun perilaku laporan. Penjagaannya berbeda per laporan: Buku Besar punya tes kesetaraan khusus (`GeneralLedgerPagingEquivalenceTest`, lulus pada kode lama maupun baru). Rekap Pajak dan Umur tidak punya tes yang membandingkan kode lama dan baru; keduanya dijaga tes yang sudah ada (`TaxSummaryReportTest`, termasuk ukuran potongan 5 dan 100 dan satu tes faktur yang di-soft-delete yang juga lulus pada kode lama; `AgingGroupingTest`, `AgingReportTest`, `PartyOpenItemsTest`).

- **Buku Besar, urutan halaman per akun (`GeneralLedgerReport::slice`).** Sebelumnya setiap halaman menjalankan satu `ORDER BY nomor akun, id akun, tanggal, kode jurnal, line_no, id ... LIMIT OFFSET` atas seluruh populasi filter. MySQL mengurutkan semua barisnya (`select *`, kunci urut memuat `varchar(255)`) di setiap halaman: 12 sampai 15 detik untuk 340 ribu baris, 65 detik untuk halaman tengah, dan tanpa filter tanggal (1,1 juta baris) berkas sementara melebihi 3 GB ruang disk dan query gagal. Sekarang offset dipetakan ke akun lewat jumlah baris per akun dari ringkasan populasi yang sama (akun diurutkan oleh MySQL dengan `ORDER BY account_number, id` supaya kolasi sama), lalu hanya akun yang disentuh halaman yang diurutkan, dua langkah: urutan atas id saja (baris sempit), baru baris lengkap menurut id. Mutasi sebelum halaman (`movementBefore`) hanya diganti nama dari `before()`: tetap memakai perbandingan tuple `SORT_KEY < (tanggal, kode, line_no, id)` atas satu akun, yang hanya membaca rentang indeks `(account_id, transaction_date)` sampai tanggal baris pertama halaman, tanpa pengurutan ulang.
- **Buku Besar, ekspor (`exportChunk`).** Tiap potongan 1.000 baris sebelumnya mengurutkan seluruh sisa akun (waktu kuadratik pada akun besar: 75 detik untuk 49 ribu baris). Sekarang tanggal baris ke-1.001 (dibaca lewat indeks `(account_id, transaction_date)`, tanpa pengurutan) membatasi potongan; bila lebih dari 1.000 baris memiliki tanggal sama dengan baris pertama sisa, potongannya diambil dari kelompok tanggal itu saja. Akun yang jumlah barisnya (dari ringkasan) muat dalam satu potongan dibaca dengan satu query seperti semula.
- **Rekap Pajak.** `faktur()` sebelumnya membaca `sales_invoices` dengan `OR EXISTS` (jurnal + baris + pajak) per faktur: seluruh faktur penjualan dievaluasi, sekitar 17 dari 30 detik. Sekarang himpunan faktur dibaca sekali dari dua sisi (faktur bernomor seri pada masa itu, dan `journals`/`general_ledgers` bermuatan PPN pada masa itu lewat `ppnLedgerLines`), lalu dibaca per potongan menurut id dengan syarat dokumen (belum dihapus, cabang) yang sama. `documentPass()` membaca id jurnal bermuatan pajak sekali (sebelumnya satu query berkunci per potongan yang memindai ulang seluruh baris pajak sebulan).
- **Umur piutang/utang.** Daftar pihak dibaca dalam satu potongan 5.000 (sebelumnya sembilan query yang masing-masing memindai ulang baris akun kontrol). Pembacaan dokumen menurut kunci utama dibatasi 1.000 id per query (`InListLimit::PRIMARY_KEY`): pada daftar `IN` lebih panjang MySQL melepas pembacaan rentang (`range_optimizer_max_mem_size` 8 MB; terukur mulai sekitar 2.000 id) dan membaca seluruh tabel dokumen. Daftar `IN` pada kolom selain kunci utama memakai `InListLimit::OTHER` (5.000), nilai lama yang sengaja tidak diubah karena belum diukur ulang; keduanya konstanta bersama di `PartyLedgerService`, `AgingBuilder`, dan `TaxSummaryBuilder`. Query alokasi menurut dokumen sumber (nota kredit) memaksa indeks `payment_allocations_source_status_index`, karena `source_type`/`source_id` kosong pada hampir semua alokasi dan statistik indeksnya menyesatkan sehingga MySQL membaca seluruh tabel. **Hasil ukur belum membuktikan manfaat pada waktu.** Pada halaman piutang baris dibaca turun dari 16,04 menjadi 9,03 juta, tetapi pada ekspor piutang naik dari 16,04 menjadi 19,00 juta, jumlah query halaman utang naik dari 226 menjadi 293, dan waktu tercepat halaman 1 piutang naik dari 77,4 menjadi 107,9 detik (mesin uji berfluktuasi sampai dua kali, jadi selisih waktu tidak dapat dibaca sebagai lebih cepat atau lebih lambat). Waktu didominasi pemeriksaan akun kontrol dan pembacaan acak (lihat U-5-54). Perubahan ini tidak diklaim sebagai perbaikan waktu; keputusan tentang Umur: ditunda sebagai tugas lanjutan (U-5-54, 6 Desember 2026). `forceIndex` diterima padahal petunjuk `JOIN_ORDER` ditolak karena Laravel menerjemahkan `forceIndex` sesuai database (MySQL `FORCE INDEX`, SQLite `INDEXED BY`) dan indeksnya dijamin ada: migration `2026_12_04_100003` membuatnya bila belum ada (`hasIndex`). `JOIN_ORDER` adalah petunjuk optimizer khusus MySQL, tidak punya padanan di database lain, dan tidak menjangkau tabel di dalam view.
- **Tidak diubah, sengaja.** Ringkasan Buku Besar tetap dihitung di setiap halaman (U-5-53; sejak Task 9.2 dari tabel dasar bila syaratnya dapat dipetakan, lihat "Kinerja (Task 9.2)"). Pembanding `LedgerEarnings::net` tetap dari view (U-5-56). Jalur tanpa proyeksi tetap agregasi view. Tidak ada indeks atau migration baru (U-5-55).
- **Pelajaran untuk query baru atas `general_ledgers`.** (1) Jangan mengurutkan seluruh populasi dengan `select *` dan kunci `varchar`; urutkan id saja per akun. (2) Daftar `IN` pada kunci utama lebih dari sekitar 1.000 id membuat MySQL memindai seluruh tabel. (3) View memakai `LEFT JOIN journals`, sehingga urutan join tidak dapat diubah optimizer dan petunjuk optimizer tidak menjangkau tabel di dalam view. (4) Pada query atas `general_ledgers` yang tidak lewat view, optimizer kadang memulai dari `journals` (memindai ratusan ribu jurnal) padahal memulai dari `general_ledgers` 2 sampai 3 kali lebih cepat; petunjuk `JOIN_ORDER(gl, j)` membuktikannya tetapi tidak diterapkan.

- **Keputusan pemilik produk, 6 Desember 2026 (U-5-52 sampai U-5-56 di requirements, bagian "Putaran 8"; di sini "U-5-52" dan "U-5-53" berarti keputusan kinerja ini, bukan keputusan cermin `balance_amount` putaran 7 yang memakai nomor sama).** Target waktu kerja disetujui: Buku Besar, Laba Rugi, Neraca, Arus Kas, dan Rekap Pajak paling lama 5 detik, Umur Piutang/Utang paling lama 15 detik, Buku Besar Pihak paling lama 3 detik, pada 1 juta baris jurnal atau lebih dan bacaan hangat. Buku Besar setahun penuh dan Rekap Pajak yang masih di atas 5 detik dioptimalkan di Task 9.2 (selesai 7 Desember 2026, bagian di bawah). Umur Piutang/Utang ditunda sebagai tugas lanjutan (pantau dulu; bila perlu laporan latar belakang, lalu ringkasan per pihak bila sering dibuka). Tidak ada indeks baru. `LedgerEarnings::net` tetap membaca view. Task 9.1 dicentang bersama Task 9.2 (7 Desember 2026). Pengecualian U-5-52 (opsi tanpa jurnal legacy tak seimbang tetap 12 sampai 14 detik) dan konfirmasi pilihan C U-5-53 diputuskan pemilik produk 7 Desember 2026.

## Kinerja (Task 9.2, 7 Desember 2026)

Ukuran sebelum dan sesudah, cara ukur, dan data uji ada di `tasks.md` ("Putaran 8", bagian "Task 9.2"). Tidak ada perubahan angka, izin, batas cabang, indeks, atau migration. Penjagaannya: salinan kode lama (HEAD sebelum 9.2) dan kode baru dijalankan berpasangan pada 1,1 juta baris di MySQL dan hash seluruh hasilnya sama; tes kesetaraan dengan acuan mandiri ada di `GeneralLedgerPagingEquivalenceTest` (Buku Besar) dan `TaxSummaryReportTest` (Rekap Pajak).

- **Ringkasan Buku Besar dari tabel dasar (`GeneralLedgerReport::baseMovements`).** `summary()` menjumlah baris, debit, dan kredit per akun untuk seluruh populasi filter di setiap halaman. Agregasi itu kini dibaca langsung dari `general_ledgers` (alias `gl`), dengan `deleted_at IS NULL` dan `NOT EXISTS` atas jurnal yang statusnya NULL atau bukan `posted`/`reversed` (baris tanpa jurnal tetap masuk), yaitu isi view tanpa melewatinya. View memakai `INNER JOIN accounts` yang membuat MySQL membaca baris per akun lewat indeks `(account_id, transaction_date)` dan mencari `journals` secara acak (2,6 mikrodetik per baris); tanpa join itu MySQL memindai tabel menurut kunci utama dan `journals` terbaca hampir berurutan karena ULID berurutan waktu (0,9 mikrodetik per baris): setahun 2,7 menjadi sekitar 1,5 detik dan tanpa filter tanggal 7,1 menjadi sekitar 3,0 detik. Join `accounts` tidak diperlukan karena `general_ledgers.account_id` adalah kunci asing `RESTRICT` (akun yang dihapus lunak tetap ada barisnya, dan Laravel memberlakukan kunci asing di SQLite); bila kelak ada baris tanpa akun, view dan jalur ini akan berbeda. **Syarat tidak pernah dibuang:** syarat `lines($filter)` (rentang, akun, pihak, cabang filter, dan batas cabang pengguna dari global scope `HasBranch`) diambil dari `$query->wheres` dan dipetakan ke kolom `gl` lewat daftar tetap (`BASE_COLUMNS`: tanggal, akun, cabang, tipe dan id pihak). Bentuk syarat selain `Basic` dengan `and`, kolom yang tidak ada di daftar (`legacy_unbalanced`, `source_type`, `source_id`, kolom milik jurnal), atau query yang punya join, group, order, limit, atau union membuat hasilnya null dan `summary()` memakai view seperti sebelumnya. Urutan kunci `movements` kini selalu menurut id akun (`ksort`) pada kedua jalur, karena agregasi MySQL tidak menjamin urutan.
- **Baris halaman dengan jendela tanggal (`GeneralLedgerReport::accountRows`).** Menggantikan `accountRows` + `movementBefore` yang lama. Untuk `$take` baris akun mulai dari baris ke-`$skip`: (1) tanggal baris ke-`$skip` dan baris terakhir halaman menurut urutan tanggal saja dibaca lewat indeks (`ORDER BY transaction_date LIMIT OFFSET`, tanpa pengurutan; dari ujung akun bila halaman di paruh kedua akun, supaya paling banyak setengah akun dibaca); (2) baris akun itu dalam rentang tanggal tersebut (batas termasuk) diurutkan penuh dengan kunci `withinAccount`: baris bertanggal sama selalu ikut seluruhnya, jadi urutan di antaranya tetap menurut `kode jurnal, line_no, id`; (3) baris yang bertanggal lebih awal semuanya mendahului baris rentang menurut urutan penuh, sehingga hanya jumlahnya yang dibutuhkan: satu agregasi (rentang paruh awal akun), atau total akun dikurangi agregasi baris bertanggal sama atau sesudah tanggal pertama rentang (paruh akhir akun); (4) halaman diiris di SQL (`offset` dan `limit` atas urutan penuh rentang, hanya kolom id), sehingga tidak ada baris rentang yang dimuat ke PHP selain baris halaman; (5) mutasi sebelum halaman (`prior`, untuk saldo berjalan lintas halaman) = mutasi sebelum rentang + satu agregasi SQL atas baris rentang yang mendahului baris pertama halaman (perbandingan tuple `SORT_KEY < (tanggal, kode, line_no, id)`, syarat tanggalnya terpisah supaya indeks terpakai). Memori tetap sebesar satu halaman. **Putaran perbaikan review, 7 Desember 2026 (temuan I-1):** versi pertama Task 9.2 mengambil seluruh baris rentang (id, debit, kredit) ke PHP lalu mengiris dan menjumlahkannya di sana; pada akun yang seluruh barisnya bertanggal sama (hasil impor atau backfill) itu seluruh akun (akun 159.000 baris: 144 MB, dan lebih lambat daripada kode sebelum 9.2). Pernyataan "kasus terburuk sama dengan biaya lama" pada versi pertama tidak benar untuk memori dan hanya hampir benar untuk waktu; yang berlaku sekarang: pada kasus terburuk MySQL tetap mengurutkan seluruh akun satu kali per halaman (dan mengagregasi baris sebelum halaman), jadi tidak ada keuntungan waktu terhadap kode sebelum 9.2. Per halaman (akun 159.000 baris bertanggal sama, sesi yang sama, jalan hangat, tercepat dari 3), kode sebelum 9.2 lawan kode sekarang: halaman 1.590 4,78 lawan 5,71 detik, halaman 2.448 4,82 lawan 5,80, halaman 3.180 5,54 lawan 5,00; jadi dua dari tiga halaman tengah sekitar 19 sampai 20% lebih lambat dan satu 10% lebih cepat (versi pertama 6,1 sampai 8,3 detik). Penyebabnya tidak dapat dipastikan: agregasi tambahan atas baris rentang untuk mutasi sebelum halaman memang ada, tetapi pola per halaman tidak sepenuhnya cocok dengan itu. Memori pulih dan konstan (36 MB, sama dengan kode sebelum 9.2; versi pertama 144 MB). Pada akun 159.090 baris bertanggal beragam (tanpa filter tanggal) halaman tengah 7,6 detik (kode sebelum 9.2) menjadi 1,7 detik, halaman 1 1,9 menjadi 0,9 detik (seluruh halaman termasuk ringkasan; mesin berfluktuasi, banding hanya pada sesi yang sama). Hasil seluruh halaman identik di ketiga versi (hash sama). **Risiko berkas sementara pada kasus terburuk:** mengurutkan jendela besar dengan `OFFSET` besar memaksa MySQL menahan seluruh kunci urut (memuat `varchar`) dan menulis berkas sementara ratusan MB (halaman terakhir akun 159.000 baris satu tanggal); hal yang sama terjadi pada kode sebelum 9.2 dan versi pertama, dan ketiganya gagal "No space left on device" di mesin uji yang diskinya nyaris penuh. Pastikan direktori sementara MySQL (`tmpdir`) cukup luas pada data yang akunnya bertanggal seragam. Tidak dioptimalkan lebih lanjut (urutan menurun untuk paruh akhir jendela dapat mengurangi separuhnya) karena kasusnya langka dan tidak lebih buruk daripada sebelum 9.2. **Pembacaan yang tidak sesuai ringkasan (M-2):** hitungan baris akun berasal dari ringkasan yang dibaca dalam transaksi yang sama. Bila pembacaan lewat rentang tanggal tidak sesuai dengan hitungan itu (tanggal halaman kurang dari hitungan, posisi halaman sebelum rentangnya, baris rentang kurang, atau jumlah baris sebelum halaman tidak sama dengan posisinya), halaman tidak dikosongkan diam-diam: dicatat lewat `Log::warning` dan dibaca dari depan menurut urutan penuh akun (`accountRowsInFullOrder`, diurutkan seluruhnya sehingga lebih lambat, tanpa bergantung pada hitungan ringkasan). Syarat terakhir (jumlah baris sebelum halaman = posisinya) praktis hanya menjaga kesepakatan antara `ORDER BY` dan perbandingan tuple (collation, NULL), karena secara aritmetika selalu benar selama keduanya sepakat; ia bukan pemeriksa hitungan ringkasan. Syarat `start < 0` tidak terjangkau selama tanggal halaman cukup (baris dari tanggal pertama halaman sampai akhir akun paling sedikit sebanyak baris sesudah posisi halaman), jadi hanya pengaman dan tidak diuji. Penyimpangan hitungan yang tidak membuat salah satu syarat itu gagal (mis. ringkasan basi pada halaman paruh akhir) tidak terdeteksi; itu dicegah dengan membaca ringkasan dan halaman dalam satu transaksi (`DB::transaction` di `page()`).
- **Rekap Pajak, satu pembacaan baris pajak (`TaxSummaryBuilder`).** `documentPass` membaca id jurnal bermuatan pajak sekali; query itu kini juga mengelompokkan menurut sisi dan sumber serta menandai baris PPN penambah (`MAX(CASE WHEN behavior = additive AND category IN PPN ...)`), sehingga id faktur penjualan yang jurnalnya memuat PPN pada masa itu (`fakturSources`) tersedia tanpa membaca ulang baris pajak lewat `ppnLedgerLines` (1,3 detik: MySQL memulai dari 97.501 jurnal faktur penjualan seluruh tahun). `groups()` mengembalikannya, `TaxSummaryReport` meneruskannya ke `faktur($filter, $fakturSources)`, dan `faktur()` tanpa argumen kedua masih membaca sendiri (jalur lama, dipakai tes sebagai acuan). Himpunannya sama dengan yang lama karena `fakturCandidates` memfilter lagi dengan syarat dokumen (belum dihapus, cabang): baris sisi `sales` mensyaratkan faktur ada, dan faktur yang tidak ada dibuang oleh filter itu pada jalur lama juga.
- **Batasan jalur tabel dasar dan rentang sempit (M-5).** Tanpa indeks yang berawal dari `transaction_date` (U-5-55), MySQL memilih memindai `general_ledgers` menurut kunci utama untuk rentang berapa pun (sekitar 0,5 detik per 1,1 juta baris), jadi biayanya mengikuti ukuran tabel, bukan ukuran rentang; jalur view lama mengikuti ukuran rentang. Ringkasan untuk rentang yang kedua ujungnya terisi dan selisihnya paling banyak 30 hari (31 hari kalender inklusif; `NARROW_RANGE_DAYS`) kini dibaca dari view, bukan dari tabel dasar; hasilnya sama persis dan terukur tidak lebih lambat. Ukuran ringkasan saja (`movements` atas query yang sama, 1,25 juta baris, tercepat dari 5): satu hari 0,63 detik (tabel dasar) lawan 0,54 (view), satu minggu 0,64 lawan 0,54, satu bulan 0,69 lawan 0,71 (impas), satu kuartal 0,78 lawan 1,03, setahun 1,36 lawan 3,10, tanpa filter tanggal 2,57 lawan 7,28. Batasnya di titik impas (satu bulan); di atasnya jalur tabel dasar lebih cepat, dan pada tabel yang tumbuh beberapa kali lipat jalur view untuk rentang sempit tetap cepat karena mengikuti rentang. Ukur ulang batas ini bila tabel tumbuh jauh atau bila indeks berawal `transaction_date` pernah disetujui.
- **Diperiksa dan dibiarkan.** `FinanceReportNotices::dataQuality` (tiga query atas `general_ledgers`) hanya 0,15 detik karena MySQL memulai dari `journals` yang `legacy_unbalanced`; dua query proyeksi `account_balances` 0,8 detik (periode saldo awal dan periode mutasi dibaca terpisah dan tidak tumpang tindih); `unsplit` dan pembacaan dokumen sekitar 0,4 detik. Buku Besar dengan opsi tanpa jurnal legacy tak seimbang (non-bawaan) tetap 12 sampai 14 detik, karena proyeksi tidak memisahkan jurnal legacy dan saldo awalnya dibaca dari view; memperbaikinya memerlukan komponen persisten, jadi diajukan sebagai pertanyaan pemilik produk (di decision log).
- **Salinan syarat view dan baris yatim (M-1, M-6).** Jalur tabel dasar (`baseMovements`) menyalin klausa WHERE `report_ledger_line_view`: `deleted_at IS NULL` dan `NOT EXISTS` jurnal yang statusnya NULL atau bukan `posted`/`reversed`. Komentar di kelas dan di kedua migration view (`2026_12_04_100011` dan pembuatan ulangnya `2026_12_08_100001`) saling menunjuk, dan `GeneralLedgerPagingEquivalenceTest::test_the_base_table_conditions_still_mirror_the_view_definition` membaca definisi view dari database (SQLite dan MySQL) dan gagal bila klausa WHERE-nya tidak lagi sama dengan salinan itu. Akun yang dihapus lunak tidak disaring view dan ikut ke kedua jalur; fixture kesetaraan kini memuat akun dihapus lunak yang masih punya baris. Baris yatim (`account_id` yang tidak ada di `accounts`) tidak dapat terjadi selama kunci asing `RESTRICT` berlaku; bila kunci asing dimatikan (pemulihan dump atau impor), jalur tabel dasar menghitungnya di `total` dan KPI sedangkan view dan daftar akun tidak memuatnya, sehingga halaman terakhir dapat lebih pendek dan angka KPI berbeda dari jumlah baris tampil. Itu diterima sebagai kegagalan data yang harus diperbaiki di sumbernya (tidak diberi pemeriksaan tambahan karena join `accounts` justru yang dihindari jalur ini); pemeriksaan "Buku Besar = Neraca Saldo" menangkapnya bila penyaring tidak mempersempit baris.
- **Pelajaran tambahan untuk query atas `general_ledgers`.** (5) Urutan baca menentukan: pembacaan `journals` per kunci utama 3 kali lebih cepat bila gabungannya mengikuti urutan `general_ledgers` (ULID berurutan waktu) daripada urutan akun. (6) Jangan menyimpulkan waktu dari angka sesi lain: mesin uji berfluktuasi sampai dua kali (kode lama halaman 1 setahun: 7,0 detik pada putaran 8, 4,3 sampai 4,9 detik pada putaran 9), jadi banding hanya kode lama dan baru pada sesi yang sama.

## Konfirmasi yang Masih Diperlukan

D-11, D-19, D-20, dan Q-P5-1…3 diputuskan 4 Desember 2026; U-5-1 sampai U-5-9, cara teknis putaran 1, dan entri menu dua laporan diputuskan 5 Desember 2026; izin pelaporan masalah diterapkan menurut rekomendasi (lihat requirements). U-5-10 sampai U-5-17 (putaran 3) diputuskan 5 Desember 2026. U-5-18 sampai U-5-25 (putaran 4, Arus Kas) diputuskan 5 Desember 2026; G1, G1b, dan G2 diputuskan 6 Desember 2026. Kata "pembayaran" pada peringatan laporan per cabang disetujui pemilik produk 6 Desember 2026. U-5-26 sampai U-5-37 (putaran 5) diputuskan 6 Desember 2026 (U-5-28, U-5-30, dan U-5-36 diubah). U-5-38 sampai U-5-46 (putaran 6, Rekap Pajak) diputuskan 6 Desember 2026. U-5-47 sampai U-5-51 (putaran 8, kinerja Task 9.1) diputuskan pemilik produk 6 Desember 2026. Standar acuan (Q2, Q6) menunggu akuntan.
