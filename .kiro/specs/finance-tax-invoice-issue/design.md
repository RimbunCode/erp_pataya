# Design Document: Faktur Pajak di Antarmuka (mencatat hasil Coretax)

## Overview

Keputusan pemilik produk 11 Desember 2026 (disetujui pemilik produk; lihat `requirements.md`): nomor Faktur Pajak keluaran **diketik dari Coretax** (U-FP-2), pembatalan dan penggantian **mengikuti Coretax** dan dicatat di ERP sebagai hasil (U-FP-7, U-FP-8), aturan **cabang aktif** (U-FP-14), sisanya sesuai rekomendasi.

Yang sudah ada dan dipakai: kolom `tax_invoice_*` (menyimpan Faktur Pajak aktif, dibaca Rekap Pajak), perhitungan DPP/PPN (`TaxInvoiceAmounts`), `recordTaxInvoice` (pola pencatatan nomor yang diketik). Yang ditambahkan:

1. **Tabel riwayat Faktur Pajak keluaran** supaya nomor yang dibatalkan atau diganti tetap tersimpan dan tidak dipakai ulang.
2. **Tiga aksi keluaran** (catat, tandai dibatalkan, catat pengganti) dan **satu aksi masukan** (catat/ubah), dengan izin, cabang aktif, kunci baris, audit.
3. **Perbaikan akibat langsung**: amend tidak menyalin kolom Faktur Pajak; penulisan tidak menggeser `submitted_at`.
4. **Layar**: menu Aksi, dialog, panel riwayat, kolom dan saringan, teks id/en.

`TaxInvoiceSerialAllocator` **tidak dipakai** aksi ini (setelan rentang nomornya disembunyikan dari UI Finance Settings sejak 18 Desember 2026, pemilik produk menyetujui); kode, pengaturan rentang di Finances Settings, dan tesnya **dibiarkan, tidak dihapus**. `SalesInvoiceService::assignTaxInvoice()` (memakai alokator) dan `PurchaseInvoiceService::recordTaxInvoice()` (jalur lama tanpa riwayat) **dimatikan: kedua method dihapus** (diputuskan 18 Desember 2026, pemilik produk menyetujui: fitur lama yang tidak relevan dimatikan lebih dulu, berlaku untuk semua yang punya dua jalur; tidak ada rute, controller, atau layar yang memanggilnya). Kolom `tax_invoice_*` dan data lama tidak diubah; skenario hitung DPP/PPN-nya dipindah ke tes `TaxInvoiceRules::amounts`. Alokator dan pengaturan rentang tetap ada tetapi kini tanpa pemanggil produksi (menunggu keputusan pemilik produk).

Jurnal, buku besar, proyeksi saldo, dan perhitungan Rekap Pajak tidak berubah.

## Data

### Tabel baru `sales_invoice_tax_invoices` (riwayat keluaran)

| Kolom | Isi |
|---|---|
| `id` | ulid |
| `sales_invoice_id` | FK `sales_invoices`, `restrictOnDelete` (faktur bernomor tidak dihapus; faktur pasca-persetujuan memang tidak bisa dihapus) |
| `serial_number` | string(32), **unik** (seluruh nomor keluaran yang pernah dicatat) |
| `transaction_code` | string(2) |
| `tax_invoice_date` | date |
| `kind` | `normal` / `replacement` |
| `status` | `active` / `canceled` / `replaced` |
| `replaces_id` | FK ke baris riwayat yang diganti (nullable) |
| `dpp_amount`, `ppn_amount` | `double`, salinan nilai saat dicatat (mata uang faktur); kosong berarti 0 (keputusan tahap A butir 3, 12 Desember 2026) |
| `reason` | teks (wajib untuk `canceled`; opsional untuk pengganti) |
| `recorded_by_id`, `recorded_at` | pencatat |
| `status_changed_by_id`, `status_changed_at` | penanda batal/diganti |

Invarian: paling banyak satu baris `active` per faktur; kolom `tax_invoice_*` faktur = salinan baris `active` (atau kosong bila tidak ada). Rekap Pajak tetap membaca kolom faktur, sehingga `TaxSummaryBuilder` tidak berubah.

Model `SalesInvoiceTaxInvoice` di `app/Models/Finances/` (relasi `salesInvoice`, `replaces`, `replacedBy`), tanpa form/CRUD sendiri; diserialkan hanya lewat prop halaman detail faktur (izin baca faktur). Tidak didaftarkan pada endpoint lookup umum.

### Keunikan nomor keluaran

Pemeriksaan di service (pesan 422 generik, tanpa kode faktur lain):
- `sales_invoice_tax_invoices.serial_number` (semua status), dan
- `sales_invoices.tax_invoice_serial_number` termasuk baris soft-delete (data lama yang tercatat lewat `assignTaxInvoice` sebelum tabel riwayat ada).

Indeks unik tabel riwayat dan kolom faktur menjadi pengaman terakhir; `UniqueConstraintViolationException` saat menulis diubah ke pesan yang sama. U-FP-18 (14 Desember 2026) mempertahankan nomor unik penuh pada pengganti, jadi indeks unik tabel riwayat tidak berubah; nomor pengganti yang tidak mengikuti pola Coretax hanya diberi peringatan di dialog.

## Alur

```mermaid
sequenceDiagram
    participant U as Pengguna
    participant C as SalesInvoiceController
    participant S as SalesInvoiceTaxInvoiceService
    U->>C: POST /salesInvoices/{salesInvoice}/tax-invoice (catat) | /tax-invoice/cancel | /tax-invoice/replace
    Note over C: izin issue_tax_invoice (enforcePermission), hanya-milik-sendiri, guardFinanceBranch (cabang aktif, 404)
    C->>S: record / markCanceled / recordReplacement
    S->>S: DB::transaction, lockForUpdate baris faktur (dan faktur asal bila pengganti lintas amend, urut id), assertCanActOn
    S->>S: periksa syarat pada baris terkunci, validasi nomor (format, unik)
    S->>S: tulis riwayat + kolom tax_invoice_* (query builder, tanpa hook saving)
    S->>S: AuditableModelSaved
    C-->>U: redirect back + flash
```

### Service `App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService`

Satu service baru (folder `{Domain}/{Feature}`), dipanggil controller. `SalesInvoiceService` tidak dibebani tiga method tambahan.

- **`record(SalesInvoice, code, serial, date)`** (Requirement 1): kunci baris faktur; `assertCanActOn`; syarat: status pasca-persetujuan dan tidak `canceled` (konstanta status bersama dengan `TaxSummaryBuilder::POST_APPROVAL`, dipindah ke satu tempat), bukan retur, tidak ada baris riwayat `active` (bila ada: pesan "sudah tercatat", tanpa perubahan); tanggal dalam batas (zona `FiscalPeriodService::companyTimezone()`); nomor dinormalkan, format, unik; nilai dari `TaxInvoiceAmounts` dengan jatuhan jumlah item; PPN 0 hanya untuk `07`/`08`. Tulis baris riwayat `normal/active`, lalu kolom `tax_invoice_*` faktur.
- **`markCanceled(SalesInvoice, reason)`** (Requirement 4.1, 4.2): kunci; `assertCanActOn`; harus ada baris `active`; boleh walau faktur `canceled`. Baris → `canceled` dengan alasan dan pelaku; kolom `tax_invoice_*` faktur dikosongkan (null/0). Faktur yang dibatalkan sesudah itu bisa dicatat Faktur Pajak normal baru (Requirement 4.3).
- **`recordReplacement(SalesInvoice, code, serial, date, ?reason)`** (Requirement 4.4, 4.5):
  - Sasaran yang diganti: baris `active` faktur ini; bila tidak ada dan faktur ini hasil amend, baris `active` pada faktur di rantai `amended_from_id` (dicari naik ke akar; hanya faktur yang lebih awal di keluarga amend yang sama, yaitu akar dan revisi dengan id lebih kecil). Bila tidak ditemukan: 422. Bila lebih dari satu baris `active` ditemukan: 422 `ambiguous_target`, tidak menebak (keputusan tahap A butir 2, 12 Desember 2026).
  - Kunci kedua faktur dengan urutan id agar tidak deadlock. Cabang faktur asal diperiksa dengan `assertCanActOn` juga, dan pada izin "hanya milik sendiri" faktur asal harus dibuat pengguna ini (`assertTargetOwnership`, 422 `tax_invoice`; keputusan 13 Desember 2026) (faktur hasil amend satu cabang dengan asalnya karena amend menyalin `branch_id`; tetap diperiksa).
  - Faktur tempat pengganti dicatat harus memenuhi syarat status `record` (bukan dibatalkan, pasca-persetujuan, bukan retur).
  - Baris lama → `replaced`; baris baru `replacement/active` dengan `replaces_id`; kolom `tax_invoice_*` faktur ini = pengganti (nilai dihitung dari faktur ini); bila baris lama milik faktur asal, kolom faktur asal dikosongkan.
  - Batas tanggal berbeda dari `record` (U-FP-18, 14 Desember 2026): tidak sebelum tanggal Faktur Pajak yang diganti (`TaxInvoiceRules::assertReplacementDateWithinBounds`, memakai tanggal baris riwayat `old`) dan tidak sesudah hari ini. `SalesTaxInvoiceReplaceRequest::minimumDate()` mengambil batas bawah dari `replacementTarget()`; bila sasaran belum ada, tidak ada batas bawah di request dan service menolak dengan pesan keadaan.
- **Penulisan kolom faktur** lewat query builder (`SalesInvoice::query()->whereKey()->update([...])`), bukan `$model->update()`, supaya hook model tidak berjalan (saat spec ini ditulis, hook `saving` `Submitable` mengisi ulang `submitted_at`; sejak 30 Desember 2026 hanya diisi sekali). Akibatnya hook `saved` `LinkModel` (`HaveTransactionsSyncService`, `CommandSearchIndexService::syncFromModel`) tidak terpanggil; Task 1.2 memeriksa apakah keduanya membaca kolom Faktur Pajak dan bila ya memanggilnya manual (Risiko 2).
- **Audit**: `AuditableModelSaved($invoice, 'tax_invoice_recorded' | 'tax_invoice_canceled' | 'tax_invoice_replaced', $before, $after)` berisi kolom Faktur Pajak; pada pengganti lintas amend, faktur asal juga diberi audit.

### Rute, controller, request

Di grup yang sama dengan `Route::resourceDetail('salesInvoice', ...)`, semua `POST` (Requirement 2.8) dan bernama parameter `{salesInvoice}` (syarat `guardFinanceBranch` dan pemeriksaan hanya-milik-sendiri):

| Rute | Nama | Method controller | Request |
|---|---|---|---|
| `POST /salesInvoices/{salesInvoice}/tax-invoice` | `salesInvoices.taxInvoice.record` | `recordTaxInvoice` | `SalesTaxInvoiceRequest` (kode, nomor, tanggal) |
| `POST /salesInvoices/{salesInvoice}/tax-invoice/cancel` | `salesInvoices.taxInvoice.cancel` | `cancelTaxInvoice` | `TaxInvoiceCancelRequest` (alasan wajib, maks 1000) |
| `POST /salesInvoices/{salesInvoice}/tax-invoice/replace` | `salesInvoices.taxInvoice.replace` | `replaceTaxInvoice` | `SalesTaxInvoiceRequest` + alasan opsional |
| `POST /purchaseInvoices/{purchaseInvoice}/tax-invoice` | `purchaseInvoices.taxInvoice.record` | `recordTaxInvoice` | `PurchaseTaxInvoiceRequest` |

- `SalesInvoiceController::enforcePermission()`: ketiga method → `issue_tax_invoice`; `PurchaseInvoiceController::enforcePermission()`: `recordTaxInvoice` → `record_tax_invoice` (pola `JournalController`).
- `extraPermissions()`: tambah `issue_tax_invoice` (SalesInvoice) dan `record_tax_invoice` (PurchaseInvoice).
- Request turunan `FormRequest`, bukan `BaseFormRequest`. Nomor: `required|string|max:32|regex:/^[0-9.\-]+$/` sesudah `trim`; `TaxInvoiceRules::normalizeSerial()` lalu membuang semua non-digit (disimpan angka saja, 18 Desember 2026) dan `TaxInvoiceRules::whereSerialIs()` membandingkan dengan kolom tersimpan tanpa titik dan strip; kode: `Rule::in(TaxInvoiceSerialAllocator::TRANSACTION_CODES)` (hanya daftar kodenya yang dipakai; pindahkan konstanta ke tempat bersama bila diinginkan, tanpa mengubah alokator); tanggal: `date_format:Y-m-d` dan batas di `after()`.

### Props halaman detail Sales Invoice

`show()` menambah prop `taxInvoice` (closure):
- `active`, `history` (baris riwayat faktur ini, plus baris di rantai amend yang relevan untuk pengganti);
- `can_record`, `can_cancel`, `can_replace` (izin lewat helper privat `hasPermission()` seperti di `JournalController`, dan syarat; hanya petunjuk tampilan, server memeriksa ulang);
- `replace_target` (nomor yang akan diganti, bila `can_replace`);
- `default_date`, `min_date`, `max_date`, `transaction_codes`;
- `replace_min_date` (tanggal Faktur Pajak yang diganti, bila `can_replace`) dan `replace_default_date` (hari ini): batas dan bawaan tanggal mode `replace` (U-FP-18);
- `estimate` (DPP, PPN, mata uang, perkiraan rupiah dengan kurs faktur bila valas);
- `period_warning` (tanggal faktur sebelum bulan berjalan, untuk peringatan SPT).

## Faktur Pajak Masukan

`App\Services\Finances\TaxInvoice\PurchaseInvoiceTaxInvoiceService::record(PurchaseInvoice, code, serial, date)`: kunci, `assertCanActOn`, status pasca-persetujuan, bukan retur, belum batal; format dan keunikan terhadap `purchase_invoices.tax_invoice_serial_number` lain (termasuk soft-delete); tangkap `UniqueConstraintViolationException`; boleh dipanggil lagi untuk mengubah (U-FP-9); nilai dari `TaxInvoiceAmounts`; penulisan query builder; audit `tax_invoice_input_recorded` dengan sebelum/sesudah. Tanpa tabel riwayat (di luar cakupan). `recordTaxInvoice()` lama dibiarkan untuk tes.

Pembatalan Purchase Invoice (`PurchaseInvoiceService::cancel`) mengosongkan kolom Faktur Pajak sesudah semua pemeriksaan penolakan, dengan audit `tax_invoice_input_cleared` (U-FP-13).

## Pembatalan dan amend faktur

- `SalesInvoiceService::cancel()` tidak diubah: data Faktur Pajak dan baris riwayat `active` tetap. Dialog batal di frontend menampilkan pengingat Requirement 4.8 bila ada Faktur Pajak aktif.
- `amendExcludedColumns()` kedua model ditambah keenam kolom Faktur Pajak. Riwayat tidak disalin (relasi `HasMany` ke tabel riwayat tidak boleh ikut direplikasi oleh `Submitable::amend`, yang menyalin relasi `HasMany` yang ter-load: relasi riwayat tidak didaftarkan sebagai relasi yang di-load saat amend, atau dikecualikan; diuji di Task 1.5).
- Amend tidak membuat pengganti otomatis (Requirement 4.6).

## Layar

- `Finances/SalesInvoice/Show.jsx`: syarat menu Aksi diperluas dengan `can_record || can_cancel || can_replace`; tiga item menu.
- `resources/js/Pages/Finances/Components/TaxInvoice/`:
  - `TaxInvoiceDialog.jsx` (mode `record`, `replace`, `input` untuk masukan): kode, nomor, tanggal, alasan (pengganti), perkiraan nilai, nomor yang diganti, teks "nomor dan tanggal dari Coretax"; mode `replace` menambah keterangan "catat sesudah status Amended" dan peringatan kuning nomor pengganti (fungsi murni `replacementSerialWarnings.js`; hanya peringatan, tidak menghalangi simpan; U-FP-18).
  - `TaxInvoiceCancelDialog.jsx`: alasan wajib, teks "pembatalan dilakukan dan dikonfirmasi di Coretax; ERP hanya mencatat", peringatan SPT bila `period_warning`.
  - `TaxInvoicePanel.jsx`: Faktur Pajak aktif dan tabel riwayat.
- `Finances/PurchaseInvoice/Show.jsx`: menu "Catat/Ubah Faktur Pajak Masukan" dan panel.
- Daftar: kolom `tax_invoice_serial_number` sudah terdaftar; pakai saringan kosong/tidak kosong yang ada, atau kolom turunan bila tidak didukung (dicatat di tasks).
- Rekap Pajak: kunci teks baru di `lang/id|en/report.php` sebagai petunjuk dekat sebab `not_issued`; label sebab tidak diubah (dipakai ekspor, U-5-46).
- Teks layar dan pesan galat backend berada di satu tempat: `lang/id|en/finances/taxInvoice.php` (`errors`, `success`, `actions`, `fields`, `dialog`, `panel`, `kind`, `status`, `cancel_invoice_note`); disesuaikan dengan kenyataan implementasi 11 Desember 2026, bukan di `salesInvoice.php`/`purchaseInvoice.php`.
- `FormPage` mendapat prop `cancelNote` (node opsional) yang ditampilkan di dialog batal dokumen; `SalesInvoice/Show.jsx` mengisinya bila ada Faktur Pajak aktif (Requirement 4.8).
- Daftar (Task 3.3): memakai kolom `tax_invoice_serial_number`, `tax_invoice_date`, dan `tax_invoice_transaction_code` yang sudah terdaftar di `$fields` kedua model dan saringan kosong/tidak kosong yang sudah ada di `FilterItem2`; tidak ada kolom turunan baru.

## Tes

| Berkas | Isi |
|---|---|
| `tests/Feature/Finances/TaxInvoice/SalesTaxInvoiceRecordTest.php` | Requirement 1, 2, 3 lewat HTTP: berhasil; 403; hanya-milik-sendiri; 404 cabang lain; status (draft, menunggu, ditolak, dibatalkan, retur); sudah tercatat; format; nomor ganda (riwayat aktif/batal/diganti, faktur soft-delete, kolom data lama); alokator tidak dipanggil (`tax_invoice_serial_last_used` tetap, rentang kosong tidak menghalangi); PPN 0 dengan 01 ditolak dan 07 diterima; batas tanggal; `submitted_at`/`status`/`code` tetap; jurnal dan `general_ledgers` faktur sama sebelum/sesudah; audit; `returned` boleh |
| `tests/Feature/Finances/TaxInvoice/SalesTaxInvoiceCancelReplaceTest.php` | Tandai batal (alasan wajib, kolom kosong, riwayat `canceled`, nomor tidak bisa dicatat lagi, boleh pada faktur dibatalkan, catat normal baru sesudahnya); pengganti pada faktur yang sama; pengganti pada hasil amend (rantai dua tingkat, kolom faktur asal kosong, tautan dua arah); pengganti tanpa sasaran 422; izin dan cabang untuk kedua aksi; jurnal tidak berubah; hanya-milik-sendiri: rute cancel dan replace faktur buatan orang lain 403 tanpa data tertulis; pengganti lintas amend ditolak 422 bila sasaran buatan orang lain, berhasil bila sasaran buatan sendiri atau izin penuh; `can_replace` panel mengikuti aturan yang sama |
| `tests/Feature/Finances/TaxInvoice/TaxInvoiceAmendTest.php` | Amend faktur batal bernomor berhasil, tidak membawa kolom maupun riwayat, tidak membuat pengganti otomatis; Purchase Invoice juga; faktur asal tidak berubah sesudah diretur |
| `tests/Feature/Finances/TaxInvoice/PurchaseTaxInvoiceRecordTest.php` | Requirement 5 |
| `TaxSummaryReportTest` (tambah) | Faktur Pajak aktif dihitung terbit; sesudah ditandai batal dihitung "belum diterbitkan"; pengganti tetap pada masa tanggal faktur; teks petunjuk |
| `TaxInvoiceAssignmentTest`, `TaxSummaryPostingEngineTest` | Tetap hijau tanpa diubah |
| `.rtl.test.jsx`: `TaxInvoiceDialog`, `TaxInvoiceCancelDialog`, `TaxInvoicePanel`, tambahan `SalesInvoice/Show`, `PurchaseInvoice/Show` | Isian per mode, bawaan, perkiraan valas, nomor yang diganti, alasan wajib, peringatan SPT, riwayat, tampil/tidaknya menu menurut prop, galat isian |

Kunci baris tidak bisa diuji sungguhan di SQLite; yang diuji: pemeriksaan dilakukan pada baris yang dibaca ulang di dalam transaksi, dan pelanggaran unik diubah menjadi 422 (dengan menyisipkan nomor yang sama langsung ke tabel sebelum memanggil service).

## Risiko

1. **U-FP-18 ditutup 14 Desember 2026** (keputusan pemilik produk berdasarkan sumber sekunder; teks peraturan resmi tidak dibaca langsung). Bila akuntan kelak menyatakan lain, yang berubah hanya batas tanggal pengganti dan peringatan nomor (Task 9). **U-FP-19 ditutup 14 Desember 2026 (dibiarkan):** pengganti lintas amend pada faktur hasil amend bertanggal di bulan lain tercatat pada masa faktur hasil amend (Rekap memakai tanggal faktur); tidak diubah karena Rekap dibandingkan dengan jurnal menurut tanggal faktur yang sama, dan tanpa peringatan tambahan.
2. **Penulisan tanpa hook model** melewati hook `saved` `LinkModel`. Diperiksa 11 Desember 2026: tidak ada `observe`/`ObservedBy` untuk kedua faktur; indeks command-search memakai template judul (`resolveTemplateTitle`), bukan `$searchScope` (yang adalah pencarian `LIKE` saat query di `DataTable`). Belum dipastikan: isi template judul dan `HaveTransactionsSyncService`; Task 1.2 memeriksanya.
3. **Urutan kunci.** Pengganti lintas amend mengunci dua faktur; selalu urut id. Pemeriksaan ulang di review (Task 6).
4. **Data dua tempat** (kolom faktur dan riwayat) bisa tidak sinkron bila ada penulis lain. Penulisnya hanya service ini; jalur lama `assignTaxInvoice`/`recordTaxInvoice` sudah dihapus (18 Desember 2026, pemilik produk menyetujui), jadi tidak ada penulis kolom faktur lain. Review memeriksa tidak ada pemanggil baru.
5. **Izin baru** tidak otomatis dimiliki peran yang ada.

## Perbaikan hasil review akhir (13 Desember 2026)

Keputusan pemilik produk 13 Desember 2026: pengganti pada faktur hasil amend ditolak bila faktur sasaran dibuat orang lain dan izin `issue_tax_invoice` pengguna hanya milik sendiri (menggantikan pemeriksaan cabang saja untuk faktur sasaran di bagian "Alur"). `recordReplacement()` memanggil `assertTargetOwnership()` sesudah `assertBranch($target)`, memakai `FinancePermission::allows()` (mekanisme hanya-milik-sendiri yang sama dengan panel); galat 422 pada kunci `tax_invoice` (`finances/taxInvoice.errors.replace_target_not_own`). `TaxInvoicePanel` menyamakan syarat `can_replace`. Pembatalan (`markCanceled`) tidak terdampak karena sasarannya faktur yang dibuka (sudah dijaga izin rute); Purchase Invoice tidak punya pengganti.
