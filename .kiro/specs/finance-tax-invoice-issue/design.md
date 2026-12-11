# Design Document: Penerbitan Faktur Pajak di Antarmuka

## Overview

Bagian inti sudah ada: kolom `tax_invoice_*`, alokator nomor (`TaxInvoiceSerialAllocator`), perhitungan DPP/PPN (`TaxInvoiceAmounts`), dan dua method service tanpa pemanggil (`assignTaxInvoice`, `recordTaxInvoice`). Yang ditambahkan spek ini:

1. **Jalur aman di service**: method baru yang memeriksa status, cabang, nomor yang sudah ada, dan mengunci baris faktur, lalu memakai logika lama untuk nomor dan nilai.
2. **Rute, request, dan izin** untuk dua aksi baru.
3. **Perbaikan akibat langsung**: amend tidak menyalin kolom Faktur Pajak; penulisan tidak menggeser `submitted_at`.
4. **Layar**: menu Aksi, dialog, panel baca-saja, kolom dan saringan di daftar, teks id/en.

Jurnal, buku besar, proyeksi saldo, dan perhitungan Rekap Pajak tidak berubah (Requirement 7).

Rancangan di bawah mengikuti **rekomendasi** U-FP-1 sampai U-FP-17. Bagian yang bergantung pada pertanyaan terbuka diberi tanda.

## Alur penerbitan (Sales Invoice)

```mermaid
sequenceDiagram
    participant U as Pengguna
    participant C as SalesInvoiceController::issueTaxInvoice
    participant R as IssueTaxInvoiceRequest
    participant S as SalesInvoiceService::issueTaxInvoice
    participant A as TaxInvoiceSerialAllocator
    U->>C: POST /salesInvoices/{salesInvoice}/tax-invoice
    Note over C: Controller::__construct: izin issue_tax_invoice (enforcePermission), hanya-milik-sendiri, guardFinanceBranch (404)
    C->>R: validasi kode transaksi + tanggal
    C->>S: issueTaxInvoice(invoice, code, date)
    S->>S: DB::transaction, lockForUpdate baris faktur, assertCanActOn
    S->>S: periksa: status pasca-persetujuan, bukan retur, belum batal, belum bernomor, PPN > 0 atau kode 07/08
    S->>A: nextSerial(code, statusCode) (kunci finance_settings)
    S->>S: tulis kolom tax_invoice_* saja (tanpa hook saving)
    S->>S: event AuditableModelSaved('tax_invoice_issued')
    C-->>U: redirect back + flash sukses
```

### Service

`SalesInvoiceService::issueTaxInvoice(SalesInvoice $invoice, string $transactionCode, CarbonInterface $taxInvoiceDate): SalesInvoice`

- Seluruhnya di dalam `DB::transaction`.
- Baca ulang faktur dengan `SalesInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail()`. Semua pemeriksaan memakai baris terkunci ini, bukan model dari route binding.
- `assertBranch()` (sudah ada, memakai `FinanceBranchAccess::assertCanActOn`).
- Pemeriksaan, masing-masing `ValidationException` dengan kunci isian yang jelas:
  - status memuat salah satu status pasca-persetujuan dan tidak memuat `canceled` (konstanta yang sama dengan `TaxSummaryBuilder::POST_APPROVAL`; pindahkan ke satu tempat bersama, mis. konstanta publik di `TaxInvoiceAmounts` atau enum helper, agar kedua tempat tidak berbeda) (U-FP-4);
  - `is_return` false (U-FP-5);
  - `tax_invoice_serial_number` kosong; bila terisi, lempar pesan "sudah diterbitkan" **sebelum** alokator dipanggil (Requirement 2.4);
  - tanggal: tidak sebelum tanggal faktur dan tidak sesudah hari ini, dibandingkan sebagai hari dalam zona waktu perusahaan (`FiscalPeriodService::companyTimezone()`, pola `JournalReverseRequest`) (U-FP-3). Pemeriksaan ini juga ada di request untuk pesan isian; service memeriksanya lagi karena service bisa dipanggil tanpa request.
- Nilai: `TaxInvoiceAmounts::fromBreakdown($invoice->tax_breakdown)` dengan jatuhan jumlah item, sama dengan `assignTaxInvoice`. Bila PPN 0 dan kode bukan `07`/`08`, tolak (U-FP-6).
- Kode status: `'1'` bila `amended_from_id` terisi dan faktur asalnya punya `tax_invoice_serial_number`; selain itu `'0'` (U-FP-8). Faktur asal dibaca tanpa kunci (hanya dibaca nomornya).
- Nomor: `app(TaxInvoiceSerialAllocator::class)->nextSerial($code, $statusCode)`. Alokator memakai `DB::transaction` sendiri; di dalam transaksi luar Laravel menjadikannya savepoint, jadi bila transaksi luar dibatalkan, kenaikan `tax_invoice_serial_last_used` ikut batal (Requirement 2.5). Urutan kunci: baris faktur lalu `finance_settings`. Pemanggil `lockedCurrent()` lain yang diketahui (`ModuleDefaultRulesService`) tidak mengunci faktur, jadi urutan terbalik yang menyebabkan deadlock tidak terlihat; diperiksa ulang di review (Risiko 3).
- Penulisan: hanya kolom Faktur Pajak dan `updated_at`, **tidak** lewat `$model->update()` karena hook `saving` di `Submitable` mengisi ulang `submitted_at` (Kondisi nyata 7). Pilihan: `SalesInvoice::query()->whereKey($id)->update([...])` (query builder Eloquent, tanpa event model) lalu `refresh()`. Ini sengaja tidak memicu hook model; audit dikirim manual (di bawah).
- Audit: `event(new AuditableModelSaved($invoice, 'tax_invoice_issued', $before, $after))` dengan `$before`/`$after` berisi keenam kolom Faktur Pajak saja.

`assignTaxInvoice()` lama dipertahankan untuk tes yang ada (Fase 3 Requirement 9.6); isinya dipecah sehingga perhitungan nilai dan pengambilan nomor dipakai bersama oleh `issueTaxInvoice()`. Penulisan di `assignTaxInvoice()` ikut diganti ke query builder supaya tidak menggeser `submitted_at`; perilaku lain tidak berubah. Docblock-nya diberi catatan "tanpa pemeriksaan status, cabang, dan kunci; pemanggil aplikasi memakai `issueTaxInvoice`".

### Rute, controller, request

- Rute ditambahkan di grup yang sama dengan `Route::resourceDetail('salesInvoice', ...)`:
  `Route::post('/salesInvoices/{salesInvoice}/tax-invoice', [SalesInvoiceController::class, 'issueTaxInvoice'])->name('salesInvoices.issueTaxInvoice');`
  - `POST`, bukan `PUT`: `PUT /salesInvoices/{salesInvoice}/{level?}` (update) menangkap semua `PUT` berakhiran satu segmen (Requirement 2.8).
  - Nama parameter **harus** `{salesInvoice}`: `guardFinanceBranch()` mencari parameter bernama `Str::camel(class_basename(model))`, dan pemeriksaan hanya-milik-sendiri di `Controller::__construct` mencari parameter bertipe model.
- `SalesInvoiceController::enforcePermission(string $method)`: `'issueTaxInvoice' => 'issue_tax_invoice'`, selain itu `parent::enforcePermission($method)` (pola `JournalController`).
- `SalesInvoice::extraPermissions()`: tambah `'issue_tax_invoice'`. `PurchaseInvoice::extraPermissions()`: tambah `'record_tax_invoice'` (U-FP-1).
- `App\Http\Requests\Finances\IssueTaxInvoiceRequest extends FormRequest` (bukan `BaseFormRequest`, supaya `branch_id` sesi tidak disisipkan; pola `JournalReverseRequest`):
  - `transaction_code`: `required`, `Rule::in(TaxInvoiceSerialAllocator::TRANSACTION_CODES)`;
  - `tax_invoice_date`: `required`, `date_format:Y-m-d`, batas tanggal di `after()`.
- Controller: panggil service, `redirect()->back()->with('success', __('finances/salesInvoice.tax_invoice.issued', ['number' => ...]))`. Tidak ada `DB::beginTransaction` di controller (transaksi di service).

### Props halaman detail

`SalesInvoiceController::show()` menambah prop `taxInvoice` (closure, ringan):

- `can_issue`: izin `issue_tax_invoice` (helper privat `hasPermission()` seperti di `JournalController`, yang belum ada di `SalesInvoiceController`; bila dipakai di dua controller, pertimbangkan memindahkannya ke tempat bersama) DAN syarat Requirement 1.1 terpenuhi. Hanya petunjuk tampilan; server tetap memeriksa ulang.
- `default_date`: tanggal faktur (Y-m-d, zona perusahaan), `max_date`: hari ini.
- `transaction_codes`: daftar kode.
- `estimate`: DPP dan PPN yang akan tercatat (dari `TaxInvoiceAmounts` dengan jatuhan yang sama), mata uang, kurs, dan perkiraan rupiah bila valas (U-FP-10).
- `replaces`: nomor Faktur Pajak faktur asal bila akan menjadi pengganti (U-FP-8); hanya dikirim bila pengguna boleh membaca faktur asal (faktur asal satu cabang dengan faktur hasil amend).

## Faktur Pajak Masukan (Purchase Invoice)

`PurchaseInvoiceService::saveTaxInvoice(PurchaseInvoice $invoice, string $transactionCode, string $serialNumber, CarbonInterface $taxInvoiceDate): PurchaseInvoice`

- Transaksi, kunci baris, `assertBranch()` yang sudah ada di `PurchaseInvoiceService` (`assertCanActOn`), status pasca-persetujuan, bukan retur, belum batal.
- Nomor dinormalkan (buang spasi di tepi), format: hanya angka, titik, dan tanda hubung, panjang maksimum yang aman untuk kolom `string` (mis. 32). Format resmi tidak dikodekan di sini (lihat U-FP-2).
- Keunikan: periksa dulu dengan query (`where tax_invoice_serial_number = ? and id != ?`, termasuk baris soft-delete karena indeks unik juga berlaku untuk baris itu); pesan generik "Nomor Faktur Pajak ini sudah dicatat pada faktur pembelian lain" tanpa kode faktur lain. Tangkap juga `UniqueConstraintViolationException` saat menulis (balapan dua pengguna) dan ubah menjadi pesan yang sama.
- Boleh dipanggil lagi untuk mengubah data yang sudah ada (U-FP-9); audit `tax_invoice_recorded` dengan nilai sebelum dan sesudah.
- Penulisan dengan query builder seperti sisi Sales.
- Rute `POST /purchaseInvoices/{purchaseInvoice}/tax-invoice` (`purchaseInvoices.recordTaxInvoice`), izin `record_tax_invoice`, request `RecordTaxInvoiceRequest` (kode, nomor, tanggal tidak sesudah hari ini).
- `recordTaxInvoice()` lama dipertahankan untuk tes yang ada.

**Pembatalan (U-FP-13 A1):** `PurchaseInvoiceService::cancel()` mengosongkan keenam kolom Faktur Pajak (nomor, kode, tanggal menjadi null; nilai menjadi 0) di dalam transaksi pembatalan yang ada, lalu mengirim audit `tax_invoice_cleared` dengan nilai lama. Ditaruh sesudah semua pemeriksaan penolakan pembatalan, supaya pembatalan yang ditolak tidak mengubah apa pun.

## Pembatalan dan amend Sales Invoice

- `cancel()` tidak diubah (U-FP-7 A): data Faktur Pajak tetap. Dialog batal di frontend menampilkan peringatan bila `tax_invoice_serial_number` terisi.
- `amendExcludedColumns()` pada kedua model ditambah `tax_invoice_transaction_code`, `tax_invoice_serial_number`, `tax_invoice_date`, `tax_invoice_dpp_amount`, `tax_invoice_ppn_amount`, `tax_invoice_ppnbm_amount`. Kolom nilai berdefault 0 di database, jadi tidak disalin berarti 0.

## Layar

- `Finances/SalesInvoice/Show.jsx`: syarat tampil menu Aksi diperluas dengan `taxInvoice?.can_issue`; tambah `DropdownMenuItem` "Terbitkan Faktur Pajak" yang membuka dialog.
- Komponen baru `resources/js/Pages/Finances/Components/TaxInvoice/TaxInvoiceDialog.jsx` (dipakai Sales dan Purchase, dengan mode `issue` dan `record`): pilihan kode transaksi, tanggal, nomor (hanya mode `record`), ringkasan perkiraan nilai, nomor yang diganti, kirim lewat `useForm().post(route(...))`, galat per isian.
- Komponen baru `TaxInvoicePanel.jsx`: baca-saja, tampil bila nomor terisi (di bawah `TaxBreakdownPanel`).
- `Finances/PurchaseInvoice/Show.jsx`: menu "Catat Faktur Pajak Masukan" / "Ubah Faktur Pajak Masukan".
- Daftar: kolom `tax_invoice_serial_number` sudah terdaftar di model. Pastikan kolom itu bisa ditampilkan dan disaring kosong/tidak kosong dengan saringan DataTable yang ada; bila saringan "kosong" belum didukung untuk kolom teks, tambahkan kolom turunan `tax_invoice_status` (terbit/belum) mengikuti pola kolom turunan yang ada. Keputusan teknis ini diambil implementer dan dicatat di tasks.
- Rekap Pajak: kunci teks **baru** untuk petunjuk "terbitkan dari halaman Sales Invoice" di `lang/id/report.php` dan `lang/en/report.php`, ditampilkan di halaman dekat sebab `not_issued` (U-FP-14 A). Label sebab `not_issued` yang ada tidak diubah, karena dipakai juga di ekspor CSV/PDF (U-5-46) dan mungkin dicocokkan tes.
- Teks baru di `lang/id|en/finances/salesInvoice.php` dan `purchaseInvoice.php` (bagian `tax_invoice.*`: judul aksi, judul dialog, label, pesan sukses, pesan galat, peringatan batal).

## Bila U-FP-2 = B (nomor diketik)

Perubahan dari rancangan di atas, bila pemilik produk memilih nomor diketik dari aplikasi DJP:

- `issueTaxInvoice()` menerima `$serialNumber` dan tidak memanggil alokator; pemeriksaan format dan keunikan sama dengan sisi Purchase.
- Kode status dari nomor yang diketik, bukan dari `amended_from_id`.
- Pengaturan rentang di Finances Settings tidak lagi dipakai untuk penerbitan (dibiarkan, tidak dihapus; keputusan terpisah).
- Requirement 1.3, 1.6, 2.3 (bagian alokator), 2.5, dan 4.3 diubah; tes alokator di spek ini dihapus dari daftar.

## Tes

| Berkas | Isi |
|---|---|
| `tests/Feature/Finances/TaxInvoice/SalesInvoiceTaxInvoiceIssueTest.php` (baru) | Jalur HTTP sungguhan (rute, request, controller, service): berhasil (nomor, kode, tanggal, DPP/PPN, `last_used` naik satu); 403 tanpa izin; 403 izin hanya-milik-sendiri pada faktur orang lain; 404 cabang lain; ditolak untuk draft, menunggu persetujuan, ditolak, dibatalkan, retur; sudah terbit (tanpa nomor baru, `last_used` tetap); rentang belum diatur dan habis; PPN 0 dengan kode 01 ditolak dan dengan 07 diterima; tanggal sebelum faktur dan masa depan ditolak; `submitted_at`, `status`, `code` tidak berubah; jumlah dan isi `journals`/`general_ledgers` faktur sama sebelum dan sesudah; audit `tax_invoice_issued` tercatat; transaksi gagal sesudah alokasi (paksa galat penulisan) mengembalikan `last_used` |
| `tests/Feature/Finances/TaxInvoice/TaxInvoiceAmendTest.php` (baru) | Amend faktur batal yang bernomor berhasil dan tidak membawa kolom; penerbitan pada hasil amend berkode status 1 dan `replaces` berisi nomor lama; Purchase Invoice juga |
| `tests/Feature/Finances/TaxInvoice/PurchaseInvoiceTaxInvoiceRecordTest.php` (baru) | Berhasil; ubah dengan audit sebelum/sesudah; nomor ganda 422 (juga terhadap faktur soft-delete) tanpa galat database dan tanpa kode faktur lain di pesan; format salah; izin dan cabang; batal mengosongkan data dan audit `tax_invoice_cleared`; jurnal tidak berubah |
| `tests/Feature/Report/Finance/TaxSummaryReportTest.php` (tambah) | Faktur yang diterbitkan lewat rute baru dihitung terbit pada Rekap Pajak; teks petunjuk `not_issued` |
| `TaxInvoiceAssignmentTest`, `TaxSummaryPostingEngineTest` | Tetap hijau tanpa diubah (kecuali bila penulisan tanpa hook membutuhkan `refresh()` di tes; catat bila ada) |
| `resources/js/Pages/Finances/Components/TaxInvoice/TaxInvoiceDialog.rtl.test.jsx` (baru) | Isian per mode, nilai bawaan, perkiraan valas, nomor yang diganti, galat isian dari server |
| `TaxInvoicePanel.rtl.test.jsx` (baru) | Tampil hanya bila ada nomor; isi kolom |
| `Finances/SalesInvoice/Show.rtl.test.jsx`, `Finances/PurchaseInvoice/Show.rtl.test.jsx` (tambah) | Menu muncul/tidak menurut `can_issue`; menu Aksi muncul untuk faktur lunas yang hanya punya aksi Faktur Pajak; peringatan batal |
| `Finances/SalesInvoice/Index.rtl.test.jsx` (tambah bila kolom turunan dibuat) | Kolom status Faktur Pajak |

Kunci baris tidak dapat diuji sungguhan di SQLite (tidak ada `SELECT ... FOR UPDATE`). Yang diuji: pemeriksaan "sudah terbit" dilakukan pada baris yang dibaca ulang di dalam transaksi (panggilan kedua dengan model basi tidak mengambil nomor). Urutan kunci diperiksa lewat review kode.

## Risiko

1. **Pertanyaan U-FP-2 belum dijawab akuntan.** Bila jawabannya B, task yang ditandai U-FP-2 berubah (lihat bagian di atas). Karena itu Task 0 harus selesai sebelum Task 1.
2. **Penulisan tanpa hook model** melewati semua hook `saved`. Yang diperiksa 11 Desember 2026: pencarian `observe(`/`ObservedBy` pada model (tidak ada untuk kedua faktur), dan hook `saved` dari trait `LinkModel` (`bootLinkModel`), yang memanggil `HaveTransactionsSyncService::syncFromModel` dan `CommandSearchIndexService::syncFromModel`. Indeks command-search memakai judul dari template judul model (`resolveTemplateTitle`), bukan `$searchScope`; `$searchScope` (yang memuat `tax_invoice_serial_number`) adalah pencarian `LIKE` saat query di `DataTable`, jadi pencarian daftar menurut nomor Faktur Pajak tetap jalan tanpa hook. Belum dipastikan: apakah template judul Sales/Purchase Invoice memuat kolom Faktur Pajak dan apakah `HaveTransactionsSyncService` membaca kolom itu. Task 1.2 memeriksanya; bila ya, service memanggil sinkronisasi itu secara manual sesudah menulis. Hook lain yang kelak ditambahkan tidak ikut terpanggil; docblock menjelaskan alasannya.
3. **Urutan kunci.** Pemanggil `SettingsService::lockedCurrent()` lain saat ini hanya `ModuleDefaultRulesService` (pengaturan modul, tidak mengunci faktur). Klaim "tidak ada jalur yang mengunci `finance_settings` lalu faktur" diperiksa ulang pada review (Task 6).
4. **Izin baru** tidak otomatis dimiliki peran yang ada; tanpa pemberian izin, tombol tidak muncul bagi siapa pun selain peran yang mendapat semua izin.
