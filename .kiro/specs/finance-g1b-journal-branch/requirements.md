# Requirements Document

## Introduction

Tugas khusus **G1b** dari program **Finance Engine** (lihat `docs/prd/finance-engine-prd.md` butir 18.3 #4 dan `docs/prd/finance-decision-log.md`, keputusan penutup Fase 5 putaran 4, 6 Desember 2026). Laporan keuangan per cabang (Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Buku Besar Pihak) menyaring menurut cabang **baris** jurnal (`general_ledgers.branch_id`), tetapi jurnal yang diposting otomatis dari dokumen tidak membawa cabang. Akibatnya laporan per cabang kosong atau tidak lengkap, sehingga Fase 5 memasang peringatan `branch_incomplete` (G1) dan aturan sementara "cabang menurut dokumen sumber" pada Rekap Pajak (U-5-39). Pemilik produk memutuskan (6 Desember 2026) bahwa pengisian cabang adalah tugas khusus dengan spek tersendiri, dan perilaku posting tidak diubah di Fase 5.

Spek ini menetapkan: (1) dari mana cabang setiap jenis jurnal otomatis diturunkan, (2) perubahan kecil pada jalur posting supaya cabang itu tertulis, (3) backfill jurnal lama yang aman dan dapat diulang, (4) dampaknya ke laporan, keamanan, dan penutupan periode (Fase 6), dan (5) uji serta langkah deploy.

### Kondisi nyata (diverifikasi di kode, 10 Desember 2026)

Temuan ini mengubah anggapan di spek lama, yang menyebut jurnal otomatis "belum membawa penanda cabang" seakan-akan kolomnya belum ada.

1. **Kolom dan jalurnya sudah ada; yang kosong hanya nilainya.**
   - `journals.branch_id` (`2026_11_04_100003_create_journals_table`) dan `general_ledgers.branch_id` (`2025_10_26_064210_create_general_ledgers_table`) sudah ada, nullable, FK ke `branches` dengan `nullOnDelete`.
   - `PostingContext::$branchId` → `PostingService::resolveDrafts()` → `JournalDraft::$branchId` → `JournalService::insertJournal()` (header) dan `insertLines()` (setiap baris) sudah tersambung.
   - Yang membuat jurnal tanpa cabang: **semua pabrik konteks mengoper `branchId: null`**: `SalesInvoicePostingContextFactory`, `PurchaseInvoicePostingContextFactory`, `PaymentEntryPostingContextFactory`, `DeliveryNotePostingContextFactory`, `PurchaseReceiptPostingContextFactory`, `StockEntryPostingContextFactory`, `AssetPostingContextFactory` (empat jenis), dan `AllocationReclassPoster` (dua jenis). Komentar di pabrik-pabrik itu menyebut "`branchId` null ... sama dengan jalur `postPair` lama".
   - Yang sudah mengisi cabang: `JournalVoucherService` (dari `journal_vouchers.branch_id`), `JournalReversalService` (menyalin cabang header jurnal asal), dan `JournalBackfillService` (cabang pertama yang tidak kosong dari baris legacy).
   - `FxRevaluationService` (revaluasi) dan `YearEndClosingService` (jurnal penutup) tidak mengisi cabang.
2. **Satu cabang per jurnal.** `JournalService::insertLines()` menulis `branch_id` header ke **setiap** baris; `JournalLineDraft` tidak punya isian cabang. Skema sebenarnya mengizinkan cabang per baris (kolom baris terpisah dari kolom header), dan laporan membaca cabang **baris** (`report_ledger_line_view.branch_id = gl.branch_id`).
3. **Kolom `branch_id` dokumen tidak dibuat migration.** Kolom itu ditambahkan saat runtime oleh `DataTable::initPermissions()` untuk model `Submitable` (`app/Traits/DataTable.php`). Nilainya diisi `BaseFormRequest::validated()` dari cabang aktif di sesi saat dokumen dibuat (bukan pada PUT/PATCH, sejak 31 Desember 2026: mengubah dokumen tidak memindahkan cabangnya; temuan CRM-21, FIN-2, PUR-6, AST-9), **hanya bila** request tidak punya aturan `branch`/`branch_id` sendiri. Dokumen yang dibuat seeder, impor, perintah konsol, atau service tanpa request dapat bercabang kosong. **Pembaruan 11 Desember 2026 (keputusan pemilik produk):** dokumen turunan (Purchase Receipt, Delivery Note, Sales Invoice, Purchase Invoice) yang dibuat dari dokumen referensi kini menyalin `branch_id` dari referensinya (`DerivedDocumentBranch`), bukan dari sesi; referensi lintas cabang ditolak 422. Karena cabang jurnal mengikuti `branch_id` dokumen, ini memperbaiki cabang jurnal dokumen turunan; dokumen lama tidak diubah.
4. **Ada dua jenis "cabang" di tabel `branches`.** Kolom `customer_branch_id` (Sales Invoice, Delivery Note, Sales Order) merujuk alamat cabang **pelanggan** (`branchable`), bukan cabang perusahaan (SEC-11). Cabang jurnal hanya boleh berasal dari `branch_id` dokumen dan harus cabang perusahaan (`BranchAccess::isCompanyBranch`).
5. **Aset tidak punya cabang yang dapat dipercaya di tabelnya.**
   - `Asset` memakai `Submitable`, jadi tabel `assets` dapat memiliki kolom runtime `branch_id`, tetapi `AssetService` tidak pernah mengisinya (`Arr::only` tanpa `branch_id`).
   - Cabang aset yang sebenarnya adalah `assetLocation.branch_id` (`Asset::branch()`, `asset_locations.branch_id` NOT NULL); `asset_location_id` boleh kosong.
   - Nilai itu adalah lokasi **sekarang**. Riwayat perpindahan ada di `asset_movement_items` (`source_location_id`, `target_location_id`) dengan tanggal di `asset_movements.transaction_date`.
   - Keempat listener aset sudah memakai `$asset->branch()?->id` untuk memilih `AssetCategoryAccount` per cabang. Jadi akun jurnal aset sudah bergantung pada cabang aset, tetapi cabang itu tidak ditulis ke jurnal.
6. **Gudang punya cabang** (`warehouses.branch_id` NOT NULL). Baris Delivery Note, Purchase Receipt, dan Stock Entry merujuk gudang, sehingga cabang gudang bisa berbeda dari cabang dokumen. Stock Entry `item_transfer` tidak membuat jurnal sama sekali (`StockEntryRule`, T-5).
7. **Alokasi lintas cabang memang terjadi.**
   - Pengguna cabang utama dapat membayar atau mengalokasikan faktur dari cabang lain (`FinanceBranchAccess`, `PaymentEntryService::assertBranchAccess`).
   - U-5-26 mencatat bahwa "alokasi dari cabang lain tetap mengurangi tagihan cabang itu".
   - Jurnal pelunasan (`PaymentSettlementRule`) dan reklasifikasi uang muka (`AllocationReclassPoster::advanceApplication`) dapat menyentuh akun kontrol milik faktur dari cabang lain dalam satu jurnal.
8. **Jurnal tidak dapat diubah lewat model.**
   - `Journal::booted()` menolak setiap `updating`/`deleting`.
   - `GeneralLedger::boot()` menolak update pada baris yang sudah ber-`journal_id` (D-7).
   - Satu-satunya preseden pengisian kolom pada baris lama adalah `PartyLineBackfillService` (keputusan K4, 2–3 Desember 2026). Service itu memakai UPDATE query builder dengan syarat `whereNull` di dalam UPDATE, hanya kolom pihak dan `updated_at`, berkas log, `--dry-run`, dan terdaftar di `LedgerWriteAllowlistTest::ALLOWED_BULK_MUTATIONS` dengan pemeriksaan kolom per kolom.
9. **Proyeksi saldo dikunci per cabang.**
   - `account_balances` adalah agregat akun × periode × cabang (`AccountBalanceBucket::keyFor`).
   - Mengisi cabang pada baris lama memindahkan angka antar-kelompok. `BalanceProjectionStatus` tetap "ok" sampai rekonsiliasi berikutnya, sehingga laporan per cabang yang membaca proyeksi akan memakai angka basi.
   - Cermin `accounts.balance_amount` adalah total semua cabang, jadi tidak terpengaruh.
10. **Laporan per cabang memakai kesamaan persis.** `BalanceReader`, `GeneralLedgerReport`, dan `PartyLedgerService` memakai `where branch_id = ?`, sehingga baris tanpa cabang hanya masuk laporan semua cabang. Sebaliknya, daftar Jurnal dan Buku Besar (`DataTableScope::applyBranchFilter` dengan `branchFilterIncludesUnassigned() = true`, SEC-3/SEC-17) menampilkan baris tanpa cabang ke **semua** cabang.
11. **Penutupan tahun (Fase 6) tetap benar per cabang tanpa cabang pada jurnal penutup.**
    - `FinancialStatementBuilder::balanceSheet` menjadikan saldo awal akun laba rugi sebagai "laba ditahan" virtual per kolom.
    - Neraca per cabang tetap seimbang walau jurnal penutup tidak bercabang. Laba ditahan cabang tampil sebagai angka virtual, bukan saldo akun laba ditahan.
    - Revaluasi selisih kurs (Fase 6) berbeda: posisi piutang/utang per dokumen (`fx_revaluation_lines.document_type/id`) punya cabang dokumen. Tanpa cabang, laba/rugi kurs belum terealisasi dan penyesuaian piutang/utang tidak masuk laporan cabang mana pun.
12. **Test yang menegaskan perilaku lama:** `tests/Feature/Report/Finance/AutomaticJournalBranchTest.php` dan bagian reklasifikasi di `tests/Feature/Finances/Settlement/ReturnCreditAllocationTest.php` menegaskan jurnal otomatis tanpa cabang. Keduanya harus diubah bersama peringatannya (catatan di berkas test itu sendiri).

### Di luar cakupan

- Akuntansi antarcabang (akun "hutang/piutang antarcabang", jurnal penyeimbang otomatis). Butuh keputusan akuntan dan peran akun baru; lihat U-G1b-3.
- Mengubah cara akun dipilih per cabang (profil posting tetap tidak peka cabang; `AssetCategoryAccount` tetap per cabang aset).
- Jurnal untuk perpindahan stok antargudang (`item_transfer`) dan perpindahan aset antarcabang. Keduanya tetap tanpa jurnal.
- Mengubah aturan visibilitas baris tanpa cabang (SEC-3/SEC-17); lihat U-G1b-15.
- Konsolidasi multi-entitas.

## Glossary

- **Cabang jurnal**: nilai `journals.branch_id` (header) dan `general_ledgers.branch_id` (baris). Laporan membaca cabang baris.
- **Cabang dokumen**: kolom `branch_id` (runtime, `Submitable`) pada dokumen sumber; selalu cabang perusahaan, bukan `customer_branch_id`.
- **Cabang perusahaan**: baris `branches` tanpa `branchable` (bukan alamat pelanggan/pemasok), sesuai `BranchAccess::isCompanyBranch`.
- **Cabang tak tentu**: tidak ada cabang yang dapat diturunkan tanpa menebak. Jurnal dibiarkan tanpa cabang dan alasannya dicatat.
- **Penentu cabang (branch source)**: satu aturan per jenis sumber yang dipakai **bersama** oleh posting baru dan backfill, supaya keduanya tidak pernah berbeda.
- **Backfill cabang**: pengisian `branch_id` pada jurnal dan baris lama yang masih kosong, dari kosong menjadi terisi, tidak pernah menimpa nilai yang ada.

## Keputusan yang sudah berlaku (dirujuk, tidak diubah spek ini)

| ID | Isi singkat | Sumber |
|---|---|---|
| G1 | Laporan per cabang memperingatkan bahwa jurnal otomatis belum bercabang (`branch_incomplete`) | P5 Requirement 9.5, 6 Desember 2026 |
| G1b | Pengisian cabang adalah tugas khusus berspek tersendiri; posting tidak diubah di Fase 5 | Decision log, 6 Desember 2026 |
| U-5-26 | Umur piutang/utang memakai cabang dokumen; pencocokan akun kontrol tidak diperiksa per cabang | P5, 6 Desember 2026 |
| U-5-27 | Buku besar pihak per cabang memakai cabang baris jurnal; "baru benar-benar selesai bersama G1b" | P5, 6 Desember 2026 |
| U-5-39 | Rekap Pajak per cabang sementara memakai cabang dokumen; "sesudah G1b, aturan ini ditinjau ulang" | P5, 6 Desember 2026 |
| SEC-3, SEC-17 | Baris GL dan jurnal tanpa cabang tetap terlihat oleh cabang mana pun sampai G1b selesai | Decision log, 5–6 Desember 2026 |
| K4 | Pengisian kolom pada baris GL lama hanya lewat satu service backfill dengan UPDATE query builder; guard model tidak dilonggarkan | Decision log (Fase 4), 2 Desember 2026 |
| D-7 | Jurnal imutabel | Fase 1 |

## Keputusan pemilik produk (10 Desember 2026)

Semua butir U-G1b-1 sampai U-G1b-18 **diputuskan pemilik produk pada 10 Desember 2026** (jawaban langsung di chat: "Setuju semua rekomendasi"). Butir U-G1b-19 sampai U-G1b-21 diputuskan pemilik produk pada hari yang sama (jawaban langsung di chat sesudah review independen putaran 3). Setiap butir berlaku sebagaimana tertulis pada kolom Keputusan. Alasan singkatnya ada di bagian "Pertanyaan yang sudah dijawab" dan di `docs/prd/finance-decision-log.md`; alasan itu dirumuskan implementer, tidak dinyatakan pemilik produk.

| ID | Hal | Keputusan (sesuai rekomendasi) | Alternatif yang tidak dipilih | Requirement |
|---|---|---|---|---|
| U-G1b-1 | Sumber cabang | Cabang jurnal diambil dari kolom `branch_id` dokumen sumber, dibaca saat posting dari database. Tidak pernah dari sesi pengguna, tidak dari `customer_branch_id`, dan tidak dari cabang bawaan pembuat dokumen. Bila kosong atau bukan cabang perusahaan, jurnal dibiarkan tanpa cabang (cabang tak tentu) | Mengisi dari cabang bawaan pembuat dokumen (menebak) | 1 |
| U-G1b-2 | Satu jurnal satu cabang | Jurnal dokumen memakai satu cabang untuk header dan semua barisnya | Cabang per baris menurut gudang/dokumen tertaut | 1, 3 |
| U-G1b-3 | Pelunasan dan reklasifikasi lintas cabang | **Diubah 11 Desember 2026 (pemilik produk):** Payment Entry yang membayar faktur memakai CABANG FAKTUR yang dibayar (semua faktur satu Payment Entry harus satu cabang, campur cabang ditolak 422; akses: pengguna harus dapat menjangkau cabang faktur, cabang utama dari mana pun, galat `exists` seragam bila tidak; cabang nonaktif ditolak untuk semua pengguna; setelah disimpan cabang aktif TIDAK dipindah otomatis (diubah 12 Desember 2026, pemilik produk): pengguna diberi pemberitahuan "Dokumen disimpan di cabang X" dan membuka dokumen lewat konfirmasi pindah cabang; tanpa faktur, cabang aktif; penegasan 11 Desember 2026, putaran kedua), jadi jurnal pembayaran faktur jatuh di cabang faktur dan lintas cabang tidak lagi terjadi untuk pembayaran faktur baru. Untuk kasus yang tersisa (Payment Entry lama, nota kredit, uang muka yang dipakai ke faktur cabang lain, alokasi sesudah submit) berlaku keputusan awal: seluruh jurnal mengikuti cabang dokumen sumbernya: Payment Entry untuk pelunasan dan reklasifikasi uang muka, dokumen retur untuk selisih kurs nota kredit. Akibatnya piutang/utang cabang faktur tetap tampak belum lunas di laporan cabang itu. Laporan cabang memperingatkan bila ada alokasi lintas cabang dalam rentang. Akun antarcabang ditunda ke akuntan | (b) Cabang per baris + akun antarcabang (butuh akuntan); (c) Melarang alokasi lintas cabang | 2, 7 |
| U-G1b-4 | Dokumen retur | Retur (Sales/Purchase Invoice, Delivery Note, Purchase Receipt retur) memakai cabang dokumen retur itu sendiri, bukan cabang dokumen asal (sama dengan U-5-26) | Cabang dokumen asal | 2 |
| U-G1b-5 | Penyusutan, scrap, dan penyesuaian nilai aset | Cabang lokasi aset saat posting (`assetLocation.branch_id`), nilai yang sama yang dipakai memilih `AssetCategoryAccount`. Aset tanpa lokasi: cabang tak tentu | Penyesuaian nilai memakai cabang dokumen `AssetValueAdjustment` | 2 |
| U-G1b-6 | Penjualan aset (pelepasan) | Cabang Sales Invoice yang menjual. Jurnal pelepasan membalik pendapatan yang dicatat jurnal faktur di cabang faktur. Bila cabang lokasi aset berbeda, perbedaannya dilaporkan | Cabang lokasi aset | 2 |
| U-G1b-7 | Stok (Delivery Note, Purchase Receipt, Stock Entry) | Cabang dokumen, bukan cabang gudang. Dokumen tanpa cabang: dipakai cabang gudang bila **semua** baris bergudang dan gudangnya satu cabang; selain itu cabang tak tentu | Cabang gudang selalu; atau tanpa cadangan gudang | 2 |
| U-G1b-8 | Revaluasi selisih kurs (Fase 6) | Cabang per baris: baris piutang/utang mengikuti cabang dokumennya, baris laba/rugi kurs lawannya dipecah per cabang supaya tiap cabang seimbang. Baris kas/bank tanpa cabang | Revaluasi tetap tanpa cabang (laporan cabang tanpa laba/rugi kurs belum terealisasi) | 3, 9 |
| U-G1b-9 | Jurnal penutup tahun (Fase 6) | Tetap tanpa cabang. Neraca per cabang tetap seimbang karena saldo awal laba rugi tampil sebagai laba ditahan virtual (temuan 11) | Jurnal penutup dipecah per cabang (baris laba ditahan per cabang) | 9 |
| U-G1b-10 | Backfill jurnal lama | Diizinkan sebagai pengecualian imutabilitas yang sempit, mengikuti preseden K4: hanya `branch_id` (dan `updated_at`), hanya dari kosong ke terisi, lewat satu service dan perintah, dengan log baris per baris | Tidak backfill (laporan cabang hanya benar sejak tanggal deploy); atau membalik lalu memposting ulang semua jurnal lama | 5 |
| U-G1b-11 | Cabang aset pada backfill | Lokasi aset pada tanggal jurnal, direkonstruksi dari riwayat perpindahan aset yang sudah disetujui, **hanya bila perpindahannya jelas** (disetujui 10 Desember 2026): tujuan perpindahan terakhir harus sama dengan lokasi aset sekarang, dan perpindahan berstatus `canceled` sesudah tanggal jurnal membuat lokasi tak tentu. Bila riwayatnya tidak cukup, tidak konsisten, atau tidak jelas, cabang tak tentu | Lokasi aset sekarang (bisa salah bila aset pernah pindah) | 5 |
| U-G1b-12 | Revaluasi dan jurnal tanpa sumber dokumen pada backfill | Tidak diisi (cabang tak tentu, dilaporkan): baris revaluasi lama tidak dapat dipasangkan dengan aman ke dokumennya, dan jurnal manual tanpa voucher tidak punya sumber | Memasangkan baris revaluasi lewat akun+pihak+nilai | 5 |
| U-G1b-13 | Peringatan G1 | `branch_incomplete` tidak dihapus begitu saja. Peringatan menjadi bersyarat: muncul hanya bila dalam rentang laporan ada baris jurnal tanpa cabang, dengan jumlah jurnalnya. Yang tidak dihitung: jurnal manual, jurnal penutup, dan baris kas/bank revaluasi; yang terakhir disebut sebagai keterangan tetap pada laporan cabang yang rentangnya memuat revaluasi. Teks diganti: "N jurnal dalam rentang ini tidak punya cabang ...". Ditambah peringatan alokasi lintas cabang (U-G1b-3) | Hapus total sesudah backfill | 7 |
| U-G1b-14 | Rekap Pajak (U-5-39) | Bagian jurnal beralih ke cabang baris jurnal, sama dengan Neraca Saldo. Bagian yang bersumber dari faktur tetap memakai cabang faktur. `tax_summary_branch` diganti teks baru | Biarkan U-5-39 apa adanya | 7 |
| U-G1b-15 | Visibilitas jurnal tanpa cabang (SEC-3/SEC-17) | Aturan tidak diubah di G1b. Efek samping dinyatakan: jurnal otomatis yang kini bercabang tidak lagi terlihat oleh pengguna cabang lain di daftar Jurnal dan Buku Besar. Peninjauan ulang aturan baris tanpa cabang menjadi butir terbuka sesudah backfill di staging | Mengubah baris tanpa cabang menjadi hanya untuk cabang utama | 8 |
| U-G1b-16 | Sakelar | Tanpa sakelar konfigurasi. Posting baru langsung bercabang sesudah deploy; rollback cukup dengan revert kode, karena cabang yang sudah tertulis benar dan tidak mengubah angka | Sakelar `finance_journal_branch_enabled` seperti `finance_payment_allocation_enabled` | 10 |
| U-G1b-17 | Pencocokan akun kontrol per cabang pada Umur (U-5-26) | Tetap tidak diperiksa per cabang di G1b (alokasi lintas cabang membuat selisih yang sah). Menjadi tugas lanjutan sesudah U-G1b-3 diputuskan bersama akuntan | Dinyalakan sekarang dengan rincian "alokasi lintas cabang" | 7 |
| U-G1b-18 | FK `branch_id` jurnal `nullOnDelete` | Tidak diubah. `branches` memakai soft delete, sehingga hapus permanen jarang terjadi. Dicatat sebagai risiko | Ubah ke `restrictOnDelete` (migration pada tabel terbesar) | 4 |
| U-G1b-19 | Peringatan saldo awal (review putaran 3, I-3) | **Ditambah** peringatan `branch_opening` pada laporan per cabang yang punya saldo awal (Neraca Saldo, Buku Besar, Arus Kas, Buku Besar Pihak): jurnal otomatis tanpa cabang SEBELUM tanggal mulai laporan membuat saldo awal cabang kurang. Kriteria hitungan sama dengan `branch_incomplete`; hilang sesudah backfill. Laba Rugi dan Neraca tidak mendapat peringatan ini (tanpa saldo awal, atau rentang tanpa tanggal mulai) | Membiarkan saldo awal tanpa peringatan; menghitung dari awal waktu untuk semua laporan | 7 |
| U-G1b-20 | Tafsiran peringatan laporan | Tiga tafsiran implementer disetujui: (a) `statement_branch` Buku Besar Pihak diganti peringatan bersyarat (Requirement 7.3); (b) peringatan juga dihitung untuk rentang pembanding (kunci berawalan `compare_`); (c) alokasi lintas cabang dihitung menurut `allocated_at` dan status aktif SEKARANG, dengan cabang dari dokumen di kedua sisi (Payment Entry; pada nota kredit faktur retur), dan penyaringan tanggal memakai `journals.transaction_date` | Kalimat `statement_branch` tetap; aktif-pada-tanggal-akhir-rentang | 7 |
| U-G1b-21 | Cakupan peringatan alokasi pada Buku Besar Pihak (review putaran 3, M-4) | Hitungan alokasi lintas cabang pada Buku Besar Pihak disaring ke faktur sisi laporan (penjualan untuk pelanggan, pembelian untuk pemasok) DAN ke pihak yang dipilih | Menghitung semua sisi dan semua pihak | 7 |

## Requirements

### Requirement 1: Aturan umum penentuan cabang

**User Story:** Sebagai pemilik produk, saya ingin setiap jurnal otomatis membawa cabang tempat transaksinya terjadi, so that laporan per cabang memuat transaksi cabang itu.

#### Acceptance Criteria

1. THE sistem SHALL menentukan cabang jurnal otomatis dari dokumen sumbernya lewat satu penentu cabang per jenis sumber, yang dipakai bersama oleh posting baru dan backfill (U-G1b-1).
2. THE penentu cabang SHALL membaca dokumen dari database tanpa global scope (termasuk dokumen yang di-soft-delete) dan SHALL NOT membaca sesi, cabang aktif, cabang bawaan pengguna, atau `customer_branch_id`.
3. WHEN cabang yang ditemukan kosong, tidak ada di `branches`, atau bukan cabang perusahaan, THE jurnal SHALL diposting tanpa cabang (perilaku lama) dan alasannya SHALL dapat dibaca oleh backfill dan laporan (cabang tak tentu). Posting SHALL NOT gagal karena cabang tak tentu.
4. THE cabang SHALL ditentukan saat jurnal dibangun (di dalam job posting atau transaksi persetujuan), bukan saat event dikirim, sehingga job antrean memakai nilai dokumen yang sudah tersimpan.
5. THE jurnal dokumen SHALL memakai satu cabang yang sama untuk header dan semua barisnya (U-G1b-2), kecuali jenis yang dinyatakan per baris pada Requirement 3.
6. THE penentu cabang SHALL hidup di domain pemilik dokumen atau di lapisan Finances yang boleh mengenal model dokumen. Posting Engine (`app/Services/Finances/Posting`) SHALL tetap tidak mengimpor model Sales/Purchase/Inventory/Asset (P-8); engine hanya menerima `PostingContext::$branchId`.

### Requirement 2: Cabang per jenis posting

**User Story:** Sebagai akuntan, saya ingin tahu dengan pasti dari mana cabang setiap jenis jurnal berasal, so that saya dapat menjelaskan angka laporan cabang.

#### Acceptance Criteria

1. THE sistem SHALL menurunkan cabang menurut tabel berikut (diputuskan pemilik produk 10 Desember 2026; U-G1b-n merujuk tabel keputusan di atas):

| Jenis posting | Sumber jurnal (`source_type`) | Cabang | Kasus tanpa cabang yang jelas |
|---|---|---|---|
| Faktur penjualan, termasuk retur | `SalesInvoice` | `sales_invoices.branch_id` (retur: dokumen retur sendiri, U-G1b-4) | Faktur tanpa cabang (dibuat tanpa request/sesi) |
| Faktur pembelian, termasuk retur | `PurchaseInvoice` | `purchase_invoices.branch_id` (U-G1b-4) | Sama |
| Pembayaran (bentuk Fase 2 dan pelunasan Fase 4) | `PaymentEntry` | `payment_entries.branch_id` (sejak 11 Desember 2026 = cabang faktur yang dibayar, U-G1b-3); seluruh jurnal, termasuk baris akun kontrol faktur cabang lain pada kasus lintas cabang yang tersisa | Pembayaran tanpa cabang; alokasi lintas cabang |
| Reklasifikasi uang muka | `PaymentEntry` | Cabang Payment Entry (U-G1b-3) | Sama |
| Selisih kurs nota kredit | Dokumen retur (`SalesInvoice`/`PurchaseInvoice`) | Cabang dokumen retur (U-G1b-3, U-G1b-4) | Retur dan faktur sasaran beda cabang |
| Pengiriman barang, termasuk retur | `DeliveryNote` | `delivery_notes.branch_id`; cadangan cabang gudang (U-G1b-7) | Baris dengan gudang beda cabang; dokumen tanpa cabang |
| Penerimaan barang, termasuk retur | `PurchaseReceipt` | `purchase_receipts.branch_id`; cadangan cabang gudang (U-G1b-7) | Sama |
| Stok masuk/keluar dan biaya tambahan | `StockEntry` | `stock_entries.branch_id`; cadangan cabang gudang sumber/tujuan (U-G1b-7) | `item_transfer` hanya punya jurnal biaya tambahan; gudang sumber dan tujuan dapat beda cabang |
| Penyusutan aset | `AssetDepreciationSchedule` | Cabang lokasi aset saat posting (U-G1b-5) | Aset tanpa lokasi; tabel jadwal tidak bercabang |
| Scrap aset | `Asset` | Cabang lokasi aset (U-G1b-5) | Aset tanpa lokasi; kolom runtime `assets.branch_id` diabaikan |
| Penyesuaian nilai aset | `AssetValueAdjustment` | Cabang lokasi aset (U-G1b-5) | Cabang dokumen penyesuaian berbeda dari lokasi aset |
| Pelepasan aset lewat penjualan | `Asset` (penjaga: `SalesInvoice`) | Cabang Sales Invoice (U-G1b-6) | Lokasi aset beda cabang dengan faktur |
| Jurnal manual (Journal Voucher) | `JournalVoucher` | `journal_vouchers.branch_id` (sudah berjalan, tidak diubah) | Voucher tanpa cabang |
| Pembalikan jurnal | sama dengan jurnal asal | Menyalin cabang jurnal asal, per baris (Requirement 3.3) | Jurnal asal tanpa cabang |
| Revaluasi selisih kurs | `FxRevaluation` | Per baris menurut dokumen posisi (U-G1b-8) | Posisi kas/bank (tanpa dokumen) |
| Jurnal penutup tahun | `FiscalYear` | Tanpa cabang (U-G1b-9) | Disengaja |
| Jurnal legacy hasil backfill Fase 1 | `referenceable` lama | Cabang baris legacy bila ada (sudah berjalan); selain itu penentu cabang sumbernya lewat backfill | Sumber tidak dikenal |

2. WHEN Delivery Note, Purchase Receipt, atau Stock Entry tidak punya cabang dokumen, THE penentu cabang SHALL memakai cabang gudang hanya bila setiap baris bernilai punya gudang dan semua gudang itu satu cabang; selain itu cabang tak tentu (U-G1b-7). "Baris bernilai" berarti baris item yang tidak dihapus (soft delete) dan berjumlah (`quantity`) bukan nol. Aturan cadangan gudang ini berlaku sama pada posting baru dan backfill (disetujui pemilik produk 10 Desember 2026: cadangan gudang hanya bila baris bernilai berada pada satu gudang/cabang).
3. WHEN pelepasan aset memakai cabang faktur yang berbeda dari cabang lokasi aset, THE sistem SHALL tetap memposting, dan perbedaan itu SHALL dapat dihitung oleh laporan backfill (U-G1b-6).
4. THE pabrik konteks aset (`AssetPostingContextFactory`) SHALL menentukan cabang jurnal sendiri lewat `SourceBranchRegistry` dan `AssetBranchSource` dari lokasi aset (atau cabang Sales Invoice untuk pelepasan), dan listener aset SHALL tetap memilih `AssetCategoryAccount` dari lokasi aset yang sama (`$asset->branch()`). Dengan begitu cabang jurnal dan akun jurnal tidak berbeda sumber untuk penyusutan, scrap, dan penyesuaian nilai. Bentuk ini menggantikan rumusan awal ("listener mengoper `?string $branchId` ke pabrik") dan disetujui pemilik produk 10 Desember 2026: pabrik memanggil registry sendiri, sehingga empat listener tidak perlu menghitung cabang, dan hasilnya sama dengan yang dibaca backfill. Kunci posting pelepasan yang dibangun pabrik (`{sourceType}:{sourceId}:{purpose}`) SHALL sama dengan kunci yang ditulis `PostingService`, dan test mengunci keduanya.

### Requirement 3: Cabang per baris untuk jurnal yang memang lintas cabang

**User Story:** Sebagai pengguna laporan cabang, saya ingin laba/rugi kurs belum terealisasi masuk ke cabang pemilik piutang/utangnya, so that laba rugi cabang lengkap.

#### Acceptance Criteria

1. THE `JournalLineDraft` SHALL mendapat isian cabang opsional. Bila diisi, `JournalService` SHALL menulisnya ke baris itu; bila kosong, baris memakai cabang header (perilaku sekarang, kompatibel mundur).
2. WHEN baris sebuah jurnal memakai lebih dari satu cabang (termasuk kosong sebagai satu kelompok), THE `JournalDraftValidator` SHALL menolak draft yang tidak seimbang per kelompok cabang, dan header jurnal SHALL bercabang kosong.
3. THE `JournalReversalService` SHALL menyalin cabang **setiap baris** jurnal asal ke baris pembaliknya, bukan hanya cabang header. Pengecualian jurnal legacy (disetujui pemilik produk 10 Desember 2026): bila cabang baris jurnal asal tidak seimbang per kelompok cabang (jurnal lama yang bercabang campuran tanpa pernah divalidasi per kelompok), pembalik memakai cabang header asal untuk semua barisnya seperti perilaku sebelum G1b, supaya pembalikan tidak ditolak validator Requirement 3.2. Celah yang diterima: baris asal tanpa cabang pada jurnal semacam itu ikut cabang header pembaliknya. Jurnal yang diposting sesudah G1b selalu seimbang per kelompok, sehingga pengecualian ini hanya mengenai data lama.
4. THE isian cabang per baris SHALL hanya dipakai `FxRevaluationService` (U-G1b-8) dan `JournalReversalService`; pabrik konteks dokumen SHALL tetap satu cabang per jurnal.
5. U-G1b-8 disetujui (10 Desember 2026), sehingga revaluasi memakai isian cabang per baris (Requirement 9.1). Pembalikan yang menyalin cabang baris tetap benar untuk jurnal satu cabang.

### Requirement 4: Invarian posting dan kompatibilitas mundur

**User Story:** Sebagai pemilik produk, saya ingin pengisian cabang tidak mengubah angka apa pun, so that laporan gabungan dan audit tetap sama.

#### Acceptance Criteria

1. THE pengisian cabang SHALL NOT mengubah akun, debit, kredit, pihak, kolom asing, kurs, versi aturan pajak, tanggal, periode fiskal, `posting_key`, jumlah jurnal, atau urutan baris jurnal mana pun, baik pada posting baru maupun backfill. Pengecualian (Requirement 9.1, dicatat 17 Desember 2026): pada revaluasi selisih kurs, baris laba/rugi lawan dipecah per cabang, sehingga yang dijaga adalah total per akun, bukan jumlah baris.
2. THE laporan semua cabang (Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Umur, Buku Besar Pihak, Rekap Pajak) SHALL menghasilkan angka identik sebelum dan sesudah posting bercabang dan backfill.
3. THE jumlah laporan per cabang atas semua cabang ditambah kelompok tanpa cabang SHALL sama dengan laporan semua cabang (sifat partisi), per akun dan per periode.
4. THE setiap jurnal SHALL seimbang dalam setiap kelompok cabang barisnya.
5. THE jurnal yang sudah ada SHALL tetap tidak dapat diubah lewat model (guard `Journal::booted` dan `GeneralLedger::boot` tidak dilonggarkan). Satu-satunya jalur yang menulis cabang pada jurnal lama adalah service backfill Requirement 5.
6. THE `PostingContext::$branchId` dan `JournalDraft::$branchId` yang sudah ada SHALL tetap dipakai, tanpa mengubah tanda tangan publik yang dipakai pemanggil lain. Isian baru bersifat opsional dengan nilai bawaan null.
7. THE `ParityComparator` dan panel "Akun pencatatan" SHALL tidak berubah hasilnya (cabang bukan bagian pembandingan).
8. FK `branch_id` jurnal tetap `nullOnDelete` (U-G1b-18, disetujui 10 Desember 2026); G1b tidak membuat migration. Risiko hapus permanen cabang dicatat pada bagian "Risiko yang dicatat". Bila kelak FK diubah, migration SHALL menjaga semua atribut kolom yang ada.

### Requirement 5: Backfill cabang jurnal lama

**User Story:** Sebagai admin sistem, saya ingin jurnal lama di staging (dan produksi bila kelak ada data) ikut bercabang, so that laporan cabang benar untuk periode sebelum deploy.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan perintah `finance:backfill-journal-branches {--dry-run} {--chunk=} {--limit=}` yang memanggil satu service backfill (U-G1b-10). Perintah ini dijalankan sesudah deploy, bukan sebagai migration, karena kolom `branch_id` dokumen dibuat saat runtime. **Diubah 11 Desember 2026 (pemilik produk, jawaban langsung di chat): backfill TIDAK PERLU dijalankan di staging maupun produksi, karena data staging hanya data uji coba dan produksi belum punya data; langkah ini dijalankan hanya bila kelak ada data nyata.** Perintah dan kodenya tetap ada (tidak dihapus).
2. THE backfill SHALL membaca jurnal per jendela primary key (`id > kursor ORDER BY id LIMIT chunk`), menentukan cabangnya dengan penentu cabang yang SAMA dengan posting (Requirement 1.1), dan menulis header beserta barisnya dalam satu transaksi per jendela.
3. THE UPDATE SHALL dilakukan lewat query builder dengan syarat `branch_id IS NULL` di dalam UPDATE itu sendiri, pada `journals` dan `general_ledgers`, dan SHALL hanya menulis `branch_id` dan `updated_at`. Nilai yang sudah terisi SHALL NOT ditimpa.
4. THE backfill SHALL mencakup jurnal berstatus `posted`, `reversed`, dan `voided`, serta baris yang di-soft-delete, supaya jurnal dan pembaliknya konsisten. Ini mengikuti preseden pengisian pihak (K8).
5. THE pembalik jurnal SHALL memperoleh cabang yang sama dengan jurnal asalnya, per baris.
6. THE backfill SHALL lebih dulu menggolongkan jurnal penutup (`is_closing`) dan jurnal revaluasi (`is_revaluation`) menurut alasannya (`closing`, `revaluation`) tanpa pemeriksaan konsistensi, karena revaluasi sesudah deploy sah berheader kosong dengan baris bercabang (Requirement 3.2). Untuk jenis sumber satu cabang, WHEN header kosong tetapi sebagian barisnya bercabang, atau sebaliknya, THE backfill SHALL tidak menulis apa pun pada jurnal itu dan melaporkannya sebagai tidak konsisten.
7. THE cabang aset pada backfill SHALL ditentukan menurut U-G1b-11. Jurnal revaluasi dan jurnal tanpa sumber dokumen SHALL ditentukan menurut U-G1b-12. Aturan keamanan backfill (disetujui pemilik produk 10 Desember 2026): (a) lokasi aset historis hanya dipakai bila perpindahan jelas, yaitu tujuan perpindahan terakhir sama dengan lokasi aset sekarang dan tidak ada perpindahan `canceled` bertujuan terisi sesudah tanggal jurnal; selain itu `asset_history_unclear`; (b) cadangan gudang untuk dokumen stok tanpa cabang hanya dipakai bila baris bernilai (Requirement 2.2) berada pada satu gudang/cabang; selain itu `mixed_warehouses`. Catatan Task 6: dry-run tidak dapat membedakan kolom `branch_id` dokumen yang tidak ada (masalah skema) dari dokumen yang memang tanpa cabang, karena keduanya `document_without_branch` (daftar alasan dikunci Requirement 5.10); pembedanya adalah baris log peringatan dari pembaca dokumen. Tanggal jurnal harus disamakan dengan hari kalender perusahaan sebelum dibandingkan dengan `asset_movements.transaction_date` (lihat tasks.md Task 6).
8. THE `--dry-run` SHALL hanya membaca dan menghasilkan laporan yang sama bentuknya dengan jalan sungguhan.
9. THE backfill SHALL idempoten dan dapat dilanjutkan: jalan kedua mengubah 0 baris, dan backfill yang terputus dapat diulang dari awal tanpa efek ganda.
10. THE laporan backfill SHALL memuat: jurnal diperiksa, jurnal dan baris diisi per jenis sumber, jurnal yang sudah bercabang, dan jurnal cabang tak tentu per alasan. Alasannya: dokumen tidak ditemukan, dokumen tanpa cabang, cabang bukan cabang perusahaan atau sudah tidak ada, aset tanpa lokasi, riwayat lokasi aset tidak cukup, gudang campuran, jurnal manual tanpa voucher, jurnal penutup (disengaja), revaluasi, jurnal tidak konsisten, dan sumber tidak dikenal. Laporan juga memuat jumlah pelepasan aset yang cabang faktur dan lokasi asetnya berbeda, dan jumlah alokasi lintas cabang.
11. THE setiap jurnal yang diubah SHALL dicatat ke berkas log (id jurnal, sumber, cabang baru, jumlah baris) sebelum transaksi jendelanya disimpan, mengikuti `PartyLineBackfillLog`.
12. THE service backfill SHALL terdaftar di `LedgerWriteAllowlistTest::ALLOWED_BULK_MUTATIONS` dengan pemeriksaan kolom per kolom (hanya `branch_id` dan `updated_at`). Bila pola test diperluas ke UPDATE tabel `journals`, penulis yang sudah ada SHALL masuk daftar izin: `JournalReversalService` (status dan tautan pembalik), `SalesInvoiceService` (void pelepasan aset), dan `Traits/Submitable.php` (void legacy). Penulis lain yang ditemukan pemindaian juga dimasukkan. Pemeriksaan kolom per kolom hanya berlaku untuk service backfill.
13. THE backfill SHALL aman berjalan bersamaan dengan posting baru (syarat `IS NULL` di dalam UPDATE). Jalankan di luar jam transaksi hanya bila ingin laporan yang konsisten.

### Requirement 6: Proyeksi saldo sesudah backfill

#### Acceptance Criteria

1. WHEN backfill akan menulis baris pertama (bukan dry-run), THE service SHALL menghapus status proyeksi (`BalanceProjectionStatus::forget()`), sehingga laporan jatuh ke agregasi langsung dari view sampai proyeksi dibangun ulang.
2. THE perintah SHALL mencetak langkah berikutnya: `finance:rebuild-balances` lalu `finance:reconcile-balances`. Proyeksi kembali dipakai hanya bila rekonsiliasi hijau.
3. THE cermin `accounts.balance_amount` SHALL tidak berubah oleh backfill (total semua cabang).
4. THE posting baru bercabang SHALL memperbarui proyeksi ke kelompok cabangnya lewat jalur yang sudah ada (`AccountBalanceProjector::apply`), tanpa perubahan pada projector.

### Requirement 7: Dampak ke laporan

**User Story:** Sebagai pengguna laporan cabang, saya ingin peringatan hanya muncul bila memang ada data yang tidak bercabang, so that saya tahu kapan laporan cabang dapat dipercaya.

#### Acceptance Criteria

1. THE peringatan `branch_incomplete` (G1) SHALL menjadi bersyarat (U-G1b-13). Teks keterangan revaluasi SHALL menyebut bahwa revaluasi yang dibuat sebelum cabang dicatat pada jurnal tidak punya cabang sama sekali (tidak diisi backfill, U-G1b-12), bukan hanya baris kas/bank. Pada laporan per cabang, peringatan tampil bila dalam rentang laporan ada jurnal `posted`/`reversed` yang punya paling sedikit satu baris aktif tanpa cabang. Hitungan dibaca dari cabang **baris**, bukan header, karena header revaluasi multi-cabang sah kosong. Yang tidak dihitung:
   - jurnal manual (Journal Voucher dan jurnal tanpa sumber),
   - jurnal penutup,
   - baris kas/bank revaluasi, yang memang tanpa cabang (U-G1b-8). Teks peringatan menyebutnya sebagai keterangan tetap pada laporan per cabang yang rentangnya memuat revaluasi.
   
   Peringatan memuat jumlah jurnalnya. Batas rentang memakai `storageDayStart` yang sama dengan `BalanceReader`. Bila jumlahnya nol, peringatan tidak tampil.
2. WHEN dalam rentang laporan per cabang ada jurnal pelunasan atau reklasifikasi yang mengalokasikan ke dokumen cabang lain, THE laporan SHALL menampilkan peringatan alokasi lintas cabang (U-G1b-3; sejak 11 Desember 2026 terutama untuk Payment Entry lama, nota kredit, dan uang muka, karena pembayaran faktur baru mengikuti cabang fakturnya). Hitungannya (U-G1b-20): alokasi aktif sekarang dengan `allocated_at` pada rentang, cabang sisi pemberi dibaca dari dokumen (Payment Entry; alokasi nota kredit tanpa Payment Entry memakai faktur retur pada `source_type`/`source_id`), dan definisi yang sama dipakai hitungan backfill.
3. THE peringatan `statement_branch` pada Buku Besar Pihak (U-5-27) SHALL mengikuti aturan 7.1, dan kalimat tambahannya diganti dengan peringatan alokasi lintas cabang.
4. THE Rekap Pajak (U-G1b-14, disetujui 10 Desember 2026) SHALL menyaring bagian jurnal menurut cabang baris jurnal dan bagian faktur menurut cabang faktur. `tax_summary_branch` SHALL diganti teks baru, dan entri U-5-39 SHALL diperbarui di spek Fase 5.
5. THE Umur Piutang/Utang SHALL tetap memakai cabang dokumen tanpa pencocokan akun kontrol per cabang (U-5-26 tidak berubah; U-G1b-17).
6. THE `AutomaticJournalBranchTest` dan pernyataan cabang kosong di `ReturnCreditAllocationTest` SHALL dibalik: jurnal otomatis membawa cabang dokumennya.
7. THE ekspor PDF/CSV SHALL membawa peringatan yang sama dengan halaman, mengikuti aturan Requirement 9.4 dan 9.5 Fase 5.
8. THE indikator posting lag (U-5-6) SHALL tidak berubah.
9. THE laporan per cabang yang punya saldo awal (Neraca Saldo, Buku Besar, Arus Kas, dan Buku Besar Pihak) SHALL menampilkan peringatan `branch_opening` dengan jumlah jurnal otomatis tanpa cabang sebelum tanggal mulai rentang (kriteria hitungan sama dengan 7.1), pada halaman, PDF, dan CSV Arus Kas; peringatan hilang sesudah backfill (U-G1b-19).
10. THE peringatan cakupan cabang SHALL juga dihitung untuk rentang pembanding yang tidak tercakup rentang laporan (kunci berawalan `compare_`), dan penyaringan tanggal memakai `journals.transaction_date` (U-G1b-20).
11. THE hitungan alokasi lintas cabang pada Buku Besar Pihak SHALL disaring ke faktur sisi laporan dan pihak yang dipilih (U-G1b-21).

### Requirement 8: Visibilitas dan keamanan

#### Acceptance Criteria

1. THE aturan `branchFilterIncludesUnassigned() = true` pada `Journal` dan `GeneralLedger` (SEC-3/SEC-17) SHALL tidak diubah di G1b (U-G1b-15).
2. THE spek dan catatan rilis SHALL menyatakan efek samping yang disengaja: jurnal otomatis yang bercabang hanya terlihat oleh cabangnya (dan cabang utama) pada daftar Jurnal, Buku Besar, lookup, dan halaman rincian. Sebelumnya jurnal itu terlihat oleh semua cabang.
3. THE penentu cabang SHALL NOT menerima cabang dari input pengguna (request, sesi, parameter perintah), sehingga pengguna tidak dapat memindahkan jurnal ke cabang lain.
4. THE perintah backfill SHALL hanya dapat dijalankan dari konsol server (tidak ada rute HTTP).
5. THE pemeriksaan cabang ulang pada retry posting GL (M-7, PR #377) SHALL tetap memakai cabang dokumen dan tidak terpengaruh.

### Requirement 9: Dampak ke penutupan periode dan revaluasi (Fase 6)

#### Acceptance Criteria

1. THE `FxRevaluationService` (U-G1b-8, disetujui 10 Desember 2026) SHALL mengisi cabang setiap baris posisi piutang/utang dari cabang dokumen posisinya. Baris laba/rugi kurs lawannya SHALL dipecah per kelompok cabang. Baris kas/bank SHALL tanpa cabang. Pembalikan terjadwal (`finance:auto-reverse-revaluations`) SHALL menyalin cabang per baris (Requirement 3.3).
2. THE jurnal penutup tahun SHALL tetap tanpa cabang (U-G1b-9). Neraca per cabang SHALL tetap seimbang sesudah penutupan tahun, dibuktikan dengan test.
3. THE pemeriksaan penutupan periode (`TrialBalanceCheck`, `SubledgerCheck`, `BalanceProjectionCheck`, dan lainnya) SHALL tetap memeriksa semua cabang dan hasilnya tidak berubah.
4. THE `BalanceProjectionCheck` (blocking) membandingkan proyeksi periode dengan agregasi ledger lewat `AccountBalanceReconciler::forPeriod()`, sehingga periode yang barisnya dipindah cabang oleh backfill SHALL gagal diperiksa sampai `finance:rebuild-balances` dijalankan. Perilaku ini SHALL dibuktikan dengan test, dan langkah rebuild SHALL mendahului tutup periode di staging.

### Requirement 10: Rollout dan deploy

#### Acceptance Criteria

1. THE rilis SHALL berjalan dalam urutan ini (langkah 2 sampai 6 terkait backfill: **Diubah 11 Desember 2026 (pemilik produk, jawaban langsung di chat): backfill dan langkah pendampingnya TIDAK PERLU dijalankan di staging maupun produksi, karena data staging hanya data uji coba dan produksi belum punya data; langkah ini dijalankan hanya bila kelak ada data nyata.** Cukup langkah 1; di staging berdata uji lama tanpa cabang, peringatan laporan per cabang tetap tampil, itu diharapkan dan bukan bug, karena langkah 7 hanya berlaku sesudah backfill):
   1. Deploy kode. Posting baru langsung bercabang (U-G1b-16).
   2. Tunggu antrean posting kosong.
   3. Jalankan `finance:backfill-journal-branches --dry-run` dan tinjau laporannya.
   4. Jalankan backfill sungguhan.
   5. Jalankan `finance:rebuild-balances` lalu `finance:reconcile-balances` sampai hijau.
   6. Bandingkan laporan semua cabang sebelum dan sesudah.
   7. Baru sesudah itu peringatan G1 hilang dengan sendirinya (Requirement 7.1).
2. THE staging SHALL menjalankan urutan itu lebih dulu. Laporan dry-run dan hasil pembanding SHALL dilampirkan ke PR checkpoint. **Diubah 11 Desember 2026 (pemilik produk, hanya soal backfill):** urutan backfill (langkah 2 sampai 6) tidak perlu dijalankan di staging (data uji coba saja). Yang TIDAK berubah: pengukuran query peringatan cakupan cabang di MySQL (EXPLAIN dan waktu, Task 8.2 butir 9) tetap SYARAT RILIS yang harus selesai sebelum produksi berisi data nyata, walau bukan syarat menutup G1b; uji tampilan laporan per cabang opsional.
3. THE langkah deploy SHALL ditulis di PRD 18.4 (langkah khusus G1b) dan butir 18.3 #4 SHALL diperbarui.
4. THE rollback SHALL cukup dengan revert kode. Cabang yang sudah tertulis tidak mengubah angka gabungan, dan proyeksi dibangun ulang bila perlu.

### Requirement 11: Pengujian

#### Acceptance Criteria

1. THE setiap jenis posting pada Requirement 2.1 SHALL punya test bahwa jurnalnya membawa cabang yang diharapkan, termasuk kasus cabang tak tentu (jurnal tetap terposting tanpa cabang).
2. THE golden test per jenis posting SHALL membuktikan multiset (akun, debit, kredit, pihak, asing, kurs, versi pajak) identik dengan posting setara tanpa cabang dokumen (skenario yang sama diposting dua kali). Hanya cabang yang berbeda. Diubah 17 Desember 2026 (pemilik produk, jawaban langsung di chat): pembanding semula "posting sebelum perubahan"/snapshot diganti posting setara tanpa cabang, karena sebelum G1b jurnal otomatis memang tanpa cabang sehingga keduanya setara; regresi yang mengubah kedua jalur sama-sama dijaga tes karakterisasi `Characterization/*`.
3. THE property test SHALL membuktikan sifat partisi (Requirement 4.3) dan keseimbangan per kelompok cabang (Requirement 4.4) pada dataset acak yang mencampur cabang, dokumen tanpa cabang, pembalikan, void, dan alokasi lintas cabang.
4. THE test backfill SHALL membuktikan:
   - dry-run tidak menulis apa pun;
   - jalan kedua mengubah 0 baris;
   - nilai yang terisi tidak ditimpa;
   - debit/kredit tidak berubah;
   - pembalik mengikuti jurnal asal;
   - baris soft-deleted ikut terisi;
   - jurnal tidak konsisten dilewati;
   - setiap alasan cabang tak tentu terhitung;
   - status proyeksi dihapus;
   - hasil backfill sama dengan hasil posting baru untuk dokumen yang sama.
5. THE test laporan SHALL membuktikan peringatan bersyarat (muncul bila ada jurnal otomatis tanpa cabang, hilang sesudah backfill) dan Neraca per cabang seimbang sesudah jurnal penutup tahun.
6. THE `LedgerWriteAllowlistTest` SHALL gagal bila service backfill menulis kolom selain `branch_id`/`updated_at` pada `journals` atau `general_ledgers`.

## Pertanyaan yang sudah dijawab (ditutup 10 Desember 2026)

Bahasa awam untuk pemilik produk. Pemilik produk menjawab "Setuju semua rekomendasi" pada 10 Desember 2026, sehingga pertanyaan awal U-G1b-1 sampai U-G1b-18 sudah tertutup. Yang masih terbuka sesudah review putaran 3 ada tiga: (1) sikap backfill terhadap periode `soft_closed` (usulan di design, belum disetujui; **DITUTUP 11 Desember 2026: tidak relevan karena backfill tidak dijalankan sekarang, pemilik produk**); (2) bentuk query peringatan bila angka MySQL di Task 8.2 di atas target (pilihan di decision log, "G1b putaran 3 perbaikan" butir 5; TETAP TERBUKA setelah G1b ditutup 11 Desember 2026 dan dicatat sebagai tugas lanjutan di ringkasan Task 9); dan (3) apakah hitungan jurnal tanpa cabang pada Buku Besar Pihak kelak disaring ke pihak yang dipilih (rekomendasi: ya, tidak mendesak; decision log butir 6). Ketiganya tidak mengubah acceptance criteria di atas. Setiap butir di bawah tetap memuat usulan awalnya sebagai alasan keputusan; "U-G1b-n" merujuk tabel keputusan di atas.

1. **Cabang jurnal diambil dari mana? (U-G1b-1, U-G1b-2)** Setiap faktur, pembayaran, dan dokumen stok sudah mencatat cabang tempat dokumen itu dibuat. Usulan: jurnalnya ikut cabang itu, satu cabang untuk seluruh jurnal. Bila dokumen tidak punya cabang (misalnya data contoh atau hasil impor), jurnalnya dibiarkan tanpa cabang dan dihitung di laporan, bukan ditebak. **Keputusan 10 Desember 2026: setuju.**
2. **Pembayaran dari cabang lain (U-G1b-3, U-G1b-17).** Kantor pusat bisa membayar atau mengalokasikan faktur milik cabang lain. Akuntansi yang benar untuk ini butuh akun khusus "antarcabang" yang harus dirancang akuntan. Usulan untuk sekarang: jurnal pembayaran masuk ke cabang pembayaran. **Diubah 11 Desember 2026 (pemilik produk): cabang pembayaran = cabang faktur yang dibayar untuk pembayaran faktur baru; usulan ini hanya berlaku untuk kasus lintas cabang yang tersisa.** Akibatnya laporan cabang pemilik faktur masih menunjukkan piutang/utang faktur itu, dan laporan memberi peringatan bila hal ini terjadi. Pilihan lain adalah melarang pembayaran lintas cabang. **Keputusan 10 Desember 2026: pakai usulan, dan jadwalkan pembahasan akun antarcabang dengan akuntan sebagai tugas lanjutan.**
3. **Retur (U-G1b-4).** Retur dicatat di cabang dokumen returnya sendiri, sama dengan laporan umur piutang sekarang. **Keputusan 10 Desember 2026: setuju.**
4. **Aset (U-G1b-5, U-G1b-6).** Cabang aset ditentukan oleh lokasinya. Penyusutan, scrap, dan penyesuaian nilai ikut lokasi aset, karena akun aset juga dipilih menurut cabang itu. Penjualan aset ikut cabang faktur penjualannya, karena jurnal itu membalik pendapatan yang dicatat di cabang faktur. Bila lokasi aset dan faktur beda cabang, angkanya tetap masuk dan perbedaannya dilaporkan. **Keputusan 10 Desember 2026: setuju; minta akuntan meninjau kasus beda cabang bila muncul di staging.**
5. **Stok (U-G1b-7).** Jurnal stok ikut cabang dokumen, bukan cabang gudang. Gudang hanya dipakai bila dokumen tidak punya cabang dan semua gudangnya satu cabang. **Keputusan 10 Desember 2026: setuju.**
6. **Revaluasi kurs dan tutup buku (U-G1b-8, U-G1b-9).** Penyesuaian kurs atas piutang/utang valas akan masuk ke cabang pemilik fakturnya, supaya laba rugi cabang lengkap. Jurnal tutup tahun tetap tanpa cabang, karena neraca cabang sudah benar tanpa itu: laba tahun lalu tampil sebagai laba ditahan cabang. **Keputusan 10 Desember 2026: setuju keduanya.**
7. **Mengisi data lama (U-G1b-10, U-G1b-11, U-G1b-12).** Jurnal pada prinsipnya tidak boleh diubah. Usulan: satu pengecualian sempit, seperti saat mengisi pihak pada Fase 4. Hanya kolom cabang yang kosong yang diisi, angka tidak disentuh, dan setiap perubahan dicatat. Untuk aset yang pernah pindah lokasi, cabangnya dihitung dari riwayat perpindahan pada tanggal jurnal. Revaluasi lama dan jurnal tanpa dokumen dibiarkan dan dilaporkan. Produksi belum punya data, jadi ini terutama untuk staging. **Keputusan 10 Desember 2026: setuju.**
8. **Peringatan di laporan cabang (U-G1b-13).** Peringatan "laporan cabang belum lengkap" diganti peringatan yang hanya muncul bila memang ada jurnal tanpa cabang di rentang itu, beserta jumlahnya. **Keputusan 10 Desember 2026: setuju.**
9. **Rekap Pajak (U-G1b-14).** Bagian jurnal Rekap Pajak per cabang beralih ke cabang jurnal, sama dengan laporan lain. Bagian faktur tetap ikut cabang faktur. **Keputusan 10 Desember 2026: setuju.**
10. **Siapa yang melihat jurnal (U-G1b-15).** Setelah ini jurnal otomatis cabang A tidak lagi terlihat oleh pengguna cabang B di daftar Jurnal dan Buku Besar. Ini lebih aman dan memang tujuannya, tetapi pengguna akan merasakannya. Jurnal yang tetap tanpa cabang masih terlihat semua cabang seperti sekarang. **Keputusan 10 Desember 2026: setuju; tinjau ulang aturan jurnal tanpa cabang sesudah staging.**
11. **Tanpa sakelar (U-G1b-16).** Fitur langsung aktif sesudah deploy. Bila ada masalah, kode dikembalikan, dan angka gabungan tidak berubah. **Keputusan 10 Desember 2026: setuju.**
12. **Hapus permanen cabang (U-G1b-18).** Bila sebuah cabang dihapus permanen dari database, jurnalnya kehilangan cabang. Cabang biasanya hanya diarsipkan (soft delete), jadi risikonya kecil. **Keputusan 10 Desember 2026: biarkan; catat sebagai risiko.**
13. **Bentuk pengerjaan jalur aset (Requirement 2.4).** Spek awal meminta listener aset menghitung cabang lalu mengopernya ke pabrik. Implementer membuat pabrik memanggil registry sendiri, sementara listener tetap memilih akun kategori aset dari lokasi aset. Hasilnya sama, dan satu titik aturan dipakai posting dan backfill. **Keputusan 10 Desember 2026 (putaran perbaikan 1): setuju; bunyi Requirement 2.4 dan design diubah.**
14. **Pembalikan jurnal lama bercabang campuran (Requirement 3.3).** Jurnal lama yang barisnya bercabang campuran dan tidak seimbang per cabang dibalik memakai cabang header, seperti sebelum G1b, bukan per baris. Baris asal tanpa cabang ikut cabang header pada kasus itu. **Keputusan 10 Desember 2026: setuju.**
15. **Aturan aman pengisian data lama (Requirement 5.7).** Lokasi aset lama dipakai hanya bila riwayat perpindahannya jelas, dan cadangan gudang hanya bila baris bernilai berada pada satu gudang/cabang; selain itu dibiarkan tanpa cabang dan dilaporkan. **Keputusan 10 Desember 2026: setuju.**
17. **Peringatan saldo awal (U-G1b-19).** Laporan cabang yang punya saldo awal bisa salah tanpa peringatan bila jurnal tanpa cabang ada SEBELUM tanggal mulai laporan. Ditambah peringatan ringan "saldo awal memuat N jurnal tanpa cabang". **Keputusan 10 Desember 2026 (jawaban langsung pemilik produk): tambah peringatan.**
18. **Tiga tafsiran peringatan laporan (U-G1b-20) dan cakupan Buku Besar Pihak (U-G1b-21).** Kalimat `statement_branch` diganti peringatan bersyarat; peringatan juga untuk rentang pembanding; alokasi lintas cabang dihitung menurut tanggal alokasi dan status aktif sekarang; peringatan alokasi di Buku Besar Pihak hanya menghitung sisi laporan dan pihak yang dipilih. **Keputusan 10 Desember 2026 (jawaban langsung pemilik produk): setuju.**
16. **Revaluasi multi-cabang berheader kosong (risiko 5).** Jurnal revaluasi yang barisnya bercabang lebih dari satu memakai header tanpa cabang, sehingga daftar Jurnal tingkat header tidak menampilkannya sebagai milik satu cabang. **Keputusan 10 Desember 2026: tidak diubah; dicatat sebagai risiko dan dibahas pada peninjauan U-G1b-15 sesudah staging.**

## Risiko yang dicatat

Risiko berikut diterima pemilik produk pada 10 Desember 2026 (bukan pertanyaan terbuka):

1. **Hapus permanen cabang (U-G1b-18).** Bila baris `branches` dihapus permanen dari database, FK `nullOnDelete` mengosongkan `branch_id` pada jurnal dan baris GL yang memakainya, sehingga jurnal itu kembali tanpa cabang. Cabang biasanya hanya diarsipkan (soft delete), jadi risikonya kecil. Tidak ada migration di G1b. Peringatan bersyarat (Requirement 7.1) akan menghitung jurnal itu kembali bila hal ini terjadi.
2. **Alokasi lintas cabang (U-G1b-3).** Sebelum akun antarcabang dirancang akuntan, piutang/utang cabang pemilik faktur tetap tampak belum lunas di laporan cabang itu bila dilunasi dari cabang lain. Laporan memberi peringatan (Requirement 7.2). Tugas lanjutan bersama akuntan: akun antarcabang dan pencocokan akun kontrol per cabang pada Umur (U-G1b-17).
3. **Visibilitas jurnal (U-G1b-15).** Jurnal otomatis yang kini bercabang tidak lagi terlihat oleh cabang lain di daftar Jurnal dan Buku Besar (Requirement 8.2). Aturan baris tanpa cabang (SEC-3/SEC-17) ditinjau ulang sesudah backfill di staging.
4. **Tanpa sakelar (U-G1b-16).** Rollback hanya dengan revert kode (Requirement 10.4).
5. **Jurnal revaluasi multi-cabang berheader kosong (U-G1b-8, U-G1b-15; dicatat 10 Desember 2026).** Revaluasi yang posisinya berasal dari lebih dari satu cabang menghasilkan header tanpa cabang (Requirement 3.2), padahal setiap barisnya bercabang. Laporan yang membaca cabang baris (Neraca Saldo, Buku Besar, Laba Rugi, Neraca) tidak terpengaruh, tetapi filter cabang pada daftar Jurnal dan aturan visibilitas tingkat header (SEC-3/SEC-17) memperlakukannya seperti jurnal tanpa cabang. Dampak yang sama pada halaman rincian jurnal (`JournalController::lines` memuat semua baris, termasuk baris bertanda cabang lain) dan pada pembalikan (pengguna cabang mana pun yang punya izin pembalikan dapat membalik jurnal itu, karena `JournalReverseRequest` memakai `isInActiveBranch` dan header kosong dianggap milik semua cabang). Pemilik produk memutuskan tidak mengubahnya sekarang; dibahas pada peninjauan U-G1b-15 sesudah staging.

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 17 | Purchase Order dari Purchase Request cabang lain tetap disimpan di cabang aktif, dan pengguna mendapat pemberitahuan. | Perilaku dipertahankan; yang kurang hanya pemberitahuannya | GAPA-503 | Selesai 26 Desember 2026. Pemberitahuan menyebut cabang aktif saja. Pembuatan PO massal tidak terpengaruh karena hanya menerima PR cabang aktif. |
