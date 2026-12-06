# Requirements Document

## Introduction

Fase 5 dari 7 fase program **Finance Engine** (lihat `docs/prd/finance-engine-prd.md`). Fase ini menjadikan ledger (journal lines) sumber **semua** laporan keuangan: Trial Balance, Buku Besar (GL detail), Laba Rugi, Neraca, Arus Kas, AR/AP Aging, dan Rekap Pajak. Saldo akun yang saat ini disimpan sebagai angka mutable (`accounts.balance_amount`, dimutasi langsung oleh `StockEntryService` — F-09) digantikan oleh **proyeksi turunan** `account_balances` yang dapat dibangun ulang dan direkonsiliasi.

Kondisi nyata yang membentuk fase ini (diverifikasi di kode):

- Infrastruktur laporan sudah ada dan matang (spec `modul-laporan`): setiap laporan = **Row model baca-saja di atas view DB** (`report_*_view`) + `ReportFilter` (`applyTo`, `toSummary`, `KEYS`) + `KpiBuilder` + controller (`ReportAccess::canRead`) + halaman Inertia + entri `ReportCatalog`/`ReportDefinition`, dengan `ReportExporter` (`csv`, `pdf`), `ReportFilterStore`, dan `ReportConsistencyChecker` (hitung ulang KPI dari baris). Rute di bawah `/reports/*`. Fase ini **mengikuti pola itu**, bukan membuat pola baru.
- Laporan yang ada bersifat operasional (stok, penjualan, pembelian, invoice, work order, dll.); belum ada laporan keuangan dari GL. Halaman `Finances/GeneralLedger` hanya daftar baris.
- COA memiliki `root_type` (`asset`, `liability`, `equity`, `income`, `expense`), `report_type` (`balance_sheet`/`profit_and_loss`), `balance_type` (`debit`/`credit`), dan hierarki pohon (`parent_id`, `lft`, `rgt`, `depth`) — cukup untuk menyusun laporan. Seeder memuat akun ekuitas "Laba".
- Pembatalan dokumen (perilaku sekarang) men-soft-delete baris GL lewat update massal yang tidak memicu event model (F-04); proyeksi saldo harus tahu soal ini (Requirement 3.5).
- Posting GL bersifat asinkron (D-1): laporan dapat tertinggal dari dokumen; keputusan D-1 opsi B mensyaratkan **indikator posting lag** pada laporan.

**Prasyarat:** Fase 1 (journals, periode, kolom `foreign_*`), Fase 2 (semua titik posting via Posting Engine; peran akun), Fase 3 (baris pajak terpisah — bergantung pada cutover), dan Fase 4 (`PartyLedgerService`, alokasi) selesai atau tersedia untuk bagian laporan yang memerlukannya. Laporan dapat dirilis bertahap: TB dan GL detail hanya butuh Fase 1.

**Di luar scope:**
- Konsolidasi multi-entitas, laporan segmen/dimensi analitik di luar cabang.
- Format laporan resmi regulator dan pelaporan SPT/e-Faktur (hanya rekap pajak internal; D-11/Q6).
- Penutupan periode dan jurnal penutup (Fase 6); fase ini menghitung laba berjalan secara virtual.
- Dasbor/visualisasi lanjutan (number card/chart existing dapat memakai proyeksi kemudian).
- Penyaringan analitik multi-dimensi dan perbandingan multi-periode berbentuk pivot (hanya perbandingan dua rentang dasar).

## Glossary

- **Ledger line view**: view `report_ledger_line_view` — satu baris per baris jurnal aktif dari jurnal `posted`/`reversed`, lengkap dengan atribut akun, periode, cabang, pihak, sumber.
- **Proyeksi saldo / `account_balances`**: tabel agregat turunan (akun × periode fiskal × cabang) berisi total debit dan kredit; bukan sumber kebenaran.
- **Posting lag**: selisih antara dokumen yang disetujui dan jurnalnya yang belum terposting (`GlPostingStatus` `pending`/`failed`).
- **Laba berjalan (current year earnings)**: Σ saldo akun `profit_and_loss` pada tahun fiskal berjalan yang belum ditutup; ditampilkan sebagai bagian ekuitas pada Neraca.
- **Akun kontrol**: akun piutang/utang yang saldonya harus sama dengan sub-ledger.

## Keputusan Pemilik Produk 4 Desember 2026

Disetujui pemilik produk. Alasan umum: pemilik produk bukan akuntan dan menyetujui rekomendasi; produksi belum punya data.

| ID | Keputusan | Kriteria yang disesuaikan |
|---|---|---|
| D-11 | Laporan dibuat versi dasar dengan susunan umum; penyesuaian format oleh akuntan menyusul. Pilihan standar acuan (SAK/PSAK atau IFRS) tidak diputuskan di sini | 4.6, 6.5 |
| Q-P5-3 | Harga pokok penjualan tampil sebagai beban tersendiri di Laba Rugi, dengan Laba Kotor | 4.1 |
| D-19 | Proyeksi saldo diperbarui dalam transaksi posting, dengan perintah hitung ulang | 3.2, 3.4 |
| D-20 | Arus Kas metode tidak langsung saja; `cash_flow_category` diisi pengguna; akun tanpa kategori menjadi peringatan | 6.1, 6.4, 6.6 |
| Q-P5-1 | Invoice tanpa termin jatuh tempo pada tanggal faktur | 7.2 |
| Q-P5-2 (juga menjawab Q7) | Akses laporan mengikuti izin dan cabang pengguna (cabang utama dapat mengakses semua cabang); tidak meniru laporan eksternal | 11.2 |
| Task `*` 2.5, 2.6, 3.3, 4.4 | Dikerjakan (disetujui lewat arahan "lakukan test") | `tasks.md` |

## Keputusan Pemilik Produk 5 Desember 2026

Disetujui pemilik produk lewat pertanyaan langsung. Alasan: pilihan yang paling hati-hati dan lebih tahan kesalahan.

| ID | Keputusan | Kriteria yang disesuaikan |
|---|---|---|
| U-5-1 | Untuk sementara laporan hanya memakai mata uang dasar; pilihan mata uang lain ditolak | 1.5 |
| U-5-2 | Laporan keuangan dibatasi ke cabang yang dipilih; cabang utama dapat mengakses semua; akun tanpa cabang ditolak | 1.5, 11.2 |
| Cara teknis putaran 1 | Perbedaan terhadap rancangan awal disetujui: kunci `balance_key`, satu upsert dengan penulis diserialkan lewat kunci baris akun, hitung ulang per akun, bentuk `void()`, dan kolom tambahan view | 3.1, 3.2, 3.4 |

## Keputusan Pemilik Produk 5 Desember 2026 (Putaran 2: Neraca Saldo dan Buku Besar)

U-5-3 sampai U-5-9 disetujui pemilik produk seperti yang diterapkan. Alasan: pilihan yang paling hati-hati. Tiga baris terakhir tabel diputuskan pada hari yang sama; cara putusannya ditulis pada barisnya.

| ID | Hal | Keputusan | Kriteria |
|---|---|---|---|
| U-5-3 | Izin Neraca Saldo dan Buku Besar | Hanya `select` `GeneralLedger` (sama dengan penjaga lookup); izin `Journal` saja tidak cukup; ekspor memakai izin yang sama, tanpa mewajibkan `export` | 11.2 |
| U-5-4 | Bentuk halaman Buku Besar | Tabel sendiri per akun, bukan DataTable2: urutan tetap, 50 baris per halaman, tanpa urut kolom, pencarian, dan filter lanjutan; mode semua akun hanya memuat akun yang punya baris dalam rentang | 2.4, 11.1 |
| U-5-5 | PDF Buku Besar yang besar | Ditolak bila lebih dari 2.000 baris; CSV tanpa batas | 2.7, 12.2 |
| U-5-6 | Posting lag pada laporan berbatas cabang | Jumlah hanya untuk posting yang dokumennya pasti milik cabang itu; yang cabangnya tidak dapat ditentukan diperingatkan tanpa jumlah | 9.1 |
| U-5-7 | Tautan dan nama dari modul lain | Tautan jurnal, nomor dan tautan dokumen sumber, nama dan pilihan pihak hanya dengan izin modul pemiliknya | 2.4 |
| U-5-8 | Penyaring pihak atau dokumen sumber | Saldo awal dan berjalan hanya mencakup baris yang cocok; pemeriksaan "Buku Besar = Neraca Saldo" dilewati dengan keterangan | 2.4, 2.5, 9.2 |
| U-5-9 | "Hanya akun bertransaksi" | Akun yang punya saldo awal atau mutasi; bawaan menampilkan semua akun | 2.3 |
| Menu | Entri menu Neraca Saldo dan Buku Besar | Disetujui: ditambahkan sekarang lewat mekanisme Desk/menu proyek, dengan izin yang sama dengan laporannya. Bagian Task 11.2 untuk dua laporan ini saja. Alasan: supaya dapat dicoba di staging | 11.4 |
| Ekspor baris induk | Ekspor Neraca Saldo (CSV dan PDF) menampilkan baris "(akun ini sendiri)" di bawah akun induk yang punya saldo sendiri | Disetujui pemilik produk lewat pertanyaan langsung (menjawab temuan Minor review perbaikan). Angkanya sama dengan di halaman, nomor akun utuh, dan total tidak menghitungnya dua kali. Alasan: supaya unduhan dapat dicocokkan dengan Buku Besar | 2.5, 2.7 |
| Lapor masalah | Izin tombol "Laporkan masalah ini" (semua laporan) | Pemilik produk menyatakan **tidak punya preferensi**; yang diterapkan adalah rekomendasi implementer, yaitu mewajibkan izin baca laporan yang dilaporkan, karena selaras dengan Requirement 11.2 | 11.6 |

## Keputusan Pemilik Produk 5 Desember 2026 (Putaran 3: Laba Rugi dan Neraca)

Task `*` 5.4 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026); entri menu Laba Rugi dan Neraca ditambahkan bersama laporannya, mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu (11.4). Dataset golden dibuat di test dan **belum ditinjau akuntan**.

U-5-10 sampai U-5-17 disetujui pemilik produk lewat pertanyaan langsung, 5 Desember 2026, seperti yang diterapkan, dengan tambahan yang ditulis pada barisnya. Alasan ditulis bila disampaikan atau berasal dari temuan review; untuk baris lain pemilik produk tidak menyampaikan alasan tersendiri.

| ID | Hal | Keputusan | Kriteria |
|---|---|---|---|
| U-5-10 | Izin Laba Rugi dan Neraca | Hanya `select` `GeneralLedger`, sama dengan U-5-3; izin `Journal` saja tidak cukup | 11.2 |
| U-5-11 | Rentang bila filter kosong | Laba Rugi: awal tahun fiskal yang mencakup hari ini sampai hari ini; **bila tidak ada tahun fiskal yang mencakup hari ini, seluruh periode sampai hari ini** (tambahan). Neraca: per hari ini | 4.3, 5.1 |
| U-5-12 | Tanda baris | Mengikuti sisi bagiannya (Pendapatan, Liabilitas, Ekuitas kredit; HPP, Beban, Aset debit); akun HPP bersaldo normal kredit tampil positif sebagai beban, dengan peringatan; akun kontra tampil negatif. **Tambahan:** pada bagan akun bawaan, saldo normal akun HPP (grup 4200 dan akun 4210) menjadi debit untuk **pemasangan baru**; akun yang sudah ada tidak diubah, termasuk saat `db:seed` dijalankan lagi ketika deploy. Alasan: menghilangkan peringatan akibat data bawaan yang tidak lazim | 4.2, 5.4 |
| U-5-13 | Bagian "lain-lain" Laba Rugi | Tidak ditebak dari nama atau nomor akun: "Pendapatan Lain-Lain" dan "Beban Lain-Lain" tampil sebagai kelompok di dalam Pendapatan dan Beban | 4.1 |
| U-5-14 | Akun yang tidak dapat diklasifikasi | Laba Rugi: bagian sendiri dan ikut Laba Bersih. Neraca: tampil di bagian sendiri, tidak dijumlahkan, sehingga muncul sebagai selisih. Akun tanpa `report_type` yang dikenal hanya ada di Neraca (Laba Rugi memberi peringatan dengan teksnya sendiri). **Tambahan:** bila pemeriksaan keseimbangan gagal dan ada akun belum terklasifikasi, pesannya menyebut daftar akun yang perlu dibetulkan lebih dulu, lalu meminta pemeriksaan jurnal (`finance:audit-gl`) bila selisih masih ada sesudahnya (kalimat kedua diputuskan sesudah review perbaikan, 5 Desember 2026). Alasan: klasifikasi bagan akun adalah yang pertama dibetulkan, tetapi penyebabnya belum tentu hanya itu | 4.1, 5.1, 5.3 |
| U-5-15 | Tanggal Neraca yang tidak dicakup tahun fiskal | Satu baris "Laba Belum Ditutup (tidak dapat dipisah per tahun)" dengan peringatan; pemeriksaan Laba Berjalan dilewati | 5.2 |
| U-5-16 | Arti "seimbang dalam satu minor unit" | Selisih mutlak harus lebih kecil dari satu satuan terkecil mata uang dasar (selisih tepat satu satuan sudah gagal). **Tambahan:** selisih di bawah satuan terkecil tampil nol, di halaman dan ekspor. Alasan: selaras dengan status "lulus" | 5.3 |
| U-5-17 | "Tautan ke audit" | Teks yang menyebut perintah `finance:audit-gl`, karena audit tidak punya halaman; pada keadaan U-5-14 teksnya didahului daftar akun | 5.3 |
| Periode dan tanggal | Periode fiskal bersama `date_from`/`date_to` pada Neraca Saldo, Buku Besar, dan Laba Rugi | Ditolak dengan galat validasi, di halaman dan ekspor, sama seperti Neraca; di halaman keduanya saling mengosongkan; filter yang ditolak tidak disimpan. Alasan: pengguna tidak boleh salah membaca rentang | 1.5 |

## Putaran 4: Arus Kas (5 Desember 2026)

Berlaku: Task `*` 6.3 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026); entri menu Arus Kas ditambahkan bersama laporannya, mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu (11.4). Dataset golden dibuat di test dan **belum ditinjau akuntan**.

**Diputuskan pemilik produk 5 Desember 2026 (disetujui lewat pertanyaan langsung):** U-5-18 sampai U-5-24 disetujui seperti yang diterapkan; alasan: pilihan paling hati-hati. U-5-25 dipertahankan sebagai **versi dasar** dengan keterangan jelas di halaman dan ekspor bahwa penjualan aset belum dipisah; alasan: pemilik produk bukan akuntan dan total kas benar. Susunan yang lazim diputuskan bersama akuntan (Q6 tetap terbuka; tugas lanjutan Task 6.4).

| ID | Hal | Keputusan (5 Desember 2026) | Kriteria |
|---|---|---|---|
| U-5-18 | Kategori pada akun laba rugi | Kategori hanya untuk akun neraca: form tidak menawarkannya dan server menolaknya untuk akun laba rugi; nilai yang terlanjur ada diabaikan dengan peringatan dan hanya dapat dikosongkan. Alasan: akun laba rugi sudah terhitung dalam laba bersih, sehingga memberinya kategori menghitungnya dua kali. Penyusutan ditambahkan kembali lewat akun Akumulasi Penyusutan berkategori `non_cash_adjustment` | 6.1, 6.2 |
| U-5-19 | Mengubah kategori akun yang sudah punya transaksi | Form Akun akun semacam itu terkunci seluruhnya, jadi kategori punya isian dan tombol simpan sendiri dengan izin ubah (`write`) Akun; jalur simpan kategori itu hanya mengubah kolom kategori. Jalur ubah akun yang lama (`PUT /accounts/{account}`) pada akun bertransaksi hanya mengunci `account_type` di server, sedangkan kolom lain hanya dikunci oleh form (masalah lama sebelum fase ini, tidak diubah). Kategori dapat diubah kapan saja, dan laporan periode lampau ikut berubah karena kategori tidak berversi (perubahannya tercatat pada riwayat akun). Kategori tidak diwariskan ke akun anak | 6.1 |
| U-5-20 | Izin Arus Kas | Sama dengan Laba Rugi dan Neraca (U-5-10): hanya `select` `GeneralLedger`; izin `Journal` saja tidak cukup | 11.2 |
| U-5-21 | Rentang dan pembanding | Sama dengan Laba Rugi: filter kosong berarti awal tahun fiskal yang mencakup hari ini sampai hari ini (seluruh periode sampai hari ini bila tidak ada), satu rentang pembanding dengan selisih dan persen | 6.2, 11.3 |
| U-5-22 | Ketelitian rekonsiliasi | Jumlah ketiga aktivitas harus persis sama dengan perubahan saldo kas; tidak memakai batas satu satuan terkecil seperti Neraca (U-5-16), sehingga selisih sekecil apa pun dilaporkan | 6.3, 9.2 |
| U-5-23 | Belum ada akun berkategori `cash` | Saldo dan perubahan kas nol, ada peringatan khusus; pemeriksaan gagal bila ada selisih, dan "tidak diperiksa" bila tidak ada | 6.3, 9.2 |
| U-5-24 | Isi "belum terklasifikasi" dan daftar peringatan | Akun belum berkategori, berkategori `none`, atau tanpa jenis laporan yang dikenal tampil sebagai penyebab bila bergerak, juga bila perubahannya saling meniadakan; jurnal tidak seimbang tampil sebagai baris tersendiri. Daftar peringatan "belum berkategori" memuat semua akun neraca rinci tanpa kategori (juga yang tidak bergerak) dan akun induk atau terhapus hanya bila bernilai; `none` tidak dimasukkan. Banner halaman menulis paling banyak 20 nomor akun belum berkategori lalu "dan N lainnya"; ekspor PDF memuat semuanya (temuan review, 6 Desember 2026) | 6.3, 6.4 |
| U-5-25 | Bentuk penyajian versi dasar | Dipertahankan sebagai versi dasar dengan keterangan di halaman, PDF, dan CSV. Akun ditampilkan rata di bawah tiap aktivitas (bukan pohon bagan akun), hanya yang bergerak; saldo kas awal dan akhir dirinci per akun. Investasi dan pendanaan menampilkan perubahan bersih saldo akun: pelepasan aset tidak dipecah menjadi hasil penjualan bruto, laba atau ruginya tetap di laba bersih. Contoh pada dataset golden triwulan I 2026: versi dasar operasi 7.700 dan investasi 4.400; susunan tidak langsung yang lazim (laba/rugi pelepasan dikeluarkan dari operasi, hasil penjualan 3.800 masuk investasi) menghasilkan operasi 8.300 dan investasi 3.800. Total perubahan kas sama, 12.100 | 6.2, 11.3 |

### Keputusan penutup putaran 4: cabang dan daftar akun (6 Desember 2026)

Diputuskan pemilik produk 6 Desember 2026 (disetujui lewat pertanyaan langsung).

| ID | Hal | Keputusan dan alasan | Kriteria |
|---|---|---|---|
| G1 | Laporan per cabang belum memuat jurnal otomatis | Neraca Saldo, Buku Besar, Laba Rugi, Neraca, dan Arus Kas yang disaring per cabang menampilkan peringatan jelas di halaman dan PDF (CSV hanya Arus Kas, yang sudah punya baris keterangan): jurnal otomatis dari faktur, pengiriman/penerimaan barang, stok, aset, dan reklasifikasi alokasi belum membawa penanda cabang sehingga tidak termasuk; laporan gabungan lengkap. Alasan: pengguna tidak boleh menganggap laporan per cabang lengkap | 9.5 |
| G1b | Pengisian cabang pada jurnal posting otomatis | Tugas khusus yang butuh spek tersendiri, selesai sebelum laporan per cabang dipakai pengguna; perilaku posting tidak diubah di fase ini | 9.5 |
| G2 | Keterangan "Akun penyebab" pada `cf_cash_change` | Di layar paling banyak 20 nomor akun lalu "dan N lainnya"; PDF lengkap. Alasan: sesudah deploy daftarnya dapat sangat panjang | 6.3 |

Hasil verifikasi G1 (`AutomaticJournalBranchTest`, `ReturnCreditAllocationTest`): pernyataannya benar untuk semua sumber yang disebut, dan **jurnal pembayaran (Payment Entry) juga tidak membawa cabang**, padahal tidak ada dalam daftar yang disetujui. Teks peringatan karena itu juga menyebut "pembayaran" (tambahan implementer; disetujui pemilik produk 6 Desember 2026, alasan: tanpa kata itu pengguna bisa mengira pembayaran sudah termasuk).

## Putaran 5: Umur Piutang/Utang dan Buku Besar Pihak (6 Desember 2026)

Berlaku: Task `*` 7.3 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026); entri menu empat laporan ditambahkan bersama laporannya, mengikuti keputusan 5 Desember 2026 bahwa laporan baru langsung diberi menu (11.4).

U-5-26 sampai U-5-37 **diputuskan pemilik produk 6 Desember 2026** (disetujui lewat pertanyaan langsung): U-5-26, U-5-27, U-5-29, dan U-5-31 sampai U-5-34 disetujui seperti yang diterapkan (alasan, rumusan implementer: pilihan paling hati-hati); U-5-28 dan U-5-30 diubah (lihat barisnya). U-5-27 baru benar-benar selesai bersama G1b (pengisian cabang pada jurnal otomatis). Tugas lanjutan atas U-5-29 ada pada Task 13.

| ID | Hal | Keputusan (6 Desember 2026) | Kriteria |
|---|---|---|---|
| U-5-26 | Cabang pada umur piutang/utang | Cabang diambil dari DOKUMEN (faktur, retur, pembayaran), karena jurnal otomatis tidak membawa cabang. Dokumen tanpa cabang hanya masuk laporan semua cabang. Alokasi dari cabang lain tetap mengurangi tagihan cabang itu. Pencocokan dengan akun kontrol tidak diperiksa pada laporan per cabang (saldo akun kontrol per cabang tidak lengkap, G1). Pembatasan memakai cabang terpilih seperti laporan keuangan lain (U-5-2) | 7.4, 7.6 |
| U-5-27 | Cabang pada buku besar pihak | Disaring menurut cabang BARIS jurnal, seperti Buku Besar, dengan peringatan G1 dan satu kalimat tambahan. Akibatnya, sampai G1b selesai, buku besar pihak per cabang umumnya tidak memuat faktur dan pembayaran dan tidak sama dengan umur per cabang | 7.5, 7.6, 9.5 |
| U-5-28 | Sisa per termin | **Diubah pemilik produk 6 Desember 2026.** Sisa tidak dibaca dari kolom sisa termin (keadaan hari ini), melainkan dibagikan ulang dari total terselesaikan pada tanggal laporan, termin tertua dulu, sama seperti pembayaran. Kelebihan jumlah termin terhadap nilai invoice dipangkas dari termin TERAKHIR (mundur ke termin sebelumnya bila belum cukup); kekurangannya (bagian invoice yang tidak tercakup termin) jatuh tempo pada tanggal faktur, kecuali sisa pembulatan di bawah 0,01 (U-5-36). Baris termin (jatuh tempo dan jumlah) dibaca menurut keadaan sekarang, juga untuk tanggal lampau, dan laporan bertanggal lampau memperingatkannya. Alasan (rumusan implementer; tidak dinyatakan pemilik produk): bagian yang tidak bertermin mengikuti aturan invoice tanpa termin (Q-P5-1) dan kelebihan tidak boleh menghapus tagihan yang paling lama. Rincian pelunasan dan pembulatan: U-5-35 dan U-5-36 | 7.2 |
| U-5-29 | Termin otomatis | Termin yang dibuat otomatis saat pengajuan invoice tanpa termin (jatuh tempo 30 hari sejak diajukan) diperlakukan sebagai termin biasa; Q-P5-1 hanya berlaku bila invoice benar-benar tidak punya baris termin | 7.2 |
| U-5-30 | Izin dan nama | **Diubah pemilik produk 6 Desember 2026.** Halaman umur dan daftar per pihak cukup `select` Sales Invoice (piutang) atau Purchase Invoice (utang), hanya-pembuat ditolak, tanpa mewajibkan `export`. Bagian pencocokan dengan akun kontrol beserta rinciannya (saldo buku besar, tanpa pihak, pihak lain, jurnal manual), nomor dan nama akun, kode jurnal (beserta tautannya), dan deskripsi baris jurnal pada buku besar pihak HANYA bagi yang juga punya izin lihat Buku Besar (aturan `ReportAccess` yang sama dengan laporan keuangan: `select` `GeneralLedger`, hanya-pembuat ditolak). Berlaku di halaman, ekspor CSV/PDF, banner, pemeriksaan, dan laporan masalah; tanpa izin itu datanya tidak dihitung atau tidak dikirim, bukan sekadar disembunyikan. Nama dan pilihan pihak hanya dengan `select` Customer/Supplier (U-5-7); tanpa itu tampil id pihak. Alasan (rumusan implementer; tidak dinyatakan pemilik produk): izin faktur saja tidak boleh membuka isi buku besar | 7.3, 7.4, 7.5, 9.2, 11.2 |
| U-5-31 | Pencocokan akun kontrol | Dibandingkan dengan saldo akun kontrol SISI itu (akun peran piutang/uang muka pelanggan, atau utang/uang muka pemasok, beserta akun yang dicatat dokumen sisi itu). Dianggap berbeda bila selisih mutlak satu satuan terkecil mata uang dasar atau lebih (sama dengan rekonsiliasi Fase 4). Selisih dirinci: tanpa pihak, jurnal berpihak di luar dokumen, selisih buku besar dengan sub-ledger, pihak jenis lain, akun kontrol sisi lain, dan sisa belum terjelaskan | 7.4, 9.2 |
| U-5-32 | Batas umur | Tepat tiga batas (lima kelompok), bilangan bulat naik 1 sampai 3650, diatur pada Pengaturan Keuangan (tab "Umur Piutang/Utang") dengan izin ubah pengaturan; bawaan 30, 60, 90. Hari jatuh tempo itu sendiri belum jatuh tempo; hari sama dengan batas masuk rentang yang berakhir di batas itu | 7.1 |
| U-5-33 | Bentuk halaman dan ekspor | Tabel sendiri (bukan DataTable2): 50 pihak per halaman, urut nama (urut id tanpa izin nama), tanpa pencarian; buku besar pihak 50 baris per halaman. PDF kedua laporan dibatasi 2.000 baris (mengikuti U-5-5), CSV tanpa batas. CSV kedua laporan memuat peringatan (dan pada umur hasil pencocokan). Pilihan jurnal legacy tidak ditawarkan karena sub-ledger selalu memuatnya. Rentang bawaan buku besar pihak sama dengan U-5-11; tautan dari umur membawa seluruh riwayat sampai tanggal laporan. Buku besar pihak tidak punya pemeriksaan konsistensi tersendiri | 7.3, 7.5, 9.2, 11.1 |
| U-5-34 | Data yang bergantung backfill | Peringatan bila ada pembayaran lama tanpa alokasi atau retur tanpa nota kredit sampai tanggal laporan (pada cabang laporan); angka total tetap sama dengan akun kontrol, pembagian umur yang terpengaruh. Hitungan retur memakai keadaan sekarang | 7.1, 7.3, 7.4 |
| U-5-35 | Urutan pelunasan pada faktur yang terminnya kurang | **Disetujui pemilik produk 6 Desember 2026 seperti yang diterapkan:** pembayaran mengisi termin tersimpan lebih dulu (termin tertua dulu), baru bagian yang tidak tercakup termin, walau tanggal fakturnya lebih tua. Alasan: angka tetap sama dengan data termin yang tertera di faktur | 7.2 |
| U-5-36 | Sisa pembulatan termin | **Diubah pemilik produk 6 Desember 2026.** Kekurangan jumlah termin yang nilai mutlaknya kurang dari 0,01 (satu satuan terkecil dua desimal) digabung ke termin TERAKHIR, bukan jatuh tempo pada tanggal faktur; kekurangan 0,01 atau lebih tetap jatuh tempo pada tanggal faktur (U-5-28). Rincian penerapan, penafsiran implementer yang belum dikonfirmasi pemilik produk (dampak di bawah 0,01): batas dinilai atas kekurangan yang tersisa sesudah pelunasan, dan tepat 0,01 sudah dihitung sebagai kekurangan penuh (0,005 dan 0,0099 masih sisa pembulatan). Alasan: menghindari baris tunggakan bernilai 0,00 yang membingungkan. Konstanta yang sudah ada tidak dipakai karena tidak cocok (`PaymentAllocationService::ROUNDING_TOLERANCE` bernilai 0,005; toleransi 0,01 lain bersifat privat bertipe float); `AgingBuilder::TERM_ROUNDING_LIMIT` bernilai 0,01 | 7.2 |
| U-5-37 | Batas pilihan pihak | **Disetujui pemilik produk 6 Desember 2026:** pilihan pihak pada filter buku besar pihak tetap dibatasi 500; pencarian pihak di server ditunda sebagai tugas lanjutan yang disetujui (Task 14). Keterbatasan tetap tertulis pada Requirement 7.5. Alasan: cukup untuk sekarang, pencarian memerlukan pekerjaan antarmuka tersendiri | 7.5 |

## Requirements

### Requirement 1: View dasar baris jurnal dan landasan laporan

**User Story:** Sebagai developer, saya ingin satu sumber data baris jurnal yang konsisten, so that semua laporan menghitung populasi baris yang sama.

#### Acceptance Criteria

1. THE sistem SHALL membuat view `report_ledger_line_view` yang memuat baris `general_ledgers` dengan `deleted_at IS NULL` dari `journals` berstatus `posted` atau `reversed` (tidak termasuk `voided`), dengan kolom: id baris, `journal_id`, kode jurnal, `transaction_date`, `fiscal_period_id`, `branch_id`, `account_id`, nomor/nama/`root_type`/`report_type`/`balance_type` akun, `debit`, `credit`, `partyable_*`, `source_type`/`source_id`, `tax_rule_version_id`, kolom asing, dan `description`.
2. THE baris jurnal legacy yang `legacy_unbalanced = true` SHALL tetap muncul di view (tanda khusus), karena angkanya adalah apa yang tercatat.
3. THE baris GL yang belum memiliki `journal_id` (pra-backfill) SHALL tetap muncul (jurnal null) selama backfill belum selesai, agar laporan tidak kehilangan data; fase ini tidak memerlukan backfill selesai untuk mulai dirilis tetapi melaporkan jumlah baris tanpa jurnal sebagai peringatan.
4. THE setiap laporan keuangan SHALL didaftarkan di `ReportCatalog` (atau definisi setara bila bentuknya statement), memakai `ReportFilter`, `ReportAccess`, dan mengikuti rute `/reports/*`.
5. THE filter bersama SHALL mencakup: rentang tanggal atau periode fiskal (memilih periode fiskal bersama `date_from`/`date_to` SHALL ditolak dengan galat validasi pada Neraca Saldo, Buku Besar, Laba Rugi, dan Arus Kas, di halaman dan ekspor, seperti periode bersama `as_of` pada Neraca; di halaman keduanya saling mengosongkan, dan filter yang ditolak tidak disimpan di sesi; diputuskan pemilik produk 5 Desember 2026, supaya rentang tidak salah dibaca), cabang (mengikuti Requirement 11.2), mata uang (tampilan), dan opsi sertakan/abaikan jurnal legacy tak seimbang. Untuk sementara filter mata uang SHALL hanya menerima mata uang dasar, tidak mengubah baris yang dihitung, dan menolak pilihan lain dengan galat validasi (U-5-1, diputuskan 5 Desember 2026). Nilai filter yang bukan teks (mis. berbentuk array) SHALL ditolak dengan galat validasi pada semua laporan, termasuk laporan operasional, dan tidak disimpan di sesi.
6. THE view dan seluruh query laporan SHALL dapat dijalankan di SQLite untuk test (view dibuat mengikuti pola migration `report_*_view` yang ada).

### Requirement 2: Trial Balance dan Buku Besar (GL detail)

**User Story:** Sebagai akuntan, saya ingin neraca saldo dan buku besar yang dapat ditelusuri ke jurnal, so that saya dapat memeriksa angka sampai ke sumbernya.

#### Acceptance Criteria

1. THE Trial Balance SHALL menampilkan per akun (daun dan agregat induk mengikuti pohon COA): saldo awal, mutasi debit, mutasi kredit, saldo akhir untuk rentang yang dipilih, dengan total debit = total kredit.
2. THE saldo awal SHALL = Σ seluruh baris dengan `transaction_date` sebelum awal rentang (bukan hanya dalam tahun fiskal) sehingga laporan konsisten tanpa jurnal penutup.
3. THE baris akun induk SHALL menjumlahkan turunannya (rollup `lft/rgt`); opsi tampilan "hanya akun bertransaksi" SHALL menampilkan akun yang punya saldo awal atau mutasi, dan bawaannya menampilkan semua akun (U-5-9, diputuskan 5 Desember 2026).
4. THE Buku Besar SHALL menampilkan baris jurnal per akun (atau semua akun) dengan saldo berjalan per akun, filter pihak/sumber/cabang, tautan ke jurnal dan dokumen sumber, serta total per akun; urutan `transaction_date` lalu `journal.code` lalu `line_no`. Halamannya SHALL berupa tabel per akun (bukan DataTable2) dengan urutan tetap dan 50 baris per halaman, tanpa urut kolom, pencarian, dan filter lanjutan; mode semua akun hanya memuat akun yang punya baris dalam rentang (U-5-4). Tautan jurnal, nomor dan tautan dokumen sumber, serta nama dan pilihan pihak SHALL hanya tampil dengan izin modul pemiliknya (U-5-7). Selagi penyaring pihak atau dokumen sumber aktif, saldo awal dan saldo berjalan SHALL hanya mencakup baris yang cocok (U-5-8). U-5-4, U-5-7, dan U-5-8 diputuskan 5 Desember 2026.
5. THE saldo akhir terakhir pada Buku Besar sebuah akun SHALL sama dengan saldo akhir akun itu pada Trial Balance untuk rentang yang sama. Baris akun induk pada Trial Balance yang punya baris jurnal sendiri SHALL menampilkan bagian akun itu sendiri (saldo awal, mutasi, saldo akhir) beserta tautan ke Buku Besarnya, agar angka kedua laporan dapat dicocokkan (perbaikan review 5 Desember 2026). Ekspor Neraca Saldo (CSV dan PDF) SHALL memuat bagian itu sebagai baris "(akun ini sendiri)" tepat di bawah baris induknya, setingkat anaknya, dengan nomor akun induk yang utuh dan angka yang sama dengan di halaman; baris total SHALL tidak menghitungnya dua kali (diputuskan pemilik produk 5 Desember 2026, supaya unduhan dapat dicocokkan dengan Buku Besar).
6. THE laporan SHALL menggunakan `account_balances` bila tersedia dan konsisten (Requirement 8), selain itu agregasi langsung dari view; hasil keduanya identik.
7. THE kedua laporan SHALL dapat diekspor CSV dan PDF memakai `ReportExporter` (ekspor Neraca Saldo memuat baris "(akun ini sendiri)", Requirement 2.5). PDF Buku Besar SHALL ditolak bila lebih dari 2.000 baris; CSV tanpa batas (U-5-5, diputuskan 5 Desember 2026).

### Requirement 3: Proyeksi saldo `account_balances`

**User Story:** Sebagai operator, saya ingin saldo akun cepat dibaca tetapi selalu dapat dibuktikan dari jurnal, so that kinerja laporan baik tanpa mengorbankan kebenaran.

#### Acceptance Criteria

1. THE sistem SHALL membuat tabel `account_balances` dengan `account_id`, `fiscal_period_id` (nullable), `branch_id` (nullable), `debit_total`, `credit_total` (`decimal(20,4)`), `last_journal_at`, timestamps; unik `(account_id, fiscal_period_id, branch_id)` ditambah `balance_key` unik tidak-null agar kelompok bernilai `NULL` tidak terduplikasi (disetujui 5 Desember 2026).
2. THE `AccountBalanceProjector` SHALL memperbarui proyeksi **dalam transaksi yang sama** dengan `JournalService::post()` (D-19, diputuskan 4 Desember 2026): peningkatan debit/kredit per akun/periode/cabang lewat satu upsert, dengan para penulis proyeksi diserialkan lewat kunci baris akun (disetujui 5 Desember 2026), sehingga proyeksi selalu konsisten dengan jurnal terposting.
3. WHEN jurnal dibalik (Fase 1), THE pembalik sebagai jurnal baru SHALL menambah proyeksi sebagaimana jurnal lain; tidak ada pengurangan khusus.
4. THE sistem SHALL menyediakan `finance:rebuild-balances {--from=} {--to=} {--dry-run}` yang menghitung ulang proyeksi dari baris jurnal aktif secara idempoten dan dalam potongan (chunk).
5. WHEN hook `Submitable` men-soft-delete baris GL dokumen yang dibatalkan (perilaku legacy, F-04) dan menandai jurnal `voided`, THE sistem SHALL mengurangi proyeksi dengan nilai jurnal itu pada saat yang sama; pada mode `reversal` (D-13) tidak diperlukan.
6. THE sistem SHALL menyediakan `finance:reconcile-balances` yang membandingkan proyeksi dengan agregasi langsung ledger per akun/periode dan melaporkan selisih (target nol); dijadwalkan harian dan keluar non-nol bila ada selisih.
7. THE proyeksi SHALL diperlakukan sebagai cache: bila rekonsiliasi gagal, laporan secara otomatis jatuh ke agregasi langsung dan menampilkan peringatan.
8. THE baris GL tanpa `fiscal_period_id` (periode tak terdefinisi) SHALL dikelompokkan pada periode sintetis `null` dan dilaporkan; tidak boleh hilang.

### Requirement 4: Laporan Laba Rugi

**User Story:** Sebagai manajer keuangan, saya ingin laporan laba rugi per periode, so that kinerja dapat dinilai dari ledger.

#### Acceptance Criteria

1. THE Laba Rugi SHALL menyusun akun `report_type = profit_and_loss` menurut pohon COA: pendapatan, harga pokok, beban, lain-lain, dengan subtotal, Laba Kotor, dan laba bersih. Harga pokok penjualan (`account_type = cost_of_goods_sold`, apa pun `root_type`-nya) SHALL tampil sebagai beban tersendiri di luar bagian pendapatan; Laba Kotor = pendapatan − harga pokok (Q-P5-3, diputuskan 4 Desember 2026). Bagian "lain-lain" SHALL tidak ditebak dari nama atau nomor akun: "Pendapatan Lain-Lain" dan "Beban Lain-Lain" tampil sebagai kelompok di dalam Pendapatan dan Beban (U-5-13). Akun laba rugi yang tidak dapat diklasifikasi SHALL tampil di bagian sendiri dan ikut Laba Bersih; akun tanpa `report_type` yang dikenal tidak masuk Laba Rugi dan diperingatkan (U-5-14). U-5-13 dan U-5-14 diputuskan 5 Desember 2026.
2. THE tanda baris SHALL mengikuti sisi bagiannya (Pendapatan kredit; HPP dan Beban debit): akun yang saldonya berlawanan dengan sisi bagiannya (mis. Retur Penjualan dan Potongan Penjualan di bawah Pendapatan) tampil bernilai negatif dan otomatis mengurangi induknya pada rollup; tidak ada flag akun kontra (kolom `accounts.is_contra` dihapus, Fase 2 Task 14.2). Akun HPP yang di bagan akun bersaldo normal kredit SHALL tampil positif sebagai beban, dengan peringatan. Bagan akun bawaan SHALL membuat grup 4200 dan akun 4210 bersaldo normal debit pada pemasangan baru; menjalankan seeder lagi SHALL tidak mengubah saldo normal akun HPP yang sudah ada (U-5-12, diputuskan 5 Desember 2026).
3. THE laporan SHALL mendukung rentang tanggal dan perbandingan dengan satu rentang pembanding (selisih dan persen), per cabang atau gabungan. Bila tanggal dan periode kosong, rentangnya SHALL dari awal tahun fiskal yang mencakup hari ini sampai hari ini; bila tidak ada tahun fiskal yang mencakup hari ini, seluruh periode sampai hari ini (U-5-11, diputuskan 5 Desember 2026). Isian tanggal di halaman SHALL menampilkan rentang bawaan yang dipakai tanpa menyimpannya sebagai pilihan pengguna; saat pengguna mengubah salah satu tanggal rentang bawaan, tanggal pasangannya ikut terpakai seperti yang terlihat (temuan review 5 Desember 2026).
4. THE laba bersih Laba Rugi untuk rentang tahun fiskal berjalan SHALL sama dengan laba berjalan yang dipakai Neraca (Requirement 5).
5. THE laporan SHALL dapat diekspor CSV/PDF.
6. THE laporan statement SHALL dibuat sebagai versi dasar dengan susunan umum, untuk disesuaikan kemudian oleh akuntan (D-11, diputuskan 4 Desember 2026).

### Requirement 5: Laporan Neraca

**User Story:** Sebagai manajer keuangan, saya ingin neraca per tanggal, so that posisi keuangan jelas dan seimbang.

#### Acceptance Criteria

1. THE Neraca SHALL menyusun akun `report_type = balance_sheet` per tanggal (as-of) menjadi Aset, Liabilitas, Ekuitas menurut pohon COA. Tanpa tanggal maupun periode, tanggalnya SHALL hari ini (U-5-11, diputuskan 5 Desember 2026), dan isian tanggal menampilkannya tanpa menyimpannya sebagai pilihan pengguna. Periode fiskal bersama tanggal as-of SHALL ditolak dengan galat validasi, bukan diabaikan salah satunya (temuan review 5 Desember 2026). Akun yang tidak dapat diklasifikasi SHALL tampil di bagian sendiri dan tidak dijumlahkan ke sisi mana pun, sehingga muncul sebagai selisih (U-5-14, diputuskan 5 Desember 2026).
2. THE Ekuitas SHALL menyertakan baris virtual **Laba Berjalan** = Σ akun `profit_and_loss` dari awal tahun fiskal sampai tanggal as-of bagi tahun yang belum ditutup (Fase 6), dan saldo laba ditahan = Σ akun `profit_and_loss` tahun-tahun sebelumnya yang belum ditutup bila tidak ada jurnal penutup. Untuk tanggal yang tidak dicakup tahun fiskal, THE Neraca SHALL menampilkan satu baris "Laba Belum Ditutup (tidak dapat dipisah per tahun)" dengan peringatan, dan pemeriksaan Laba Berjalan dilewati (U-5-15, diputuskan 5 Desember 2026).
3. THE Neraca SHALL menunjukkan indikator keseimbangan: selisih mutlak Aset − (Liabilitas + Ekuitas) harus lebih kecil dari satu satuan terkecil mata uang dasar; selisih di bawah itu lulus dan tampil nol di halaman dan ekspor (U-5-16). Bila gagal, laporan SHALL menampilkan peringatan dengan selisih, tanpa menyembunyikan angka: bila ada akun neraca belum terklasifikasi yang bernilai, pesannya menyebut daftar akun yang perlu dibetulkan di bagan akun (U-5-14) dan meminta pemeriksaan jurnal (`finance:audit-gl`) bila selisih masih ada sesudah daftar itu dibetulkan, karena penyebabnya belum tentu hanya bagan akun (diputuskan pemilik produk 5 Desember 2026); selain itu pesannya menyebut perintah audit `finance:audit-gl` berupa teks, karena audit tidak punya halaman (U-5-17). U-5-14, U-5-16, dan U-5-17 diputuskan 5 Desember 2026.
4. THE tanda baris Neraca SHALL mengikuti sisi bagiannya (Aset debit; Liabilitas dan Ekuitas kredit), sehingga akun bersaldo berlawanan (mis. Akumulasi Penyusutan) tampil negatif, tanpa flag akun kontra (U-5-12, diputuskan 5 Desember 2026).
5. THE laporan SHALL dapat dibandingkan dengan satu tanggal pembanding, per cabang atau gabungan, dan diekspor CSV/PDF.

### Requirement 6: Laporan Arus Kas (metode tidak langsung)

**User Story:** Sebagai manajer keuangan, saya ingin arus kas turunan dari ledger, so that perubahan kas dapat dijelaskan.

#### Acceptance Criteria

1. THE sistem SHALL menambah kolom `accounts.cash_flow_category` (nullable; nilai `operating`, `investing`, `financing`, `cash`, `non_cash_adjustment`, `none`) dan memuat UI untuk mengaturnya; nilainya diisi pengguna ber-izin ubah Akun (D-20, diputuskan 4 Desember 2026); akun `account_type` `cash`/`bank` default `cash` secara saran, tidak otomatis. Seeder tidak mengisi atau mengubahnya. Kategori hanya untuk akun neraca (U-5-18), dan tetap dapat diubah pada akun yang sudah punya transaksi lewat jalur simpan tersendiri yang hanya mengubah kategori (U-5-19); keduanya diputuskan 5 Desember 2026.
2. THE Arus Kas SHALL menghitung: laba bersih periode + penyesuaian non-kas (akun `non_cash_adjustment`) + perubahan modal kerja (selisih saldo awal/akhir akun neraca berkategori `operating`) → kas dari operasi; perubahan akun `investing` → kas dari investasi; perubahan akun `financing` → kas dari pendanaan. Angka positif menambah kas. Rentang bawaan, pembanding, dan bentuk penyajiannya mengikuti U-5-21 dan U-5-25 (diputuskan 5 Desember 2026).
3. THE hasil SHALL direkonsiliasi: total perubahan kas (operasi + investasi + pendanaan) = selisih saldo akun `cash` antara awal dan akhir periode; bila berbeda, laporan menampilkan "belum terklasifikasi" dengan daftar akun yang menyebabkannya. Ketelitian, keadaan tanpa akun kas, dan isi daftar penyebab mengikuti U-5-22 sampai U-5-24 (diputuskan 5 Desember 2026). Tiap kali laporan dibuka, sistem SHALL memeriksa bahwa jumlah akun penyebab ditambah selisih jurnal tidak seimbang sama dengan total "belum terklasifikasi"; bila tidak, pemeriksaan gagal dan dicatat di log. Keterangan "Akun penyebab" di halaman SHALL menulis paling banyak 20 nomor akun lalu jumlah sisanya, sedangkan PDF memuat semuanya (G2, diputuskan 6 Desember 2026). Pada laporan per cabang, label selisih debit-kredit SHALL juga menyebut kemungkinan jurnal lintas cabang. Kegagalan rekonsiliasi yang penyebabnya hanya akun belum berkategori (keadaan awal sesudah deploy) SHALL tetap tampil gagal di layar tetapi dicatat paling sering sekali sehari sebagai informasi; penyebab lain dicatat sebagai peringatan tiap kali. Pencatatan itu beserta penandanya di cache SHALL dijalankan sesudah transaksi pembacaan laporan selesai (ketentuan lintas cabang, log, dan transaksi dari temuan review, 6 Desember 2026).
4. THE akun neraca yang tidak berkategori SHALL dilaporkan pada daftar peringatan, bukan diabaikan diam-diam (cakupan daftar: U-5-24, diputuskan 5 Desember 2026). Banner halaman SHALL menulis paling banyak 20 nomor akun belum berkategori lalu jumlah sisanya; ekspor PDF SHALL memuat semuanya.
5. THE fase ini SHALL menandai laporan sebagai versi dasar dengan susunan umum yang bergantung pada klasifikasi akun oleh pengguna (D-11, diputuskan 4 Desember 2026); penyesuaian format oleh akuntan dilakukan setelahnya (Q6 tetap terbuka). Halaman, PDF, dan CSV SHALL menyatakan bahwa penjualan aset belum dipisah: laba atau rugi pelepasan aset masih berada di aktivitas operasi, dan angka aktivitas investasi bukan uang yang diterima (U-5-25, diputuskan 5 Desember 2026).
6. THE Arus Kas SHALL hanya memakai metode tidak langsung; metode langsung tidak dibuat (D-20, diputuskan 4 Desember 2026).

### Requirement 7: AR/AP Aging dan buku besar pihak

**User Story:** Sebagai staf keuangan, saya ingin umur piutang/utang per pihak, so that penagihan dan pembayaran dapat diprioritaskan.

#### Acceptance Criteria

1. THE laporan Aging SHALL dibangun di atas `PartyLedgerService` (Fase 4) dengan tanggal as-of, mengelompokkan sisa tiap open item ke bucket berdasarkan jatuh tempo: `belum jatuh tempo`, `1–30`, `31–60`, `61–90`, `>90` (batas dapat dikonfigurasi lewat setting).
2. THE jatuh tempo SHALL berasal dari `payment_schedules.due_date`. Sisa per termin SHALL dibagikan dari total yang terselesaikan pada tanggal laporan (termin tertua lebih dulu), bukan dibaca dari kolom sisa termin; kelebihan jumlah termin terhadap nilai invoice SHALL dipangkas dari termin terakhir, dan bagian invoice yang tidak tercakup jumlah termin SHALL jatuh tempo pada tanggal faktur (U-5-28, diputuskan 6 Desember 2026). Kekurangan jumlah termin yang nilai mutlaknya kurang dari 0,01 SHALL digabung ke termin terakhir (U-5-36, diputuskan 6 Desember 2026). Pembayaran SHALL mengisi termin tersimpan lebih dulu (U-5-35). Invoice tanpa termin jatuh tempo pada tanggal faktur (Q-P5-1, diputuskan 4 Desember 2026). Baris termin dibaca menurut keadaan sekarang; laporan bertanggal sebelum hari ini SHALL memperingatkannya.
3. THE laporan SHALL menampilkan per pihak dan total, mata uang asing dengan jumlah asli dan nilai dasar, uang muka/kredit terbuka sebagai kolom terpisah, dan tautan ke buku besar pihak.
4. THE total Aging SHALL sama dengan saldo akun kontrol GL pada as-of yang sama; ketidaksamaan ditampilkan sebagai peringatan (rekonsiliasi Fase 4). Saldo akun kontrol, pencocokan, dan rinciannya SHALL hanya dihitung dan dikirim bagi pengguna yang juga punya izin lihat Buku Besar (U-5-30, diputuskan 6 Desember 2026).
5. THE buku besar pihak (statement) SHALL menampilkan baris jurnal pihak dengan saldo berjalan dan dapat diekspor. Nomor dan nama akun, kode jurnal beserta tautannya, dan deskripsi baris jurnal SHALL hanya tampil (di halaman dan ekspor) dengan izin lihat Buku Besar (U-5-30). Daftar pilihan pihak pada filternya SHALL dibatasi 500 pihak pertama menurut nama, dengan keterangan pada judul isian bila terpotong; pihak yang dipilih lewat tautan tetap terbuka (temuan review 6 Desember 2026). Pencarian pihak di server ditunda sebagai tugas lanjutan (U-5-37, Task 14). Keterbatasan: pihak di luar 500 itu yang tidak punya tagihan terbuka (sehingga tidak tampil pada umur) hanya dapat dibuka lewat alamat bertautan; pada laporan per cabang pilihan hanya memuat pihak yang punya baris jurnal bercabang itu, sehingga pengguna yang dibatasi ke satu cabang umumnya mendapat pilihan yang sangat sedikit sampai G1b selesai, dan membuka pihak lewat tautan pada laporan umur.
6. THE kedua laporan SHALL mengikuti pembatasan cabang pengguna.

Cara mewujudkan butir 1 sampai 6 (cabang, sisa per termin, termin otomatis, izin dan nama, pencocokan, batas umur, bentuk halaman, ketergantungan backfill) ditulis pada U-5-26 sampai U-5-34, diputuskan pemilik produk 6 Desember 2026.

### Requirement 8: Rekap Pajak

**User Story:** Sebagai staf pajak, saya ingin rekap PPN masukan/keluaran per masa dari ledger, so that SPT dapat disiapkan dan dicocokkan.

#### Acceptance Criteria

1. THE Rekap Pajak SHALL, per masa pajak (bulan), mengelompokkan baris jurnal yang memiliki `tax_rule_version_id` per pajak/versi: Σ PPN Keluaran, Σ PPN Masukan, serta DPP terkait bersumber dari `tax_breakdown` dokumen.
2. THE laporan SHALL menampilkan rekonsiliasi terhadap Faktur Pajak: Σ `tax_invoice_ppn_amount` dokumen penjualan pada masa itu vs Σ PPN Keluaran di ledger; selisih dilaporkan dan dijelaskan (invoice pra-cutover Fase 3 tidak memiliki baris pajak terpisah).
3. THE invoice yang dipisah pajaknya SHALL dihitung dari ledger; invoice pra-cutover (pajak tertanam) SHALL ditampilkan terpisah sebagai "tidak terpisah di ledger" dengan jumlah dokumen dan nilai pajak dari `tax_amount` tersimpan.
4. THE laporan SHALL dapat diekspor CSV/PDF dan tidak menggantikan e-Faktur/SPT (di luar scope).

### Requirement 9: Indikator posting lag dan konsistensi

**User Story:** Sebagai pengguna laporan, saya ingin tahu apakah laporan sudah memuat semua transaksi, so that saya tidak salah menafsirkan angka.

#### Acceptance Criteria

1. THE setiap laporan keuangan SHALL menampilkan banner bila terdapat `GlPostingStatus` `pending` atau `failed` yang `created_at`-nya ≤ batas akhir laporan, dengan jumlah dan tautan ke halaman monitoring (selaras D-1 opsi B). Pada laporan berbatas cabang, jumlahnya SHALL hanya menghitung posting yang dokumennya pasti milik cabang itu; posting yang cabangnya tidak dapat ditentukan diperingatkan tanpa jumlah (U-5-6, diputuskan 5 Desember 2026).
2. THE setiap laporan SHALL menjalankan pemeriksaan konsistensi sesuai bentuknya (TB: debit = kredit; Neraca: seimbang; Buku Besar: saldo akhir = TB; Aging: = akun kontrol; Arus Kas: = perubahan kas) memakai pola `ReportConsistencyChecker` dan menampilkan hasilnya. Selagi penyaring pihak atau dokumen sumber aktif, pemeriksaan "Buku Besar = TB" SHALL dilewati dengan keterangan (U-5-8, diputuskan 5 Desember 2026). Tanpa izin lihat Buku Besar, pemeriksaan Aging SHALL tampil sebagai tidak diperiksa dengan keterangan, tanpa angka, dan tidak dapat dilaporkan lewat "Laporkan masalah ini" (U-5-30, diputuskan 6 Desember 2026).
3. THE jumlah baris GL tanpa `journal_id` (pra-backfill) dan jurnal `legacy_unbalanced` dalam rentang SHALL ditampilkan sebagai catatan kualitas data.
4. THE banner dan hasil konsistensi SHALL ikut dalam ekspor PDF.
5. WHEN Neraca Saldo, Buku Besar, Laba Rugi, Neraca, atau Arus Kas disaring per cabang, THE halaman dan ekspor PDF (serta CSV Arus Kas) SHALL memperingatkan bahwa jurnal otomatis dari faktur, pembayaran, pengiriman/penerimaan barang, stok, aset, dan reklasifikasi alokasi belum membawa penanda cabang sehingga tidak termasuk, dan bahwa laporan gabungan lengkap; laporan semua cabang tidak menampilkannya, dan susunan CSV laporan lain tidak berubah (G1, diputuskan 6 Desember 2026; kata "pembayaran" disetujui 6 Desember 2026). Pengisian cabang pada jurnal otomatis adalah tugas khusus dengan spek tersendiri, prasyarat sebelum laporan per cabang dipakai pengguna (G1b).

### Requirement 10: Pensiun `accounts.balance_amount` sebagai sumber

#### Acceptance Criteria

1. THE `StockEntryService` SHALL berhenti memutasi `accounts.balance_amount` secara langsung; kolom itu dipertahankan sebagai cermin internal yang diperbarui oleh `AccountBalanceProjector` (Σ semua waktu bertanda menurut `balance_type`). Cermin TIDAK ditampilkan ke pengguna: kolom itu tersembunyi dari serialisasi model (`$hidden`), kolom daftar/penyaring "Jumlah Saldo" pada daftar Akun dan kartu dasbor "Total Saldo Account" dihapus, dan log audit baru tidak memuatnya (keputusan U-5-48, 6 Desember 2026, mengubah maksud "tampilan existing tetap berfungsi" di butir ini; salinan lama di log audit tidak dapat diperbaiki). Cermin diperbarui dalam transaksi dan di bawah kunci akun yang sama dengan posting, void, dan reversal, untuk SEMUA jalur posting (bukan hanya Stock Entry), dan ditambah selisih bertanda pada tiap pembaruan (UPDATE di SQL atas nilai baris akun yang terkunci, bukan baca-lalu-tulis); `finance:rebuild-balances` menghitung ulang dari ledger bila ada selisih. Tanda: saldo normal `credit` bernilai kredit − debit, selain itu (termasuk `balance_type` kosong) debit − kredit; huruf besar dan spasi di tepi `balance_type` tidak membedakan ('Credit' dan 'credit ' setara 'credit'), seragam di SQL dan PHP; mengubah saldo normal akun menghitung ulang cerminnya dari ledger. Konvensi lama (debit − kredit untuk semua akun, ditulis `StockEntryService`) berakhir; akun bersaldo normal kredit berbalik tanda dan drift lama (termasuk akibat pembatalan dokumen, F-04) terkoreksi (Task 10.1; tanda, cakupan semua jalur, dan koreksi drift: U-5-47, disetujui pemilik produk 6 Desember 2026, alasan: sesuai Requirement 10.1).
2. WHEN rekonsiliasi `finance:reconcile-balances` hijau selama dua siklus tutup bulan dan atas persetujuan, THE kode yang membaca `balance_amount` untuk keputusan SHALL diganti dengan layanan saldo, dan kolom dapat ditandai deprecated.
3. THE `finance:snapshot-balances` (Fase 0) SHALL tetap dapat dijalankan untuk membandingkan baseline lama dengan proyeksi baru. `net` tetap Σdebit − Σkredit; `difference` = `net` × tanda saldo normal − `balance_amount`, sehingga akun bersaldo normal debit tidak berubah rumusnya (DV-A diperbarui mengikuti konvensi cermin baru; U-5-47, disetujui pemilik produk 6 Desember 2026). `finance:rebuild-balances` menghitung ulang cermin dari seluruh ledger (idempoten, dry-run melaporkan selisih tanpa menulis) dan `finance:reconcile-balances` memeriksa cermin dan melaporkan selisihnya terpisah (keluar non-nol, tanpa mengubah status proyeksi yang dipakai laporan).
4. THE perubahan ini SHALL diuji bahwa total saldo per akun sebelum/sesudah migrasi sama (selain koreksi yang disengaja untuk drift lama, dilaporkan). Task `*` 10.2 dikerjakan (disetujui lewat arahan "lakukan test", 4 Desember 2026); pembaca `balance_amount` didata untuk keputusan Task 10.3 (lihat catatan putaran 7 di `tasks.md`).

### Requirement 11: Antarmuka, izin, dan ekspor

#### Acceptance Criteria

1. THE halaman laporan baru: `Report/TrialBalance`, `Report/GeneralLedgerDetail`, `Report/IncomeStatement`, `Report/BalanceSheet`, `Report/CashFlow`, `Report/Aging` (piutang/utang, dua rute), `Report/PartyStatement` (pelanggan/pemasok, dua rute), `Report/TaxSummary`, mengikuti pola halaman laporan yang ada (filter, ringkasan/KPI, tabel, ekspor, tombol laporkan masalah).
2. THE izin laporan SHALL dicek lewat `ReportAccess::canRead` pada modul sumber yang sesuai (`GeneralLedger` untuk TB dan Buku Besar, lihat U-5-3 di bawah; `Journal`/`GeneralLedger` untuk LR/Neraca/Arus Kas/Pajak; `SalesInvoice`/`PurchaseInvoice` untuk Aging dan buku besar pihak, ditambah `select` `GeneralLedger` untuk bagian yang berasal dari buku besar menurut U-5-30) dan menghormati pembatasan cabang pengguna: akses mengikuti izin dan cabang pengguna, pengguna cabang utama dapat mengakses semua cabang, dan laporan tidak meniru laporan eksternal (Q-P5-2/Q7, diputuskan 4 Desember 2026). Laporan keuangan SHALL dibatasi ke cabang yang dipilih (cabang aktif): cabang aktif utama bebas memilih semua atau salah satu cabang; cabang aktif lain membatasi laporan ke cabang itu, juga bagi pengguna cabang utama; akun tanpa cabang SHALL ditolak (403), begitu pula cabang aktif yang bukan milik pengguna non-utama. Tidak ada pengecualian peran (U-5-2, diputuskan 5 Desember 2026). Modul sumber Neraca Saldo dan Buku Besar SHALL hanya `select` `GeneralLedger` (hanya-pembuat ditolak; izin `Journal` saja tidak cukup), dan ekspornya memakai izin yang sama tanpa mewajibkan `export` (U-5-3, diputuskan 5 Desember 2026). Izin Laba Rugi dan Neraca SHALL sama dengan itu: hanya `select` `GeneralLedger` (U-5-10, diputuskan 5 Desember 2026). Arus Kas memakai izin yang sama (U-5-20, diputuskan 5 Desember 2026). Data buku besar dan proyeksi saldo SHALL tidak terbaca lewat endpoint lookup generik tanpa izin `select` `GeneralLedger`; cermin `accounts.balance_amount` tidak ikut serialisasi model Akun (U-5-48, 6 Desember 2026).
3. THE statement (Laba Rugi, Neraca, Arus Kas) SHALL dirender sebagai tabel hierarkis (indentasi, subtotal, ekspansi/ciutkan) dan ekspor datar (kolom: kode, nama, level, jumlah, pembanding). Indentasi hierarki SHALL terlihat pada PDF Laba Rugi, Neraca, dan Neraca Saldo; CSV tetap memakai spasi indentasi biasa (temuan review 5 Desember 2026).
4. THE entri menu laporan keuangan SHALL didaftarkan sesuai mekanisme Desk/menu project. Entri Neraca Saldo dan Buku Besar SHALL ada pada grup "Laporan" (desk Core) dan tampil hanya dengan izin `select` `GeneralLedger` (diputuskan pemilik produk 5 Desember 2026); entri Laba Rugi dan Neraca ada pada grup yang sama dengan izin yang sama dengan laporannya (putaran 3, mengikuti keputusan 5 Desember 2026); entri Arus Kas ada pada grup yang sama dengan izin yang sama dengan laporannya (putaran 4, mengikuti keputusan yang sama); entri Umur Piutang, Umur Utang, Buku Besar Pelanggan, dan Buku Besar Pemasok ada pada grup yang sama dengan `select` Sales Invoice atau Purchase Invoice sesuai sisinya (putaran 5, mengikuti keputusan yang sama); entri laporan keuangan lain menyusul bersama laporannya.
5. THE kunci terjemahan di `lang/id` & `lang/en` (`report.finance.*`) dan `report_rows`; `LocaleKeysTest` hijau; komponen React baru memiliki `.rtl.test.jsx`.
6. THE pelaporan masalah dari halaman laporan (semua laporan, termasuk operasional) SHALL mengenali laporan lewat kunci `ReportCatalog`, mengambil nama laporan pada Ticket dari katalog, dan mensyaratkan `ReportAccess::canRead` pada modul sumber laporan itu: tanpa izin ditolak (403), dan laporan di luar katalog ditolak sebagai galat validasi (5 Desember 2026; pemilik produk menyatakan tidak punya preferensi, yang diterapkan rekomendasi implementer karena selaras dengan 11.2).

### Requirement 12: Non-fungsional

#### Acceptance Criteria

1. THE Trial Balance setahun SHALL selesai ≤ 3 detik pada ≥ 1 juta baris jurnal dan ≤ 1.000 akun (pembacaan dari `account_balances`); tanpa proyeksi, ≤ 15 detik dan ditampilkan peringatan kinerja.
2. THE Buku Besar SHALL mendukung paginasi dan tidak memuat seluruh baris ke memori; ekspor memakai streaming/chunk.
3. THE rilis laporan SHALL tidak mengubah perilaku posting selain penambahan proyeksi dalam transaksi posting; overhead proyeksi ≤ 10% waktu posting rata-rata.
4. THE seluruh migration aditif dengan `down()`; view dibuat ulang idempoten.
5. THE characterization Fase 0, test Fase 1–4, dan test laporan existing (`tests/Feature/Report/*`) SHALL tetap hijau.

## Pertanyaan yang Menunggu Konfirmasi

D-11, D-19, D-20, Q-P5-1, Q-P5-2, dan Q-P5-3 diputuskan pemilik produk 4 Desember 2026; U-5-1, U-5-2, dan cara teknis putaran 1 diputuskan 5 Desember 2026 (lihat kedua bagian "Keputusan Pemilik Produk"). U-5-3 sampai U-5-9, entri menu dua laporan, dan baris "(akun ini sendiri)" pada ekspor Neraca Saldo diputuskan 5 Desember 2026; izin pelaporan masalah diterapkan menurut rekomendasi pada tanggal yang sama (pemilik produk tidak punya preferensi). Tidak ada pertanyaan implementasi putaran 1 dan 2 yang masih terbuka. U-5-10 sampai U-5-17 (putaran 3) diputuskan 5 Desember 2026. U-5-18 sampai U-5-25 (putaran 4, Arus Kas) diputuskan 5 Desember 2026; G1, G1b, dan G2 diputuskan 6 Desember 2026. Kata "pembayaran" pada peringatan laporan per cabang disetujui 6 Desember 2026 (lihat hasil verifikasi G1). U-5-26 sampai U-5-34 (putaran 5, umur dan buku besar pihak) menunggu keputusan pemilik produk. U-5-47 dan U-5-48 (putaran 7, pensiun `balance_amount`) diputuskan pemilik produk 6 Desember 2026. Pilihan standar acuan (Q2, Q6, termasuk susunan penjualan aset pada Arus Kas) tetap terbuka dan menunggu akuntan; dataset golden Laba Rugi/Neraca/Arus Kas juga belum ditinjau akuntan.
