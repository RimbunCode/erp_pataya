# Requirements Document

## Introduction

Fase 3 dari 7 fase program **Finance Engine** (lihat `docs/prd/finance-engine-prd.md`). Tujuan: aturan pajak menjadi **data berversi dengan tanggal berlaku**, perhitungan pajak dapat **dijelaskan**, dan jurnal **memisahkan baris pajak** (PPN Keluaran/Masukan) ke akun sendiri sehingga laporan pajak dan neraca dapat diturunkan dari ledger (F-03).

Kondisi nyata yang membentuk fase ini (diverifikasi di kode):

- `taxes` hanya berisi `name` dan `rate` (F-14). Spec `dpp-discount-and-tax-compliance` Requirement 4 (kolom `category`/`behavior`/`use_dpp_nilai_lain`) **belum diimplementasi** — Task 11 spec itu opsional dan dilewati. Karena itu fase ini **menyerap** pekerjaan tersebut (keputusan D-15).
- Pada item Sales Invoice dan Purchase Invoice, `dpp_amount = (basic_amount − discount_amount) × 11/12` dan `tax_amount = dpp_amount × tax_rate / 100` adalah **kolom generated** dengan faktor 11/12 *tetap untuk semua jenis pajak* (F-17). Perhitungan di dokumen tidak dapat berubah lewat aturan data sebelum kolom itu dikonversi.
- Data contoh memakai PPN `rate = 11`; dengan DPP 11/12 hasil efektif ≈ 10,08%, bukan 11% atau 12% × 11/12. Semantik `rate` pada data produksi harus diaudit (Q-P3-1).
- `assignTaxInvoice` mengisi `tax_invoice_ppn_amount` dari `sum(items.tax_amount)` — seluruh jenis pajak, termasuk yang bukan PPN.
- GL hari ini menerima satu `totalAmount` (dasar + pajak) ke satu pasang akun (F-03); seeder COA hanya memiliki satu `account_type = tax`.

**Struktur fase dua bagian:**

- **Bagian A (aman, default)** — tidak mengubah angka di dokumen. Menambah master pajak berklasifikasi, versi aturan, snapshot versi, `TaxEngine` yang *menjelaskan* perhitungan, dan pemisahan baris pajak di jurnal berdasarkan nilai yang **sudah tersimpan** di item.
- **Bagian B (GATED D-15)** — mengonversi `dpp_amount`/`tax_amount`/`amount` dari kolom generated menjadi kolom biasa yang dihitung `TaxEngine`, agar faktor DPP dan pemotongan (withholding) benar-benar ditentukan aturan data.

**Prasyarat:** Fase 2 selesai untuk Sales Invoice dan Purchase Invoice (mode `on` dan stabil), karena pemisahan pajak menambah baris pada rule posting kedua dokumen itu. D-12 (kebijakan posting pajak; disetujui pemilik produk 22 November 2026 sebagai usulan PRD; diimplementasikan di fase ini) dan Q-P3-1…3 terjawab sebelum Task 6.

**Di luar scope:**
- Pajak pada dokumen order (Sales/Purchase Order) dan perhitungan diskon DPP (ditangani spec `dpp-discount-and-tax-compliance` Requirement 1–3).
- PPnBM/barang mewah, e-Faktur API, SPT, bukti potong.
- Multi-jurisdiksi; hanya Indonesia (`jurisdiction_code = 'ID'` sebagai titik ekstensi, D-5).
- Restatement jurnal historis: invoice yang sudah diposting dengan bentuk lama tidak diubah; bentuk baru berlaku mulai tanggal cutover.

## Glossary

- **Tax Rule Version**: satu versi aturan pajak (tarif, faktor DPP, pembulatan, peran akun) untuk satu `Tax`, berlaku pada rentang tanggal.
- **Faktor DPP**: pecahan (numerator/denominator) pengali basis sebelum tarif; `11/12` untuk DPP Nilai Lain, `1/1` untuk basis penuh.
- **Behavior**: `additive` (menambah total, seperti PPN) atau `withholding` (dipotong dari pembayaran, seperti PPh).
- **Category**: klasifikasi pajak (`ppn_standard`, `ppn_luxury`, `pph_21`, `pph_22`, `pph_23`, `pph_4_2`, `other`, `unclassified`).
- **TaxResult / TaxComponent**: hasil perhitungan yang dapat dijelaskan: per komponen (pajak, versi, basis, faktor, tarif, jumlah, pembulatan).
- **Cutover pajak**: tanggal mulai invoice diposting dengan baris pajak terpisah (per jenis dokumen).
- **Unclassified**: pajak yang belum diklasifikasi; tidak dipisah di jurnal (tetap tertanam di total seperti perilaku lama).
- **PKP**: Pengusaha Kena Pajak; menentukan apakah PPN Masukan dikreditkan (akun piutang pajak) atau dibebankan ke biaya/persediaan.

## Requirements

### Requirement 1: Master pajak berklasifikasi (menyerap DPP spec Requirement 4)

**User Story:** Sebagai akuntan, saya ingin master pajak membedakan PPN dari PPh dan arahnya, so that sistem tahu pajak mana yang ditambahkan ke total dan mana yang dipotong.

#### Acceptance Criteria

1. THE sistem SHALL menambah kolom pada `taxes`: `category` (default `unclassified`), `behavior` (`additive`/`withholding`, default `additive`), `jurisdiction_code` (default `ID`), `is_creditable` (boolean, default true; hanya bermakna untuk pajak masukan).
2. THE migration SHALL TIDAK menebak klasifikasi pajak yang sudah ada: seluruh baris existing diberi `category = unclassified` dan `behavior = additive` (menyamai perilaku hitung sekarang), sesuai peringatan DPP spec Requirement 8.1.
3. THE halaman master Pajak SHALL memungkinkan pengisian `category` dan `behavior`, menampilkan peringatan bila pajak `unclassified` yang dibuka dipakai transaksi 12 bulan terakhir, dan melarang `behavior = withholding` pada kategori PPN. Keputusan pemilik produk 27 November 2026 (Q-P3-10): "transaksi" berarti invoice penjualan dan pembelian AKTIF (draf dan dibatalkan tidak dihitung; SO/PO/penawaran tidak dihitung) menurut tanggal invoice (batas 12 bulan termasuk hari batas), dihitung global tanpa pembatasan cabang; peringatan tampil di halaman pajak itu sendiri. `category` divalidasi `Rule::in(Tax::CATEGORIES)` sehingga kategori di luar daftar ditolak.
4. THE sistem SHALL menyediakan seed `PPN 12% (DPP Nilai Lain 11/12)` hanya bila belum ada pajak `ppn_standard`; seed tidak menimpa data. Diimplementasikan di `Database\Seeders\TaxSeeder` (Task 1.5, 27 November 2026): pajak `rate` 12, `category = ppn_standard`, `behavior = additive`, versi 1 aktif berfaktor DPP 11/12 lewat `TaxRuleVersionService::createInitialVersion()`; pajak `ppn_standard` yang terhapus lunak juga menghalangi seed.
5. THE field `use_dpp_nilai_lain` dari DPP spec SHALL digantikan oleh faktor DPP pada versi aturan (Requirement 2) dan tidak dibuat di `taxes`; DPP spec Requirement 4 dinyatakan *disupersede* oleh spec ini setelah D-15 disetujui.

### Requirement 2: Versi aturan pajak berlaku-tanggal

**User Story:** Sebagai akuntan, saya ingin perubahan tarif menjadi versi baru dengan tanggal berlaku, so that transaksi lama tetap dihitung dengan aturan saat itu dan perubahan regulasi tidak butuh perubahan kode.

#### Acceptance Criteria

1. THE sistem SHALL membuat tabel `tax_rule_versions` dengan: `tax_id`, `version`, `effective_from` (date), `effective_to` (date nullable), `rate` (`decimal(9,4)`), `dpp_numerator` & `dpp_denominator` (smallint unsigned, default 1/1, denominator > 0), `rounding_mode` (`per_line`/`per_document`), `output_role` & `input_role` (string, default `tax_output`/`tax_input`), `status` (`draft`/`active`/`retired`), `notes`, `created_by_id`, timestamps; unik `(tax_id, version)`.
2. THE sistem SHALL menolak dua versi `active` untuk `tax_id` yang sama dengan rentang tanggal tumpang-tindih.
3. THE versi `active` yang sudah dirujuk dokumen SHALL tidak diedit; perubahan dibuat sebagai versi baru dengan `effective_from` baru dan versi sebelumnya diberi `effective_to`.
4. THE `output_role`/`input_role` SHALL merujuk kunci peran Posting Profile (Fase 2), bukan akun; Tax Engine tidak mengetahui akun.
5. THE perubahan versi SHALL tercatat (siapa, kapan, sebelum/sesudah) dan memerlukan izin `manage_rule_versions`. Keputusan pemilik produk 27 November 2026 (Q-P3-9): SEMUA aksi tulis versi (buat/ubah/hapus draft, aktifkan, pensiunkan) hanya memerlukan `manage_rule_versions`; izin `write` pada `TaxRuleVersion` tidak memberi akses ke aksi apa pun.
6. THE `taxes.rate` SHALL tetap ada sebagai nilai tampilan/default; untuk perhitungan baru, sumber kebenaran adalah versi yang berlaku (Requirement 3).
7. UNTIL Bagian B (Requirement 12) aktif, THE sistem SHALL menolak penyimpanan versi `active` yang faktor DPP-nya bukan `11/12`, dengan pesan yang menjelaskan bahwa kolom hitung dokumen masih memakai 11/12 tetap (F-17). Guard ini dikendalikan setting `finance_tax_engine_calc_enabled` (default `false`, diaktifkan oleh migrasi Bagian B). Ini mencegah data aturan menyimpang diam-diam dari angka yang benar-benar dihitung dokumen.
8. THE sistem SHALL menolak pensiun (`retire`) sebuah versi `active` bila belum ada versi `active` lain milik pajak yang sama yang berlaku sesudahnya (`effective_from` lebih besar); pesan galat meminta pengguna membuat dan mengaktifkan versi pengganti lebih dulu. _Diputuskan pemilik produk 19 Desember 2026 (temuan verifikasi finance-engine 43, "pensiun hanya jika ada aturan baru"): sebelumnya pensiun tanpa pengganti diizinkan dan membuat tanggal di ujung rentang gagal tertutup (`NoEffectiveTaxRuleException`). Tanggal di antara versi yang dipensiunkan dan versi penggantinya tetap gagal tertutup (riwayat tidak dihapus)._
9. THE sistem SHALL menolak versi yang faktor DPP-nya lebih dari 1 (`dpp_numerator` > `dpp_denominator`), saat disimpan dan saat diaktifkan. _Diputuskan pemilik produk 26 Desember 2026 (temuan QA FIN-19): dasar pengenaan pajak tidak pernah melebihi nilai transaksi, jadi faktor seperti 12/11 pasti salah ketik._

### Requirement 3: Resolusi versi pada tanggal transaksi

**User Story:** Sebagai auditor, saya ingin tahu aturan mana yang dipakai untuk setiap transaksi, so that perhitungan dapat ditelusuri.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `TaxRuleResolver::resolve(Tax|string $tax, CarbonInterface $date): TaxRuleVersion`.
2. THE resolver SHALL memilih versi `active` dengan `effective_from <= date <= effective_to (atau null)`; bila tidak ada, melempar `NoEffectiveTaxRuleException` yang menyebut pajak dan tanggal.
3. THE resolver SHALL deterministik dan men-cache hasil per `(tax_id, date)` dalam satu request/job.
4. THE `date` yang dipakai untuk invoice SHALL `transaction_date`/tanggal dokumen, bukan `now()`.

### Requirement 4: `TaxEngine` dan hasil yang dapat dijelaskan

**User Story:** Sebagai pengguna, saya ingin tahu mengapa pajak suatu invoice bernilai sekian, so that saya dapat memverifikasi dan mempertanggungjawabkannya.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `TaxEngine::calculate(TaxInput $input): TaxResult` untuk satu baris (basis bersih setelah diskon, `tax`, tanggal, dan minor unit mata uang DOKUMEN; keputusan Q-P3-7, 27 November 2026) dan `TaxEngine::calculateDocument(list<TaxInput>): TaxResult` yang mengagregasi.
2. THE `TaxResult` SHALL berisi `components` (per komponen: `tax_id`, `tax_code/nama`, `category`, `behavior`, `rule_version_id`, `base_amount`, `dpp_factor`, `dpp_amount`, `rate`, `tax_amount`, `rounding_adjustment`), `total_additive`, `total_withholding`, dan `explanation` (daftar langkah berbahasa terstruktur yang dapat dirender).
3. THE perhitungan SHALL: `dpp = base × numerator/denominator`; `tax = dpp × rate/100`; pembulatan ke minor unit mata uang dokumen (`currencies.minor_unit`; nilai item invoice disimpan dalam mata uang dokumen, Q-P3-7) HALF_UP sesuai `rounding_mode` (per baris, atau sekali di akhir per komponen dokumen) dengan sisa pembulatan dibebankan pada baris terbesar sehingga jumlah komponen = jumlah dokumen (selaras DPP spec Req. 1.7).
4. THE `TaxEngine` SHALL murni (tanpa DB) selain pemanggilan resolver, dan TIDAK memanggil kelas model Sales/Purchase.
5. THE `TaxEngine` SHALL TIDAK mengetahui akun; ia mengembalikan peran (`output_role`/`input_role`) untuk dipetakan Posting Engine.
6. THE `TaxResult` SHALL dapat diserialisasi ke JSON dan diverifikasi ulang (`TaxEngine::verify(json)` menghitung ulang dari versi yang disnapshot dan membandingkan).

### Requirement 5: Snapshot versi pada dokumen dan jurnal

**User Story:** Sebagai auditor, saya ingin dokumen dan jurnal menyimpan versi aturan yang dipakai, so that perubahan aturan di masa depan tidak mengubah penjelasan transaksi lama.

#### Acceptance Criteria

1. THE sistem SHALL menambah `tax_rule_version_id` (nullable, FK) pada `sales_invoice_items` dan `purchase_invoice_items`, dan `tax_breakdown` (JSON nullable) pada `sales_invoices` dan `purchase_invoices`.
2. WHEN item invoice dibuat/diubah, THE service SHALL me-resolve versi pada tanggal dokumen, mengisi `tax_rate` dari versi tersebut (kolom tetap ada untuk kompatibilitas) dan menyimpan `tax_rule_version_id`. Bila sebuah pajak tidak punya versi berlaku pada tanggal dokumen, permintaan SHALL gagal tertutup sebelum penulisan apa pun dengan pesan pada `items.{i}.tax`, tanpa fallback ke `taxes.rate` (Q-P3-5, 2026-11-21). Pajak baru dari UI tidak diberi versi awal otomatis; versi dibuat manual di tab Versi Aturan (Q-P3-11, 2026-11-27, pemilik produk).
3. WHEN invoice disetujui (`onApproved`), THE service SHALL menyimpan `TaxResult` serial ke `tax_breakdown` (immutable setelah approved). Bila pembangunan snapshot gagal (mis. `RangeException` pada basis sangat besar), approve SHALL tetap berjalan: `tax_breakdown` disimpan dengan `warnings` berkode `snapshot_build_failed` (atau null bila tak mungkin), kegagalan dicatat ke log dengan id dokumen dan pajak, dan angka dokumen tidak berubah (Q-P3-6, 2026-11-27, disetujui pemilik produk; alasan: snapshot hanya penjelasan, Q-P3-5 berlaku untuk aturan bukan snapshot).
4. THE sistem SHALL menambah `general_ledgers.tax_rule_version_id` (nullable, FK) yang diisi pada baris jurnal pajak.
5. THE invoice yang dibuat sebelum fase ini (tanpa snapshot) SHALL tetap valid; `tax_rule_version_id` null diperlakukan sebagai "legacy" dan penjelasannya dibangun dari `tax_rate`/`dpp_amount` tersimpan dengan label legacy.
6. WHEN versi yang dirujuk tidak ada (dihapus lewat jalur tak terduga), THE tampilan penjelasan SHALL tidak error dan menampilkan pesan "versi tidak tersedia".

### Requirement 6: Backfill versi awal dan audit semantik tarif

**User Story:** Sebagai pemilik produk, saya ingin data pajak yang ada tetap menghasilkan angka yang sama, so that transisi tidak mengubah dokumen lama.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan perintah `finance:init-tax-rules {--dry-run}` yang membuat versi 1 per pajak existing: `effective_from` = `1970-01-01`, `rate` = `taxes.rate`, faktor DPP `11/12` (menyamai formula generated saat ini), `rounding_mode = per_line`, status `active`, ditandai `notes = 'migrated; needs review'`.
2. THE perintah SHALL idempoten dan tidak menimpa versi yang sudah ada.
3. THE perintah SHALL melaporkan pajak dengan `rate` yang mencurigakan terhadap faktor 11/12 (mis. `rate = 11` dengan DPP 11/12 → tarif efektif ≈ 10,083%) agar ditinjau (Q-P3-1); laporan TIDAK mengubah data.
4. FOR setiap item invoice historis, THE test paritas SHALL menunjukkan `TaxEngine` (versi 1, per_line) menghasilkan `tax_amount` yang sama dengan nilai tersimpan dalam toleransi satu minor unit.
5. THE seluruh perubahan tarif lanjutan (mis. dari 11 menjadi 12) SHALL dilakukan sebagai versi baru dengan tanggal berlaku, bukan edit versi 1.

### Requirement 7: Pemisahan baris pajak pada jurnal (Bagian A)

**User Story:** Sebagai akuntan, saya ingin PPN Keluaran dan PPN Masukan tercatat di akunnya sendiri, so that Neraca dan rekap pajak benar tanpa hitung manual.

#### Acceptance Criteria

1. THE rule posting Sales Invoice SHALL (untuk invoice bertanggal ≥ cutover) menghasilkan: Debit `receivable` sebesar total; Kredit `revenue` sebesar total dikurangi jumlah pajak yang dipisah; dan satu Kredit per komponen pajak `additive` terklasifikasi pada peran `output_role` versinya, bernilai `tax_amount` tersimpan komponen itu (dikelompokkan per versi dan peran).
2. THE rule posting Purchase Invoice (jurnal `expense`) SHALL (untuk invoice bertanggal ≥ cutover) menghasilkan: Debit `expense` sebesar total dikurangi pajak yang dipisah; Debit peran `input_role` per komponen pajak `additive` terklasifikasi yang `is_creditable`; Kredit `payable` sebesar total. Jurnal `stock` (stok/SRNB) TIDAK berubah.
3. THE komponen pajak `unclassified`, atau `is_creditable = false`, atau `withholding` (sebelum Bagian B), SHALL tetap tertanam di baris `revenue`/`expense` (perilaku lama) dan dilaporkan sebagai `unsplit_tax` pada log posting agar terlihat.
4. THE jurnal SHALL tetap seimbang secara konstruksi (baris `revenue`/`expense` dihitung sebagai sisa, bukan dijumlahkan ulang) dan setiap baris pajak mengisi `general_ledgers.tax_rule_version_id`.
5. THE cutover SHALL dikendalikan setting per jenis dokumen `finance_tax_split_from.{sales_invoice|purchase_invoice}` (tanggal; kosong = tidak aktif, default kosong). Invoice bertanggal sebelum cutover memakai bentuk lama. Untuk invoice RETUR, bentuk jurnal (pajak terpisah atau tertanam) mengikuti bentuk jurnal invoice ASAL, bukan tanggal retur (keputusan pemilik produk 27 November 2026, Q-P3-8; selaras Q-P2-25): retur terpisah bila dan hanya bila jurnal asal memuat baris pajak terpisah; tanpa invoice asal atau jurnal asal belum ada dipakai tanggal retur sendiri.
6. THE invoice retur SHALL memakai rule yang sama dengan sisi ditukar, dan bentuknya (terpisah atau tertanam) mengikuti invoice asal sesuai kriteria 5: retur atas invoice pra-cutover tetap tertanam walau tanggal retur sesudah cutover, sehingga saldo `tax_output`/`tax_input` tidak pernah debit/kredit tanpa lawan dari invoice asal (Q-P3-8); pembatalan (Fase 2 D-13) membalik jurnal asli apa adanya sehingga invoice lama berbentuk lama tetap dibalik dengan bentuk lamanya.
7. THE peran `tax_output`/`tax_input` (dan peran kustom dari versi) SHALL ter-resolve lewat Posting Profile; profil tanpa pemetaan peran tersebut membuat posting gagal dengan `UnresolvedAccountRoleException` (bukan fallback ke total), kecuali setting cutover masih kosong. Halaman Posting Profile SHALL memperingatkan peran `tax_output` (Sales Invoice) dan `tax_input` (Purchase Invoice) yang belum dipetakan hanya sesudah `finance_tax_split_from.{type}` jenis dokumen itu terisi (keputusan pemilik produk 27 November 2026, Q-P3-8); sebelum itu tidak menuntut.
8. THE `finance:init-posting-profile` (Fase 2) SHALL diperluas untuk melaporkan akun `tax` ambigu dan *tidak* menebak pemisahan PPN Masukan/Keluaran; COA harus dilengkapi akuntan (Q-P2-2).
9. THE kebijakan PKP (`finance_company_is_pkp`, default true) SHALL menentukan apakah PPN Masukan dipisah (true) atau tertanam di biaya (false), mengikuti D-12 (disetujui 22 November 2026).

### Requirement 8: Pembulatan jurnal pajak

#### Acceptance Criteria

1. THE jurnal pajak SHALL membulatkan jumlah tiap komponen ke minor unit mata uang dasar (HALF_UP) sebelum dikirim ke `JournalService`. Konversi dari mata uang dokumen ke mata uang dasar (kurs dokumen) dilakukan pada tahap posting (Task 6) dan FX Engine (Fase 4), bukan oleh `TaxEngine`/snapshot (Q-P3-7).
2. IF pembulatan menyebabkan ketidakseimbangan, THEN THE selisih (≤ 1 minor unit per komponen) SHALL diserap oleh baris `revenue`/`expense` (karena dihitung sebagai sisa), bukan oleh akun pembulatan, sehingga tidak ada baris pembulatan di Bagian A.
3. WHERE Bagian B aktif dan `rounding_mode = per_document` menghasilkan selisih terhadap jumlah item, THE sisa pembulatan SHALL dibebankan ke baris item terbesar (`TaxEngine::calculateDocument`) sehingga jumlah item sama dengan total dokumen dan jurnal seimbang tanpa baris peran `rounding`. Akibatnya satu baris dapat bergeser lebih dari 1 minor unit dari pembulatan per baris. _Keputusan 2026-11-28 (pemilik produk menyetujui): menggantikan bunyi lama "diposting ke peran `rounding`"; alasan: engine sudah mendistribusikan sisa pada item sehingga tidak ada selisih yang tersisa untuk diposting._

### Requirement 9: Tautan ke Faktur Pajak

#### Acceptance Criteria

1. WHEN penerbitan Faktur Pajak (`TaxInvoiceRules::amounts()`, dipakai `SalesInvoiceTaxInvoiceService` dan `PurchaseInvoiceTaxInvoiceService`; method lama `assignTaxInvoice` (Sales) dan `recordTaxInvoice` (Purchase) dimatikan 18 Desember 2026, pemilik produk menyetujui) mengisi `tax_invoice_dpp_amount` dan `tax_invoice_ppn_amount`, THE nilai SHALL berasal dari komponen berkategori `ppn_standard`/`ppn_luxury` pada snapshot `tax_breakdown` (jumlah `dpp_amount` dan `tax_amount` komponen PPN) bila snapshot ada, `components` tidak kosong, dan tidak ada komponen `unclassified`; selain itu (tanpa snapshot, `components` kosong termasuk `snapshot_build_failed`, atau invoice legacy) THE nilai SHALL berasal dari `sum(items)` (perilaku lama). Cakupan `recordTaxInvoice` mengikuti design.md ("Hubungan dengan Faktur Pajak" dan audit Task 1.2).
2. WHERE snapshot memuat satu atau lebih komponen `unclassified`, THE DPP/PPN faktur pajak SHALL memakai perilaku lama untuk seluruh dokumen (penjumlahan item), supaya pajak yang belum diklasifikasi akuntan tidak diam-diam terbuang (keputusan pemilik produk 27 November 2026, Q-P3-9).
3. WHERE snapshot terklasifikasi sepenuhnya tetapi tanpa komponen PPN (mis. hanya PPh), THE `tax_invoice_dpp_amount` dan `tax_invoice_ppn_amount` SHALL bernilai 0 (Q-P3-9).
4. THE komponen dengan `rule_version_id` null (legacy) yang kategorinya sudah terklasifikasi SHALL diperlakukan sebagai terklasifikasi, berdasarkan kategorinya (Q-P3-9).
5. THE perubahan ini SHALL tidak mengubah nomor seri, kode transaksi, atau alokasi `TaxInvoiceSerialAllocator`.
6. THE test `TaxInvoiceAssignmentTest` yang ada SHALL tetap hijau.

### Requirement 10: Antarmuka dan penjelasan

**User Story:** Sebagai pengguna, saya ingin melihat rincian perhitungan pajak dan mengelola versi aturan dari UI, so that saya tidak perlu developer untuk perubahan tarif.

#### Acceptance Criteria

1. THE halaman master Pajak SHALL menampilkan field baru (kategori, behavior) dan tab/tabel **Versi Aturan** (tambah versi baru, tanggal berlaku, aktivasi, lihat riwayat) di balik izin.
2. THE halaman detail Sales Invoice dan Purchase Invoice SHALL menampilkan panel **Rincian Pajak** (komponen, versi, basis, faktor DPP, tarif, jumlah, pembulatan) dari `tax_breakdown`/rekonstruksi legacy.
3. THE halaman jurnal (Fase 1) SHALL menampilkan tautan versi aturan pada baris pajak.
4. THE kunci terjemahan baru SHALL tersedia di `lang/id` dan `lang/en`; komponen React baru memiliki test `.rtl.test.jsx`.
5. THE laporan "Pajak tak terklasifikasi" (daftar pajak `unclassified` yang dipakai + jumlah transaksi) SHALL tersedia sebagai perintah dan tampilan sederhana.

### Requirement 11: Golden tests dan migrasi tarif

#### Acceptance Criteria

1. THE test suite SHALL memuat skenario *golden* yang masing-masing menyatakan input, `TaxResult`, dan jurnal yang diharapkan: (a) PPN dengan DPP 11/12, (b) tarif lama vs tarif baru di sekitar tanggal berlaku, (c) invoice dengan diskon baris, (d) banyak baris dengan tarif berbeda, (e) retur, (f) pajak `unclassified` (tetap tertanam), (g) pembulatan banyak baris, (h) mata uang minor unit 0.
2. WHEN tarif berubah, THE prosedur SHALL: tambah versi baru + tambah/ubah golden test; tidak ada perubahan kode (diverifikasi dengan test yang menambah versi lewat data saja).
3. THE test paritas Requirement 6.4 SHALL dijalankan atas sampel data staging sebagai bagian checkpoint.

### Requirement 12: Konversi perhitungan dokumen (Bagian B — GATED D-15)

**User Story:** Sebagai pemilik produk, saya ingin faktor DPP dan pemotongan PPh benar-benar ditentukan oleh aturan data, so that perubahan regulasi tidak lagi membutuhkan perubahan skema.

#### Acceptance Criteria

1. IF D-15 tidak disetujui, THEN Requirement 12 SHALL dikeluarkan dari fase ini tanpa memengaruhi requirement lain. _D-15 disetujui 2026-11-15 oleh pemilik produk; butir 2 berlaku._
2. IF D-15 disetujui, THEN THE kolom `dpp_amount`, `tax_amount` (dan `amount` pada Purchase Invoice) pada `sales_invoice_items` dan `purchase_invoice_items` SHALL dikonversi dari *stored generated column* menjadi kolom biasa bertipe sama, dengan nilai tersalin dan diverifikasi sama persis sebelum kolom lama dilepas.
3. THE perhitungan SHALL berpindah ke `TaxEngine` pada `SalesInvoiceService`/`PurchaseInvoiceService` (`fillItemRelations`), dengan faktor DPP dan `rate` dari versi aturan. Baris tanpa pajak (`tax_id` kosong) menyimpan `dpp_amount` 0 dan pajak 0. Jaring pengaman legacy pada model item (hanya untuk penulis di luar service, yaitu seeder dan fixture tes) menulis 0 untuk baris tanpa `tax_id` DAN bertarif 0, serta menulis pajak potong ke `withholding_amount`; baris tanpa `tax_id` tetapi bertarif lebih dari 0 tetap memakai formula 11/12 lama agar fixture karakterisasi Fase 0 tetap hijau (Requirement 13.5). Jalur service tidak terpengaruh. _Penyempitan disetujui 2026-11-28 (D-d, pemilik produk)_. Saat approve, dokumen DITOLAK (gagal sebelum commit, pesan id/en) bila versi aturan yang berlaku pada tanggal dokumen berbeda dari versi tersimpan pada item; pengguna harus menyimpan ulang draft. _Keputusan 2026-11-28 (pemilik produk menyetujui)_.
4. THE pajak `withholding` SHALL dikeluarkan dari `tax_amount` yang menambah total dokumen dan ditampilkan sebagai pemotongan terpisah, selaras DPP spec Requirement 4.3; jurnal SHALL memetakannya ke peran `withholding_receivable` (penjualan) atau `withholding_payable` (pembelian) sesuai D-12. Pajak potong disimpan pada kolom `withholding_amount` per item (default 0); `amount` header, outstanding, dan jadwal pembayaran NET dari pajak potong (bersih + pajak penambah - potongan), sedangkan jumlah bruto (bersih + penambah) yang dibawa ke posting. Saat approve, dokumen yang memuat pajak potong DITOLAK (sebelum commit, pesan id/en) bila peran `withholding_receivable`/`withholding_payable` belum terpetakan pada Posting Profile yang berlaku; kedua peran masuk `PostingRoleRequirements` sehingga tampil di peringatan halaman Posting Profile. _Keputusan 2026-11-28 (pemilik produk menyetujui)_.
5. THE migrasi SHALL memuat pra-pemeriksaan paritas (jumlah baris dengan selisih > 1 minor unit harus nol atau disetujui), jendela pemeliharaan, dan `down()` terdokumentasi.
6. THE seluruh pemakai kolom (view laporan `report_sales_invoice_view`, laporan invoice, `assignTaxInvoice`, cetak) SHALL diaudit sebelum konversi. Template cetak standar Sales/Purchase Invoice menampilkan baris "Pajak Dipotong" bila ada pajak potong (agar Grand Total cocok); DPP pada cetak Sales Invoice hanya dari baris pajak penambah berfaktor selain 1/1 (basis pajak potong tidak dicampur dengan DPP PPN). _Keputusan 2026-11-28 (pemilik produk menyetujui)_.
7. THE konversi SHALL TIDAK mengubah dokumen order (di luar scope).
8. THE kolom DPP pada dokumen invoice SHALL murni tampilan dari hasil `TaxEngine` (faktor DPP versi aturan yang berlaku pada tanggal dokumen), bukan jumlah yang menambah pajak, dan SHALL hanya ditampilkan bila versi aturan pajak baris itu memakai faktor DPP selain `1/1`; baris dengan pajak tanpa DPP Nilai Lain (mis. "no tax") tidak menampilkan angka DPP. Faktor DPP, tarif, dan peran akun SHALL dapat diubah lewat versi aturan baru tanpa perubahan kode ketika regulasi berubah. Versi aturan dikirim ke form lewat prop `taxRuleVersions` (closure, hanya field yang dipakai form: id, tax_id, status, rentang tanggal, rate, faktor DPP, behavior; tanpa catatan/peran/pembuat) dan TIDAK memakai gerbang izin baru karena tarif pajak bersifat publik. _Keputusan 2026-11-28 (pemilik produk menyetujui)_. _Keputusan 2026-11-15 (disetujui pemilik produk): kebutuhan ini dikerjakan pada fase mesin perpajakan (Fase 3), bukan sebagai perbaikan terpisah; temuan E2E: DPP 9.166.666,67 tampil pada SI-0011 berpajak "no tax" karena rumus tampilan saat ini memakai faktor 11/12 tetap (F-17)._
9. THE form invoice yang dibuat dari dokumen sumber (Sales Invoice dari Sales Order, Purchase Invoice dari Purchase Order, Sales Order dari Quotation) SHALL mengisi pajak baris dari sumber TANPA membawa `tax_rule_version_id` sumber (pivot maupun kolom item), sehingga pratinjau klien memilih versi aturan menurut tanggal dokumen baru, sama dengan server saat simpan (`DocumentTaxRules::prefillTaxes`). Pada form Sales Invoice, baris impor Sales Order yang belum dihitung ulang (belum punya `tax_lines`) SHALL memakai pratinjau klien untuk ringkasan DPP, pajak, dan total, bukan kolom pajak salinan SO (Purchase Invoice sudah selalu memakai pratinjau). _Diputuskan pemilik produk 19 Desember 2026 (temuan verifikasi finance-engine 45): sebelumnya pratinjau memakai versi milik sumber sehingga angka pratinjau berbeda dari angka tersimpan bila versi aturan berubah di antara kedua dokumen._

### Requirement 13: Non-fungsional

#### Acceptance Criteria

1. THE penambahan resolver/engine SHALL tidak menambah lebih dari 15% waktu pembuatan/approve invoice pada dataset uji.
2. THE tabel/model baru SHALL mendeklarasikan kolom eksplisit di migration dan diuji terhadap `initPermissions()` (F-12).
3. THE izin baru: `TaxRuleVersion` (`select`, `read`, `write`, `manage_rule_versions`).
4. THE semua migration aditif dengan `down()`; Bagian B terdokumentasi terpisah.
5. THE characterization Fase 0, test Fase 1–2, dan test pajak existing (`TaxInvoiceAssignmentTest`, `PurchaseInvoiceMissingTaxItemTest`, `*DiscountPersistenceTest`, `InvoiceDppMigrationTest`) SHALL tetap hijau.
6. THE antarmuka `TaxEngine` SHALL tidak mengasumsikan satu pajak per baris dokumen: `TaxInput` mewakili satu pasangan (baris, pajak) dan `lineRef` yang sama dapat muncul berulang; hal ini kait untuk spec masa depan `multi-tax-per-line` dan tidak mengubah perilaku saat ini.

## Pertanyaan yang Menunggu Konfirmasi

| ID | Pertanyaan | Dampak |
|---|---|---|
| D-12 | Kebijakan posting pajak (PPN Masukan/Keluaran terpisah; PPh sebagai utang/piutang pajak) — disetujui pemilik produk 22 November 2026 sebagai usulan PRD (implementasi di fase ini) | Requirement 7, 12.4 |
| D-15 | ~~Konversi kolom generated invoice ke kolom biasa (Bagian B) disetujui? Spec DPP Requirement 4 dinyatakan disupersede?~~ **DISETUJUI 2026-11-15 oleh pemilik produk.** Alasan: faktor DPP harus dapat diatur lewat aturan data (Requirement 12.8) dan dikerjakan di Fase 3; saat ini belum ada data asli, semua invoice adalah data uji. Konsekuensi: Requirement 12 berlaku (bukan dikeluarkan, lihat 12.1) dan spec DPP Requirement 4 disupersede (Requirement 1.5). Pra-pemeriksaan paritas dan jendela pemeliharaan (Requirement 12.5) tetap dijalankan sebelum konversi; risiko migrasi data historis rendah selama belum ada data asli. | Requirement 1.5, 12 |
| Q-P3-1 | Semantik `taxes.rate` di data produksi: apakah 11 dengan DPP 11/12 (≈10,08%), atau seharusnya 12? Apakah invoice historis bernilai benar? **DIJAWAB pemilik produk 2026-11-27: produksi tidak punya data pajak historis sama sekali**, sehingga tidak ada `rate` yang perlu direkonsiliasi dan tidak ada invoice historis yang perlu dinilai; Task 1.1 tidak berlaku dan `finance:init-tax-rules` di produksi menghasilkan kosong. | Requirement 6.3 |
| Q-P3-2 | Apakah perusahaan PKP? Apakah PPN Masukan seluruhnya dapat dikreditkan? **DIJAWAB pemilik produk 2026-11-27 (sementara, dikonfirmasi akuntan):** aturan perpajakan (Pasal 9 ayat 8 UU PPN, PMK 131/2024, PMK 11/2025) menentukan PPN Masukan hanya dapat dikreditkan oleh PKP dan dengan syarat (faktur pajak sah, berhubungan dengan usaha, bukan perolehan sebelum pengukuhan PKP, bukan kendaraan sedan/station wagon, dll.). Status PKP adalah fakta perusahaan: dipakai default spek `finance_company_is_pkp = true` dan `is_creditable = true` per pajak, dapat diubah akuntan; pengecualian per transaksi di luar lingkup Fase 3. | Requirement 7.2, 7.9 |
| Q-P3-3 | Tanggal cutover pemisahan pajak per jenis dokumen (awal bulan/periode terbuka) **DIJAWAB pemilik produk 2026-11-27:** cutover pemisahan jurnal pajak = awal periode fiskal terbuka berikutnya, per jenis dokumen (`finance_tax_split_from.{type}`); nilai tanggal ditetapkan saat deploy; NULL = tidak aktif. | Requirement 7.5 |
| Q-P3-4 | Akun COA PPN Keluaran/Masukan/PPh yang akan dipakai (akuntan melengkapi COA) **DIJAWAB pemilik produk 2026-11-27:** produksi belum punya akun COA PPN Keluaran/Masukan/PPh; akuntan melengkapi COA. Kode Task 6 memetakan lewat peran Posting Profile (`tax_output`, `tax_input`, dst.) tanpa menebak akun, sehingga implementasi tidak menunggu COA; COA wajib ada sebelum cutover. | Requirement 7.7–7.8 |
| Q-P3-5 | ~~Pajak tanpa versi aturan berlaku pada tanggal dokumen: fallback ke `taxes.rate` atau gagal?~~ **DIJAWAB 2026-11-21 oleh pemilik produk: selalu gagal tertutup (sesuai Requirement 3.2/5.2).** Service invoice menerjemahkan `NoEffectiveTaxRuleException` menjadi 422 pada `items.{i}.tax`; tidak ada fallback ke `taxes.rate`. Konsekuensi: `finance:init-tax-rules` dijalankan sebelum deploy Task 5, dan pajak baru butuh versi aturan sebelum dapat dipakai di invoice. | Requirement 3.2, 5.2 |
| Q-P3-6 | ~~Bila snapshot `tax_breakdown` gagal dibangun saat approve, apakah approve diblokir?~~ **DIJAWAB 2026-11-27 oleh pemilik produk: tidak diblokir.** Snapshot disimpan dengan `warnings` `snapshot_build_failed` (atau null), dicatat ke log, approve lanjut; angka dokumen tidak berubah. Alasan: snapshot hanya penjelasan; Q-P3-5 berlaku untuk aturan, bukan snapshot. | Requirement 5.3 |
| Q-P3-7 | ~~Mata uang `tax_breakdown`/`TaxInput`: mata uang dasar atau mata uang dokumen?~~ **DIJAWAB 2026-11-27 oleh pemilik produk: mata uang DOKUMEN** (minor unit `currencies.minor_unit` dokumen). Alasan: nilai item invoice disimpan dalam mata uang dokumen. Konversi ke mata uang dasar diurus Task 6/FX Engine (Fase 4). | Requirement 4.1, 4.3, 5.3 |
