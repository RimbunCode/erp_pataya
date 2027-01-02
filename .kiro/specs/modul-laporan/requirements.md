# Requirements: Modul Laporan

## Pendahuluan

Modul Laporan menyediakan sembilan laporan yang mengacu pada modul laporan app
lama (Pataya Sarana Niaga), disesuaikan dengan data yang tersedia di app baru.

Seluruh laporan bersifat **baca-saja**: tidak membuat, mengubah, atau menghapus
data transaksi. Laporan hanya menyajikan ulang data yang sudah ada.

Perbedaan dengan app lama dicatat terpisah di [`gap-app-lama.md`](gap-app-lama.md)
sebagai bahan diskusi tim. Requirement di dokumen ini hanya mencakup yang
datanya tersedia di app baru.

### Daftar laporan

Enam laporan dikerjakan lengkap:

1. Stok Persediaan
2. Mutasi Stock
3. Laporan Penjualan
4. Laporan Invoice Penjualan
5. Laporan Pembelian
6. Laporan Invoice Pembelian

Tiga laporan dikerjakan dengan data seadanya (halaman berfungsi penuh, kolom
yang datanya belum ada dikosongkan dengan catatan):

7. Monitoring Work Order
8. Laporan Pemakaian Sparepart
9. Laporan Anggota Tim

Ketiganya berbasis `AssetService`, bukan `Service\WorkOrder`. Alasannya: menu
"Work Orders" di app baru mengarah ke `AssetService`, dan `WorkOrder` lama sudah
disembunyikan dari menu lewat `DeskSeeder`.

---

## Requirement 1: Kerangka laporan yang seragam

**User story:** Sebagai pengguna, saya ingin semua laporan punya tata letak yang
sama, supaya saya tidak perlu belajar ulang tiap kali membuka laporan berbeda.

### Acceptance Criteria

1. WHEN pengguna membuka halaman laporan mana pun THEN sistem SHALL menampilkan
   urutan bagian: panel filter, strip KPI, tabel data.
2. WHERE laporan memiliki grafik (Laporan Penjualan dan Laporan Pembelian) THEN
   sistem SHALL menempatkan grafik antara strip KPI dan tabel data.
3. WHEN halaman laporan dimuat tanpa parameter filter THEN sistem SHALL
   menerapkan filter bawaan laporan tersebut dan menampilkan hasilnya.
4. WHEN pengguna mengubah filter THEN sistem SHALL memperbarui strip KPI, grafik
   (bila ada), dan tabel data secara bersamaan berdasarkan filter yang sama.
5. IF hasil filter kosong THEN sistem SHALL menampilkan strip KPI bernilai nol
   dan tabel dengan pesan kosong, BUKAN halaman error.

---

## Requirement 2: Filter laporan

**User story:** Sebagai staf, saya ingin menyaring laporan berdasarkan kombinasi
beberapa kriteria sekaligus, supaya saya bisa menjawab pertanyaan spesifik
seperti "dari Supplier A, barang B, ada transaksi di tanggal berapa saja".

### Acceptance Criteria

1. WHEN pengguna membuka laporan THEN sistem SHALL menyediakan filter rentang
   tanggal, kecuali pada laporan Stok Persediaan yang bersifat snapshot posisi
   terkini.
   Batas hari rentang tanggal dan pengelompokan grafik per tanggal SHALL memakai zona waktu perusahaan, bukan UTC
   (keputusan pemilik produk 26 Desember 2026, keputusan 3).
2. WHEN pengguna menyaring berdasarkan kolom relasi (supplier, pelanggan, item,
   gudang, kategori) THEN sistem SHALL mendukungnya melalui mekanisme filter
   `DataTableScope` yang sudah ada.
3. WHEN pengguna menggabungkan beberapa kondisi filter THEN sistem SHALL
   mendukung kombinasi bersarang dengan operator AND dan OR.
4. WHEN pengguna menyaring berdasarkan kolom relasi bertingkat (contoh: item
   pada baris transaksi) THEN sistem SHALL mendukungnya melalui dot-notation
   yang sudah ditangani `FilterColumnResolver` dan `FilterEvaluator`.
5. WHEN pengguna menyimpan kombinasi filter THEN sistem SHALL memakai mekanisme
   saved filter yang sudah ada, tanpa mekanisme penyimpanan baru.
6. WHERE kolom relasi dibutuhkan untuk penyaringan THEN sistem SHALL
   mendaftarkan kolom tersebut sebagai kolom filter pada model laporan terkait.

---

## Requirement 3: Strip KPI

**User story:** Sebagai manajer, saya ingin melihat angka ringkasan di atas
tabel, supaya saya tahu gambaran besar tanpa membaca seluruh baris.

### Acceptance Criteria

1. WHEN halaman laporan dimuat THEN sistem SHALL menampilkan strip berisi 2
   sampai 5 angka ringkasan sesuai laporannya.
2. WHEN filter berubah THEN sistem SHALL menghitung ulang seluruh angka KPI
   berdasarkan filter yang sedang aktif.
3. WHEN KPI dihitung THEN sistem SHALL menghitungnya atas **seluruh** baris
   hasil filter, bukan hanya baris pada halaman yang sedang ditampilkan.
4. WHEN nilai KPI berupa uang THEN sistem SHALL menampilkannya dengan format
   mata uang sesuai konvensi yang berlaku di aplikasi.
5. IF sebuah KPI tidak dapat dihitung karena datanya tidak tersedia THEN sistem
   SHALL tidak menampilkan KPI tersebut, BUKAN menampilkan nilai nol yang
   menyesatkan.

---

## Requirement 4: Konsistensi KPI dengan isi tabel

**User story:** Sebagai pengguna, saya ingin yakin angka KPI benar-benar
mencerminkan isi tabel di bawahnya, supaya saya tidak mengambil keputusan dari
angka yang salah.

**Latar belakang:** Tabel dirender lewat `DataTableScope`, sedangkan KPI
dihitung lewat query agregat terpisah. Macro `dataTable()` tidak mengembalikan
builder yang sudah terfilter, sehingga filter mau tidak mau diterapkan pada dua
builder berbeda. Requirement ini mencegah kedua jalur itu menyimpang.

### Acceptance Criteria

1. WHEN filter laporan diterapkan THEN sistem SHALL memakai satu definisi filter
   yang sama untuk jalur tabel dan jalur KPI, sehingga perubahan filter cukup
   ditulis di satu tempat.
2. WHEN sebuah laporan diuji THEN sistem SHALL memiliki pengujian otomatis yang
   membandingkan nilai KPI dengan hasil perhitungan manual atas seluruh baris
   tabel pada filter yang sama.
3. WHERE lingkungan BUKAN production THEN sistem SHALL membandingkan jumlah baris
   versi KPI dengan jumlah baris versi tabel setiap kali laporan dimuat.
4. IF perbandingan pada kriteria 3 menunjukkan selisih THEN sistem SHALL mencatat
   peringatan ke log berisi nama laporan, filter yang aktif, dan kedua nilai yang
   berbeda.
5. IF terdeteksi selisih THEN sistem SHALL tetap menampilkan laporan beserta
   peringatan di layar, BUKAN menyembunyikan laporan.
6. WHERE lingkungan adalah production THEN sistem SHALL TIDAK menjalankan
   pemeriksaan pada kriteria 3, agar tidak menambah beban query.

---

## Requirement 5: Penanganan saat KPI tidak konsisten

**User story:** Sebagai staf yang menemukan peringatan ketidakcocokan, saya
ingin bisa melaporkannya ke tim IT dengan satu klik; sebagai admin, saya ingin
bisa memperoleh angka yang benar saat itu juga.

### Acceptance Criteria

1. WHEN peringatan ketidakcocokan muncul THEN sistem SHALL menampilkan tombol
   "Laporkan masalah ini" kepada seluruh pengguna yang melihat peringatan itu.
2. WHEN pengguna menekan tombol laporkan THEN sistem SHALL membuat Ticket dengan
   `type` bernilai `bug_problem`, `priority` bernilai `high`, subjek yang
   menyebutkan nama laporan, dan deskripsi berisi filter aktif serta kedua nilai
   yang berbeda.
3. WHEN Ticket dibuat THEN sistem SHALL menugaskannya ke role tim IT dan
   mengirim notifikasi kepada anggota role tersebut.
4. WHEN Ticket berhasil dibuat THEN sistem SHALL menampilkan konfirmasi berisi
   nomor Ticket kepada pengguna.
5. WHERE pengguna memiliki izin administratif THEN sistem SHALL menampilkan
   tombol tambahan "Hitung ulang akurat".
6. WHEN pengguna menekan tombol hitung ulang akurat THEN sistem SHALL menghitung
   KPI dengan mengambil seluruh baris hasil filter melalui jalur tabel lalu
   menjumlahkannya di aplikasi, sehingga hasilnya dijamin konsisten dengan tabel.
7. WHEN hasil hitung ulang akurat tersedia THEN sistem SHALL menampilkannya
   menggantikan nilai KPI sebelumnya, disertai penanda bahwa angka itu berasal
   dari perhitungan ulang.
8. IF pengguna TIDAK memiliki izin administratif THEN sistem SHALL TIDAK
   menampilkan tombol hitung ulang akurat.
9. WHEN laporan masalah dikirim THEN sistem SHALL mengenali laporannya lewat
   kunci katalog laporan dan mensyaratkan izin baca pada modul sumber laporan itu
   (sama dengan halaman laporannya); tanpa izin ditolak (403). Ditambahkan 5
   Desember 2026 lewat review Finance Fase 5; pemilik produk menyatakan tidak
   punya preferensi dan yang diterapkan adalah rekomendasi implementer. Lihat
   `finance-p5-reporting/requirements.md` Requirement 11.6.

---

## Requirement 6: Hak akses laporan

**User story:** Sebagai admin, saya ingin akses laporan mengikuti izin modul
sumbernya, supaya saya tidak perlu mengatur izin dua kali untuk data yang sama.

### Acceptance Criteria

1. WHEN pengguna mengakses sebuah laporan THEN sistem SHALL memeriksa izin baca
   pada modul sumber data laporan tersebut.
2. WHERE pengguna tidak memiliki izin modul sumber THEN sistem SHALL menolak
   akses ke laporan itu.
3. WHEN menu laporan dirender THEN sistem SHALL hanya menampilkan laporan yang
   boleh diakses pengguna tersebut.
4. WHEN laporan menampilkan data yang dibatasi cabang THEN sistem SHALL
   menerapkan pembatasan cabang yang sama seperti pada modul sumbernya.

Pemetaan laporan ke modul sumber:

| Laporan | Modul sumber |
|---------|--------------|
| Stok Persediaan | Inventory |
| Mutasi Stock | Inventory |
| Laporan Penjualan | Sales |
| Laporan Invoice Penjualan | Finances |
| Laporan Pembelian | Purchase |
| Laporan Invoice Pembelian | Finances |
| Monitoring Work Order | Asset / Service |
| Laporan Pemakaian Sparepart | Asset / Service |
| Laporan Anggota Tim | Asset / Service |

---

## Requirement 7: Export laporan

**User story:** Sebagai staf, saya ingin mengunduh laporan sebagai PDF atau CSV,
supaya bisa saya lampirkan ke email atau olah lebih lanjut.

### Acceptance Criteria

1. WHEN pengguna membuka laporan THEN sistem SHALL menyediakan tombol unduh PDF
   dan tombol unduh CSV.
2. WHEN pengguna mengunduh THEN sistem SHALL menyertakan seluruh baris hasil
   filter, bukan hanya baris pada halaman yang sedang ditampilkan (PDF paling banyak
   1.000 baris, lihat aturan tambahan 31 Desember 2026).
3. WHEN berkas diunduh THEN sistem SHALL mencantumkan nama laporan, filter yang
   aktif, dan waktu pembuatan di bagian atas berkas.
4. WHEN PDF dibuat THEN sistem SHALL memakai mekanisme PDF yang sudah ada di
   aplikasi, tanpa menambah dependensi baru.
5. WHEN CSV dibuat THEN sistem SHALL memakai PHP bawaan, tanpa menambah
   dependensi baru.
6. WHEN CSV dibuat THEN sistem SHALL menyertakan baris KPI di bagian atas berkas
   sebelum baris header tabel.

Pemisah angka pada PDF mengikuti bahasa pengguna; CSV tetap memakai titik desimal
tanpa pemisah ribuan (keputusan pemilik produk 24 Desember 2026, QA T-LANG-14).

---

## Requirement 8: Laporan Stok Persediaan

**User story:** Sebagai staf gudang, saya ingin melihat posisi stok seluruh item
beserta nilai modalnya, supaya saya tahu berapa nilai persediaan yang dipegang.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per kombinasi
   item dan gudang.
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter item, gudang, dan
   kategori.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: kode item, nama
   item, gudang, satuan, stok tersedia, harga beli rata-rata, dan nilai
   persediaan.
4. WHEN nilai persediaan dihitung THEN sistem SHALL mengalikan kuantitas dengan
   `valuation_rate`.
5. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total item dipegang dan
   total nilai persediaan.
6. WHERE app lama menampilkan harga jual, nilai jual, nilai laba, dan persentase
   margin THEN sistem SHALL TIDAK menampilkannya, karena app baru belum memiliki
   master harga jual (lihat gap 1 pada `gap-app-lama.md`).

---

## Requirement 9: Laporan Mutasi Stock

**User story:** Sebagai staf gudang, saya ingin melihat riwayat keluar-masuk
barang, supaya saya bisa menelusuri perubahan stok suatu item.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per entri
   `StockLedgerEntry`.
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   item, dan gudang.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: tanggal transaksi,
   kode item, nama item, gudang, jenis transaksi, perubahan kuantitas, dan
   kuantitas setelah transaksi.
4. WHEN kolom jenis transaksi ditampilkan THEN sistem SHALL menerjemahkan
   `referenceable_type` menjadi label berbahasa Indonesia melalui peta yang
   ditulis di kode.
5. IF `referenceable_type` tidak dikenali dalam peta THEN sistem SHALL
   menampilkan nama kelas pendeknya, BUKAN mengosongkan kolom atau gagal.
6. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total transaksi, total
   item masuk, dan total item keluar.
7. WHEN kolom jenis transaksi ditampilkan THEN sistem SHALL menjadikannya tautan
   ke dokumen sumbernya bila pengguna berizin membuka dokumen itu.

---

## Requirement 10: Laporan Penjualan

**User story:** Sebagai manajer penjualan, saya ingin melihat seluruh pesanan
penjualan dalam satu periode beserta status pengiriman dan penagihannya.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per Sales Order.
   Dokumen berstatus draf, menunggu persetujuan, ditolak, atau batal SHALL tidak ditampilkan dan tidak dihitung pada
   KPI dan grafik; status lain dan dokumen lama tanpa status tetap dihitung
   (keputusan pemilik produk 24 Desember 2026, QA T-SERVICE-13).
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   pelanggan, dan item.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: nomor SO, pelanggan,
   tanggal, total kuantitas, nilai penjualan, pajak, invoice terkait, status
   pembayaran invoice, dan status pengiriman.
4. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total transaksi, total
   kuantitas, nilai penjualan, dan nilai pajak.
5. WHEN laporan dimuat THEN sistem SHALL menampilkan grafik garis nilai penjualan
   per tanggal dalam rentang filter.
6. WHEN nomor SO ditampilkan THEN sistem SHALL menjadikannya tautan ke dokumen
   Sales Order.

---

## Requirement 11: Laporan Invoice Penjualan

**User story:** Sebagai staf keuangan, saya ingin melihat seluruh invoice
penjualan beserta sisa piutangnya, supaya saya tahu tagihan mana yang belum
lunas.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per Sales
   Invoice.
   Dokumen berstatus draf, menunggu persetujuan, ditolak, atau batal SHALL tidak ditampilkan dan tidak dihitung pada
   KPI dan grafik; status lain dan dokumen lama tanpa status tetap dihitung
   (keputusan pemilik produk 24 Desember 2026, QA T-SERVICE-13).
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   pelanggan, dan status pembayaran.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: nomor invoice,
   tanggal invoice, pelanggan, SO terkait, DPP, PPN, total invoice, total
   pelunasan, tanggal pelunasan terakhir, dan sisa piutang.
   IF Faktur Pajak faktur belum dicatat (nomor seri kosong) THEN DPP dan PPN (tabel, KPI, ekspor) SHALL memakai nilai
   faktur dengan aturan komponen PPN yang sama seperti saat Faktur Pajak dicatat, dan baris ber-PPN itu SHALL ditandai
   "Belum dicatat" pada kolom Faktur Pajak (keputusan pemilik produk 26 Desember 2026, keputusan 6).
4. WHEN kolom PPN diberi judul THEN sistem SHALL TIDAK menuliskan persentase
   secara tetap pada judul kolom, melainkan mengambilnya dari data atau
   menuliskan "PPN" saja (lihat gap 10 pada `gap-app-lama.md`).
5. WHEN total pelunasan dihitung THEN sistem SHALL menjumlahkan Payment Entry
   yang terkait invoice tersebut.
6. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: jumlah transaksi,
   jumlah item, total invoice, nilai pajak, dan sisa piutang.
7. WHERE app lama menampilkan kolom PPH, potongan breakdown, potongan pungutan
   PPN, dan jenis invoice THEN sistem SHALL TIDAK menampilkannya, karena app baru
   belum mencatat data tersebut (lihat gap 2 sampai 5 pada `gap-app-lama.md`).

---

## Requirement 12: Laporan Pembelian

**User story:** Sebagai manajer pembelian, saya ingin melihat seluruh pesanan
pembelian dalam satu periode.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per Purchase
   Order.
   Dokumen berstatus draf, menunggu persetujuan, ditolak, atau batal SHALL tidak ditampilkan dan tidak dihitung pada
   KPI dan grafik; status lain dan dokumen lama tanpa status tetap dihitung
   (keputusan pemilik produk 24 Desember 2026, QA T-SERVICE-13).
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   supplier, dan item.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: nomor PO, supplier,
   tanggal, total kuantitas, total nilai, dan pajak.
4. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total transaksi, total
   kuantitas, total nilai, dan nilai pajak.
5. WHEN laporan dimuat THEN sistem SHALL menampilkan grafik garis total pembelian
   per tanggal dalam rentang filter.
6. WHEN nomor PO ditampilkan THEN sistem SHALL menjadikannya tautan ke dokumen
   Purchase Order.

---

## Requirement 13: Laporan Invoice Pembelian

**User story:** Sebagai staf keuangan, saya ingin melihat seluruh invoice
pembelian beserta sisa hutangnya, supaya saya tahu kewajiban mana yang belum
dibayar.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per Purchase
   Invoice.
   Dokumen berstatus draf, menunggu persetujuan, ditolak, atau batal SHALL tidak ditampilkan dan tidak dihitung pada
   KPI dan grafik; status lain dan dokumen lama tanpa status tetap dihitung
   (keputusan pemilik produk 24 Desember 2026, QA T-SERVICE-13).
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   supplier, dan status pembayaran.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: nomor invoice
   supplier, tanggal invoice, supplier, PO terkait, DPP, diskon, PPN, total
   invoice, total pelunasan, tanggal pelunasan terakhir, dan keterangan.
   Ekspor SHALL memuat kolom status pembayaran; bila nomor invoice supplier kosong, kode Purchase Invoice SHALL tampil
   sebagai gantinya (keputusan pemilik produk 26 Desember 2026, keputusan 39). DPP, PPN, dan tanda "Belum dicatat"
   mengikuti aturan Requirement 11.3 (keputusan 6).
4. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: jumlah transaksi,
   jumlah item, nilai DPP, nilai pajak, dan sisa hutang.
5. WHERE app lama menampilkan kolom PPH dan tanggal terima invoice THEN sistem
   SHALL TIDAK menampilkannya, karena app baru belum mencatat data tersebut
   (lihat gap 2 dan 6 pada `gap-app-lama.md`).

---

## Requirement 14: Monitoring Work Order

**User story:** Sebagai supervisor, saya ingin memantau pekerjaan servis yang
sedang berjalan dan yang tertunda, supaya saya tahu mana yang perlu didorong.

**Catatan:** Laporan ini berbasis `AssetService`.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per
   `AssetService`.
   Work Order berstatus draf SHALL tidak ditampilkan dan tidak dihitung (termasuk sebagai "Berjalan")
   (keputusan pemilik produk 26 Desember 2026, keputusan 5).
   Work Order batal tanpa tanggal selesai juga SHALL tidak ditampilkan, supaya tidak terhitung "Berjalan"; yang sudah
   punya tanggal selesai tetap tampil (keputusan pemilik produk 27 Desember 2026, disetujui pemilik produk).
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   status, jenis servis, dan aset.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: kode, aset, jenis,
   status, tanggal kerusakan, tanggal mulai, tanggal selesai, dan lama
   pengerjaan.
4. WHEN lama pengerjaan dihitung THEN sistem SHALL mengambil selisih antara
   tanggal mulai dan tanggal selesai.
5. IF pekerjaan belum selesai THEN sistem SHALL menghitung lama pengerjaan dari
   tanggal mulai sampai hari ini dan menandainya sebagai masih berjalan.
6. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total pekerjaan,
   pekerjaan selesai, pekerjaan berjalan, dan rata-rata lama pengerjaan.

---

## Requirement 15: Laporan Pemakaian Sparepart

**User story:** Sebagai staf gudang, saya ingin tahu sparepart apa saja yang
terpakai dalam pekerjaan servis beserta nilainya.

**Catatan:** Sumber data adalah `AssetServiceConsumedItem`.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per item yang
   dikonsumsi pada sebuah `AssetService`.
   Servis berstatus draf, menunggu persetujuan, ditolak, atau batal SHALL tidak ditampilkan dan tidak dihitung; aturan
   yang sama dengan laporan lain (keputusan pemilik produk 26 Desember 2026, keputusan 39).
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal,
   item, dan aset.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: tanggal, kode
   pekerjaan, aset, kode item, nama item, kuantitas, satuan, harga satuan, dan
   nilai total.
4. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total jenis item, total
   kuantitas, dan total nilai sparepart terpakai.
5. WHEN kode pekerjaan ditampilkan THEN sistem SHALL menjadikannya tautan ke
   dokumen `AssetService`.

---

## Requirement 16: Laporan Anggota Tim

**User story:** Sebagai supervisor, saya ingin tahu siapa mengerjakan apa, supaya
saya bisa menilai beban kerja tiap anggota tim.

**Catatan:** Sumber data adalah `AssetServiceActivity`, yang mencatat PIC per
aktivitas. Satu pekerjaan bisa punya beberapa aktivitas dengan PIC berbeda.

### Acceptance Criteria

1. WHEN laporan dimuat THEN sistem SHALL menampilkan satu baris per aktivitas
   servis.
2. WHEN laporan dimuat THEN sistem SHALL menyediakan filter rentang tanggal, PIC,
   dan status aktivitas.
3. WHEN laporan dimuat THEN sistem SHALL menampilkan kolom: tanggal aktivitas,
   PIC, kode pekerjaan, aset, status, dan keterangan.
4. WHEN laporan dimuat THEN sistem SHALL menampilkan KPI: total aktivitas, jumlah
   PIC terlibat, dan jumlah pekerjaan tersentuh.
5. IF sebuah aktivitas tidak memiliki PIC THEN sistem SHALL menampilkannya dengan
   penanda "tanpa PIC", BUKAN menyembunyikan baris tersebut.
6. WHERE app lama mengelompokkan laporan per anggota tim THEN sistem SHALL
   memungkinkan pengelompokan per PIC melalui fitur grouping yang sudah ada pada
   `DataTableScope`.

---

## Requirement 17: Navigasi dan menu

**User story:** Sebagai pengguna, saya ingin menemukan laporan dari menu
navigasi, sama seperti modul lain.

### Acceptance Criteria

1. WHEN menu aplikasi dirender THEN sistem SHALL menampilkan grup menu "Laporan"
   berisi laporan yang boleh diakses pengguna.
2. WHEN pengguna membuka sebuah laporan THEN sistem SHALL menampilkan breadcrumb
   yang mencantumkan grup Laporan dan nama laporan tersebut.
3. WHEN menu laporan dibuat THEN sistem SHALL mendaftarkannya melalui mekanisme
   `DeskSeeder` yang sudah ada.
4. IF pengguna tidak berizin mengakses satu pun laporan THEN sistem SHALL TIDAK
   menampilkan grup menu Laporan sama sekali.
5. WHEN menu laporan dirender THEN sistem SHALL menampilkan setiap laporan di desk
   Core dan di desk yang sesuai ranahnya, dengan desk ranah itu sebagai desk
   default (`primary_desk_id`). Desk default laporan dipakai bila desk yang sedang
   aktif dan desk bawaan milik pengguna (`users.default_desk_id`) sama-sama tidak
   memuat laporan tersebut; pengguna yang sedang di desk Core tetap di Core.

   | Laporan | Desk default | Tampil juga di |
   |---|---|---|
   | Stock Balance, Stock Mutation | Inventory | Core |
   | Sales Report | Sales | Core |
   | Purchase Report | Purchase | Core |
   | Sales Invoice Report, Receivable Aging, Customer Statement | Finances | Sales, Core |
   | Purchase Invoice Report, Payable Aging, Supplier Statement | Finances | Purchase, Core |
   | Work Order Monitoring, Sparepart Usage, Team Member | Service | Asset, Core |
   | Trial Balance, General Ledger, Income Statement, Balance Sheet, Cash Flow, Tax Summary | Finances | Core |

   Kriteria ini diminta pemilik produk pada 25 Desember 2026, supaya laporan
   ditemukan di desk tempat pengguna bekerja; sebelumnya semua laporan hanya ada
   di desk Core. Pembagian per laporan ditentukan implementer menurut desk yang
   memuat menu dokumen sumbernya. Database yang sudah berisi menu diperbarui oleh
   migration `2026_12_25_100000_add_reports_to_domain_desks`, karena `DeskSeeder`
   tidak mengubah menu yang sudah ada. Laporan yang sudah dihapus atau dilepas
   admin dari desk Core tidak dipasang lagi.

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 3 | Batas hari pada laporan memakai zona waktu perusahaan, bukan UTC. | Dokumen dini hari masuk ke hari yang salah | STK-60, REP-A4, GAPA-106 | Sudah diterapkan 27 Desember 2026 (filter dan grafik laporan operasional, reset nomor) |
| 6 | Laporan invoice menampilkan PPN dan DPP faktur dengan tanda "belum dicatat" selama Faktur Pajaknya belum dicatat. | Angka 0 menyesatkan (Requirement 3.5) | SAL-U9, PUR-16 | Sudah diterapkan 27 Desember 2026 |
| 39 | Sparepart Usage tidak memuat servis draf dan batal; CSV Purchase Invoice memuat kolom status; kode Purchase Invoice tampil bila nomor faktur pemasok kosong. | Sama dengan laporan lain | STK-69, W7-B3, W5D-16 | Sudah diterapkan 27 Desember 2026 |

Keputusan 27 Desember 2026 (disetujui pemilik produk): ekspor CSV/PDF laporan menulis waktu pembuatan, nama berkas, dan kolom instan menurut zona waktu perusahaan; sebelumnya UTC sehingga berbeda dari filter laporan.

## Perbaikan angka dan ekspor laporan (31 Desember 2026, temuan QA)

1. THE nilai uang pada Laporan Penjualan, Pembelian, Invoice Penjualan, dan Invoice Pembelian (tabel, KPI, grafik, ekspor) SHALL dalam mata uang dasar memakai kurs dokumen.
2. THE retur faktur SHALL mengurangi total, DPP, PPN, diskon, pelunasan, dan sisa piutang/hutang (bertanda negatif). Invoice terkait dan status bayar pada Laporan Penjualan tidak memperhitungkan retur.
3. THE kuantitas Laporan Penjualan dan Pembelian (mengubah Requirement 10.3, 10.4, 12.3, 12.4) SHALL dalam satuan dasar barang. Total per baris hanya tampil bila semua item barisnya bersatuan dasar sama; KPI Total Kuantitas hanya tampil bila semua baris hasil filter bersatuan dasar sama. Keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk (alasan: menjumlah lusin dengan buah tidak bermakna). Satuan dasar = satuan bawaan barang: kuantitas baris dibagi faktor konversi satuan itu, dan baris aset dihitung sebagai satuan tersendiri, tidak digabung dengan satuan barang (2 Januari 2027, perbaikan temuan review). Barang tanpa satuan dasar (data lama) dihitung sebagai satuan tersendiri, sama di tabel, KPI, dan ekspor.
4. THE kartu stok barang lewat tagih dari Faktur Pembelian SHALL tampil pada Mutasi Stok dengan perubahan kuantitas 0, karena stoknya tidak bergerak.
5. THE Monitoring Work Order SHALL menampilkan aset dan tanggal servis perawatan (asetnya juga pada Pemakaian Sparepart dan Aktivitas Tim): aset dari jadwalnya; tanggal = tanggal kerusakan, bila kosong tanggal mulai, bila kosong tanggal dibuat.
6. THE ekspor CSV/PDF SHALL memakai filter tabel (`fid`, atau filter bawaan bersama) dan urutan tabel yang sedang berlaku di layar, selain filter laporan. Bila filter tabel dipakai, angka ringkasan di berkas dihitung dari baris yang diekspor dan berkas diberi keterangan. Mengikuti pola ERP lazim, 31 Desember 2026.

## Aturan tambahan, 31 Desember 2026

- Laporan Penjualan, Pembelian, Faktur Penjualan, Faktur Pembelian, Monitoring Work Order, Pemakaian Sparepart, dan Aktivitas Tim mengikuti Aturan Cabang butir 1 (tabel, angka ringkasan, grafik, ekspor, dashboard, dan lookup atas model baris laporan). Cabang baris = cabang dokumennya (servis aset: cabang dokumen servis); dokumen tanpa cabang hanya tampil bagi pengguna cabang utama. View memuat `branch_id` (migrasi `2026_12_31_200006`); penyaringnya `ScopesReportRowsByBranch`. Laporan faktur tetap diiris juga dengan cabang yang boleh diakses pengguna.
- Ekspor CSV memakai aturan kutip standar (RFC 4180, tanpa karakter escape); teks yang bisa dibaca sebagai rumus tetap dinetralkan.
- PDF laporan berbaris dokumen dibatasi 1.000 baris (batas yang sama dengan Buku Besar, U-5-5); selebihnya ditolak dengan pesan di halaman laporan, CSV tanpa batas. Neraca Saldo, Laba Rugi, Neraca, Arus Kas, dan Rekap Pajak tidak dibatasi, karena barisnya mengikuti jumlah akun atau pajak dan mempersempit periode tidak menguranginya. Mengubah Requirement 7.2 untuk PDF. Batas memori saat membuat PDF dinaikkan ke 512 MB karena 1.000 baris melebihi bawaan PHP 128 MB (laporan 14 kolom: 355 MB), dan tabelnya dipecah per 50 baris; judul kolom dicetak di atas tiap halaman, dan angka tidak dipotong (huruf mengecil bila kolomnya banyak) (temuan uji browser 1 Januari 2027).

## Perbaikan 1 Januari 2027 (QA sev 2/1)

- Filter tanggal laporan berformat `Y-m-d` dan tanggal awal tidak boleh sesudah tanggal akhir (REP-A3).
- Ekspor menulis KPI bilangan bulat tanpa desimal dan waktu dengan format `d-m-Y H:i` (W5D-17).

## Keputusan 1 Januari 2027 (disetujui pemilik produk)

- W5D-18 dan batas PDF: PDF memakai satu font tanpa huruf CJK dan emoji (keterbatasan yang diterima; CSV memuat teks utuh). PDF laporan tetap dibuat langsung, bukan lewat antrean, dengan batas 1.000 baris di atas. Alasan: font CJK berukuran besar dan belum ada data yang memerlukannya.

## Perbaikan temuan review (2 Januari 2027)

- Status pengiriman Laporan Penjualan sama dengan status kirim Sales Order: hanya baris barang stok dan aset, dinilai per baris, dan retur sewa mengurangi yang terkirim. SO tanpa baris seperti itu ditampilkan `-`.
- Hitung ulang dan ekspor Laporan Stok menghitung Total Item sebagai barang unik, sama dengan KPI layar (Requirement 5.6, 7.6).
