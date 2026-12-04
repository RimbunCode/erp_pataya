# Requirements Document

## Introduction

Fase 4 dari 7 fase program **Finance Engine** (lihat `docs/prd/finance-engine-prd.md`). Fase ini membuat piutang/utang (AR/AP) dapat diturunkan dari ledger per pihak dan per dokumen, mengganti model pembayaran 1-ke-1 menjadi **alokasi pembayaran N:M**, dan memperkenalkan **FX Engine**: master kurs bertipe, konversi yang dapat dijelaskan, dan pengakuan **selisih kurs terealisasi** saat pelunasan.

Kondisi nyata yang membentuk fase ini (diverifikasi di kode):

- `payment_entries` terhubung ke **satu** dokumen lewat morph `paymentable` (Sales/Purchase Invoice). Distribusi ke termin hanya terjadi di dalam satu invoice (`payment_schedules.paid_amount`, `PaymentEntryService::onApproved`). Tidak ada uang muka, tidak ada satu pembayaran untuk banyak invoice.
- Invoice menyimpan `exchange_rate` tunggal; kolom `paid_amount_base_currency` dan `outstanding_amount_base_currency` adalah *generated* `paid_amount × exchange_rate` — pelunasan selalu dinilai pada **kurs invoice**, sehingga selisih kurs tidak pernah muncul (F-11).
- GL pembayaran tidak memperhitungkan `exchange_rate` dan memposting nilai dari `paid_amount` dokumen setelah `PaymentApplied` (dugaan F-10).
- Listener posting invoice tidak mengisi `partyable_*` pada baris GL, jadi buku besar pembantu per pihak tidak dapat diturunkan dari ledger (F-18).
- Mata uang dasar berasal dari setting umum `default_currency_id`; `Currency::convertMoney` hanya perkalian; tidak ada master kurs.
- Retur diperlakukan sebagai invoice dengan `return_against_id`.

**Prasyarat:** Fase 1 (JournalService, kolom `foreign_*`/`exchange_rate` pada baris jurnal, `minor_unit`) dan Fase 2 (Posting Engine untuk Payment Entry, Sales Invoice, Purchase Invoice dalam mode `on`) selesai. Fase 3 diutamakan selesai untuk pajak pada alokasi, tetapi tidak memblokir. Kebijakan kurs **D-16** dan pengakuan selisih kurs **D-17** harus disetujui akuntan sebelum Task 6.

**Di luar scope:**
- Revaluasi *unrealized* FX dan jurnal penutup (Fase 6); fase ini hanya selisih kurs **terealisasi** saat pelunasan.
- Penyedia kurs otomatis (API Bank Indonesia/ECB). Fase ini menyediakan antarmuka `ExchangeRateProvider` dan penyedia **manual/CSV**; penyedia API ditambahkan kemudian.
- Rekonsiliasi bank otomatis, ISO 20022, cek/giro mundur.
- Laporan aging dan buku besar pihak (Fase 5); fase ini menyediakan **layanan**-nya.
- Pembayaran silang mata uang di mana mata uang pembayaran, mata uang invoice, dan mata uang dasar ketiganya berbeda (dicatat sebagai batasan; ditolak dengan pesan jelas).

## Glossary

- **Sub-ledger AR/AP / buku besar pembantu**: rincian piutang/utang per pihak dan per dokumen yang totalnya sama dengan saldo akun kontrol (receivable/payable) di GL.
- **Open item**: invoice (atau uang muka) yang masih memiliki sisa belum teralokasi.
- **Payment Allocation**: baris yang menyatakan sebagian pembayaran dipakai melunasi satu dokumen.
- **Uang muka / advance**: pembayaran tanpa invoice; jumlah tak teralokasi dicatat pada akun uang muka dan dapat dialokasikan kemudian.
- **Kurs invoice / kurs pembayaran**: kurs yang berlaku saat invoice diposting / saat pembayaran diposting.
- **Realized FX**: selisih nilai dasar antara kurs invoice dan kurs pembayaran atas bagian yang dilunasi; keuntungan (+) atau kerugian (−).
- **Rate type**: `spot`, `transaction`, `closing`, `contract`, `historical`.
- **Mata uang dasar**: `default_currency_id`; mata uang fungsional ledger.

## Requirements

### Requirement 1: Master kurs bertipe

**User Story:** Sebagai akuntan, saya ingin mengelola kurs per tipe dan tanggal, so that setiap konversi dapat ditelusuri ke kurs, tanggal, dan sumbernya.

#### Acceptance Criteria

1. THE sistem SHALL membuat tabel `exchange_rates` dengan: `from_currency_code`, `to_currency_code` (FK `currencies`), `rate_type` (`spot`/`transaction`/`closing`/`contract`/`historical`), `rate` (`decimal(20,8)` > 0), `rate_date` (date), `source` (`manual`/`import`/`provider`), `source_ref` (nullable), `created_by_id`, timestamps; unik `(from_currency_code, to_currency_code, rate_type, rate_date)`.
2. THE sistem SHALL menolak `from = to`, `rate <= 0`, dan kurs untuk kode mata uang yang tidak ada.
3. THE kurs yang sudah dirujuk transaksi (ada dokumen atau baris jurnal dengan `exchange_rate_id` kurs itu) SHALL tidak diubah; koreksi dilakukan dengan baris baru pada tanggal/tipe yang sama hanya jika belum dirujuk, atau dengan tipe/tanggal berbeda; upaya mengubah kurs yang dirujuk ditolak.
4. THE sistem SHALL menyediakan antarmuka `ExchangeRateProvider` dengan penyedia `ManualProvider` (input UI) dan `CsvImportProvider` (impor berkas dengan validasi per baris dan laporan galat), tanpa ketergantungan jaringan.
5. THE halaman Kurs SHALL menampilkan daftar (filter pasangan/tipe/tanggal), form tambah, koreksi nilai, hapus, dan impor CSV, di balik izin `ExchangeRate` (`select`, `read`, `write`, `import`, `delete`). Form tambah SHALL menolak pasangan/tipe/tanggal yang sudah ada dengan galat yang mengarahkan ke aksi Koreksi; impor CSV tetap upsert. Hapus SHALL hanya untuk kurs yang belum dirujuk transaksi, dengan konfirmasi, dan nilai yang dihapus tercatat di audit log (keputusan pemilik produk 28 November 2026).

### Requirement 2: `FxEngine` dan konversi yang dapat dijelaskan

**User Story:** Sebagai pengguna, saya ingin tahu kurs apa yang dipakai suatu konversi, so that angka dapat dipertanggungjawabkan.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `ExchangeRateService::get(from, to, date, type): ExchangeRate` yang mengambil kurs pada tanggal tepat; bila tidak ada, kurs dengan tanggal terdekat sebelumnya dalam batas `finance_fx_max_age_days` (default 7); bila tetap tidak ada → `NoExchangeRateException` yang menyebut pasangan, tipe, dan tanggal.
2. THE sistem SHALL menyediakan kurs kebalikan (`to→from = 1/rate`) hanya bila setting `finance_fx_allow_inverse` aktif (default aktif), dan menandainya pada hasil.
3. THE sistem SHALL menyediakan `FxEngine::convert(amount, from, to, date, type): FxConversion` yang mengembalikan `amount`, `rate`, `rate_type`, `rate_date`, `source`, `inverse` (bool), dan pembulatan HALF_UP ke minor unit mata uang tujuan.
4. WHEN `from = to`, THE konversi SHALL mengembalikan jumlah yang sama dengan `rate = 1` tanpa mencari kurs.
5. THE `FxConversion` SHALL dapat diserialisasi dan dipakai sebagai penjelasan pada UI.
6. THE `Currency::convertMoney` yang ada SHALL ditandai deprecated dan tidak dipakai kode baru.

### Requirement 3: Jejak kurs pada dokumen dan jurnal

**User Story:** Sebagai auditor, saya ingin dokumen dan jurnal menyimpan kurs beserta tipe, tanggal, dan sumbernya, so that transaksi dapat direkonstruksi.

#### Acceptance Criteria

1. THE sistem SHALL menambah kolom `exchange_rate_type`, `exchange_rate_date`, `exchange_rate_source` (nullable) pada `sales_invoices`, `purchase_invoices`, dan `payment_entries`, serta kolom `exchange_rate_id` (nullable, FK ke `exchange_rates`, `restrictOnDelete`) pada ketiga tabel itu dan pada `general_ledgers`. `exchange_rate_id` adalah penanda kurs "dirujuk" (keputusan pemilik produk 28 November 2026): `ExchangeRate::isReferenced()` ditentukan dari keberadaan baris yang menyimpan id kurs itu, bukan dari flag `have_transactions`, dan `exchange_rates` TIDAK masuk `config/have_transactions.php` `tracked_tables`.
2. WHEN dokumen berhasil diposting dengan mata uang ≠ mata uang dasar, THE kolom jejak kurs SHALL terisi dari `FxConversion` yang dipakai; invoice lama tanpa jejak tetap valid (null = legacy).
3. THE baris jurnal piutang/utang dalam mata uang asing SHALL mengisi `foreign_currency_code`, `foreign_debit`/`foreign_credit`, dan `exchange_rate` (kolom dari Fase 1); baris dalam mata uang dasar membiarkannya null.
4. THE `JournalService` SHALL memvalidasi bahwa untuk baris berkolom asing, `debit/credit` dasar sama dengan `foreign × exchange_rate` dalam toleransi satu minor unit (`InvalidJournalException` bila tidak).
5. THE kurs dokumen SHALL berasal dari `FxEngine` (tipe `transaction` untuk invoice dan pembayaran secara default; dapat dioverride pengguna ber-izin dengan alasan tercatat), bukan diketik bebas tanpa jejak, kecuali impor legacy.

### Requirement 4: Jurnal piutang/utang membawa pihak dan referensi

**User Story:** Sebagai akuntan, saya ingin saldo piutang/utang per pihak berasal dari ledger, so that sub-ledger dan GL tidak pernah berbeda.

#### Acceptance Criteria

1. THE rule posting Sales Invoice, Purchase Invoice, **dan Payment Entry** SHALL menyertakan `party` (customer/supplier; untuk Payment Entry diambil dari `payment_entries.partyable_type`/`partyable_id`) pada baris peran `receivable`/`payable`, sehingga `general_ledgers.partyable_*` terisi pada posting baru (F-18). Pada Payment Entry, `party` hanya menempel pada baris lawan kas (`receivable`/`payable`), BUKAN pada baris `cash_or_bank`. Grup baris hasil resolusi `PostingService` yang memuat minimal satu baris peran `receivable`/`payable` membawa `party` seluruhnya, tidak bergantung urutan baris; kunci grup tidak diubah dan jurnal tanpa `party` tidak berubah perilakunya (keputusan 2 Desember 2026, lihat bagian Keputusan Pemilik Produk: K1, K3).
2. THE jurnal legacy yang tidak memiliki `partyable_*` SHALL di-backfill dengan kriteria berbasis akun kontrol: baris `general_ledgers` dipilih bila `account_id`-nya termasuk himpunan akun kontrol (butir 5) DAN dokumen sumbernya (`referenceable`) adalah Sales Invoice, Purchase Invoice, atau Payment Entry; pihak diambil dari dokumen sumber (`customer_id`, `supplier_id`, atau `partyable_*` pada Payment Entry). Baris soft-deleted IKUT diisi. Baris yang tidak dapat diatribusikan (bukan dokumen sumber di atas, mis. Journal Voucher manual, atau dokumen tanpa customer/supplier/pihak) TIDAK diisi dan dilaporkan sebagai "tak teratribusi". Backfill SHALL idempoten (hanya baris `partyable_type IS NULL`; baris yang sudah berpihak tidak ditimpa), berjalan per chunk, dan tidak mengubah `debit`/`credit`. Hasil backfill SHALL sama dengan hasil posting baru untuk dokumen yang sama (butir 1). Penulisan memakai update query builder pada SATU service yang dikecualikan secara eksplisit dari larangan update massal GL; guard model `GeneralLedger` tidak dilonggarkan, dan pengecualian itu berlaku hanya untuk kolom `partyable_type`, `partyable_id`, dan `updated_at` (dijaga tes arsitektur `LedgerWriteAllowlistTest`; keputusan 3 Desember 2026: E) (keputusan 2 Desember 2026: K4, K8). Backfill SHALL tetap berbasis akun tanpa batas waktu: baris posting baru pada akun kontrol yang sengaja tanpa pihak (mis. peran non-pihak yang dipetakan ke akun yang sama dengan piutang/utang tetapi tergabung dalam kelompok lain) dapat ikut diisi, dan itu perilaku yang disengaja (keputusan 3 Desember 2026: C). Baris akun kontrol yang hanya salah satu kolom pihaknya kosong TIDAK diisi otomatis, SHALL dihitung sebagai "tanpa pihak" pada saldo, serta dihitung dan ditampilkan pada laporan. Baris yang diisi backfill ikut diperbarui `updated_at`-nya (keputusan 3 Desember 2026: d, e).
3. THE sistem SHALL menyediakan `PartyLedgerService` dengan `balance(party, asOf)` dan `statement(party, from, to)` yang bersumber dari baris jurnal akun kontrol. `openItems(party, asOf)` BUKAN bagian butir ini: dipindahkan ke Requirement 5 butir 9 (Task 6) karena bergantung pada `payment_allocations` (keputusan 2 Desember 2026: K2). Definisi saldo mengikuti rekonsiliasi Fase 1 (`LedgerReconciliationService`): query `DB::table` tanpa scope `exclude_example_data`, hanya baris GL aktif (`deleted_at IS NULL`), hanya jurnal berstatus `posted`/`reversed` (jurnal `legacy_unbalanced` ikut; jurnal `voided` tidak), saldo = Σ`debit` − Σ`credit` dengan tanda mentah; tampilan positif untuk pemasok adalah urusan presentasi (keputusan 2 Desember 2026: K7). `balance` dan `statement` SHALL memakai seluruh himpunan akun kontrol (butir 5) untuk setiap jenis pihak (pelanggan tidak dibatasi ke akun piutang, pemasok tidak dibatasi ke akun utang), dan SHALL hanya menyajikan jumlah dalam mata uang dasar; tampilan valas per pihak dibahas di Task 10 (keputusan 3 Desember 2026: a, b).
4. THE Σ `balance` seluruh pihak ditambah saldo baris akun kontrol "tanpa pihak" SHALL sama dengan saldo GL seluruh akun kontrol pada tanggal yang sama (Requirement 9). `PartyLedgerService` SHALL melaporkan baris akun kontrol tanpa pihak (mis. dari Journal Voucher manual atau dokumen tanpa customer/supplier, serta data legacy yang belum ter-backfill) sebagai saldo "tanpa pihak" terpisah, bukan menyembunyikannya. Larangan Journal Voucher pada akun kontrol atau penolakan invoice tanpa pihak BUKAN bagian Fase 4 (pertanyaan terbuka fase berikutnya, lihat `tasks.md`) (keputusan 2 Desember 2026: K6).
5. THE himpunan akun kontrol SHALL berasal dari SATU titik kode yang dipakai bersama oleh `PartyLedgerService` dan backfill (butir 2), terdiri dari gabungan: (a) akun peran `receivable` dan `payable` dari semua versi Posting Profile (aktif dan sudah pensiun; peta akun dan aturan bersyarat; versi berstatus draft TIDAK masuk, keputusan 3 Desember 2026: c); (b) akun yang tercatat pada dokumen: `sales_invoices.debit_account_id`, `purchase_invoices.credit_account_id`, dan untuk `payment_entries` HANYA kolom sisi pihak menurut `payment_type` (`receive` = `account_paid_from_id`, `pay` = `account_paid_to_id`), HANYA bila `accounts.account_type` akun itu `receivable` atau `payable` (nilai yang dipakai `AccountSeeder`, form akun, dan `AccountRole::legacyPair()`); akun dokumen berjenis lain atau tanpa jenis (mis. kas/bank dari penjualan tunai lama) TIDAK masuk, dan SHALL ditampilkan pada `finance:backfill-party-lines --dry-run` beserta `account_type` dan asal kolomnya. Akun dari peran Posting Profile (a) masuk apa adanya, apa pun jenisnya. Tetap tanpa fallback berbasis `account_type` (`legacyPair`): jenis akun hanya MENYARING akun dokumen, tidak pernah menambah akun. Akun soft-deleted atau nonaktif ikut bila memenuhi syarat di atas. Lebih dari satu akun kontrol didukung (keputusan 2 Desember 2026: K5; diubah 3 Desember 2026: A).
6. WHEN `finance:backfill-party-lines` dijalankan nyata (bukan `--dry-run`) dan mengubah baris, THE sistem SHALL menulis berkas log berisi id setiap baris GL yang diubah beserta `partyable_type` dan `partyable_id` yang diisikan (cukup untuk membatalkan pengisian), tanpa data lain yang sensitif. Catatan SHALL ditulis ke disk sebelum transaksi kelompok disimpan sehingga tidak ada baris berubah yang tidak tercatat (catatan berlebih diperbolehkan); bila catatan tidak dapat ditulis, baris tidak diubah. `--dry-run` dan jalan tanpa perubahan tidak menulis berkas. Perintah SHALL menampilkan lokasi berkas, juga bila gagal di tengah jalan (keputusan 3 Desember 2026: D). Berkas log SHALL tidak dihapus otomatis; ia disimpan sampai hasil pengisian di produksi diperiksa (keputusan 3 Desember 2026: f).
7. THE sistem SHALL menolak perubahan `account_type` sebuah akun dari input pengguna (termasuk mengosongkannya atau mengisi jenis yang semula kosong) bila akun itu sudah punya baris `general_ledgers` (termasuk soft-deleted) atau tercatat pada `sales_invoices.debit_account_id`, `purchase_invoices.credit_account_id`, atau `payment_entries.account_paid_from_id`/`account_paid_to_id` (termasuk dokumen soft-deleted). Hanya perubahan nilai yang ditolak: menyimpan ulang dengan nilai yang sama (atau tanpa mengirim field itu) dan mengubah field lain tetap boleh. Galat validasi terjemahan (id/en) SHALL menempel pada field `account_type`, dan form akun menandai field itu terkunci. Seeder dan migration tidak termasuk. Akun terpakai yang jenisnya kosong atau salah tidak dapat diperbaiki lewat form; jalan koreksi khusus sengaja TIDAK dibuat sekarang karena produksi belum punya data, dan dibuat bila benar-benar dibutuhkan (pertanyaan terbuka yang disengaja, Task 5 di `tasks.md`) (keputusan 3 Desember 2026: R-4 dan koreksi jenis akun; terkait butir 5).

### Requirement 5: Payment Allocation (N:M)

**User Story:** Sebagai staf keuangan, saya ingin satu pembayaran melunasi beberapa invoice (atau sebagian), dan menyimpan uang muka, so that alur kas sesuai praktik.

#### Acceptance Criteria

1. THE sistem SHALL membuat tabel `payment_allocations`: `payment_entry_id`, `allocatable_type`/`allocatable_id` (morph: Sales Invoice/Purchase Invoice), `kind` (`invoice`/`credit_note`/`advance_application`), `allocated_amount` (mata uang invoice), `payment_amount` (mata uang pembayaran), `invoice_rate`, `payment_rate`, `base_at_invoice_rate`, `base_at_payment_rate`, `realized_fx`, `status` (`active`/`reversed`), `allocated_at` (tanggal efektif alokasi, sama dengan tanggal transaksi jurnal pelunasan/reklasifikasinya), `reversed_at` (nullable; tanggal efektif pembalikan, terisi saat `status` menjadi `reversed`), `journal_id` (nullable), timestamps. Kolom `allocated_at` dan `reversed_at` diwajibkan agar `openItems(party, asOf)` dengan `asOf` lampau dapat direkonstruksi (keputusan 2 Desember 2026: K2). Pada Task 8 `payment_entry_id` menjadi nullable dan ditambah `source_type`/`source_id` (dokumen sumber alokasi tanpa Payment Entry, Requirement 6.2); belum diubah pada Task 6 (keputusan 4 Desember 2026: K-4).
2. THE `PaymentEntry` SHALL mendukung nol, satu, atau banyak alokasi; jumlah tak teralokasi (`paid_amount − Σ alokasi aktif`) diperlakukan sebagai uang muka.
3. THE alokasi SHALL ditolak jika: melebihi sisa belum dibayar dokumen (alur satu-`paymentable`: toleransi pembulatan 0,005 seperti form, alokasi paling banyak sebesar sisa, dan dokumen tanpa sisa selalu ditolak; termasuk pengembalian dana retur di atas nilai retur); dokumen bukan milik pihak yang sama dengan pembayaran; dokumen berstatus draft, menunggu persetujuan, ditolak, atau canceled; arah tidak sesuai (`receive`→Sales, `pay`→Purchase; pada alur satu-`paymentable` arah dokumen retur tidak diperiksa sampai diputuskan di Task 8, dan alokasi eksplisit menolak dokumen retur); atau, pada alur satu-`paymentable`, mata uang pembayaran berbeda dari mata uang invoice. Alokasi eksplisit juga SHALL menolak invoice tanpa pemilik dan Payment Entry tanpa pihak. Aturan "pihak yang sama" untuk alur satu-`paymentable` diatur butir 10. Penolakan ini berlaku langsung dan tidak bergantung pada sakelar Requirement 12.1 (keputusan 4 Desember 2026: K-1, K-4, K-5).
4. THE alur lama (satu `paymentable`) SHALL tetap berjalan: pembuatan Payment Entry dengan satu `paymentable` otomatis menghasilkan satu alokasi senilai pembayaran; UI lama tidak rusak.
5. THE `paid_amount`, `status` (`UNPAID`/`PARTIALLY_PAID`/`PAID`), dan distribusi termin (`payment_schedules.paid_amount`) pada dokumen SHALL tetap dipelihara oleh jalur existing (`PaymentApplied`/`UpdatePaymentableStatus`) berdasarkan alokasi, agar laporan dan UI lama konsisten. Dokumen menjadi `PAID` hanya bila total terbayar ≥ jumlah dokumen pada ketelitian 4 desimal, `PARTIALLY_PAID` bila di atas nol; aturan yang sama berlaku sesudah pembatalan yang membalik alokasi (total terbayar nol: `UNPAID`). Pembatalan pembayaran lama tanpa baris alokasi tetap memakai toleransi 0,005 (keputusan 4 Desember 2026: K-5).
6. THE sisa dokumen SHALL = `amount − Σ alokasi aktif (invoice) − Σ alokasi credit_note`; kolom `paid_amount` menjadi turunan yang direkonsiliasi (Requirement 9).
7. THE alokasi aktif SHALL tidak diubah; pembatalan Payment Entry membalik jurnal pelunasan dan menandai alokasi `reversed` (bergantung perilaku cancel D-13: pada mode `soft_delete` alokasi ditandai `reversed` dan jurnal di-soft-delete oleh hook yang ada).
8. THE uang muka yang kemudian dialokasikan SHALL menghasilkan jurnal reklasifikasi (uang muka → piutang/utang) pada tanggal alokasi.
9. THE `PartyLedgerService::openItems(party, asOf)` SHALL menghitung open item (invoice dengan `amount` − Σ alokasi aktif per `asOf` > 0, digabung dengan uang muka tak teralokasi dan kredit terbuka) dari `payment_allocations` dengan `allocated_at`/`reversed_at` (butir 1), sehingga `asOf` lampau menghasilkan nilai yang benar. Butir ini dikerjakan di Task 6 bersama tabel alokasi, bukan di Task 5 (dipindahkan dari Requirement 4.3; keputusan 2 Desember 2026: K2). Sebuah alokasi SHALL hanya dihitung bila invoice dan Payment Entry-nya sama-sama tercatat di sub-ledger pihak itu pada `asOf` (bersaldo tidak nol pada baris akun kontrol aktif), sehingga untuk `asOf` sebelum pembatalan yang menghapus baris GL (D-13) hasilnya cocok dengan saldo ledger, walau `reversed_at` tetap hari pembatalan; alokasi pembayaran tanpa jurnal tidak mengurangi invoice. Alokasi tanpa Payment Entry (Requirement 6.2) SHALL diberi pemeriksaan dokumen sumbernya sendiri saat dibuat (Task 8). Sejak Task 7 akun uang muka (`customer_advance`/`supplier_advance`) SHALL ikut menjadi sumber open item (keputusan 4 Desember 2026: K-3, K-4).
10. WHEN Payment Entry dibuat atau draft-nya diubah dari input pengguna dan pihaknya (`partyable`) berbeda dengan pemilik invoice yang dibayar (`customer_id` pada Sales Invoice, `supplier_id` pada Purchase Invoice), THE sistem SHALL menolaknya dengan galat validasi terjemahan (id/en) pada field pihak, baik di request maupun di `PaymentEntryService`. `internal_transfer` tidak punya pemilik invoice untuk dibandingkan dan diatur butir 11. Id invoice atau id pihak yang terisi tetapi bukan string tunggal (mis. array) SHALL ditolak dengan galat yang sama (rincian implementasi dari syarat keputusan B bahwa aturan tidak dapat dilewati lewat input pengguna; bukan keputusan tersendiri pemilik produk). Invoice tanpa pemilik pihak (kolom kosong) tidak ditolak oleh aturan ini karena tidak ada yang bisa dibandingkan. `finance:backfill-party-lines` SHALL melaporkan (jumlah dan id) Payment Entry lama yang pihaknya tidak cocok dengan pemilik invoice; kriteria pengisian backfill tidak berubah (pihak Payment Entry tetap dari kolomnya sendiri). WHEN Payment Entry `receive`/`pay` dibuat atau draft-nya diubah tanpa mengisi pihak, THE sistem SHALL mengisi `party_type` dan `partyable` dari pemilik invoice yang dibayar (di request dan `PaymentEntryService`), dan draft lama SHALL diisi saat persetujuan sebelum jurnal diposting sehingga baris ledger membawa pihak. Pengisian hanya dilakukan bila jenis pihaknya serasi dengan jenis pembayaran (`receive`: pelanggan dari Sales Invoice; `pay`: pemasok dari Purchase Invoice) dan `party_type` yang dikirim tidak bertentangan; pengembalian dana retur, yang arahnya terbalik, tidak diisi (menunggu keputusan arah retur di Task 8). Invoice tanpa pemilik tidak diisi: input lewat form/HTTP tetap wajib menyertakan pihak seperti sebelumnya, dan draft lamanya tetap dapat disetujui tanpa pihak. `internal_transfer` tidak diisi (keputusan 4 Desember 2026: K-2). Aturan pemilik yang sama SHALL diperiksa lagi saat persetujuan, di dalam transaksi `onApproved` sesudah dokumen yang dibayar dan Payment Entry dikunci dan sebelum ada data atau jurnal yang ditulis (berlaku juga untuk draft lama, hasil `amend`, dan invoice yang pemiliknya berubah; jenis pihak ikut dibandingkan). Penolakannya berupa galat validasi terjemahan (id/en) pada field pihak dan menggulung seluruh persetujuan; pengecualiannya sama (invoice tanpa pemilik tidak ditolak; Payment Entry tanpa pihak diisi lebih dulu menurut aturan pengisian di atas, dan yang tidak dapat diisi tidak ditolak pada alur satu-`paymentable`). `submit` pada skema persetujuan tetap masuk status menunggu persetujuan dan baru ditolak saat disetujui. Pembatalan dokumen yang sudah disetujui TIDAK diperiksa (keputusan 3 Desember 2026: B, R-1; diubah 4 Desember 2026: K-2; terkait butir 3).
11. WHEN `payment_type` = `internal_transfer`, THE sistem SHALL menolak isian `party_type`, `partyable`, dan `paymentable` pada create dan update dari input pengguna (request dan `PaymentEntryService`) dengan galat validasi terjemahan (id/en) pada field yang terisi; nilai kosong atau null bukan isian. Form Payment Entry SHALL mengosongkan ketiga isian itu saat jenis diganti menjadi `internal_transfer` dan saat draft `internal_transfer` dibuka (dokumen yang sudah di-submit tidak diubah). Draft lama `internal_transfer` yang sudah berisi data tidak diubah otomatis; bila disimpan ulang oleh pengguna, pihak dan dokumen yang dibayar disimpan kosong. Submit dan persetujuannya diatur butir 12 (keputusan 3 Desember 2026: R-2; menambah perilaku di luar spek semula).
12. WHEN Payment Entry berjenis `internal_transfer` diajukan (dengan atau tanpa skema persetujuan) atau disetujui, THE sistem SHALL menolaknya dengan galat validasi terjemahan (id/en) pada field jenis pembayaran yang menyatakan pemindahan dana antar rekening belum didukung, sampai aturan jurnalnya (T-4) diputuskan. Pada skema persetujuan penolakan SHALL sudah terjadi saat submit sehingga dokumen tidak menunggu persetujuan; dokumen lama yang telanjur menunggu persetujuan tidak dipindahkan otomatis, melainkan ditolak saat disetujui dan keputusan itu digulung (keputusan 3 Desember 2026: g). Penolakan tidak meninggalkan perubahan status, kode, riwayat persetujuan, pembayaran dokumen, atau jurnal. Menyimpan dan menghapus draft, penolakan oleh approver, dan pembatalan tetap boleh. Butir ini bukan implementasi aturan jurnal transfer internal (keputusan 3 Desember 2026: R2-1).
13. WHEN Sales Invoice atau Purchase Invoice yang masih punya alokasi aktif dibatalkan (termasuk retur yang sudah dikembalikan dananya), THE sistem SHALL menolaknya dengan galat validasi terjemahan (id/en); pembayarannya dibatalkan lebih dulu. Berlaku langsung, tidak bergantung sakelar (keputusan 4 Desember 2026: K-1).

### Requirement 6: Credit/debit note (retur) pada alokasi

**User Story:** Sebagai staf keuangan, saya ingin retur mengurangi sisa invoice asal atau dikompensasi ke invoice lain, so that saldo pihak benar.

#### Acceptance Criteria

1. THE retur (invoice dengan `return_against_id`) SHALL dapat dialokasikan terhadap invoice asalnya secara otomatis saat disetujui (alokasi `credit_note`) sebesar yang dapat diserap; sisa yang tidak terserap menjadi kredit terbuka pihak tersebut.
2. THE kredit terbuka SHALL dapat dialokasikan ke invoice lain milik pihak yang sama lewat form alokasi (tanpa Payment Entry; alokasi bersumber dokumen retur: pada Task 8 `payment_allocations.payment_entry_id` menjadi nullable dan ditambah `source_type`/`source_id`; keputusan 4 Desember 2026: K-4). Arah pembayaran pengembalian dana retur juga diputuskan di Task 8 (K-4).
3. THE jurnal retur existing (Fase 2) SHALL tetap membalik sisi piutang/utang; alokasi `credit_note` tidak menghasilkan jurnal kas tambahan, hanya jurnal selisih kurs bila ada.
4. THE perilaku status retur existing (`RETURNED`) dan perhitungan `returned_quantity` SHALL tidak berubah.

### Requirement 7: Jurnal pelunasan dan selisih kurs terealisasi

**User Story:** Sebagai akuntan, saya ingin selisih kurs antara invoice dan pelunasan tercatat otomatis, so that laba rugi kurs benar.

#### Acceptance Criteria

1. THE rule posting Payment Entry (Fase 2) SHALL diganti oleh rule `payment_settlement` yang membentuk jurnal dari alokasi pembayaran **ini** (bukan dari total kumulatif dokumen), sehingga dugaan F-10 tidak dapat terjadi secara struktural.
2. FOR pembayaran penerimaan (`receive`) atas invoice penjualan: Debit akun kas/bank sebesar `base_at_payment_rate` total; Kredit piutang (`receivable`) sebesar `base_at_invoice_rate` per alokasi (dengan `party`, referensi invoice); selisih sebagai Kredit `fx_gain` atau Debit `fx_loss` sebesar |`realized_fx`|; uang muka (jika ada) Kredit `customer_advance`.
3. FOR pembayaran keluar (`pay`) atas invoice pembelian: arah dibalik dengan peran `payable`, `supplier_advance`, dan tanda selisih kurs dibalik (kurs naik pada utang = kerugian).
4. THE `realized_fx` per alokasi SHALL dihitung dari `base_at_payment_rate − base_at_invoice_rate` dengan tanda sesuai arah (Requirement 7.2–7.3), dibulatkan ke minor unit mata uang dasar; jumlah baris `fx_*` sama dengan Σ per alokasi.
5. WHEN invoice dan pembayaran sama-sama dalam mata uang dasar, THE `realized_fx` SHALL nol dan baris `fx_*` tidak dibuat.
6. THE jurnal pelunasan SHALL seimbang dan melewati `JournalService`; `postingKey` = `{PaymentEntry}:{id}:settlement`.
7. THE sistem SHALL menolak kombinasi tiga mata uang berbeda (invoice, pembayaran, dasar) dengan pesan jelas.
8. THE peran `fx_gain`, `fx_loss`, `customer_advance`, `supplier_advance`, dan `payment_difference` (selisih kecil dalam toleransi `finance_payment_tolerance`, default 0) SHALL ditambahkan ke katalog `AccountRole` dan dipetakan di Posting Profile; posting gagal dengan `UnresolvedAccountRoleException` bila perlu dan belum terpetakan.
9. WHEN pelunasan terakhir sebuah invoice valas diposting, THE sistem SHALL memakai sisa saldo dasar invoice sehingga selisih pembulatan terserap dan saldo dasar invoice menjadi nol (Task 7; keputusan 4 Desember 2026: K-4).

### Requirement 8: Invoice mata uang asing

#### Acceptance Criteria

1. WHEN Sales/Purchase Invoice berkurs ≠ dasar diposting, THE jurnal piutang/utang SHALL membawa jumlah asing, kurs, dan jejak kurs (Requirement 3) dan nilai dasar = jumlah asing × kurs dibulatkan.
2. THE baris pendapatan/beban/pajak dalam mata uang asing SHALL dikonversi dengan kurs yang sama; selisih pembulatan ≤ 1 minor unit diserap oleh baris pendapatan/beban (selaras Fase 3).
3. THE kolom generated `*_base_currency` pada invoice SHALL tetap ada untuk kompatibilitas; sumber kebenaran nilai dasar untuk pelaporan keuangan adalah jurnal, bukan kolom tersebut.
4. THE sistem SHALL mendokumentasikan bahwa `paid_amount_base_currency` (generated, kurs invoice) bukan nilai kas dasar aktual; nilai kas dasar ada pada alokasi (`base_at_payment_rate`).

### Requirement 9: Rekonsiliasi sub-ledger

**User Story:** Sebagai operator, saya ingin peringatan bila sub-ledger tidak cocok dengan GL, so that selisih ketahuan lebih awal.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `finance:reconcile-subledger {--as-of=}` yang memeriksa: (a) Σ saldo pihak + saldo "tanpa pihak" (Requirement 4.4) per akun kontrol = saldo GL akun kontrol, dan Σ open items (Requirement 5.9) konsisten dengan saldo pihak; (b) `invoice.paid_amount` = Σ alokasi aktif (invoice) + advance_application; (c) setiap alokasi aktif memiliki jurnal (kecuali `credit_note` tanpa selisih); (d) tidak ada alokasi yang melebihi dokumen.
2. THE perintah SHALL dijadwalkan harian, keluar non-nol dan mencatat peringatan bila ada pelanggaran, dan melaporkan selisih per pihak.
3. THE perintah SHALL memperhitungkan dokumen legacy (pra-fase) lewat backfill alokasi (Requirement 10).

### Requirement 10: Backfill data historis

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `finance:backfill-allocations {--dry-run}` yang untuk setiap Payment Entry berstatus approved/paid membuat satu alokasi `invoice` ke `paymentable`-nya, idempoten, tanpa mengubah jumlah/jurnal historis.
2. THE alokasi historis SHALL ditandai `legacy = true` dengan `realized_fx = 0` dan `payment_rate`/`invoice_rate` diisi dari `payment_entries.exchange_rate` / `sales|purchase_invoices.exchange_rate` bila ada; selisih kurs historis TIDAK dihitung ulang (tidak ada restatement).
3. THE backfill SHALL melaporkan Payment Entry yang `paid_amount`-nya tidak konsisten dengan Σ distribusi termin atau yang dokumennya hilang.
4. THE backfill `partyable_*` baris receivable/payable (Requirement 4.2) SHALL dijalankan lewat perintah terpisah `finance:backfill-party-lines` dengan `--dry-run` dan laporan jumlah (diisi, dilewati, tak teratribusi, baris berpihak setengah), daftar akun dokumen yang dikeluarkan (Requirement 4.5), dan Payment Entry yang pihaknya tidak cocok (Requirement 5.10); jalan nyata menulis berkas log (Requirement 4.6). Opsi `--chunk` (1 s.d. 10.000) dan `--limit` (1 s.d. 10.000.000) SHALL bilangan bulat positif; nilai lain ditolak. Cakupannya mencakup Payment Entry (keputusan 2 Desember 2026: K1, K8; diperluas 3 Desember 2026: A, B, D).

### Requirement 11: Antarmuka

#### Acceptance Criteria

1. THE form Payment Entry SHALL mendukung: pilihan pihak, daftar invoice terbuka pihak tersebut dengan input alokasi per baris, ringkasan (dibayar, teralokasi, uang muka), dan tetap menerima alur satu-invoice dari halaman invoice.
2. THE form SHALL menampilkan kurs yang dipakai (tipe, tanggal, sumber), mengizinkan override oleh pengguna ber-izin dengan alasan, dan menampilkan estimasi selisih kurs per alokasi sebelum submit.
3. THE halaman detail Payment Entry SHALL menampilkan alokasi, jurnal terkait, dan selisih kurs; halaman detail invoice menampilkan alokasi yang melunasinya. Daftar alokasi SHALL dibatasi per cabang mengikuti cabang Payment Entry-nya (Task 10; keputusan 4 Desember 2026: K-4).
4. THE halaman Kurs (Requirement 1.5) dan aksi "Alokasikan uang muka/kredit" tersedia di balik izin.
5. THE kunci terjemahan baru di `lang/id` & `lang/en` (`LocaleKeysTest` hijau); komponen React baru memiliki `.rtl.test.jsx`.

### Requirement 12: Non-fungsional dan keamanan transisi

#### Acceptance Criteria

1. THE perubahan jurnal Payment Entry SHALL diaktifkan lewat mode Posting Engine yang ada (`finance_posting_mode.payment_entry`) dan sakelar tambahan `finance_payment_allocation_enabled` (default `false`); saat `false`, alur Fase 2 (parity) tetap berjalan, dengan pengecualian yang berlaku langsung: penolakan pada Requirement 5.3 dan 5.13 serta pengisian pihak otomatis pada Requirement 5.10. Alasan pengecualian: produksi belum punya data dan perilaku lama menghasilkan data yang salah (keputusan 4 Desember 2026: K-1, K-2).
2. THE sistem SHALL menolak aktivasi sakelar bila rekonsiliasi sub-ledger awal tidak hijau atau backfill belum selesai.
3. THE tabel/model baru SHALL mendeklarasikan kolom eksplisit di migration dan diuji terhadap `initPermissions()` (F-12); izin: `ExchangeRate` (`select`, `read`, `write`, `import`, `delete`; keputusan pemilik produk 28 November 2026, konsisten dengan Requirement 1.5) dan `PaymentAllocation` (`select`, `read`).
4. THE operasi alokasi pada satu dokumen SHALL aman terhadap konkurensi (`lockForUpdate` pada dokumen dan Payment Entry; pola yang sudah dipakai `PaymentEntryService`).
5. THE characterization Fase 0, test Fase 1–3, dan test Payment/Invoice existing (`PaymentEntrySubmitTest`, `PurchaseInvoice*`, `SalesInvoice*`) SHALL tetap hijau pada sakelar `false`; tes yang mengunci perilaku yang sengaja diubah oleh Requirement 5.3, 5.10, dan 5.13 disesuaikan (keputusan 4 Desember 2026: K-1, K-2).
6. THE perubahan perilaku yang disengaja (jumlah jurnal pembayaran, F-10) SHALL dicatat di decision log beserta persetujuan pemilik produk.

## Keputusan Pemilik Produk (28 November 2026)

Diputuskan sebelum Fase 4 dimulai (pemilik produk memutuskan atau menyerahkan pilihan kepada tim pengembang; tercatat sebagai Q-P4-D di `docs/prd/finance-decision-log.md`). Butir di tabel berikut yang bertentangan dengan keputusan ini dianggap diganti olehnya.

- **D-16 (tipe kurs):** invoice dan pembayaran memakai tipe `transaction`; revaluasi akhir periode memakai `closing`; kurs `spot` (BI/pajak) tidak dipakai di Fase 4.
- **D-18 (granularitas alokasi):** per invoice. Termin (`payment_schedules`) tetap dipelihara lewat jalur existing (distribusi dari termin tertua); tidak ada alokasi per termin. Dapat diperluas kemudian tanpa membuang tabel alokasi.
- **Q-P4-2 (pembayaran valas):** fleksibel. `payment_entries` boleh berupa mata uang dasar atau mata uang asing; pembayaran yang dikonversi bank ke IDR dicatat dalam IDR dan selisih kurs dihitung dari jumlah IDR aktual. Kombinasi tiga mata uang berbeda tetap ditolak (Requirement 7.7, Q-P4-1: tidak didukung sekarang).
- **Q-P4-3 (uang muka):** dipakai; Requirement 5.8 (alokasi uang muka beserta jurnal reklasifikasi) dikerjakan di Fase 4, bukan ditunda.
- **Q-P4-4:** sudah terjawab oleh hotfix Payment Entry (PR #277; F-10 dikonfirmasi bug dan diperbaiki).
- **Penanda kurs dirujuk (diputuskan 28 November 2026, pemilik produk menyetujui rekomendasi reviewer Task 2):** kurs "dirujuk" ditandai lewat kolom `exchange_rate_id` (nullable FK `restrictOnDelete`) pada `sales_invoices`, `purchase_invoices`, `payment_entries`, dan `general_ledgers`; `exchange_rates` tidak dimasukkan ke `tracked_tables` `have_transactions`. Alasan: definisi "dirujuk" yang tahan reset `HaveTransactionsSyncService` dan dapat dijamin FK. Mengganti Requirement 1.3/3.1 (lihat butir terkait) dan menutup pertanyaan terbuka "Prasyarat Task 4" di `tasks.md`.
- **Izin dan UI master Kurs (28 November 2026, pemilik produk menyetujui saat Task 3):** (1) izin `ExchangeRate` = `select`, `read`, `write`, `import` (Requirement 12.3 diubah agar konsisten dengan Requirement 1.5); (2) setting `finance_fx_max_age_days` dan `finance_fx_allow_inverse` DIBUKA di halaman Pengaturan Keuangan (tab "Kurs"), divalidasi lewat `FinanceSetting::rules()` (bukan lagi `internalRules()`); (3) penyedia kurs API otomatis TIDAK dikerjakan di fase ini (hanya Manual dan CSV), sesuai bagian "Di luar scope".
- **Hapus kurs dan form tambah (28 November 2026, pemilik produk menyetujui saat Task 3):** (1) izin `delete` ditambahkan pada `ExchangeRate`; kurs yang belum dirujuk dapat dihapus dari UI dengan konfirmasi dan audit log. (2) Form tambah menolak kunci (pasangan, tipe, tanggal) yang sudah ada; nilai diubah lewat Koreksi. Impor CSV tetap upsert. Alasan: mencegah penimpaan kurs tanpa sengaja, hapus dibatasi agar jejak kurs terpakai tetap utuh.
- **D-17 (toleransi selisih kecil `payment_difference`):** tetap usulan spek, default `finance_payment_tolerance` = 0 (dapat dikonfigurasi).
- **Keputusan Task 5, party pada jurnal dan sub-ledger pihak (2 Desember 2026, pemilik produk menyetujui semua rekomendasi K1-K9):** keputusan berikut mengikat dan mengganti butir spek yang bertentangan (Requirement 4.1-4.5, 5.1, 9.1, 10.4).
  - **K1:** Payment Entry ikut membawa party (di luar bunyi Requirement 4.1 semula yang hanya menyebut invoice). Pabrik konteks Payment Entry mengisi `PostingContext::$party` dari `payment_entries.partyable_*`; rule menempelkannya pada baris lawan kas (`receivable`/`payable`) saja. Tes karakterisasi `PaymentEntryPostingTest` yang mengunci `partyable` null diubah. Alasan: tanpa itu saldo per pihak menghitung invoice tetapi tidak pembayaran sehingga P-5 gagal untuk data baru.
  - **K2:** `openItems` dipindahkan dari Task 5 ke Task 6 (Requirement 5.9). `payment_allocations` mendapat kolom `allocated_at` (tanggal efektif) dan `reversed_at` (nullable) sebelum Task 6.1. Alasan: `openItems` berbasis alokasi, sedangkan tabel alokasi baru dibuat Task 6.1; tanpa tanggal efektif, `asOf` lampau tidak dapat direkonstruksi.
  - **K3:** party tidak masuk kunci grup `PostingService::resolveLines`; grup yang memuat minimal satu baris `receivable`/`payable` membawa party seluruhnya (tidak bergantung urutan baris). Hasil posting baru HARUS sama dengan hasil backfill berbasis akun (K8). Alasan: konsisten dengan backfill dan menjaga P-5.
  - **K4:** backfill `partyable_*` pada baris GL immutable lewat update query builder (`whereNull('partyable_type')`) di satu service yang ditambahkan ke `ALLOWED_BULK_MUTATIONS` pada `LedgerWriteAllowlistTest`; guard model `GeneralLedger` TIDAK dilonggarkan; `debit`/`credit` tidak boleh disentuh. Alasan: tidak membuka celah mutasi bagi kode lain dan cepat untuk tabel besar.
  - **K5:** himpunan akun kontrol = gabungan akun peran Posting Profile (semua versi) dan akun tercatat pada dokumen (hanya sisi pihak untuk Payment Entry), tanpa `legacyPair`, akun soft-deleted/nonaktif ikut, satu titik kode tunggal (Requirement 4.5).
  - **K6:** baris akun kontrol tanpa pihak dilaporkan terpisah; P-5 = Σ saldo pihak + saldo tanpa pihak = saldo GL akun kontrol. Larangan Journal Voucher pada akun kontrol / penolakan invoice tanpa pihak di luar Fase 4 (pertanyaan terbuka di `tasks.md`).
  - **K7:** definisi saldo mengikuti rekonsiliasi Fase 1 (Requirement 4.3), sama dengan yang dipakai Task 9 dan tes P-5.
  - **K8:** kriteria dan cakupan backfill `finance:backfill-party-lines` (Requirement 4.2): berbasis akun kontrol + dokumen sumber SI/PI/PE, baris soft-deleted ikut diisi, baris tanpa pihak/akun dokumen dilaporkan "tak teratribusi".
  - **K9:** Task 5.4 (opsional) dikerjakan penuh.
  - Alasan umum: konsistensi sub-ledger dengan GL (Requirement 4.4) tanpa melonggarkan proteksi ledger. Pertanyaan terbuka yang ditutup: cakupan pihak pada Payment Entry, sumber alokasi untuk `openItems` di Task 5, jalur tulis backfill, himpunan akun kontrol, dan perlakuan baris tanpa pihak.
- **Keputusan lanjutan Task 5 sesudah review (3 Desember 2026, pemilik produk menyetujui A-F):** keputusan berikut mengikat dan mengganti butir spek yang bertentangan.
  - **A (mengubah K5):** akun dari kolom akun dokumen (SI, PI, sisi pihak Payment Entry) hanya masuk himpunan akun kontrol bila `account_type`-nya `receivable` atau `payable`; akun peran Posting Profile tetap masuk apa adanya; akun dokumen yang dikeluarkan ditampilkan pada `--dry-run`. Alasan: form lama mengizinkan akun kas/bank sebagai akun debit (penjualan tunai) dan menyalinnya ke Payment Entry, sehingga backfill memberi pihak pada baris kas dan saldo pihak salah. (Requirement 4.5)
  - **B:** Payment Entry yang pihaknya berbeda dengan pemilik invoice yang dibayar ditolak; Payment Entry lama yang tidak cocok dilaporkan backfill. Alasan: sejak K1 nilai pihak ditulis ke buku besar. (Requirement 5.10, 5.3)
  - **C:** backfill tetap berbasis akun walau dapat mengisi baris posting baru yang sengaja tanpa pihak; tidak ada perubahan kode. Alasan: konsisten dengan K8; dengan A risiko utamanya (akun kas) sudah tertutup. (Requirement 4.2)
  - **D:** jalan nyata backfill menulis berkas log baris yang diubah. Alasan: satu-satunya jalur yang menulis ulang baris jurnal yang sudah diposting harus dapat dibatalkan. (Requirement 4.6)
  - **E:** tes allowlist diperketat per kolom untuk `PartyLineBackfillService`. Alasan: allowlist semula berlaku per berkas sehingga update `debit`/`credit` di berkas itu akan lolos. (Requirement 4.2)
  - **F:** perilaku deploy tidak diubah (migration indeks berjalan lewat `migrate --force`); risikonya diterima karena produksi belum punya data; bila data sudah besar, jalankan pada jendela pemeliharaan. (lihat `design.md`, Rollout)
- **Keputusan atas temuan review perbaikan Task 5 (3 Desember 2026, pemilik produk menyetujui R-1, R-2, R-4):** mengikat dan mengganti butir spek yang bertentangan.
  - **R-1 (melengkapi B):** aturan pemilik invoice diperiksa juga saat persetujuan, di dalam transaksi `onApproved`; pembatalan tidak terhalang. Alasan: draft lama, hasil amend, dan perubahan pemilik invoice sesudah disimpan masih dapat menulis pihak yang salah ke buku besar. (Requirement 5.10)
  - **R-2 (di luar spek semula):** `internal_transfer` tidak boleh membawa `party_type`, pihak, atau dokumen yang dibayar. Alasan: data itu tidak punya arti pada transfer internal dan lolos dari aturan pemilik invoice. (Requirement 5.11)
  - **R-4:** `account_type` akun yang sudah dipakai dikunci. Alasan: sejak A keanggotaan akun kontrol dari kolom dokumen bergantung pada jenis akun, sehingga mengubah jenis akan mengubah saldo sub-ledger ke belakang. (Requirement 4.7)
- **Keputusan atas temuan R2-1 dan koreksi jenis akun (3 Desember 2026, pemilik produk menyetujui):**
  - **R2-1:** submit dan persetujuan Payment Entry `internal_transfer` ditolak dengan pesan terjemahan sampai T-4 diputuskan. Alasan: belum ada aturan jurnalnya, dan sebelumnya pengguna hanya melihat galat server. (Requirement 5.12)
  - **Koreksi jenis akun terkunci:** tidak diimplementasikan sekarang; tetap pertanyaan terbuka yang disengaja. Alasan: produksi belum punya data sehingga belum ada akun yang terkunci salah; jalan koreksi khusus dibuat saat benar-benar dibutuhkan. (Requirement 4.7)
- **Persetujuan pilihan implementasi Task 5.2/5.3 (3 Desember 2026, pemilik produk menyetujui a–g):**
  - **a:** saldo dan statement memakai seluruh himpunan akun kontrol untuk semua jenis pihak. Alasan: setiap baris akun kontrol jatuh ke tepat satu wadah sehingga P-5 berlaku. (Requirement 4.3)
  - **b:** saldo dan statement hanya dalam mata uang dasar; tampilan valas per pihak dibahas di Task 10. Alasan: spek tidak mengatur tampilan valas. (Requirement 4.3)
  - **c:** Posting Profile berstatus draft tidak masuk himpunan akun kontrol. Alasan: draft belum berlaku. (Requirement 4.5)
  - **d:** baris yang data pihaknya setengah terisi dihitung "tanpa pihak" dan tidak diisi otomatis. Alasan: tidak menimpa data yang meragukan. (Requirement 4.2)
  - **e:** backfill ikut memperbarui `updated_at`. Alasan: perubahan terlacak. (Requirement 4.2)
  - **f:** berkas log backfill disimpan sampai hasil pengisian di produksi diperiksa. Alasan: satu-satunya bahan untuk membatalkan pengisian. (Requirement 4.6)
  - **g:** `internal_transfer` lama yang menunggu persetujuan tidak dipindahkan otomatis; ditolak saat disetujui. Alasan: tidak mengubah data tanpa tindakan pengguna. (Requirement 5.12)
- **Keputusan Task 6, Payment Allocation (4 Desember 2026, pemilik produk menyetujui K-1 s.d. K-5 lewat pertanyaan langsung):** mengikat dan mengganti butir spek yang bertentangan.
  - **K-1:** empat penolakan berlaku langsung tanpa sakelar: pembayaran di atas sisa (termasuk pengembalian dana retur di atas nilai retur), mata uang pembayaran berbeda dari invoice pada alur satu-dokumen, invoice draft/menunggu persetujuan/ditolak/dibatalkan, dan pembatalan invoice yang masih punya alokasi aktif. Ini pengecualian dari "merge tidak mengubah perilaku". Alasan: produksi belum punya data dan perilaku lama menghasilkan data yang salah. (Requirement 5.3, 5.13, 12.1, 12.5)
  - **K-2 (mengubah B):** pihak yang tidak diisi pada Payment Entry `receive`/`pay` diisi otomatis dari pemilik invoice saat disimpan dan, untuk draft lama, saat disetujui sebelum jurnal diposting; pihak yang berbeda dari pemilik tetap ditolak. Alasan: sejak pihak ditulis ke buku besar, pembayaran tanpa pihak membuat sub-ledger tidak lengkap. (Requirement 5.10, 12.1)
  - **K-3:** `openItems` hanya menghitung alokasi yang Payment Entry-nya tercatat di sub-ledger pada `asOf`; `reversed_at` tetap hari pembatalan. Alasan: tanggal lampau sesudah pembatalan D-13 harus cocok dengan saldo ledger. (Requirement 5.9)
  - **K-4:** (a) alokasi eksplisit menolak invoice tanpa pemilik dan pembayaran tanpa pihak (Requirement 5.3); (b) arah pembayaran retur diputuskan di Task 8; (c) pada Task 8 `payment_allocations.payment_entry_id` menjadi nullable dengan `source_type`/`source_id` (Requirement 5.1, 6.2); (d) pada Task 7 akun uang muka menjadi sumber `openItems` dan pelunasan valas terakhir menyerap selisih pembulatan (Requirement 5.9, 7.9); (e) pada Task 10 daftar alokasi dibatasi per cabang mengikuti cabang Payment Entry (Requirement 11.3).
  - **K-5:** pembayaran untuk invoice tanpa sisa ditolak walau dalam toleransi 0,005, dan `UpdatePaymentableStatus` membandingkan pada 4 desimal. Alasan: tidak mencatat pembayaran atas tagihan yang sudah lunas, dan status mengikuti ketelitian alokasi. (Requirement 5.3, 5.5)

## Pertanyaan yang Menunggu Konfirmasi

| ID | Pertanyaan | Dampak |
|---|---|---|
| D-16 | Kebijakan tipe kurs: invoice dan pembayaran memakai `transaction`? Revaluasi akhir periode memakai `closing`? Apakah kurs BI/pajak (`spot`) dipakai untuk pajak? | Requirement 3.5, 2 |
| D-17 | Selisih kurs diakui saat pelunasan (terealisasi) — sudah standar; apakah ada kebijakan toleransi/pembulatan selisih kecil (`payment_difference`)? | Requirement 7.8 |
| D-18 | Granularitas alokasi: per invoice (usulan) atau per termin (`payment_schedules`)? Usulan: per invoice di alokasi, termin tetap dipelihara jalur existing | Requirement 5.5 |
| Q-P4-1 | Apakah transaksi tiga mata uang berbeda perlu didukung nanti? | Requirement 7.7 |
| Q-P4-2 | Bagaimana pembayaran dalam mata uang asing diterima di bank (rekening valas atau dikonversi bank ke IDR)? Menentukan mata uang `payment_entries` | Requirement 7.2, 11.2 |
| Q-P4-3 | Apakah uang muka dipakai sekarang (proses bisnis nyata)? Menentukan prioritas Requirement 5.8 | Requirement 5 |
| Q-P4-4 | F-10: apakah dikonfirmasi sebagai bug oleh Fase 0? Tentukan apakah hotfix terpisah lebih dulu | Requirement 7.1 |
