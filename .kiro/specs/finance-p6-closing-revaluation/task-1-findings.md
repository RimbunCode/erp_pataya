# Temuan Task 1: Verifikasi dan Kebijakan (Fase 6, putaran 1)

Dibuat pada 6 Desember 2026 oleh pelaksana putaran 1. Dokumen ini memuat hasil Task 1.1 sampai 1.4. Keputusan yang sudah
disetujui pemilik produk pada 4 Desember 2026 dicatat di `requirements.md`, `tasks.md`, dan decision log
(`docs/prd/finance-decision-log.md`); dokumen ini hanya merinci faktanya dan menandai hal yang masih menunggu keputusan.

## 1.1 Alur tanggal pembukuan setiap titik posting

Tanggal pembukuan = `journals.transaction_date` dan `general_ledgers.transaction_date`. Hari kalender dibaca dalam zona
waktu perusahaan (`CoreSetting.timezone`, bawaan `Asia/Jakarta`), yang juga menentukan periode fiskal dan laporan.

| Titik posting | Sumber tanggal sebelum putaran ini | Sesudah putaran ini | Catatan |
|---|---|---|---|
| Sales Invoice (approve) | `now()` saat approve (`SalesInvoiceService::onApproved`) | **Tanggal dokumen** (`bookingDate()`: pukul 12.00 pada hari `date` dokumen, zona perusahaan) | D-21. Berlaku juga untuk retur Sales Invoice (tanggal dokumen retur, bukan tanggal faktur asal). |
| Purchase Invoice (approve) | `now()` (`PurchaseInvoiceService::onApproved`) | **Tanggal dokumen** | D-21. Termasuk retur. |
| Pelepasan aset lewat Sales Invoice (`AssetSoldViaInvoice`) | `now()` (job pelepasan) | Tanggal dokumen invoice; akumulasi penyusutan sampai tanggal itu | Satu tanggal untuk jurnal invoice, pelepasan, dan pengecekan peran withholding. Approve ditolak bila aset punya penyusutan terposting sesudah tanggal faktur (putaran perbaikan r2, 6 Desember 2026), supaya tidak ada akumulasi tertinggal pada aset terjual. |
| Ulangi posting dari halaman Status Posting (Purchase Invoice) | `now()` | Tanggal dokumen | Agar ulangan tidak pindah periode. Ulangi posting Sales Invoice memang belum didukung `GlPostingStatusController` (di luar scope). |
| Payment Entry | `date ?? now()` | Tidak berubah | Sudah memakai tanggal dokumen. |
| Alokasi pembayaran, selisih kurs terealisasi, nota kredit retur | yang terlambat dari `now()`, tanggal pembayaran, dan tanggal dokumen (`latestDate`) | Tidak berubah | Pelunasan terjadi saat dialokasikan, jadi jurnalnya jatuh pada hari alokasi (keputusan Fase 4). |
| Delivery Note, Purchase Receipt, Stock Entry | `now()` saat approve | **Tanggal dokumen** (12 Desember 2026, Task 11.1) | Penahanan "tunggu akuntan" dicabut pemilik produk karena produksi kosong. Pendapatan (Sales Invoice) dan harga pokok (Delivery Note) mengikuti tanggal dokumennya masing-masing. `StockLedgerEntry` Purchase Receipt dan Stock Entry tetap `now()`. |
| Depresiasi aset | `now()` (perintah `PostAssetDepreciationCommand` mengirim `now()`, bukan `schedule_date`) | **`schedule_date`** (12 Desember 2026, Task 11.2) | Jadwal pada periode tertutup dikejar ke awal periode terbuka pertama (catch-up, penanda pada keterangan jurnal); tanpa periode terbuka dilewati dengan peringatan. |
| Scrap aset, penyesuaian nilai aset | `now()` | **Tanggal dokumen** (tanggal pelepasan; `date` penyesuaian), 12 Desember 2026, Task 11.2 | Menolak periode tertutup sebelum efek apa pun. |
| Journal Voucher | tanggal voucher | Tidak berubah | Sekarang memakai `assertCanPost()` pada pra-pemeriksaan, sama dengan `JournalService`. |
| Jurnal pembalik | `date ?? now()` | Tidak berubah | Mengikuti Fase 1 Req. 5.5. |

### Dampak D-21 pada pihak lain

- **Kurs.** Kurs invoice sudah dipilih dari tanggal dokumen (`DocumentExchangeRateResolver`), jadi tanggal jurnal kini
  selaras dengan tanggal kurs. Sebelumnya jurnal bertanggal approve, kursnya bertanggal dokumen. Pemilih kurs yang sama juga
  dipakai Payment Entry (`PaymentEntryService`, `PaymentRateOverride::check`, `PaymentSettlementPreview`): hari kurs
  Payment Entry dini hari (00.00 sampai 06.59 WIB) kini mengikuti hari zona waktu perusahaan, sehingga kurs tersimpan
  dapat terbaca berbeda saat dokumennya diedit.
- **Pajak.** Versi aturan pajak sudah dipilih dari tanggal dokumen (`assertStoredVersionsCurrent`) dan masa pajak Rekap
  Pajak memakai tanggal faktur (U-5-40). Sekarang jurnal, versi aturan, dan masa pajak membaca hari yang sama.
  Draft invoice lama berjam dini hari tepat pada tanggal mulai berlaku sebuah versi aturan dapat ditolak saat approve
  (`StaleTaxRuleVersionException`) karena versi tersimpan memakai hari UTC lama (jarang).
  `tax_invoice_date` (tanggal Faktur Pajak) tetap `now()` saat nomor faktur diberikan (`assignTaxInvoice`): tidak
  diubah di Fase 6; pertanyaannya ditutup 11 Desember 2026 di spek `finance-tax-invoice-issue` (U-FP-3).
- **Laporan Fase 5.** Neraca Saldo, Buku Besar, Laba Rugi, Neraca, dan Arus Kas membaca `transaction_date` jurnal,
  jadi faktur bertanggal September yang disetujui Oktober kini muncul di September (data lama tidak dibukukan ulang
  dan tetap pada tanggal approve-nya). Umur piutang/utang (`asOf`) membaca tanggal jurnal/dokumen yang sama.
- **Cutover pajak dan diskon.** Pembanding setting `finance_tax_split_from.*` dan `finance_discount_split_from.*` kini
  memakai tanggal dokumen; faktur bertanggal sebelum cutover yang disetujui sesudahnya memakai bentuk lama. Itu
  konsekuensi langsung D-21 dan tidak diubah.
- **Tes.** Tes karakterisasi `SalesInvoicePostingTest` dan `PurchaseInvoicePostingTest` mengunci "tanggal jurnal =
  `now()` saat approve" (F-19). Perilaku itulah yang diubah D-21, jadi harapannya diubah menjadi tanggal dokumen dengan
  alasan tertulis di tesnya; asersi lain tidak dilonggarkan.

### Penolakan saat approve

Bila `finance_enforce_fiscal_period` aktif, approve ditolak sebelum efek apa pun (`ValidationException` pada kolom
`date`) bila tanggal dokumen jatuh pada periode `hard_closed`, periode `soft_closed` (kecuali pengguna memegang
`post_in_soft_closed`), atau tidak ada periode yang mencakupnya. Bila penegakan nonaktif (bawaan), tidak ada yang berubah
selain tanggal jurnalnya.

### Kasus yang diterapkan secara konservatif

- **Tanggal mendatang.** Dokumen bertanggal setelah hari ini dibukukan pada tanggal itu bila periodenya ada dan terbuka.
  Bila periodenya belum dibuat dan penegakan aktif, approve ditolak (pesan: buat periodenya atau ubah tanggal dokumen).
- **Mode antrean (diputuskan 6 Desember 2026).** Posting GL bawaan berjalan inline di dalam transaksi approve. Pada
  mode antrean, event posting Sales/Purchase Invoice dan pelepasan aset membawa id pengguna yang meng-approve dan
  listener menjalankan posting sebagai pengguna itu, sehingga izin `post_in_soft_closed` diperiksa ulang dari database
  atas pengguna tersebut saat job berjalan. Approver tanpa izin tetap ditolak pada periode soft close, dan hard close
  tidak pernah dilonggarkan. Pengguna nonaktif, terhapus, atau tidak ada dianggap tanpa pengguna (putaran perbaikan r2).
- **Retry.** Ulangan posting Purchase Invoice memakai tanggal dokumen yang sama dengan posting pertama dan dijalankan
  sebagai pengguna yang menekan ulang (pengguna approve asal tidak tersimpan); ia sendiri harus memegang izin.
- **Hari dokumen.** Hari kurs dan versi aturan pajak kini dibaca dari hari dokumen dalam zona waktu perusahaan
  (`FiscalPeriodService::documentDay()`), sama dengan hari jurnal: dokumen pukul 00.30 WIB tanggal 1 memakai kurs dan
  versi pajak tanggal 1.

### Tugas lanjutan dan pertanyaan terbuka

Pelepasan aset lewat invoice ikut tanggal dokumen (keputusan 6 Desember 2026). **Titik posting lain dikerjakan 12 Desember 2026
(`tasks.md`, Task 11, pemilik produk menyetujui; penahanan "tunggu akuntan" dicabut karena produksi kosong).** Daftar di
bawah dipertahankan sebagai riwayat:

1. Delivery Note, Purchase Receipt, dan Stock Entry. Selama belum diubah, pendapatan (invoice) dan harga pokok
   (Delivery Note) dapat jatuh pada bulan berbeda untuk barang yang dikirim dan ditagih di sekitar pergantian bulan.
2. Depresiasi pada `schedule_date` (perintah saat ini memakai `now()`), scrap, dan penyesuaian nilai aset.
3. ~~Masih terbuka: apakah `tax_invoice_date` (tanggal Faktur Pajak) tetap saat nomor faktur diberikan atau mengikuti
   tanggal faktur.~~ Ditutup 11 Desember 2026 (spek `finance-tax-invoice-issue`, U-FP-3).

## 1.2 Audit akun mata uang asing dan jejak `foreign_*`

Basis data dev tidak dapat diakses dari sesi ini (tanpa `.env` repo utama), jadi audit **belum dijalankan**. Kueri di
bawah siap dijalankan di staging oleh pemilik produk atau akuntan; ganti `:base` dengan kode mata uang dasar
(`core_settings.default_currency_id`) dan `:si`, `:pi`, `:pe` dengan nama kelas penuh pada kolom `referenceable_type`.

```sql
-- A. Akun bermata uang asing dan kelengkapan jejak foreign_* pada barisnya
SELECT a.account_number, a.account_name, a.account_type, a.currency_code,
       COUNT(gl.id) AS total_lines,
       SUM(CASE WHEN gl.foreign_currency_code IS NULL THEN 1 ELSE 0 END) AS lines_without_foreign,
       SUM(gl.debit - gl.credit) AS base_balance,
       SUM(COALESCE(gl.foreign_debit, 0) - COALESCE(gl.foreign_credit, 0)) AS foreign_balance
FROM accounts a
LEFT JOIN general_ledgers gl ON gl.account_id = a.id AND gl.deleted_at IS NULL
WHERE a.currency_code IS NOT NULL AND a.currency_code <> :base AND a.is_group = 0
GROUP BY a.id, a.account_number, a.account_name, a.account_type, a.currency_code
ORDER BY a.account_number;

-- B. Baris piutang/utang valas tanpa jumlah asing (invoice bermata uang asing, baris berpihak ketiga)
SELECT 'sales_invoice' AS doc, COUNT(*) AS lines_without_foreign
FROM general_ledgers gl JOIN sales_invoices d ON d.id = gl.referenceable_id AND gl.referenceable_type = :si
WHERE gl.deleted_at IS NULL AND gl.partyable_id IS NOT NULL AND d.currency_code <> :base AND gl.foreign_currency_code IS NULL
UNION ALL
SELECT 'purchase_invoice', COUNT(*)
FROM general_ledgers gl JOIN purchase_invoices d ON d.id = gl.referenceable_id AND gl.referenceable_type = :pi
WHERE gl.deleted_at IS NULL AND gl.partyable_id IS NOT NULL AND d.currency_code <> :base AND gl.foreign_currency_code IS NULL;

-- C. Baris kas/bank pada jurnal Payment Entry valas tanpa jumlah asing (prasyarat U-7-8 Fase 4)
SELECT a.account_number, a.account_name, pe.currency_code, COUNT(*) AS lines_without_foreign
FROM general_ledgers gl
JOIN payment_entries pe ON pe.id = gl.referenceable_id AND gl.referenceable_type = :pe
JOIN accounts a ON a.id = gl.account_id
WHERE gl.deleted_at IS NULL AND pe.currency_code <> :base AND gl.foreign_currency_code IS NULL
  AND a.account_type IN ('cash', 'bank')
GROUP BY a.id, a.account_number, a.account_name, pe.currency_code;
```

Cara membaca hasil: akun pada kueri A dengan `lines_without_foreign` > 0 tidak dapat direvaluasi karena saldo asingnya
tidak lengkap; revaluasi hanya mencakup pos yang jejaknya lengkap dan melaporkan sisanya (catatan di `tasks.md`).
Kueri B menunjukkan piutang/utang valas yang jumlah asingnya hilang; kueri C menunjukkan jurnal pelunasan valas yang
baris kas/banknya belum membawa jumlah asing. Perlakuan baris yang sudah terlanjur dijurnal tanpa jumlah asing
diputuskan bersama pemilik produk sebelum Task 6 (sudah dicatat sebagai prasyarat di `requirements.md`).

## 1.3 Pemetaan `retained_earnings` dan `unrealized_fx_*`

- **Akun "Laba" pada seeder** (`AccountSeeder`, nomor 3200, di bawah Equity) adalah akun **grup** tanpa anak. Akun grup
  ditolak `JournalService` ("Group accounts cannot be posted to"), jadi akun itu tidak dapat menjadi akun laba ditahan
  apa adanya. Tidak ada akun ekuitas non-grup bawaan yang bernama laba ditahan atau laba tahun berjalan.
- **D-24 (disetujui 4 Desember 2026):** operator atau akuntan memilih akun laba ditahan di pemetaan sebelum tutup tahun;
  sistem tidak menebak. Tindak lanjut praktis: akuntan membuat satu akun ekuitas non-grup (mis. di bawah "Laba") lalu
  memetakannya ke peran `retained_earnings` di Posting Profile.
- **`unrealized_fx_gain` dan `unrealized_fx_loss`:** tidak ada akun bawaan. Akuntan membuat dua akun (untung dan rugi
  selisih kurs belum terealisasi) dan memetakannya. Pemetaan akun COA nyata tetap dikonfirmasi akuntan nanti.
- **Perintah `finance:init-posting-profile`** kini memuat bagian "peran penutupan periode": peran yang belum
  dipetakan pada profil aktif, serta daftar akun ekuitas non-grup tanpa tipe khusus sebagai bahan pilihan (bukan usulan). Peran ini tidak
  pernah dipetakan otomatis.

## 1.4 Mekanisme notifikasi in-app untuk pembukaan kembali

- Mekanisme yang ada: kelas `Notification` Laravel di `app/Notifications` yang dikirim lewat
  `App\Services\Core\Notification\NotifyUser::send()`; kanal `database` dan `broadcast` dikirim sinkron (ikon lonceng
  langsung berubah), kanal `mail` ditunda lewat job. Contoh pemakai: `ApprovalPendingNotification`,
  `DocumentSubmittedNotification`, `TodoAutoClosedNotification`.
- Dipakai untuk Fase 6: `PeriodReopenedNotification` (kanal `database` dan `broadcast`, tanpa email; terjemahan
  `notification.period_reopened`). Penerima: pengguna (yang belum dihapus; status akun tidak disaring, sama dengan notifikasi persetujuan yang ada) yang memegang `close_period` (bukan hanya-pembuat) lewat
  peran yang tidak dinonaktifkan. Dikirim sesudah transaksi pembukaan selesai; kegagalan pengiriman dilaporkan ke log
  dan tidak membatalkan pembukaan.
