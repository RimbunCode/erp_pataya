# Requirements Document

## Introduction

Fase 6 (terakhir) dari program **Finance Engine** (lihat `docs/prd/finance-engine-prd.md`). Fase ini menambahkan **penutupan periode** yang dapat dipercaya: siklus status periode (`open` → `soft_closed` → `hard_closed`) dengan penegakan di `JournalService`, daftar pemeriksaan pra-penutupan, **revaluasi unrealized FX** dengan pembalikan otomatis, **jurnal penutup tahun buku** ke laba ditahan, dan pembukaan kembali yang terkontrol dan teraudit.

Kondisi nyata yang membentuk fase ini (diverifikasi di kode):

- **Tanggal pembukuan = waktu approve (keadaan sebelum D-21).** Posting invoice memakai `now()` sebagai `transaction_date` (`SalesInvoiceService` ~327, `PurchaseInvoiceService` ~351), bukan `sales_invoices.date` / tanggal invoice (F-19). Faktur tanggal 30 September yang disetujui 2 Oktober masuk ke periode Oktober di ledger. Penutupan periode hanya bermakna bila kebijakan tanggal pembukuan jelas. **D-21 diputuskan 4 Desember 2026 (pemilik produk menyetujui): tanggal pembukuan = tanggal dokumen; diterapkan pada Sales Invoice, Purchase Invoice (termasuk retur), dan pelepasan aset lewat Sales Invoice (lihat Requirement 9 dan `task-1-findings.md`).** Payment Entry memakai `date ?? now()`. Depresiasi, scrap, penyesuaian aset, Delivery Note, Purchase Receipt, dan Stock Entry tetap memakai `now()` (perintah depresiasi mengirim `now()`, bukan `schedule_date`); perubahannya menjadi tugas lanjutan (Requirement 9.5).
- Fase 1 hanya menyediakan status periode `open`/`closed` dan penegakan di balik setting `finance_enforce_fiscal_period`; belum ada checklist, jurnal penutup, atau revaluasi.
- Posting GL asinkron (D-1): jurnal dapat tertinggal dari dokumen. D-1 opsi B mensyaratkan penutupan **diblokir** selama ada posting `pending`/`failed`.
- `accounts.currency_code` ada (akun bermata uang asing), jurnal piutang/utang valas membawa `foreign_*` dan kurs (Fase 4), dan `FxEngine` menyediakan kurs bertipe `closing`.
- Seeder COA memiliki akun ekuitas "Laba" (nomor 3200), tetapi akun itu **grup** tanpa anak sehingga tidak dapat diposting dan bukan kandidat laba ditahan (Task 1.3); peran `retained_earnings` ditambahkan di Fase 6 Task 2.4 dan dipetakan operator atau akuntan (D-24), tidak pernah ditebak sistem.
- Laporan (Fase 5) sudah menampilkan *Laba Berjalan* virtual untuk tahun yang belum ditutup dan harus tetap benar setelah penutupan.

**Prasyarat:** Fase 1 (periode, reversal), Fase 4 (kurs, party ledger, selisih kurs terealisasi), Fase 5 (TB, Neraca, rekonsiliasi proyeksi dan sub-ledger). Keputusan **D-21**, **D-22**, **D-23**, dan **D-24** sudah diputuskan pemilik produk pada 4 Desember 2026 (lihat "Keputusan" di bagian akhir dan decision log); Q-P6-1, Q-P6-2, dan Q-P6-3 juga sudah dijawab.

**Prasyarat dari Fase 4 (keputusan 4 Desember 2026, pemilik produk menyetujui: U-7-8):** baris kas/bank pada jurnal pelunasan valas (`payment_settlement`, dan jurnal pembayaran Fase 2) belum mengisi `foreign_*`, karena spek Fase 4 hanya mewajibkannya pada baris piutang/utang. Hal ini SHALL dibahas dan diputuskan lagi sebelum revaluasi akun kas/bank valas (Requirement 4.2b) dikerjakan, termasuk perlakuan baris yang sudah terlanjur dijurnal tanpa jumlah asing.

**Di luar scope:**
- Konsolidasi, minoritas, eliminasi antar-entitas.
- Revaluasi aset non-moneter (persediaan, aset tetap) dan impairment; hanya pos **moneter** mata uang asing.
- Akrual/penangguhan otomatis (prepaid/accrued), alokasi biaya.
- Pembekuan data dokumen operasional (stok, PO) di luar jurnal; hanya jurnal yang dikunci.
- Rekonsiliasi bank dan pelaporan resmi regulator.

## Glossary

- **Soft close**: periode tertutup untuk pengguna biasa; hanya pengguna ber-izin khusus yang dapat memposting (dicatat).
- **Hard close**: tidak ada posting sama sekali; satu-satunya jalan adalah membuka kembali.
- **Checklist pra-penutupan**: kumpulan pemeriksaan bersifat *blocking* (harus lulus) atau *warning* (dapat di-override dengan alasan).
- **Revaluasi unrealized FX**: penyesuaian akhir periode atas saldo moneter valas ke kurs `closing`, diakui ke akun selisih kurs *belum terealisasi* dan dibalik otomatis di periode berikutnya.
- **Jurnal penutup (closing entry)**: jurnal tahun buku yang menolkan akun laba rugi ke laba ditahan; ditandai `is_closing`.
- **Posting key penutupan**: kunci idempotensi `fiscal_year:{id}:closing` / `fx_revaluation:{id}`.

## Requirements

### Requirement 1: Siklus status periode

**User Story:** Sebagai pemilik keuangan, saya ingin periode yang dapat ditutup bertahap dan dibuka kembali dengan kontrol, so that angka yang sudah dilaporkan tidak berubah diam-diam.

#### Acceptance Criteria

1. THE status periode SHALL diperluas menjadi `open`, `soft_closed`, `hard_closed`; migrasi data mengubah status `closed` dari Fase 1 menjadi `hard_closed`.
2. THE transisi yang diizinkan SHALL: `open → soft_closed`, `soft_closed → hard_closed`, `soft_closed → open`, `hard_closed → soft_closed` (pembukaan kembali, Requirement 7); transisi lain ditolak.
3. THE sistem SHALL menyimpan `soft_closed_at/by`, `hard_closed_at/by`, `reopened_at/by`, `reopen_reason` pada `fiscal_periods`, dan setiap transisi dicatat ke tabel riwayat `fiscal_period_transitions` (`from`, `to`, `user`, `reason`, `checklist_run_id`, waktu).
4. THE `JournalService::post()` SHALL memanggil `FiscalPeriodService::assertCanPost(date, ?user, draft)`: periode `open` → diizinkan; `soft_closed` → diizinkan hanya bagi pengguna terautentikasi ber-izin `post_in_soft_closed` dan jurnal ditandai `posted_in_soft_closed = true`; `hard_closed` → selalu ditolak (`ClosedPeriodException`).
5. THE posting tanpa pengguna terautentikasi (job/queue, perintah terjadwal) pada periode `soft_closed` atau `hard_closed` SHALL ditolak, kecuali draft menandai `allowSoftClosed` secara eksplisit (hanya dipakai oleh layanan penutupan dan revaluasi milik fase ini).
6. THE penegakan SHALL aktif hanya bila `finance_enforce_fiscal_period` = true. **Diputuskan 6 Desember 2026 (pemilik produk menyetujui; menggantikan syarat lama "aksi soft/hard close pertama mensyaratkan setting aktif"):** soft close tetap diizinkan walau penegakan nonaktif, supaya perilaku tutup periode Fase 1 dan perilaku produksi tidak berubah; halaman Tutup Periode (Task 5) menampilkan banner yang menjelaskan konsekuensinya (Requirement 3.2) dan dapat menawarkan pengaktifan dengan konfirmasi.
7. THE transisi SHALL memerlukan izin `close_period` (soft/hard) dan `reopen_period` (pembukaan kembali); hard close memerlukan `close_period` DAN `hard_close_period` sekaligus (diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: pilihan paling ketat, hard close sulit dibatalkan). Izin dibaca dari peran pengguna di database dan harus bukan izin hanya-pembuat; pelaku tanpa pengguna (job, perintah) tidak dapat bertransisi.
8. THE `reversal` jurnal (Fase 1) pada periode tertutup SHALL mengikuti Fase 1 Req. 5.5 (tanggal pembalik pada periode terbuka); aturan ini tidak diubah.
9. THE izin `close_period`, `hard_close_period`, `reopen_period`, `post_in_soft_closed`, dan `override_close_warning` SHALL diberikan manual lewat peran, tidak otomatis (D-22, 4 Desember 2026). Diputuskan 6 Desember 2026 (pemilik produk menyetujui): hanya peran berprofil `full` (System Manager) yang memperolehnya otomatis dari seeder, mengikuti perilaku `extraPermissions` yang ada; peran operator, approval, dan read-only tidak. Alasan: administrator sistem memang memegang semua izin, peran lain tetap diberi manual.
10. THE transisi SHALL berurutan antarperiode dalam tahun fiskal yang sama (D-23, 4 Desember 2026; setting `finance_close_sequential`, bawaan true): menutup (soft atau hard) menuntut semua periode sebelumnya tidak lagi `open`; membuka kembali dimulai dari periode terakhir (periode setelahnya tidak boleh `hard_closed`, dan untuk membuka penuh ke `open` tidak boleh tertutup sama sekali). Diputuskan 6 Desember 2026 (pemilik produk menyetujui): berlaku per tahun fiskal; urutan lintas tahun ditangani penutupan tahun (Task 8). Alasan: urutan lintas tahun memaksa seluruh riwayat ditutup lebih dulu. Mengubah setting `close_sequential` atau `finance_enforce_fiscal_period` (dari halaman Pengaturan Keuangan maupun dari halaman Periode Fiskal) memerlukan izin `close_period` dari peran di database selain izin `write` pada setting keuangan; pemeriksaan hanya berlaku bila nilainya benar-benar berubah, dan tanpa izin itu hasilnya 403 (diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: pengaturan keuangan biasa tidak boleh melemahkan kontrol penutupan; `close_sequential` pada keputusan pagi hari yang sama, `enforce_fiscal_period` disamakan pada putaran perbaikan r2).
11. THE penanda `journals.posted_in_soft_closed` dan `posted_in_reopened_period` SHALL mencerminkan keadaan periode saat jurnal diposting (periode `soft_closed`; periode yang `reopened_at`-nya terisi), baik penegakan aktif maupun tidak, termasuk jurnal layanan penutupan dengan `allowSoftClosed` (diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: jejak audit tetap benar walau penegakan dimatikan).

### Requirement 2: Pemeriksaan pra-penutupan (checklist)

**User Story:** Sebagai akuntan, saya ingin sistem memeriksa kesiapan sebelum menutup, so that periode tidak ditutup dengan data yang belum lengkap.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan kerangka `PeriodCloseCheck` (kontrak: `key`, `severity` `blocking`/`warning`, `run(FiscalPeriod): CheckResult`) dan `PeriodCloseService::runChecks(period)` yang menyimpan hasil pada `period_close_runs` + `period_close_run_items`. **Putaran 3 (Task 4):** terpasang di `app/Services/Finances/Closing`; daftar check ada di `config/finance.php` (`closing.checks`, kunci harus unik); check hanya membaca (satu-satunya tulisan adalah putaran dan itemnya); check yang melempar galat dicatat gagal (blocking `fail`, warning `warn`) dengan pesan umum, galatnya hanya ke log; blocking yang menghasilkan `warn` dinormalkan menjadi `fail` dan warning yang menghasilkan `fail` menjadi `warn`.
2. THE pemeriksaan **blocking** minimal: (a) tidak ada `GlPostingStatus` `pending`/`failed` sama sekali, dari periode mana pun (D-1 opsi B; diputuskan 7 Desember 2026, pemilik produk menyetujui; alasan: antrean tidak menyimpan tanggal pembukuan dokumennya, dan dokumen yang jurnalnya tertinggal membuat saldo belum lengkap; antrean baru sesudah putaran membuat putaran kedaluwarsa, Requirement 2.7); (b) semua jurnal periode seimbang (rekonsiliasi ledger Fase 1); (c) Trial Balance seimbang sampai akhir periode; (d) rekonsiliasi proyeksi saldo hijau (Fase 5); (e) rekonsiliasi sub-ledger AR/AP hijau pada akhir periode (Fase 4); (f) semua jadwal depresiasi aset dengan `schedule_date` ≤ akhir periode telah selesai diproses: antrean `posted` atau `skipped` (`pending`/`failed` atau tanpa antrean = belum), dengan jadwal yang sudah dihapus serta aset yang sudah terjual habis atau terlepas penuh lewat penjualan/disposal terposting dilewati, sama dengan perintah `assets:post-depreciation` (diputuskan 7 Desember 2026, pemilik produk menyetujui; alasan: periode tidak boleh macet karena aset yang sudah terjual, sedangkan perintah posting memang tidak menyusutkannya lagi); (g) revaluasi unrealized FX periode sudah diposting bila ada saldo valas (Requirement 4); (h) periode sebelumnya dalam tahun fiskal yang sama sudah `soft_closed` atau lebih (D-23: berurutan, disetujui 4 Desember 2026; berlaku selama setting `finance_close_sequential` aktif).
3. THE pemeriksaan **warning** minimal: (i) dokumen belum disetujui (status `draft` atau `need_approval`) bertanggal dalam periode (jenis dokumen dapat dikonfigurasi; pesannya netral: hanya jumlah dokumen belum disetujui, tanpa janji jurnalnya jatuh di periode mana; benar sampai Task 11); (j) pajak `unclassified` dipakai pada invoice periode; (k) selisih stok: saldo akun `stock` dengan nilai stock ledger [opsional `*`, bergantung ketersediaan nilai valuasi; **belum dibuat di Task 4**, lihat U-6-17]; (l) jurnal `legacy_unbalanced` dalam periode.
4. THE hasil SHALL berstatus `pass`/`warn`/`fail` per pemeriksaan dengan detail dan tautan ke daftar penyebab (mis. halaman monitoring posting, daftar dokumen draft). **Putaran 3 (usulan U-6-15):** detail hanya memuat hitungan dan id contoh (tidak pernah kode dokumen, nama pihak, atau jumlah) dan tautan berupa nama rute; izin dan batas cabang ditegakkan oleh halaman tujuan, jadi hasil tidak membocorkan data lintas cabang atau izin. Status putaran: `fail` bila ada blocking gagal; `warn` bila masih ada warning yang belum di-override; selain itu `pass`.
5. THE `hard_close` SHALL ditolak bila ada pemeriksaan blocking `fail` pada run terbaru; pemeriksaan blocking TIDAK dapat di-override. Diputuskan 6 Desember 2026 (pemilik produk menyetujui): `FiscalPeriodService::hardClose()` menolak bila tidak ada putaran pemeriksaan terbaru yang selesai, tidak kedaluwarsa, dan tidak `fail` (gagal tertutup). **Putaran 3:** kerangka putaran sudah diisi (Task 4), jadi hard close lewat service kini dapat berhasil pada putaran yang lulus; gerbang juga menolak putaran yang statusnya menyimpang dari itemnya (ada item blocking yang tidak lulus walau status putaran bukan `fail`). Gerbang juga mewajibkan SETIAP kunci check blocking yang terdaftar sekarang memiliki item `pass` pada putaran itu (putaran dari daftar check yang lebih lama, tanpa item, atau tanpa check blocking terdaftar ditolak; `runChecks()` sendiri menolak bila tidak ada check blocking terdaftar). Warning yang belum di-override tidak menahan hard close (keputusan 7 Desember 2026, pemilik produk menyetujui; alasan: override adalah pengakuan tercatat dan Requirement 2.5 hanya menyebut blocking). Hard close tetap belum punya rute atau tombol (Task 5).
6. THE pemeriksaan warning SHALL dapat di-override dengan alasan wajib dan izin `override_close_warning`; override tercatat di `period_close_run_items`. **Putaran 3:** `PeriodCloseService::overrideWarning(period, runId, checkKey, actor, reason)` membaca izin dari peran di database (bukan hanya-pembuat; peran nonaktif tidak dihitung), menolak alasan kosong atau lebih dari 1000 karakter, dan memverifikasi id dari pemanggil di server: putaran harus milik periode itu, putaran terbaru, dan belum kedaluwarsa; hanya item warning berstatus `warn` (blocking dan item lulus ditolak), dan hanya selama periode belum `hard_closed` (hasilnya terkunci sampai dibuka kembali dan diperiksa ulang). Idempoten, tercatat ke log audit (`close_warning_overridden`), dan status putaran dihitung ulang (semua warning di-override menjadikan putaran `pass`; status asli item tetap `warn`).
7. THE run SHALL kedaluwarsa bila ada jurnal baru pada periode setelah run (hasil lama tidak boleh dipakai untuk menutup); run baru diwajibkan. **Putaran 3 (usulan U-6-16, diperbarui 7 Desember 2026):** jurnal periode = jurnal berperiode fiskal itu atau bertanggal dalam rentangnya (jurnal tanpa penegakan dapat tidak berperiode); "baru" = `posted_at` atau `updated_at` (mis. di-void) sesudah putaran dimulai; antrean posting GL `pending`/`failed` yang dibuat sesudah putaran juga membuatnya kedaluwarsa (keputusan 7 Desember 2026); periode yang tidak ditemukan dianggap kedaluwarsa (gagal tertutup). `runChecks()` mengunci singkat baris periode (`lockForUpdate`, dalam transaksi) sebelum mencatat `started_at`, sehingga posting yang sedang berjalan (memegang kunci bersama) selesai lebih dulu. Batas sisa: tanpa penegakan periode posting tidak mengunci periode, jadi pengamannya hanya margin satu detik pada `started_at` (jurnal yang diposting kurang dari satu detik sebelum putaran ikut membuatnya kedaluwarsa dan pemeriksaan perlu diulang). Pembacanya satu: `FiscalPeriodService::hasLedgerActivitySince()` (empat query `EXISTS` jurnal terpisah tanpa OR lintas kolom, masing-masing memindai jurnal satu periode lewat indeks cakupan `fiscal_period_id` atau `transaction_date`; kolom `posted_at`/`updated_at` sendiri tidak berindeks). Celah sisa (diputuskan 7 Desember 2026, pemilik produk menyetujui, kode tidak diubah): antrean `pending`/`failed` yang dibuat sebelum `started_at` tetapi baru di-commit sesudahnya tidak terdeteksi sebagai antrean baru; dicatat sebagai batas sisa U-6-16.
8. THE soft close SHALL mensyaratkan run terbaru tanpa blocking `fail`, kecuali pemeriksaan (g) dan (h) yang boleh ditunda hingga hard close (D-22: tutup bertahap, soft close lalu hard close; disetujui 4 Desember 2026). **Keputusan 7 Desember 2026 (pemilik produk menyetujui; U-6-13):** gerbang ini dipasang bersama Task 5, bukan Task 4: tanpa tombol "Jalankan pemeriksaan" di halaman Tutup Periode, gerbang akan membuat tombol Tutup yang ada tidak dapat dipakai sama sekali. Sampai itu soft close tidak digerbang checklist. Bahan gerbangnya sudah ada: `PeriodCloseService::blockingFailures($run, forSoftClose: true)` (kunci yang ditunda ada di `config/finance.php: closing.deferrable_for_soft_close`).
9. THE perintah `finance:run-close-checks {period}` (id atau nama periode; `--json` untuk keluaran terstruktur) SHALL menjalankan putaran, mencetak hasilnya, dan keluar non-nol bila ada pemeriksaan blocking gagal; periode yang tidak ditemukan atau namanya ambigu ditolak tanpa menyimpan putaran (Requirement 8.3); keluaran `--json` yang tidak dapat dikodekan menghasilkan galat dan kode keluar non-nol (putarannya tetap tersimpan).
10. THE `SubledgerCheck` SHALL membaca keadaan sekarang (hanya saldo buku besar yang per tanggal akhir periode; dokumen, alokasi, dan retur selalu keadaan sekarang, aturan rekonsiliasi Fase 4) sehingga pelanggaran di periode lain ikut menahan; itu disengaja (gagal tertutup, M-8). Definisi "saldo valas" `FxRevaluationPostedCheck` harus diselaraskan dengan `FxRevaluationService::preview()` pada Task 6 (M-9).
11. THE jenis dokumen `PendingDocumentsCheck` bertipe DATE (`asset_value_adjustment`, tidak pada daftar bawaan) SHALL dibandingkan dengan tanggal awal dan akhir periode, bukan batas datetime zona penyimpanan (di zona waktu negatif batas datetime membuang hari pertama periode); semua check yang menyaring `transaction_date` memakai rentang zona perusahaan (`FiscalPeriodService::storageRange()`).
12. **Catatan untuk Task 5:** controller pemeriksaan SHALL membatasi frekuensi (throttle) dan mengunci per periode (mis. kunci cache atau `lockForUpdate` pada baris periode) agar dua putaran berat tidak berjalan bersamaan, dan memanggil `runChecks()` di luar transaksi lain (kunci periode singkat di dalamnya tertahan bila ada transaksi luar); tautan ke daftar penyebab belum ada rutenya untuk `balance_projection` (perbaikannya perintah `finance:rebuild-balances`), `depreciation_posted`, `fx_revaluation_posted`, dan `revaluation_reversal_pending` dan perlu disediakan Task 5 atau Task 6.

### Requirement 3: Antarmuka penutupan periode

#### Acceptance Criteria

1. THE sistem SHALL menyediakan halaman **Tutup Periode**: daftar periode dengan status, tombol Jalankan Pemeriksaan, hasil checklist (pass/warn/fail, detail, tautan), tombol Soft Close / Hard Close / Buka Kembali (sesuai izin dan status), dan riwayat transisi.
2. THE halaman SHALL menampilkan banner bila `finance_enforce_fiscal_period` belum aktif dan menjelaskan konsekuensinya.
3. THE aksi dengan dampak (hard close, buka kembali) SHALL meminta konfirmasi dan alasan.
4. THE halaman jurnal (Fase 1) SHALL menampilkan penanda "diposting saat soft close" bila berlaku.
5. THE kunci terjemahan `lang/id` & `lang/en` (`LocaleKeysTest` hijau); komponen React baru memiliki `.rtl.test.jsx`.

### Requirement 4: Revaluasi unrealized FX

**User Story:** Sebagai akuntan, saya ingin saldo valas dinilai ulang ke kurs penutup di akhir periode, so that neraca mencerminkan nilai wajar dan laba rugi kurs belum terealisasi terlihat.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `FxRevaluationService` dengan `preview(period, rateType = closing)` dan `post(period, ...)`; `preview` tidak menulis apa pun dan menampilkan baris rinci. Revaluasi dijalankan per bulan secara manual, bukan terjadwal (Q-P6-1, disetujui pemilik produk 4 Desember 2026).
2. THE cakupan pos moneter SHALL (Q-P6-2, disetujui 4 Desember 2026: hanya piutang, utang, dan kas/bank valas; uang muka dan pinjaman valas belum dicakup, dan jurnal revaluasi otomatis dibalik di awal periode berikutnya): (a) saldo piutang/utang valas per pihak dan per dokumen (open items dengan jumlah asing dan kurs asal dari ledger); (b) saldo akun kas/bank bermata uang asing (`accounts.currency_code` ≠ mata uang dasar), dengan saldo asing berasal dari kolom `foreign_*` baris jurnal; akun tanpa jejak `foreign_*` dilaporkan sebagai tidak dapat direvaluasi (bukan diabaikan).
3. THE kurs SHALL berasal dari `FxEngine` bertipe `closing` pada tanggal akhir periode; bila kurs tidak ada → `NoExchangeRateException` dan preview menampilkan daftar mata uang tanpa kurs. Kurs `closing` diisi operator di halaman Kurs beserta sumbernya (mis. BI); sistem tidak mengambilnya otomatis (Q-P6-1, disetujui 4 Desember 2026).
4. FOR tiap pos, THE penyesuaian = (saldo asing × kurs closing, dibulatkan) − saldo dasar tercatat saat ini (termasuk revaluasi periode sebelumnya yang sudah dibalik); selisih positif/negatif diakui ke `unrealized_fx_gain` / `unrealized_fx_loss` dengan tanda mengikuti sisi aset/kewajiban.
5. THE jurnal revaluasi SHALL satu per periode per cakupan: baris pada akun kontrol (dengan `party` dan referensi dokumen untuk piutang/utang agar sub-ledger tetap sejalan), baris pada akun kas/bank terkait, dan lawan pada `unrealized_fx_*`; `is_revaluation = true`, `postingKey = fx_revaluation:{period}:{scope}`; seimbang.
6. THE jurnal revaluasi SHALL otomatis dibalik pada hari pertama periode berikutnya (jurnal pembalik terjadwal memakai `JournalReversalService` dengan `allowSoftClosed` bila periode tujuan `open`); `fx_revaluations.status` bergerak `posted → reversed`.
7. IF periode berikutnya belum ada atau tidak `open`, THEN THE sistem SHALL menolak posting revaluasi dengan pesan jelas (atau membuat periode berikutnya bila tahun fiskal belum tersedia dan pengguna ber-izin).
8. THE sistem SHALL mendukung revaluasi ulang periode yang sama hanya setelah revaluasi sebelumnya dibalik/dibatalkan; revaluasi ganda ditolak.
9. THE `PartyLedgerService.balance` SHALL memperlakukan baris revaluasi sebagai penyesuaian nilai dasar (tidak mengubah jumlah asing) sehingga rekonsiliasi sub-ledger (Fase 4) tetap hijau; Aging menampilkan kolom "Penyesuaian revaluasi".
10. THE peran `unrealized_fx_gain` dan `unrealized_fx_loss` SHALL ditambahkan ke katalog `AccountRole` dan dipetakan di Posting Profile.

### Requirement 5: Penanganan hasil revaluasi pada laporan dan realized FX

#### Acceptance Criteria

1. THE Laba Rugi SHALL menampilkan `unrealized_fx_*` pada bagian terpisah ("Selisih kurs belum terealisasi") sehingga dapat dibedakan dari realized FX.
2. THE pelunasan valas sesudah revaluasi dan pembalikannya SHALL menghasilkan realized FX terhadap kurs invoice asal (Fase 4), karena revaluasi telah dibalik; test golden SHALL membuktikan total (unrealized + realized) lintas dua periode sama dengan selisih kurs ekonomi sebenarnya.
3. THE laporan SHALL tetap benar bila revaluasi periode ke-n belum dibalik (periode berjalan) dan setelah dibalik.

### Requirement 6: Penutupan tahun buku

**User Story:** Sebagai akuntan, saya ingin menutup tahun buku sehingga laba/rugi tahun itu pindah ke laba ditahan, so that tahun berikutnya dimulai dengan akun laba rugi nol.

#### Acceptance Criteria

1. THE sistem SHALL menyediakan `YearEndClosingService::preview(FiscalYear)` dan `close(FiscalYear)`; `preview` menampilkan setiap akun laba rugi yang akan dinolkan dan laba bersih yang dipindahkan. Tidak ada periode penyesuaian ke-13 (Q-P6-3, disetujui pemilik produk 4 Desember 2026): jurnal koreksi pasca-tutup dibuat dengan membuka kembali periode lewat Requirement 7.
2. THE prasyarat `close`: seluruh periode tahun itu minimal `soft_closed` dan pemeriksaan pra-penutupan periode terakhir lulus; revaluasi periode terakhir telah diposting (dan pembaliknya akan jatuh ke tahun berikutnya).
3. THE jurnal penutup SHALL: untuk setiap akun `report_type = profit_and_loss` dengan saldo tahun ≠ 0, satu baris yang menolkannya; selisih bersih dicatat pada akun peran `retained_earnings`; `is_closing = true`; tanggal = hari terakhir tahun fiskal; `postingKey = fiscal_year:{id}:closing`; melewati `JournalService` dengan `allowSoftClosed`.
4. THE jurnal penutup SHALL dihitung dari saldo akun laba rugi **tahun fiskal itu saja** (tidak termasuk tahun lain), dan mengecualikan jurnal penutup sebelumnya.
5. THE `close` SHALL idempoten: pemanggilan kedua mengembalikan jurnal yang ada tanpa membuat baru.
6. WHEN jurnal penutup diposting, THE tahun fiskal SHALL berstatus `closed` dan seluruh periodenya `hard_closed` dalam satu transaksi; kegagalan membatalkan semuanya.
7. THE laporan Laba Rugi, Trial Balance mutasi, dan KPI laba SHALL, secara default, **mengecualikan** jurnal `is_closing` agar laba tahun tertutup tetap terlihat; Neraca dan saldo SHALL menyertakannya. Opsi filter "sertakan jurnal penutup" tersedia.
8. THE Neraca setelah penutupan SHALL tetap seimbang dan baris Laba Berjalan/Laba Ditahan Belum Ditutup (Fase 5) SHALL hilang untuk tahun yang sudah ditutup (nol), digantikan saldo `retained_earnings`.
9. THE peran `retained_earnings` SHALL ditambahkan ke `AccountRole` (sudah, Task 2.4) dan dipetakan di Posting Profile ke akun ekuitas yang dipilih operator atau akuntan sebelum tutup tahun; sistem tidak menebak (D-24, disetujui 4 Desember 2026); penutupan tanpa pemetaan ditolak. Akun "Laba" pada seeder adalah akun grup dan tidak dapat dipakai apa adanya (Task 1.3).
10. THE Laba Rugi (Fase 5) SHALL mengecualikan jurnal `is_closing` dari isinya, dan pemeriksaan konsistensinya SHALL mampu menangkap kegagalan pengecualian itu: pembanding `pl_earnings` (`LedgerEarnings`) mengecualikan `is_closing` secara mandiri, tidak lewat query yang sama dengan isi laporan, atau ada pemeriksaan lain yang gagal bila baris jurnal penutup masuk ke Laba Rugi. Bila opsi "sertakan jurnal penutup" dipilih, isi dan pembanding mengikuti pilihan itu. (Syarat dari review Fase 5, 5 Desember 2026: tanpa pengecualian, laba tahun yang ditutup terbaca nol, dan pemeriksaan Fase 5 tetap lulus karena isi dan pembandingnya membaca baris yang sama.) Syarat yang sama berlaku untuk Arus Kas (Fase 5): jurnal `is_closing` SHALL dikecualikan dari laba bersih dan dari perubahan akun ekuitas penampungnya, termasuk pada pembanding `cf_net_profit` (syarat dari Fase 5 putaran 4, berlaku; disetujui pemilik produk 5 Desember 2026 lewat pertanyaan langsung. Alasan: tanpa pengecualian, laba bersih dan perubahan akun ekuitas pada Arus Kas tahun yang ditutup salah dibaca).

### Requirement 7: Pembukaan kembali terkontrol

**User Story:** Sebagai pemilik keuangan, saya ingin membuka periode yang sudah ditutup hanya dengan alasan dan jejak, so that koreksi sah tetap mungkin tanpa mengorbankan integritas.

#### Acceptance Criteria

1. THE pembukaan kembali SHALL memerlukan izin `reopen_period`, alasan wajib, dan tercatat di `fiscal_period_transitions`.
2. IF tahun fiskal periode tersebut telah ditutup (ada jurnal penutup), THEN THE sistem SHALL mensyaratkan pembalikan jurnal penutup terlebih dulu (`YearEndClosingService::reopen`), lalu pembukaan periode dari yang terakhir ke yang terawal.
3. THE pembukaan SHALL ditolak bila periode setelahnya berstatus `hard_closed` kecuali dibuka berurutan dari yang terakhir (D-23, disetujui 4 Desember 2026; lihat juga Requirement 1.10).
4. WHEN periode `hard_closed` dibuka kembali, THE statusnya SHALL menjadi `soft_closed` (bukan `open`), dan `open` memerlukan transisi eksplisit berikutnya.
5. THE jurnal yang diposting pada periode yang pernah dibuka kembali SHALL ditandai (`posted_in_reopened_period`) untuk kebutuhan audit.
6. THE sistem SHALL memberi tahu (notifikasi in-app ke pemegang izin `close_period`) saat periode dibuka kembali.

### Requirement 8: Konsistensi dan keamanan operasi

#### Acceptance Criteria

1. THE operasi penutupan, revaluasi, dan penutupan tahun SHALL berjalan dalam transaksi atomik dengan penguncian periode (`lockForUpdate` pada baris `fiscal_periods`/`fiscal_years`) sehingga dua operator tidak dapat menutup/membuka bersamaan.
2. THE operasi SHALL bersifat idempoten dan tahan terhadap pengulangan (posting key).
3. THE operasi berat (revaluasi, penutupan tahun, checklist besar) SHALL dapat dijalankan sebagai job yang melaporkan progres, atau sinkron pada skala kecil; hasil dan galat terlihat di UI.
4. THE sistem SHALL mencatat semua aksi ke log audit aplikasi.
5. THE characterization Fase 0 dan test Fase 1–5 SHALL tetap hijau; penegakan periode bernilai default `false` sehingga perilaku produksi tidak berubah sampai diaktifkan.

### Requirement 9: Kebijakan tanggal pembukuan (DIPUTUSKAN: D-21)

**User Story:** Sebagai akuntan, saya ingin tahu apakah faktur bertanggal September yang disetujui Oktober dibukukan di September atau Oktober, so that penutupan periode sesuai praktik.

**Keputusan D-21 (4 Desember 2026, pemilik produk menyetujui lewat pertanyaan langsung):** tanggal pembukuan = tanggal dokumen, bukan tanggal approve. Alasan singkat: sejalan dengan praktik akuntansi, dan versi aturan pajak serta kurs invoice sudah memakai tanggal dokumen. Pilihan "tetap tanggal approve" ditolak.

#### Acceptance Criteria

1. THE `transaction_date` posting Sales Invoice, Purchase Invoice (termasuk retur), dan jurnal pelepasan aset lewat Sales Invoice SHALL memakai tanggal dokumen (`date`): pukul 12.00 pada hari dokumen dalam zona waktu perusahaan (`FiscalPeriodService::bookingDate()`; diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: hari kalender UTC dan hari perusahaan tetap sama), sehingga hari jurnal, periode, kurs, versi aturan pajak, dan masa pajak membaca hari yang sama. Hari dokumen dibaca satu pintu lewat `FiscalPeriodService::documentDay()` (zona waktu perusahaan): dokumen pukul 00.30 WIB tanggal 1 memakai kurs dan versi pajak tanggal 1. Satu tanggal itu dipakai untuk jurnal invoice, event pelepasan aset (`AssetSoldViaInvoice`, termasuk akumulasi penyusutan sampai tanggal itu; lihat kriteria 7 untuk aset yang sudah punya penyusutan terposting sesudah tanggal itu), pemeriksaan peran withholding, dan ulangan posting dari halaman Status Posting.
2. WHEN `finance_enforce_fiscal_period` aktif, THE approve dokumen bertanggal pada periode `hard_closed`, periode `soft_closed` (kecuali pengguna memegang `post_in_soft_closed`), atau tanpa periode yang mencakupnya SHALL ditolak sebelum efek apa pun dengan pesan yang jelas (`ValidationException` pada `date`); `JournalService` tetap penjaga terakhir. Data historis tidak dibukukan ulang. Dokumen pada periode yang tidak ada ditolak saat approve bila penegakan aktif (diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: jurnalnya pasti ditolak juga, lebih baik dengan pesan yang jelas).
3. Pemeriksaan warning (m) "tanggal pembukuan berbeda dari tanggal dokumen" tidak diperlukan karena D-21 memilih tanggal dokumen; `PostingDateMismatchCheck` (Task 4.3) tidak dibuat.
4. THE keputusan D-21 SHALL dicatat di decision log sebelum `finance_enforce_fiscal_period` diaktifkan di produksi. **Sudah dicatat 6 Desember 2026.** Pengaktifan produksi tetap menunggu periode historis terisi dan satu siklus tutup bulan berhasil di staging (`tasks.md`, Catatan).
5. **Cakupan (diputuskan 6 Desember 2026, pemilik produk menyetujui):** pelepasan aset lewat invoice ikut tanggal dokumen sekarang; sisanya adalah tugas lanjutan (lihat `tasks.md`, Task 11) dan tetap tanggal approve sampai akuntan melihat dampaknya ke harga pokok: Delivery Note, Purchase Receipt, Stock Entry, depresiasi (perintah memakai `now()`, bukan `schedule_date`), scrap, dan penyesuaian nilai aset. Risikonya, selama itu, pendapatan dan harga pokok sebuah penjualan dapat jatuh pada bulan berbeda di sekitar pergantian bulan. Alokasi pembayaran dan nota kredit memakai tanggal terlambat dari `now()` dan tanggal dokumen (keputusan Fase 4, tidak berubah).
6. **Mode antrean (diputuskan 6 Desember 2026, pemilik produk menyetujui; menggantikan U-6-10 yang lama):** event posting Sales/Purchase Invoice dan pelepasan aset membawa id pengguna yang meng-approve (`approvedById`); listener antrean menjalankan posting sebagai pengguna itu (`PostingActor::runAs`) dan `assertCanPost()` memeriksa ulang izin `post_in_soft_closed` dari database atas pengguna tersebut saat job berjalan; keadaan login worker dikembalikan sesudahnya. Approver berizin lolos, approver tanpa izin atau tanpa pengguna ditolak pada periode soft close, dan hard close tidak pernah dilonggarkan. Pengguna yang tidak ada, sudah dihapus, atau berstatus nonaktif (`FormStatus::INACTIVE`) pada saat job berjalan diperlakukan sebagai tanpa pengguna (diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: pengguna nonaktif tidak boleh meminjamkan izinnya kepada job yang berjalan sesudah ia dinonaktifkan). Event yang diserialisasi sebelum properti `approvedById` ada dibaca sebagai tanpa pengguna, bukan galat. Ulangan dari halaman Status Posting membawa pengguna yang menekan ulang (bukan pengguna approve asal, yang tidak tersimpan; konsisten dengan model izin: yang bertindak yang diperiksa) dan ia sendiri harus memegang izin. **Kasus tepi lain (konservatif):** dokumen bertanggal mendatang dibukukan pada tanggal itu bila periodenya ada dan terbuka; bila periodenya belum dibuat dan penegakan aktif, approve ditolak.
7. **Penjualan aset sesudah penyusutan terposting (diputuskan 6 Desember 2026, pemilik produk menyetujui):** WHEN Sales Invoice yang menjual aset (bukan retur) di-approve dan aset itu punya jadwal penyusutan **terposting** bertanggal sesudah tanggal pembukuan invoice, THE approve SHALL ditolak sebelum efek apa pun (`ValidationException` pada `date`, pesan en dan id: gunakan tanggal faktur yang sama atau sesudah penyusutan terakhir, atau batalkan penyusutan itu dahulu). Pemeriksaan ada di titik approve (`SalesInvoiceService::onApproved`, sebelum efek samping, sama seperti pra-pemeriksaan periode) sehingga berlaku juga pada mode antrean; listener pelepasan (`PostAssetDisposalGainLoss`) memegang pemeriksaan yang sama sebagai penjaga terakhir untuk penyusutan yang terposting sesudah approve. Alasan: akumulasi di jurnal pelepasan hanya sampai tanggal faktur, sehingga jadwal terposting sesudahnya akan meninggalkan saldo akumulasi penyusutan pada aset yang sudah terjual. Jadwal sampai dan pada tanggal faktur lolos; jadwal yang belum terposting tidak menghalangi (dihentikan bila aset terlepas penuh).

### Requirement 10: Non-fungsional

#### Acceptance Criteria

1. THE checklist periode dengan ≥1 juta baris jurnal SHALL selesai ≤ 60 detik (komponen berat memakai proyeksi Fase 5).
2. THE tabel/model baru SHALL mendeklarasikan kolom eksplisit di migration dan diuji terhadap `initPermissions()` (F-12); izin: `FiscalPeriod` (`close_period`, `hard_close_period`, `reopen_period`, `post_in_soft_closed`, `override_close_warning`), `FxRevaluation` (`select`, `read`, `post`), `YearEndClosing` (`close`, `reopen`). Putaran 1: `FiscalPeriod` dan `FxRevaluation` selesai; tabel riwayat, putaran pemeriksaan, item, dan baris revaluasi memakai model biasa tanpa `DataTable` (pola `PostingProfileAccount`); `YearEndClosing` tidak punya tabel dan izinnya ditambahkan bersama Task 8 (diputuskan 6 Desember 2026, pemilik produk menyetujui; alasan: tabel pendukung tidak perlu entri izin sendiri, dan lookup generiknya dijaga lewat izin induk).
3. THE seluruh migration aditif dengan `down()`; migrasi status `closed → hard_closed` reversible.
4. THE seluruh perubahan perilaku (penegakan) SHALL dapat dimatikan lewat setting tanpa deploy.

## Keputusan dan Pertanyaan

### Sudah diputuskan (4 Desember 2026, pemilik produk menyetujui lewat pertanyaan langsung)

| ID | Keputusan | Alasan singkat | Dampak pada spek |
|---|---|---|---|
| D-21 | Tanggal pembukuan = tanggal dokumen; periode tertutup menolak approve dokumen bertanggal di periode itu (pesan jelas); data lama tidak dibukukan ulang | Sejalan praktik akuntansi; pajak dan kurs sudah memakai tanggal dokumen | Requirement 9, Task 1.1; diterapkan pada Sales Invoice dan Purchase Invoice |
| D-22 | Tutup bertahap: soft close lalu hard close; periode dapat dibuka kembali dengan alasan wajib; izin `close_period`, `hard_close_period`, `reopen_period`, `post_in_soft_closed` diberikan manual lewat peran, tidak otomatis | Kontrol dan jejak; pemilik produk mengatur siapa yang berwenang | Requirement 1, 2.8, 7 |
| D-23 | Periode ditutup berurutan (tidak boleh melompati periode sebelumnya yang masih terbuka); buka kembali dari yang terakhir | Mencegah angka lama berubah di bawah periode yang sudah ditutup | Requirement 1.10, 2.2(h), 7.3; setting `finance_close_sequential` |
| D-24 | Akun laba ditahan (`retained_earnings`) dipilih operator atau akuntan di pemetaan sebelum tutup tahun; sistem tidak menebak | Pemetaan COA nyata bergantung akuntan; akun "Laba" seeder adalah akun grup | Requirement 6.9, Task 1.3 |
| Q-P6-1 | Revaluasi per bulan, dijalankan manual; kurs closing diisi di halaman Kurs beserta sumbernya (mis. BI) | Sederhana dan dapat diaudit | Requirement 4.1 dan 4.3 |
| Q-P6-2 | Cakupan: piutang, utang, kas/bank valas; uang muka dan pinjaman valas belum; jurnal revaluasi otomatis dibalik di awal periode berikutnya | Cakupan awal yang kecil dan jelas | Requirement 4.2 dan 4.6 |
| Q-P6-3 | Tidak ada periode penyesuaian ke-13 | Koreksi pasca-tutup lewat pembukaan kembali berjejak | Requirement 6.1 |

### Diputuskan 6 Desember 2026 (pemilik produk menyetujui lewat pertanyaan langsung; sebelumnya usulan U-6-n)

| ID | Keputusan | Alasan singkat | Dampak pada spek |
|---|---|---|---|
| U-6-1 | Soft close tetap boleh walau `finance_enforce_fiscal_period` nonaktif; banner di halaman Tutup Periode (Task 5) | Perilaku produksi tidak berubah | Requirement 1.6 diubah |
| U-6-2 | Hard close memerlukan `close_period` dan `hard_close_period` sekaligus | Pilihan paling ketat | Requirement 1.7 |
| U-6-3 | Urutan D-23 per tahun fiskal | Tidak memaksa seluruh riwayat ditutup lebih dulu | Requirement 1.10 |
| U-6-4 | Pelepasan aset lewat invoice ikut tanggal dokumen sekarang; Delivery Note, Purchase Receipt, Stock Entry, depresiasi, scrap, dan penyesuaian aset tetap tanggal approve sebagai tugas lanjutan (tunggu akuntan melihat dampak ke harga pokok) | Jurnal pelepasan harus searah dengan jurnal invoicenya; sisanya butuh telaah akuntan | Requirement 9.1 dan 9.5; `tasks.md` Task 11 |
| U-6-5 | Izin penutupan otomatis hanya ke profil `full` (System Manager) | Administrator memegang semua izin; peran lain manual | Requirement 1.9 |
| U-6-6 | Tanggal pembukuan = pukul 12.00 pada hari dokumen (zona waktu perusahaan) | Hari kalender sama di zona perusahaan dan UTC | Requirement 9.1 |
| U-6-7 | Hard close ditolak tanpa putaran pemeriksaan terbaru yang selesai, segar, dan tidak `fail` | Gagal tertutup sampai Task 4 | Requirement 2.5 |
| U-6-8 | Penanda `posted_in_*` mencerminkan periode saat posting, juga tanpa penegakan | Jejak audit tetap benar | Requirement 1.11 |
| U-6-9 | Dokumen pada periode yang tidak ada ditolak saat approve bila penegakan aktif | Pesan jelas, jurnal pasti ditolak juga | Requirement 9.2 |
| U-6-10 (diganti) | Pada mode antrean, event posting membawa pengguna yang meng-approve dan job memeriksa ulang izin `post_in_soft_closed` atas pengguna itu; ulangan dari Status Posting membawa pengguna yang menekan ulang | Job antrean tidak punya pengguna login, sehingga izin approver yang sah tidak terlihat | Requirement 9.6 |
| U-6-11 | Tabel pendukung memakai model biasa dengan penjaga lookup lewat izin induk; izin `YearEndClosing` menyusul di Task 8 | Tidak perlu entri izin sendiri | Requirement 10.2 |
| Hari kurs dan versi pajak | Hari kurs dan versi aturan pajak dokumen dibaca dari hari dokumen dalam zona waktu perusahaan (`documentDay()`), sama dengan hari jurnal dan periode | Satu hari yang sama untuk jurnal, periode, kurs, versi pajak, dan masa pajak | Requirement 9.1 |
| Setting `close_sequential` dan `enforce_fiscal_period` | Mengubah salah satu setting ini (dari Pengaturan Keuangan atau halaman Periode Fiskal) memerlukan izin `close_period` dari peran selain `write` pada setting keuangan, hanya bila nilainya berubah; `enforce_fiscal_period` disamakan pada putaran perbaikan r2 | Setting ini melonggarkan kontrol penutupan; pengaturan keuangan biasa tidak boleh melemahkannya | Requirement 1.10 |
| Penjualan aset sesudah penyusutan terposting | Approve Sales Invoice yang menjual aset ditolak bila aset punya jadwal penyusutan terposting bertanggal sesudah tanggal pembukuan invoice (putaran perbaikan r2) | Tidak meninggalkan saldo akumulasi penyusutan pada aset terjual | Requirement 9.7 |
| Pengguna nonaktif pada job antrean | Pengguna berstatus `INACTIVE`, dihapus, atau tidak ada diperlakukan sebagai tanpa pengguna oleh `PostingActor` (putaran perbaikan r2) | Pengguna nonaktif tidak meminjamkan izinnya kepada job yang berjalan sesudahnya | Requirement 9.6 |

### Diputuskan 7 Desember 2026 (pemilik produk menyetujui lewat pertanyaan langsung; sebelumnya usulan putaran 3)

| ID | Keputusan | Alasan singkat | Dampak pada spek |
|---|---|---|---|
| U-6-12 | Neraca Saldo blocking (`TrialBalanceCheck`) dibaca tanpa jurnal `legacy_unbalanced`; jurnal itu hanya warning (`LegacyUnbalancedCheck`). Batas kumulatif (M-7): saldo dibaca kumulatif sampai akhir periode, sedangkan peringatannya hanya untuk jurnal bertanggal dalam periode itu, sehingga selisih jurnal lama dari periode terdahulu tidak muncul lagi pada putaran berikutnya | Blocking tidak dapat di-override dan jurnal lama tidak dapat diubah: bila ikut dihitung, penutupan terhenti tanpa jalan keluar | Requirement 2.2(c), 2.3(l) |
| U-6-13 | Gerbang soft close (Requirement 2.8) dipasang bersama Task 5, bukan Task 4 | Tanpa tombol pemeriksaan di UI, gerbang membuat tombol Tutup yang dipakai produksi tidak dapat dipakai | Requirement 2.8, `tasks.md` Task 5 |
| U-6-14 | Override warning bersifat pengakuan tercatat; hard close hanya ditahan check blocking (warning yang belum di-override tidak menahan) | Mengikuti Requirement 2.5; override mengubah status putaran dari `warn` menjadi `pass` | Requirement 2.5, 2.6 |
| U-6-19 | Jenis dokumen bawaan `PendingDocumentsCheck` (setting null): Sales Invoice, Purchase Invoice, Payment Entry, Delivery Note, Purchase Receipt, Stock Entry; daftar kosong = tidak ada yang diperiksa; belum disetujui = `draft` atau `need_approval` (bukan `submitted`); pesan netral tanpa janji periode jurnal | Dokumen yang memposting GL saat disetujui; tanggal pembukuan baru mengikuti tanggal dokumen untuk Sales/Purchase Invoice, jenis lain menunggu Task 11 | Requirement 2.3(i) |
| Antrean posting | `PostingQueueCheck`: semua `GlPostingStatus` `pending`/`failed` menahan, tanpa batas tanggal; antrean baru sesudah putaran membuat putaran kedaluwarsa | Antrean tidak menyimpan tanggal pembukuan dokumennya | Requirement 2.2(a), 2.7 |
| Override pada hard close | Override ditolak bila periode sudah `hard_closed` | Hasil terkunci sampai dibuka kembali dan diperiksa ulang | Requirement 2.6 |

### Usulan belum disetujui (putaran 3, Task 4; dipilih opsi paling aman/gagal-tertutup, menunggu pemilik produk)

| ID | Usulan | Alasan singkat | Dampak pada spek |
|---|---|---|---|
| U-6-15 | Detail hasil hanya hitungan dan id contoh; tautan berupa nama rute | Hasil dapat dibaca pengguna dengan izin atau cabang lebih sempit daripada pelaku pemeriksaan | Requirement 2.4 |
| U-6-16 | Kedaluwarsa putaran: jurnal periode = berperiode itu atau bertanggal dalam rentangnya; "baru" = diposting atau berubah (`updated_at`) sesudah putaran dimulai, atau antrean `pending`/`failed` baru (diputuskan 7 Desember 2026); `runChecks()` mengunci singkat baris periode sebelum `started_at`; margin satu detik. Batas sisa (disetujui 7 Desember 2026): tanpa penegakan periode posting tidak mengunci periode, jadi hanya margin itu yang melindungi; antrean yang dibuat sebelum `started_at` tetapi di-commit sesudahnya tidak terdeteksi sebagai antrean baru | Void jurnal mengubah saldo tanpa jurnal baru; jurnal tanpa periode tetap terhitung | Requirement 2.7 |
| U-6-17 | `StockValuationCheck` (warning opsional, Requirement 2.3k) belum dibuat | Butuh pemetaan akun `stock` per cabang dan nilai stock ledger per tanggal (kolom `double`); tugas opsional `*` | Requirement 2.3(k) |
| U-6-18 | `FxRevaluationPostedCheck` menggagalkan periode yang punya saldo valas (jumlah asing bersih per akun dan mata uang tidak nol pada baris `foreign_*`) sampai revaluasi diposting; sebelum Task 6 periode seperti itu tidak dapat lulus. Baris kas/bank valas tanpa `foreign_*` belum terdeteksi (prasyarat U-7-8) | Gagal tertutup; tidak ada revaluasi berarti saldo valas belum dinilai | Requirement 2.2(g) |

### Masih terbuka

- Tanggal Faktur Pajak (`tax_invoice_date`): tetap saat nomor faktur diberikan atau mengikuti tanggal faktur (menunggu pemilik produk).

### Catatan rilis (perubahan perilaku produksi)

- Tombol "Tutup" pada halaman Periode Fiskal kini berarti soft close; "Buka Kembali" wajib alasan. Menutup bulan menolak bila bulan sebelumnya di tahun fiskal yang sama masih terbuka (`finance_close_sequential` bawaan true).
- Semua periode yang sudah ditutup di Fase 1 menjadi `hard_closed` lewat migrasi. Membukanya kembali dua langkah (hard ke soft, lalu soft ke terbuka), masing-masing dengan alasan. Karena hard close memerlukan putaran pemeriksaan dari Task 4, periode hasil migrasi yang dibuka kembali belum dapat di-hard-close lagi sampai Task 4 selesai.
- Peran System Manager (profil `full`) otomatis memegang `post_in_soft_closed` setelah `initPermissions` dan `AdministratorSeeder` dijalankan; peran lain tidak. Sebelum itu tidak ada yang dapat memposting ke periode soft close.
- Jurnal Sales Invoice, Purchase Invoice, dan pelepasan aset lewat invoice jatuh pada tanggal dokumen; data lama tidak dibukukan ulang. Kurs dan versi aturan pajak dibaca dari hari dokumen dalam zona waktu perusahaan.
- `DocumentExchangeRateResolver` juga dipakai Payment Entry (`PaymentEntryService`, `PaymentRateOverride::check`, `PaymentSettlementPreview`): hari kurs Payment Entry yang berjam dini hari (00.00 sampai 06.59 WIB) kini mengikuti hari zona waktu perusahaan, bukan hari UTC; kurs yang tersimpan pada dokumen seperti itu dapat terbaca berbeda saat dokumennya diedit.
- Draft Sales/Purchase Invoice lama yang berjam dini hari tepat pada tanggal mulai berlaku sebuah versi aturan pajak dapat ditolak saat approve (`StaleTaxRuleVersionException`), karena versi yang tersimpan dipilih dengan hari UTC lama; kasus ini jarang terjadi.
- Approve Sales Invoice yang menjual aset kini ditolak bila aset punya penyusutan terposting bertanggal sesudah tanggal faktur; gunakan tanggal faktur yang sudah melewati penyusutan terakhir atau batalkan penyusutan itu dahulu.
- Pengguna nonaktif diperlakukan sebagai tanpa pengguna oleh job posting antrean; mengubah `finance_enforce_fiscal_period` (juga dari halaman Periode Fiskal) memerlukan izin `close_period`, dan tombol penegakan pada halaman Periode Fiskal kini hanya aktif bagi yang memegang izin `write` setting dan `close_period`.
- Putaran 3 (Task 4): perintah baru `finance:run-close-checks {period}`; log audit mendapat aksi `close_checks_run` dan `close_warning_overridden`; hard close lewat service kini dapat berhasil pada putaran pemeriksaan yang lulus (tanpa rute atau tombol sampai Task 5). Periode dengan saldo valas belum dapat lulus pemeriksaan revaluasi sebelum Task 6 (U-6-18). Antrean posting GL yang `pending`/`failed` dari periode mana pun menahan semua periode sampai selesai (7 Desember 2026).
- Prasyarat deploy: jalankan migration, lalu `initPermissions` dan `AdministratorSeeder`. `finance_enforce_fiscal_period` tetap `false` secara bawaan.
