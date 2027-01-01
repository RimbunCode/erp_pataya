# Laporan QA e2e browser, 24 sampai 26 Desember 2026

Kode yang diuji: `origin/feat/finance-engine` (`4ccd67e4`, sesudah PR #425). Atas persetujuan pemilik produk (25 Desember 2026), tiga bug penghalang diperbaiki dan komponen HTML bawaan diganti di branch lokal `test/e2e-browser-modules`, lalu diuji ulang (bagian 2.5). Tanda (✓) sesudah sebuah ID berarti temuan itu sudah diperbaiki di branch tersebut.

> **Status 1 Januari 2027:** semua temuan severity 4 dan 3 di laporan ini sudah ditangani (bagian 13). Bagian 1 sampai 12 adalah keadaan saat pengujian 24 sampai 31 Desember 2026 dan tidak diubah.

## 1. Ringkasan

Belum layak dipakai untuk data produksi. Alur lurus (buat, ajukan, kirim, tagih, bayar) berjalan dan jurnalnya seimbang. Masalah besar muncul begitu pengguna keluar dari alur lurus: membatalkan, meretur, mengirim ulang, memakai satuan selain satuan dasar, atau membuka dokumen dari dua tab.

- 657 catatan temuan: **51 severity 4**, **171 severity 3**, 288 severity 2, 147 severity 1. Ini jumlah catatan, bukan jumlah bug. Banyak catatan berasal dari akar yang sama; severity 4 mengerucut menjadi 22 akar di bagian 3.
- Semua temuan sudah dinilai pihak kedua (pengawas atau pemeriksa independen), kecuali W15-1 sampai W15-8 yang ditemukan pengawas sendiri; dua yang terberat (W15-1, W15-2) sudah diperbaiki dan direview Opus. Temuannya sendiri didapat di browser, lewat HTTP, atau dari review kode; penilaian kedua untuk severity 2 dan 1 umumnya memakai kode, spec, dan database, dan yang hanya bisa dilihat di layar diulang di browser. Lima tidak bisa dipastikan: GAPB-2 (severity 3, halaman putih yang tidak bisa dipancing ulang; kemungkinan besar sama dengan W15-2 yang sudah diperbaiki), SAL-21 (severity 2), serta INV-21, SAL-23, dan AST-34 (severity 1). Kolom "Cek" pada lampiran menandainya.
- Isian form diuji sebagai matriks terukur: 54 modul, 1.382 field, 12.794 permintaan, ditambah setelan modul (bagian 2.1).
- Kombinasi antar-field diuji berpasangan pada 27 modul: 597 kasus menutup semua 9.542 pasangan nilai yang dipilih (bagian 2.2). Sesudah itu semua kombinasi tiga field yang mungkin juga ditutup (80.461 kombinasi), dan untuk 13 jenis dokumen uang dan stok sampai empat field (341.665 kombinasi) (bagian 2.3).
- 28 temuan sudah diperbaiki di branch lokal dan lulus uji ulang (bagian 2.5). Sisanya belum disentuh, jadi kesimpulan di atas tetap berlaku.
- Yang tetap tidak bisa diuji beserta penghalangnya ada di bagian 9.

| Modul | Sev 4 | Sev 3 | Sev 2 | Sev 1 | Total |
|---|---|---|---|---|---|
| Pengawas | 0 | 2 | 2 | 1 | 5 |
| Inventory (master) | 1 | 5 | 13 | 2 | 21 |
| CRM, Supplier, Quotation | 1 | 8 | 9 | 5 | 23 |
| Finance (master, jurnal) | 0 | 4 | 9 | 7 | 20 |
| Finance (tutup buku, alokasi, valas) | 0 | 2 | 9 | 0 | 11 |
| Purchase | 11 | 6 | 7 | 4 | 28 |
| Sales | 8 | 17 | 6 | 6 | 37 |
| Stock | 8 | 11 | 22 | 6 | 47 |
| Aset, Service, Helpdesk, ToDo | 3 | 13 | 14 | 6 | 36 |
| Aset, Service, Helpdesk, inti (lanjutan) | 3 | 9 | 23 | 6 | 41 |
| Form PO/SO, daftar, cetak (lanjutan) | 2 | 5 | 9 | 5 | 21 |
| Pengaturan, approval, berkas, cabang | 1 | 11 | 13 | 11 | 36 |
| Autentikasi dan pengguna | 1 | 1 | 1 | 2 | 5 |
| Laporan dan dashboard | 0 | 7 | 9 | 4 | 20 |
| Matriks isian dan komponen | 0 | 3 | 16 | 5 | 24 |
| Sisa purchase, sales, aset jual/sewa | 4 | 12 | 13 | 5 | 34 |
| Tutup buku, perawatan, approval | 1 | 7 | 17 | 8 | 33 |
| PDF, CSV, pengaturan, Firefox | 2 | 9 | 14 | 18 | 43 |
| Sisa uji layar dan laporan | 1 | 6 | 11 | 7 | 25 |
| Setelan, inti, dan layar (akhir) | 0 | 7 | 20 | 11 | 38 |
| Kombinasi field dan urutan Tab | 1 | 11 | 6 | 1 | 19 |
| Di balik penghalang, tiga field, persetujuan | 1 | 12 | 15 | 5 | 33 |
| Komponen pengganti dan layar sisa | 0 | 1 | 13 | 13 | 27 |
| Safari, Firefox, dan beban | 2 | 1 | 1 | 3 | 7 |
| UI/UX lintas halaman | 0 | 1 | 16 | 6 | 23 |
| **Jumlah** | **51** | **171** | **288** | **147** | **657** |

Skala severity: 4 = data atau uang salah, kebocoran, atau fitur utama mati; 3 = berat; 2 = sedang; 1 = kecil. Halaman putih dinilai 4 bila dipicu tindakan dasar atau menutup alur sepenuhnya, dan 3 bila bisa dihindari dengan jalan lain.

> Repo ini publik. Rincian temuan keamanan yang belum diperbaiki disamarkan di sini; versi lengkapnya ada di `/home/dev/projects/.qa-e2e-2026-12-24/laporan-lengkap.md`.

## 2. Cara pengujian

| Hal | Isi |
|---|---|
| Data | `migrate:fresh --drop-views --seed` (`DatabaseSeeder`) pada dua database lokal, berhasil keduanya, lalu ditambah akun dan cabang uji |
| Lingkungan `main` | Database `erp`, port 8101, sakelar finance sesuai hasil seed |
| Lingkungan `iso` | Database `erp_test`, port 8102, `tax_engine_calc_enabled` dan `payment_allocation_enabled` dinyalakan; dipakai untuk tutup buku, approval, dan pengaturan |
| Server | Build produksi, `APP_DEBUG=false`, queue worker hidup, scheduler mati, surel dan broadcast ke log |
| Penguji | 30 lane agent Sonnet dalam tiga belas gelombang, paling banyak empat bersamaan karena mesin hanya 2 core. Tiap lane menjadi orchestrator untuk satu area dan boleh men-spawn sub-agent sendiri untuk fungsi, UI/UX, kode, dan keamanan. Bersama pemeriksa dan satu agent yang mengganti komponen, seluruhnya 120 agent: 39 lane dan 81 anak |
| Model | `claude-sonnet-5-6`. Pengecualian: satu anak (review keamanan endpoint generik) berjalan penuh di `claude-sonnet-5`, dan tiga agent lane keamanan serta izin berganti ke model itu di tengah jalan |
| Pemeriksa | Tiga lane terpisah mengulang 164 temuan, terutama yang berat, dengan data baru. Dua pemeriksa tambahan menilai 20 dari 38 severity 3 yang tersisa, lalu dihentikan karena memori mesin habis; 18 lainnya dinilai pengawas dari kode, database, dan hasil uji ulang lane lain. Terakhir, 381 catatan severity 2 dan 1 dinilai tiga pemeriksa Sonnet dari kode, spec, dan database; 20 di antaranya diulang di browser. Pengawas memeriksa semua usulan kenaikan severity (satu ditolak: SAL-19, karena kurs warisan Sales Order adalah keputusan pemilik produk) dan mengambil contoh acak 12 putusan, semuanya cocok dengan kode. Pengawas memeriksa sendiri sebagian besar temuan severity 4 lewat browser, database, atau kode |
| Bukti | Browser T3 (Chromium), Firefox 162, WebKit 27.2 (mesin Safari), `curl` dengan sesi login, kueri database, log Laravel, isi PDF dan CSV |

Banyak uji batas dikirim lewat HTTP, bukan diketik di form. Temuan yang menyebut "lewat HTTP" membuktikan server tidak menjaga aturan itu; tombolnya belum tentu tersedia di layar.

### 2.1 Matriks isian

Setiap field pada 54 modul yang punya form buat diisi satu per satu dengan kelas berikut, lalu hasilnya dicek ke database: hilang, null, kosong, spasi, 256 dan 5.000 karakter, emoji, HTML dan skrip, potongan SQL, tipe salah, 0, minus, desimal sangat kecil, angka raksasa, format angka lokal, id tidak ada, id terhapus atau nonaktif, pilihan tidak dikenal, dan tanggal tidak sah.

| Hasil | Jumlah |
|---|---|
| Ditolak dengan rapi | 7.587 |
| Ditolak, tetapi pesannya menunjuk field lain | 118 |
| Diterima (sah, atau dinilai di temuan) | 4.549 |
| Galat 500 | 530 |
| Lain (409) | 10 |

- 530 galat 500 berasal dari sedikit akar: angka tak hingga (144), teks kepanjangan (94), tipe atau kunci salah (91), angka di luar rentang (79), null (78), dan lainnya (44).
- Kiriman `status`, `created_by_id`, `id`, dan `have_transactions` dari klien tidak pernah tersimpan.
- Ketikan sungguhan di browser diuji per jenis komponen (angka, tanggal, LinkModel, pilihan, teks, editor, berkas, baris tabel), karena semua form memakai komponen yang sama.
- Ubah data (PUT) memakai kelas yang paling berisiko saja.
- Setelan modul, perusahaan, dan kunci pajak diuji terpisah dengan kelas yang sama.
- Tidak masuk matriks: reset sandi (diuji tersendiri), widget dashboard (matriks ringkas), dan tugas perawatan (`tasks`, kiriman sah pun 500).

### 2.2 Kombinasi antar-field

Mencoba semua kombinasi tidak mungkin: Purchase Invoice dari penerimaan saja punya 1.119.744 kombinasi untuk 16 pilihan. Karena itu dipakai metode berpasangan (pairwise): setiap pasangan nilai dari dua field mana pun muncul bersama paling sedikit sekali. Hasilnya dibandingkan dengan hitungan terpisah untuk subtotal, diskon, pajak, kurs, stok, dan jurnal, lalu dicek ke database.

| Kelompok | Modul | Kasus | Pasangan nilai |
|---|---|---|---|
| Dokumen penjualan | 5 | 144 | 2.461 |
| Dokumen pembelian | 5 | 119 | 2.417 |
| Pembayaran dan jurnal | 2 | 36 | 791 |
| Stok | 2 | 39 | 566 |
| Aset dan servis | 5 | 92 | 1.734 |
| Data master dan akses | 8 | 167 | 1.573 |
| **Jumlah** | **27** | **597** | **9.542** |

- Contoh pilihan yang dipasangkan: jenis barang, satuan, qty, harga, jumlah baris, jenis dan besar diskon, pajak, mata uang, kurs, termin, gudang, biaya tambahan, dan catatan.
- Pasangan yang mustahil menurut aturan aplikasi dikecualikan, misalnya rupiah dengan kurs manual.
- Dikirim lewat HTTP, bukan diketik di form.
- Kasus yang gagal kebanyakan mengulang akar lama. Akar baru: W10A-1 sampai W10A-11.
- Faktur di atas sekitar Rp90 triliun tersimpan sebagai draf, tetapi pengajuannya selalu gagal (PUR-27).

### 2.3 Tiga dan empat field sekaligus

| Hal | Jumlah |
|---|---|
| Kombinasi tiga nilai | 84.819 |
| Dikecualikan karena mustahil menurut aturan aplikasi, atau karena sudah pasti gagal (PUR-27) | 4.358 |
| Mungkin, dan semuanya tercakup pada kasus yang diterima | 80.461 |
| Kasus dijalankan | 1.903 (1.876 diterima, 5 ditolak karena stok uji habis, 22 galat 500 dari PUR-27) |

- 27 modul yang sama. Semua selisih cocok dengan akar yang sudah tercatat; tidak ada masalah yang baru muncul karena tiga field bertemu.
- Purchase Request diuji sebagai draf; hanya dua contoh diajukan, karena tiap pengajuan memakan lebih dari 90 detik (W10A-3).
- Aksi lanjutan (ubah draf, amend, retur, batal sesudah ada turunan, FIFO berlapis, aset, baris pengganti, pengguna satu cabang) diuji dalam kombinasi berpasangan atau satu per satu.

Untuk dokumen uang dan stok (13 jenis: Quotation, SO, PO, SI, PI, SI dan PI dari dokumen sumber, Payment Entry, Delivery Note, Purchase Receipt, Stock Entry, Internal Order, Journal Voucher), kombinasi empat field juga ditutup:

| Hal | Jumlah |
|---|---|
| Kombinasi empat nilai | 359.928 |
| Dikecualikan karena mustahil, atau karena sudah pasti gagal (PUR-27) | 18.263 |
| Mungkin, dan semuanya tercakup pada kasus yang diterima | 341.665 |
| Kasus dijalankan | 2.929 (2.928 diterima; satu kena batas waktu 90 detik saat mesin penuh, lalu lulus saat diulang) |
| Hasil | 1.971 tanpa selisih, 956 selisih dari akar yang sudah tercatat, 1 akar baru (W11B-3) |

- W11B-3 dipastikan dengan percobaan terpisah dan diperiksa pengawas di kode dan database.
- Pencocokan selisih ke akar lama disusun sambil melihat hasilnya. Untuk W10A-5, W10A-9, dan W10A-10 pencocokannya menurut pola, bukan hitungan angka.
- Kombinasi dikirim lewat HTTP pada kode asli (`4ccd67e4`), sebelum perbaikan di bagian 2.5.

Pemilik produk menetapkan batas empat field ini cukup untuk syarat "semua kemungkinan pengisian" (26 Desember 2026).

### 2.4 Uji di balik bug penghalang

Import Items, batal Asset Service, dan hapus baris barang semula tidak bisa diuji pada kode asli karena bug menutup jalannya. Uji tahap pertama memakai salinan kode sekali pakai di luar repo (`/home/dev/projects/.qa-e2e-2026-12-24/salinan-tambalan`), dengan bug penghalangnya ditambal. Sesudah bug itu diperbaiki di repo, bagian yang sama diuji ulang di kode asli (bagian 2.5). Temuan `W11A` adalah bug kode asli yang baru terlihat sesudah penghalangnya dibuka.

| Penghalang | Tambalan di salinan |
|---|---|
| W5B-15, W5B-16 (Import Items) | `ModelController`: kolom induk ditambah sebagai daftar, bukan kunci teks; `with` diteruskan; `items` dimuat ulang. Kolom qty, satuan, dan uraian pada dua model item selalu ikut |
| AST-8 (batal aset) | `$this->service` diisi di `AssetServiceController` dan `AssetValueAdjustmentController` |
| W7-2, GAPB-13 (halaman putih) | `FormTable`: hapus, sisip, dan duplikat dihitung di luar updater `_setData`, dan form induk diberi tahu tanpa `startTransition` |
| AST-13, GAPC-A11 (tugas perawatan) | Rute tugas meneruskan `tasks[]`; tugas kedua pada aset yang sama tidak lagi galat; route `assetMaintenanceTasks.show` ditambahkan |

### 2.5 Yang sudah diperbaiki

Dikerjakan di branch `test/e2e-browser-modules`, dengan test otomatis untuk tiap perbaikan, lalu diuji ulang di browser pada kode asli (lingkungan `iso`).

| Temuan | Perbaikan | Uji ulang |
|---|---|---|
| W5B-15, W5B-16, W11A-11 | Import Items membawa jumlah, satuan, uraian, dan rujukan baris. Kolom yang boleh diminta tetap disaring di server | WO ke PO, PR ke PO, WO ke PR, dan WO ke SO dari layar; hasil cocok dengan database |
| W7-2, GAPB-13, W9B-11 | Hapus, sisip, gandakan, dan geser baris langsung sampai ke form induk | SO 23 baris, PO, dan PI: hapus pertama, tengah, akhir; simpan cocok dengan database. Sisip dan geser hanya di SO |
| AST-8, W11A-3 | Batal servis dan penyesuaian nilai aset berjalan lagi. Status dan nilai aset dikembalikan | Layar dan HTTP; aset kembali ke status semula, nilai kembali Rp1.000.000, jurnal dibatalkan, batal kedua ditolak |
| AST-13, GAPC-A10, GAPC-A11 | Tugas perawatan bisa disimpan, beberapa tugas per aset, dan Work Order-nya bisa dibuka | Tiga tugas menjadi tiga Work Order (disimpan lewat HTTP); Work Order dibuka dan diselesaikan dari layar |
| W10B-7 | Tinggi dialog Import Items dibatasi | Tombol terjangkau di 1280x800 dan 390x844 |
| W11A-14 | Pengguna cabang bisa mengajukan perbaikan untuk aset di cabangnya; aset cabang lain ditolak dengan pesan | Ajukan dan batal sebagai pengguna cabang, dan penolakan untuk aset cabang lain |
| W10B-2, W12C-1, W12C-16 | `Select`: Tab tidak mengganti pilihan, panah membuka semua opsi mulai dari pilihan sekarang, Escape menutup daftar | Tiket baru, Posting Parity Logs, dan Sales Order; tiket tersimpan dengan nilai yang benar |
| W12C-4 | Kalender `DatetimePicker` tertutup saat Tab atau Shift+Tab | Tanggal yang diketik sama persis dengan database |
| W12C-10 | Kotak margin dan padding di Print Template menjadi dua baris, jadi angkanya terlihat | Klik lalu ketik 125 tersimpan 125px pada keempat sisi |
| W15-1 | Ketikan di tabel barang tidak lagi tertimpa versi lama dari form induk | Sebelum: 47 dari 96 isian salah. Sesudah: 0 dari 96, di WebKit dan Chromium dengan tampilan 30 dan 10 fps, prosesor dibebani |
| W15-2 | Form memegang data terbaru sendiri, jadi perubahan yang masih menunggu tidak hilang | Sales Order, Purchase Order, Purchase Invoice, dan Sales Invoice: 40 putaran tanpa halaman putih, 160 dari 160 isian benar, di Chromium 30 fps dan WebKit |
| W15-3 | Isian angka yang hanya dilewati Tab tidak lagi mengirim nilai | Diskon 10% tetap 10%: 71.604,92 menjadi 143.209,83 sesudah harga digandakan, juga bila diisi saat total masih 0 |
| W10B-1 | Sembuh oleh perbaikan yang sama | Tab keluar dari tabel tanpa menambah baris di Asset Maintenance, Asset Service, dan Journal Voucher |
| GAPA-501 | Semua pecahan kata cari wajib cocok, bukan salah satu | `PSN/PO-0099/26`, `PO-0099/26`, dan `PO-0099` masing-masing hanya menampilkan dokumen itu; sama untuk Sales Order |

Perbaikan ini direview Claude Opus (kode dan keamanan) dalam tujuh putaran sampai commit `e1f5bc84`. Putaran kelima menemukan satu masalah Important: pembatalan dan persetujuan servis bisa saling mengunci (deadlock), akibat kunci aset yang ditambahkan perbaikan ini sendiri. Sudah diperbaiki di `83471d49`. Putaran keenam tidak menemukan masalah Critical atau Important; hasilnya dikerjakan di `e1f5bc84`, yang direview pada putaran ketujuh tanpa temuan Critical atau Important. Perbaikan W15-1 dan W15-2 direview dua putaran lagi: putaran pertama menemukan satu masalah Important (hasil impor yang datang saat ketikan tertunda tidak tampil), diperbaiki di `b0f0e502`; putaran kedua hanya menyisakan Minor, dikerjakan di `fa107cfa` kecuali satu yang hanya terjadi bila impor datang dalam 16 milidetik sesudah ketikan. Perbaikan W15-3 dan GAPA-501 direview dua putaran: putaran pertama menemukan satu masalah Important (isian jumlah alokasi pembayaran kehilangan ketikan sesudah dilewati Tab, akibat perbaikan W15-3), diperbaiki di `0f92ef2e` dan dibuktikan di browser; putaran kedua hanya dua Minor soal test, sudah dikerjakan. Pencarian yang sama kemudian dibatasi 100 karakter. Semua review memakai satu model (Opus). Review kedua oleh Gemini dicoba 26 Desember tetapi berhenti karena quota habis sebelum memberi temuan; pemilik produk memutuskan review Opus saja sudah cukup (26 Desember 2026). Temuan review dikerjakan, kecuali yang menunggu keputusan (nomor 33 sampai 36 di bagian 7). Reviewer kedua dari model lain (Antigravity) tidak bisa dipakai karena quota ketiga akunnya habis.

| Kode | Arti | Jumlah temuan |
|---|---|---|
| H1 | Status sistem terlihat | 130 |
| H2 | Sesuai dunia nyata | 72 |
| H3 | Kendali dan kebebasan pengguna | 49 |
| H4 | Konsistensi dan standar | 82 |
| H5 | Pencegahan kesalahan | 177 |
| H6 | Mengenali, bukan mengingat | 24 |
| H7 | Fleksibel dan efisien | 32 |
| H8 | Estetis dan ringkas | 26 |
| H9 | Bantu pulih dari kesalahan | 142 |
| H10 | Bantuan dan dokumentasi | 3 |
| DATA | Data dan perhitungan | 314 |
| KEAMANAN | Keamanan | 58 |

Satu temuan bisa memuat lebih dari satu kode.

## 3. Akar masalah severity 4

### A. Dokumen yang sudah final masih bisa diubah dan diajukan ulang

CRM-10, PUR-5, SAL-9, SAL-10, STK-8, STK-9, STK-13, STK-36, AST-1, AST-2, GAPA-203. Heuristik H5, Data, Keamanan.

`PUT` dan `/submit` diterima untuk dokumen Submitted, Completed, atau Canceled. Stok, reservasi, tagihan, dan jadwal penyusutan menjadi dobel. PR yang sudah disetujui bisa diganti isinya dan persetujuannya tetap berlaku. `amend` juga tidak memeriksa status, jadi salinan dokumen yang masih aktif bisa diajukan. Salinan faktur yang sudah dibayar ikut membawa `paid_amount` lama tanpa ada pembayaran.

Penyebab: hanya Invoice, Payment Entry, dan Journal Voucher yang memanggil `assertDraft`. PO, Purchase Receipt, PR, SO, Internal Order, Delivery Note, Stock Entry, Quotation, dan dokumen aset tidak. Saran: satu penjaga status di jalur bersama (`update`, `submit`, `amend`), bukan per service.

### B. Dua tab mengajukan Delivery Note yang sama mengeluarkan stok dua kali

SAL-8. Heuristik H5, Data. Stok keluar dua kali, jurnal HPP hanya sekali. Saran: kunci baris dokumen (`lockForUpdate`) lalu periksa status di dalam transaksi.

### C. Pembatalan tidak mengembalikan apa yang sudah terjadi

PUR-3, SAL-6, STK-2, W5B-11. Heuristik Data.

- Batal Purchase Invoice dan Sales Invoice: jurnal hilang, tetapi `billed_quantity` dan status pesanan tetap "billed". Faktur pengganti masih diterima, tetapi qty tertagih menjadi dua kali lipat dan pesanan berstatus "over billed".
- Batal Stock Entry: jurnal dan ledger dibatalkan, tetapi stok tidak dibalik dan reservasi menjadi minus.
- Sales Invoice bisa dibatalkan saat returnya menunggu persetujuan. Retur itu lalu tetap bisa disetujui dan mengurangi piutang yang sudah tidak ada.

Status 31 Desember 2026: diperbaiki (PUR-3, SAL-6, STK-2, W5B-11). STK-2 sudah beres sebelumnya (`965958fa`). Faktur penjualan dan pembelian tidak bisa dibatalkan selama ada retur aktif (menunggu persetujuan atau disetujui; diperluas atas keputusan pemilik produk), dan retur atas faktur batal ditolak saat diajukan atau disetujui.

### D. Barang bersatuan selain satuan dasar dihitung salah

Status 31 Desember 2026: diperbaiki (PUR-1, PUR-2, SAL-2, W11B-3). Qty tertagih Sales Order kini dikonversi ke satuan baris pesanan. Data lama tidak dihitung ulang.

PUR-1, PUR-2. PO 2 lusin diterima sebagai 24 dibanding qty 2, sehingga PO menjadi "Over Received" dan stok dinilai 12 kali lipat. Sesudah faktur, hanya 2 dari 24 pcs yang dinilai. Penyebab: `updatePurchaseOrderReceiveStatus` dan penilaian stok menjumlah qty dengan satuan berbeda. SAL-2 (severity 3) adalah kasus serupa di sisi penjualan. W11B-3 (severity 3) ada di fungsi yang sama: faktur mencari penerimaan menurut barang, bukan menurut baris, jadi perbaiki sekaligus.

### E. FIFO rusak bila pengeluaran memakan lebih dari satu layer

Status 29 Desember 2026: sudah beres sebelumnya (STK-1).

STK-1. `StockEntryService.php:494-505` mengurangi seluruh qty dari satu layer. Antrean stok dan nilai ledger menjadi salah.

### F. Nilai jurnal berbeda dari nilai stok

Status 29 Desember 2026: diperbaiki (STK-3, PUR-21, PUR-22).

STK-3, PUR-21, PUR-22.

- Pengeluaran dijurnal dengan nilai saat Draft, bukan saat Submit.
- Penerimaan sesudah faktur dibatalkan tetap memakai harga faktur batal.
- Retur penerimaan sebelum ada faktur membuat jurnal, padahal penerimaan asalnya tidak berjurnal.

### G. Harga retur bebas

SAL-3, PUR-11. Credit note menerima 2 x Rp10.000.000 atas faktur Rp1.887.000. Debit note menerima harga 3 kali lipat dan faktur asal menjadi "paid" tanpa pembayaran. Pelanggan credit note juga boleh berbeda dari faktur asal; pemeriksaan sub-ledger menandai dua retur seperti ini (SalesInvoice-0040 dan 0045) tidak akan pernah bisa mengurangi fakturnya. Saran: ikat pelanggan, harga, dan total retur ke faktur asal di server.

Status 31 Desember 2026: diperbaiki (SAL-3, PUR-11). Server menolak retur yang pelanggan/pemasok atau mata uangnya beda, yang pajak barisnya berbeda, yang harganya melebihi baris asal, atau yang nilai bersihnya (sesudah diskon) melebihi baris asal. Lebih rendah tetap boleh.

### H. Dokumen sumber tidak diperiksa

PUR-10, PUR-23, GAPB-5, SAL-11.

- PO berstatus over received atau over billed bisa dibatalkan walau penerimaan dan fakturnya aktif (`PurchaseOrder::canCancel`).
- Penerimaan, pengiriman, dan faktur bisa dibuat atas pesanan draft, batal, atau milik pelanggan lain. Untuk PO batal, tombolnya memang tampil di layar.

### I. Gudang cabang lain bisa dipakai

SAL-12, STK-30. Validasi gudang tidak memeriksa cabang. Rincian disamarkan.

### J. Berkas dan data rahasia terbuka

AUTH-1, AST-18. Rincian disamarkan.

### K. Celah keamanan pada isian teks

GAPC-H10. Rincian disamarkan.

### L. Pembayaran valuta asing masuk buku besar sebagai rupiah

PUR-14, SAL-20. Membayar USD 58,28 pada kurs 16.000 mencatat Rp58,28 (seharusnya Rp932.480), sedangkan faktur berstatus "paid". Hanya terjadi selama `payment_allocation_enabled` mati, yaitu nilai bawaan. Ini masalah yang sudah dikenal (F-11), tetapi pengguna tidak diberi peringatan. Butuh keputusan, lihat bagian 7.

### M. Submit faktur pernah tersimpan sebagian

PUR-24, W5B-38. Satu kali, submit PI menjawab 500 "There is no active transaction", tetapi hutang sudah terjurnal sementara `billed_quantity` dan penilaian stok belum. Pada kejadian kedua, Stock Entry tetap draft tetapi jurnal Rp245.000 sudah diposting. Dampaknya terbukti di database; pemicunya masih dugaan (deadlock dengan submit lain). Terkait: PUR-7, SAL-18, dan CLS-11 (`SAVEPOINT trans2 does not exist` saat submit bersamaan).

Status 31 Desember 2026: diperbaiki, belum dibuktikan di bawah beban (PUR-24, W5B-38, PUR-7, SAL-18, CLS-11). Galat kunci dari cache store `database` tidak lagi ditelan (dugaan pemicu commit sebagian, belum terbukti). Submit Sales Invoice, Purchase Invoice, dan Stock Entry kini satu transaksi dengan persetujuan otomatis. Bentrok yang tertutup galat savepoint dijawab 409. `PUT` faktur penjualan dan Sales Order tanpa `payment_schedules` (atau `null`) tidak lagi 500.

### N. Master dan aset rusak saat alur normal

- **INV-1**: menyimpan ulang barang dengan dua atribut atau lebih, tanpa mengubah apa pun, merusak nilai varian dan membuat varian ganda.
- **GAPC-A1**: aset dari penerimaan yang dipecah sebelum faktur mendapat nilai dobel. Contoh: total net Rp5.000.000, seharusnya Rp3.000.000.

### O. Halaman menjadi putih

- **W7-2 (✓)**: menghapus baris barang pertama di draft PO, SO, atau PI (React error #185). Sudah diperbaiki. Sumbernya ada di `FormTable.jsx`: hapus dan duplikat baris memberi tahu form induk lewat `startTransition` dari dalam updater state. Perbaikan di titik itu menyembuhkan W7-2 (✓) dan GAPB-13 (✓) sekaligus. Diduga data lama sempat menimpa data baru sehingga keduanya saling memicu.
- **GAPB-13 (✓)**: sudah diperbaiki. Tombol Duplicate pada dialog baris PO dan SO, galat yang sama. Isian yang belum disimpan hilang.
- **W15-2 (✓)**: sudah diperbaiki. Mengetik jumlah atau harga di Sales Order dan Purchase Order bisa memutihkan halaman, atau menghilangkan barang yang baru dipilih, bila layar terlambat digambar. `useForm` dari Inertia menghitung perubahan dari data yang sedang tampil, bukan yang terbaru, lalu bertabrakan dengan hitung ulang di `AdditionalDiscount.jsx`. Ini menjelaskan halaman putih yang dulu tercatat "tidak bisa diulang" di GAPB-2.
- **GAPC-A11 (✓)**: sudah diperbaiki. Work Order hasil Maintenance tidak bisa dibuka, jadi tugas perawatan tidak bisa diselesaikan dari layar.

### P. Persetujuan tidak pernah sampai ke dokumen aset

W5C-A12. Disetujui atau ditolak, servis aset tetap "menunggu persetujuan" selamanya. Penyebab: enam model aset menulis `protected static $service`, sedangkan `ApprovalInstanceController` membaca `$document::$service ?? null` dan mendapat `null` tanpa galat. Tiga belas model lain memakai `public`. Terbukti pada Asset Service, Aset, Movement, dan Penyesuaian Nilai.

### Q. Cetakan bahasa Inggris seribu kali lebih kecil

W5D-1. Pada PO, SO, PI, dan Quotation yang dicetak dalam bahasa Inggris, Rp22.200 tercetak "Rp 22,20". Nilai bulat 1.000 sampai 999.999 terkena; di bawah dan di atasnya benar, jadi angka benar dan salah bercampur dalam satu dokumen. Penyebab: "22,200" yang sudah diformat dibaca lagi sebagai desimal gaya Indonesia (`initHandlebar.js:61-62` dan `FormatHelperService.php:173`).

### R. Penjualan dan sewa aset merusak buku besar

W5B-30, W5B-32.

- Faktur sewa ikut memposting pelepasan aset: aset Rp24 juta keluar dari neraca dan pendapatan sewa Rp4 juta terhapus. Berulang di setiap tagihan. `SalesInvoiceService.php:506-512` tidak memeriksa apakah barisnya sewa.
- Aset yang sama bisa difakturkan dua kali. Akun Aset Tetap dikurangi dua kali.

Status 31 Desember 2026: diperbaiki (W5B-30, W5B-32). Baris faktur sewa tidak memposting pelepasan aset. Total qty aset yang difakturkan jual tidak boleh melebihi qty aset; retur kini membalik jurnal pelepasan dan membuka kuotanya (keputusan pemilik produk 31 Desember 2026); penyusutan selama aset terjual dipulihkan dan dikejar, dan baris pesanan yang asetnya diretur dapat ditagih ulang (keputusan pemilik produk 31 Desember 2026). Data lama tidak diperbaiki.

### S. Keaslian PDF dokumen

W5D-4. Rincian disamarkan.

### T. Transfer ke gudang yang sama menambah stok

Status 29 Desember 2026: diperbaiki (W10A-1, STK-5).

W10A-1, STK-5. Heuristik H5, Data. Stock Entry transfer 5 pcs dengan gudang sumber sama dengan gudang tujuan menaikkan stok 5 pcs, dan bisa diulang tanpa batas. Kartu stok mencatat -5 dan +5, jadi kartu dan stok tidak lagi sama. Form sudah menyaring pilihan ini, tetapi server tidak (`StockEntryRequest.php:38-41`). Penyebab: stok sumber dan tujuan dimuat sebagai dua objek untuk baris yang sama, lalu yang kedua menimpa yang pertama. Saran: tolak di server bila keduanya sama.

### U. Faktur dari PO valuta asing tersimpan sebagai rupiah

W11C-14. Heuristik H5, Data. Bila PO berdolar dipilih di form Purchase Invoice, faktur tersimpan dalam rupiah dengan kurs 1 dan angka yang sama. PO USD 111 (Rp1.776.000) menjadi hutang Rp111, PO berstatus "billed" penuh, dan server tidak menolak. Penyebab: form meminta relasi `currency`, tetapi `ModelController::safeLookupColumns` hanya meloloskan relasi yang terdaftar sebagai kolom model, dan `PurchaseOrder` tidak mendaftarkannya. Termin pembayaran (`paymentSchedules`) ikut hilang dengan sebab yang sama, juga saat Sales Order dipilih di Sales Invoice. Mata uang Sales Order dan retur tidak terkena. Membuka form lewat tombol "Buat Purchase Invoice" di PO mengisi mata uang dengan benar. Saran: daftarkan kedua relasi, dan tolak di server bila mata uang faktur berbeda dari PO.

Status 31 Desember 2026: diperbaiki (W11C-14). Mata uang dan termin ikut saat PO/SO dipilih. Faktur bermata uang lain dari pesanan ditolak saat disimpan dan diajukan.

### V. Angka yang diketik di tabel barang berubah sendiri

W15-1 (✓), sudah diperbaiki. Heuristik H5, H1, Data. Di mesin Safari, jumlah `1234,5` tersimpan 12.004,5; percobaan lain menghasilkan 100 atau 120.034,5, tanpa pesan apa pun. Terjadi pada 16 dari 24 percobaan di ukuran iPhone. Di Chromium tidak terjadi pada kecepatan normal, tetapi muncul 10 dari 24 kali bila layar digambar 30 kali per detik. Penyebab: `FormTable.jsx` menganggap tampilan versi lama dari form induk sebagai data baru dan menimpa baris yang sedang diketik.

## 4. Temuan severity 3 yang perlu didahulukan

| Tema | ID | Isi |
|---|---|---|
| Pajak hilang di instalasi baru | V-01 | `PreferenceSeeder.php:94` tidak mengisi `tax_engine_calc_enabled`. Hanya 1 dari 7 pajak bawaan terbentuk |
| Tanggal kembali diam-diam | V-02 | `DatetimePicker` tidak mengenal ketikan tanggal tanpa jam dan tidak memberi pesan |
| Dokumen pindah cabang saat disimpan | CRM-21, FIN-2, PUR-6, SAL-14, STK-35, AST-9 | Mengubah dokumen cabang lain memindahkannya ke cabang aktif. Melanggar Aturan Cabang |
| Keamanan | FIN-1, SAL-17, STK-31, STK-32, STK-34, REP-S2 | Rincian disamarkan |
| Aset manual tanpa cabang | AST-12, GAPC-C3 | Pengguna cabang tidak bisa melihat aset cabangnya sendiri |
| Keamanan | AUTH-3 | Rincian disamarkan |
| Keamanan | GAPA-401 | Rincian disamarkan |
| Halaman galat putih | UIX-1 | 403, 404, dan 500 kosong bila dibuka langsung. `Ziggy` tidak tersedia di halaman `Error` |
| Aksi ditolak sesudah pindah cabang | GAPA-1 | `branchHeader.js` hanya memperbarui cabang pada event `navigate`, jadi aksi pertama ditolak 409 |
| Nilai bergeser 0,01 | CRM-1, PUR-26 | Muncul "diskon" pembulatan padahal tidak ada diskon |
| Cetakan salah angka | CRM-4, SAL-U6, SAL-U7, STK-71 | Qty 0,5 tercetak "1" di surat jalan; faktur tercetak tanpa baris PPN |
| Laporan salah angka | PUR-15, PUR-16, SAL-U8, REP-1, REP-2, REP-A1, REP-A6, GAPA-502 | USD dijumlah sebagai rupiah; filter kartu dashboard diabaikan |
| Isian hilang atau tertimpa | GAPC-C1, GAPC-H4, GAPB-4 | Sesi habis menghapus draf; dialog Update Ticket terisi nilai bawaan lalu menimpa data; tab lama menimpa tab baru |
| Persetujuan | GAPA-201, GAPA-202 | Penyetuju beda cabang mendapat 500; submit ulang sesudah skema diganti menjawab 500 |
| Keamanan | GAPA-204, GAPA-208 | Rincian disamarkan |
| Tombol mati atau galat 500 | AST-8 (✓), AST-30, INV-13, INV-14, SAL-U1, STK-50, GAPC-A10 (✓), GAPC-H2 | Batal dan amend tidak bereaksi; barang berfoto tidak bisa disimpan; halaman putih saat memilih gudang |
| Angka dan tanggal berubah saat diketik | W5A-1, W5A-2, W5B-39 | Pengguna bahasa Indonesia mengetik `150000.50`, tersimpan 15.000.050 (100 kali). Tahun dua digit tersimpan sebagai tahun 0026 |
| Diskon persen berubah jadi nominal | W15-3 (✓) | Sudah diperbaiki (bagian 2.5). Menekan Tab melewati "Jumlah Diskon" tanpa mengetik mengunci nominalnya. Sesudah harga digandakan, diskon 10% menjadi 5% tanpa pesan. Bila diisi saat total masih 0, diskonnya hilang |
| Nomor dokumen lengkap tidak ditemukan | GAPA-501 (✓) | Sudah diperbaiki (bagian 2.5). Mengetik atau menempel `PSN/PO-0099/26` di kotak pilihan menampilkan 25 dokumen pertama, tanpa dokumen yang dicari. Hanya `0099` yang berhasil. Nomor dipecah di tanda `/` dan `-`, lalu cukup salah satu pecahannya cocok |
| Pilihan terisi sendiri | W5D-46, W5D-47 | Menekan Tab melewati Currency kosong memilih dirham (AED). Sesudah itu fokus keyboard bisa macet |
| Kurs dan total faktur | W7-3, W7-4 | Kurs manual PO dan SO ditimpa kurs tabel saat form dibuka. Diskon persen di form SI dihitung dari total lama |
| Laporan tidak bisa diandalkan di layar | W8-4, W8-5, W9C-1 | Ekspor mengabaikan filter tabel; baris ganda dan hilang antarhalaman; tabel lima laporan tidak terlihat di layar laptop |
| Berkas ekspor | W5D-13, W5D-14, W5D-15, W5B-18 | CSV rusak pada teks tertentu; kode `001.125` menjadi `1.13`; PDF Buku Besar penuh gagal; PDF surel tanpa baris barang |
| Alur yang buntu | W5B-15 (✓), W5B-16 (✓), W5B-31, W5C-A13, W5C-A15, W5C-A18, W5D-7, W5D-36, W6-5 | Import Items tidak memasukkan baris; batal SI dan DN aset saling menunggu; PO dari servis tidak bisa diajukan; komentar dan lampiran aset selalu 404; pelanggan bercabang lebih dari satu tidak bisa disimpan |
| Rujukan silang antar-dokumen | W5B-1, W5B-4, W5B-5, W5B-6, W5B-10 | Retur, penerimaan, dan PO menerima baris milik dokumen, pemasok, atau cabang lain |
| Status aset | W5B-33, W5C-A14 | Aset yang disewa atau diservis bisa dijual |
| Keamanan | W5C-A10 | Rincian disamarkan |
| Tersimpan tanpa diminta | W9B-6, W9C-9 | Tombol × pada tag atau lampiran ikut menyimpan isian yang belum disimpan, karena tombolnya bertipe submit. Melanjutkan draf lama menimpa data server yang lebih baru |
| Isian tidak tersimpan tanpa pesan | W10A-5, W10A-6 | External Note di Internal Order (kolomnya tidak ada) serta uraian baris Stock Entry dan Internal Order hilang |
| Stok "akan datang" menumpuk | W10A-2 | Barang diterima di gudang selain gudang PO: angka "incoming" di gudang PO tidak pernah turun |
| Pengajuan PR sangat lambat | W10A-3 | PR tanpa dokumen sumber memproses seluruh tabel `model_connections` selama 70 sampai 90 detik. PR lain saat itu gagal 409 atau 500 |
| Batas panjang dan angka | W10A-4, W10A-7 | Nama master 255 karakter menjawab 500 karena indeks pencarian. Sen pada jurnal mulai sekitar Rp1 triliun terpotong tanpa pesan |
| Tab mengubah isian | W10B-2 (✓), W10B-9 | Melewati Type dan Priority tiket dengan Tab mengganti nilai bawaannya dan ikut tersimpan. Pada dialog New ToDo, fokus terkurung di Reminder |
| Dialog lebih tinggi dari layar | W10B-7 (✓) | Tombol Select pada Import Items tidak terjangkau di layar setinggi 800 px |
| Cookie menumpuk | W10B-3 | Tiap daftar menyimpan cookie susunan kolom, sampai 15 KB. Bisa melewati batas header server; dampaknya di staging masih dugaan |
| Aset dobel dari pembelian | W11B-1, W11B-2 | Faktur yang disetujui sebelum penerimaan membuat dua aset untuk satu unit, dan keduanya tidak bisa diaktifkan. Batal faktur tidak melepas tautannya di aset |
| Nilai stok baris lain | W11B-3 | Bila satu PO memuat barang yang sama di dua baris (harga atau gudang berbeda), faktur bisa menilai stok baris yang salah. Contoh: hanya baris gudang 2 (Rp50.000) yang ditagih, tetapi nilainya masuk ke gudang 1 dan gudang 2 tetap Rp0 |
| Batal penyesuaian nilai aset | W11A-3 (✓) | Nilai aset tidak dikembalikan ke nilai sebelum penyesuaian |
| Rujukan Work Order hilang | W11A-7 | Baris SO hasil impor WO tersimpan tanpa rujukan, jadi WO yang sama bisa dijual berulang |
| Tanggal tugas perawatan | W11A-9 | Tahun 10000 tersimpan sebagai tahun 2000 tanpa pesan |
| PDF hasil persetujuan | W11C-18 | Akun di Payment Entry dan satuan di Delivery Note kosong pada PDF yang terlampir otomatis, padahal cetak manual benar |
| Notifikasi persetujuan | W11C-3 | Pembuat menerima "Document Approved" sesudah tingkat 1, padahal tingkat 2 belum memutuskan |
| Surel dan editor teks | W11C-9, W11C-10, W11C-11 | Placeholder di isi surel terkirim mentah, template bawaan tidak dipakai, dan spasi di sekitar teks tebal hilang |
| Penomoran dokumen | W9A-3 | Seri bawaan bisa dihapus. Sesudahnya dokumen jenis itu tidak bisa dibuat atau diajukan, dan serinya tidak bisa dibuat ulang dari aplikasi |
| Angka dashboard salah | GAPA-404, REP-4 | Rentang waktu pada chart tidak pernah dipakai, jadi chart selalu memuat semua data. Kartu "Total Depresiasi Terakumulasi" ikut menjumlah jadwal yang belum jatuh tempo (contoh: 255,5 juta, seharusnya 38,7 juta) |
| Servis aset | GAPC-S3, GAPC-S4, W5C-A17 | Biaya suku cadang dicatat 0, jadi biaya perbaikan yang dikapitalisasi juga 0. Servis yang diselesaikan lewat Add Activity membuat aset tetap berstatus rusak. Riwayat perawatan hilang saat laporan disaring per aset |
| Reservasi melebihi stok | SAL-26 | Dua baris barang yang sama di satu Sales Order lolos pemeriksaan stok |
| Nomor dokumen bentrok | GAPA-107 | Sesudah format nomor diubah, submit bisa gagal 500 berulang kali tanpa pesan |
| Pengaturan keuangan tertimpa | W5C-1 | Menyimpan halaman lama mematikan penegakan periode tanpa pemberitahuan |
| Keamanan | W7-A3, W5D-8 | Rincian disamarkan |

W5B-31: diperbaiki 31 Desember 2026 untuk baris aset dari Sales Order: faktur boleh dibatalkan lebih dulu, lalu Delivery Note (spec `asset-cancel-and-purchase-return`, Requirement 3).

## 5. Standar komponen

Heuristik H4, severity 2: tampilan, format angka dan tanggal, serta validasinya berbeda dari form lain. Pemeriksaan kode seluruh `resources/js` menemukan isian HTML bawaan di 13 berkas dan 23 `<button>` bawaan di 19 berkas. Semuanya **sudah diganti** (keputusan pemilik produk, 25 Desember 2026) dan aturannya dicatat di `docs/frontend.md`.

| Bawaan HTML | Lokasi semula | Pengganti |
|---|---|---|
| `<select>` | Quotation (templat bagian), Faktur Pajak, Posting Parity Logs, Versi Aturan pajak, PO dari beberapa PR, grid dan flex di Print Template | `Components/Select`; `ui/select` untuk daftar pendek tanpa pencarian |
| `type="date"` | Faktur Pajak, Posting Parity Logs, Versi Aturan, Posting Profile, Periode Fiskal | `DatetimePicker` |
| `type="number"` | Quick List, ukuran di Print Template, Chart, Default Rules, Versi Aturan, Posting Profile, Periode Fiskal, PO dari beberapa PR | `NumberInput` |
| `type="month"` | Laporan pajak, filter tabel | `MonthPicker` (baru, memakai panel `DateSelector` yang sudah ada) |
| `type="time"` | Filter tabel | `TimePicker` (baru, memakai panel jam yang sudah ada). Belum ada kolom bertipe jam di aplikasi, jadi hanya diuji lewat test otomatis |
| `<button>` | 19 berkas `Pages` | `Components/ui/button` |

`<button>` di dalam komponen dasar `resources/js/Components` (tabel form, pemilih ikon, editor teks, dan sejenisnya) sengaja dibiarkan karena itulah komponen standarnya.

Hampir semua layar yang berubah diuji ulang di browser (lane W12C): nilai yang tersimpan sama dengan database, dalam bahasa Inggris dan Indonesia, dan di lebar 390 px untuk layar keuangan. Layar yang semula hanya dibuka lalu diuji sampai selesai (lane W13): buka-tutup baris Neraca, Laba Rugi, dan Arus Kas; filter sumber di rincian Buku Besar; Tutup Tahun (tutup, balik, dan tutup lagi pada database yang baru di-seed: laba, jurnal penutup, Laba Ditahan, dan Neraca sama dengan hitungan tangan); Generate periode fiskal; dan penyimpanan PO dari beberapa PR. Pemilih gambar di Print Template ternyata terjangkau (Style, Advanced, Background, Add, Image); memilih gambar lewat URL dan mengunggah PNG berhasil; SVG berisi skrip tersimpan tetapi skripnya tidak berjalan di editor dan Preview.

Perubahan yang perlu diketahui:

- Enter di isian tanggal tidak lagi mengirim form di empat layar keuangan, karena `DatetimePicker` memang menahannya (keputusan 34).
- Batas angka (misalnya tahun fiskal 1900 sampai 2200) kini ditolak server dengan pesan di kolomnya, bukan oleh browser (keputusan 35).
- Pada format angka Inggris, koma di isian bilangan bulat diabaikan sebagai pemisah ribuan: `2026,6` menjadi 20266.

Laporan 21 Desember menyatakan tidak ada `<select>` bawaan. Pernyataan itu salah.

Komponen proyek sendiri punya cacat yang berdampak ke semua form: W5A-1 (`NumberInput`), V-02 dan W5A-2 (`DatetimePicker`), W5D-46 dan W5D-47 (`LinkModel`), AST-30, GAPA-408 (`role="forminput"` pada kotak centang), GAPA-501 (✓) (pencarian LinkModel), dan UIX-7 (fokus dan Escape pada dialog Tambah).

## 6. Bahasa, tampilan, dan kinerja

- Kunci terjemahan Inggris dan Indonesia lengkap: 0 kunci berbeda. Namun beberapa halaman masih menampilkan kunci mentah atau teks campur (UIX-11, UIX-12, GAPB-1, GAPC-R7, FIN-14, SAL-5, GAPC-A9).
- 208 URL disapu pada lebar 375, 768, 1024, dan 1440 dalam dua bahasa untuk mencari halaman yang melebar. Hampir semua lulus; pengecualian ada di UIX-20, FIN-16, AST-38, GAPC-A13, dan STK-74.
- Sapuan kedua mengukur arah vertikal pada semua daftar, laporan, form, dan 37 dialog di lima ukuran. Lima laporan gagal: Penjualan, Pembelian, Invoice Penjualan, Invoice Pembelian, dan Work Order. Tabelnya terjepit sampai 0 px dan tidak bisa digulir (W9C-1). Pada 1280x800, 0 dari 101 baris laporan Penjualan terlihat.
- Keyboard saja: Customer, PO, dan Stock Entry bisa disimpan. Semua form buat, 49 dialog, 140 kotak peran, dan 518 kotak izin lalu dilewati dengan tombol Tab sungguhan. Hampir semua kolom tercapai, tetapi fokus macet atau nilai berubah di beberapa tempat (W5D-46, W5D-47, W9C-4, W9C-6, W10B-2 (✓), W10B-9), dan Tab terus menambah baris kosong di beberapa tabel (W10B-1 (✓), sudah diperbaiki).
- Rincian approval, template surel, template filter, dan kartu stok lulus tata letaknya di lima ukuran layar.
- Aksesibilitas: banyak tombol ikon tanpa nama dan input tanpa label (UIX-13, STK-75, REP-6), dan kontras teks abu-abu di bawah 4,5:1 (UIX-10).
- PDF: karakter Ω, huruf Asia Timur, dan emoji hilang atau menjadi "?" (W5D-2, W5D-18). `wkhtmltopdf` yang sudah terpasang pun tidak pernah terpakai karena argumen ukuran salah tulis (V-03), jadi semua PDF dibuat `dompdf`.
- Firefox 162 dan WebKit 27.2 (mesin Safari): 220 alamat dibuka di Firefox 1280, WebKit 1280, dan WebKit ukuran iPhone 15. Tidak ada galat yang khusus satu mesin dan tidak ada halaman yang meluap ke samping; format angka dan tanggal sama. W5D-43 dan W5D-44 ditemukan di Firefox; penyebabnya di kode bersama, jadi diduga sama di mesin lain, tetapi belum diulang di sana. Dua cacat yang jarang muncul di Chromium sering terjadi di WebKit: W15-1 (✓) dan W15-2 (✓), keduanya sudah diperbaiki.
- Ponsel: isian teks berhuruf 12px, jadi Safari iOS akan memperbesar halaman setiap kali isian disentuh (W15-4). Ekor huruf g dan p pada label terpotong (W15-7).
- Kinerja: halaman login memuat 245 berkas JS, 4,9 MB (REP-10). Setiap perpindahan halaman mengirim ulang daftar semua rute, 157 dari 206 KB (W15-5).
- Beban ringan: 720 permintaan baca pada sembilan halaman, sampai delapan bersamaan, tanpa galat. Waktu tengah 0,3 sampai 0,5 detik untuk satu pengguna dan 1,1 sampai 2,2 detik untuk delapan. Server uji hanya 4 proses di mesin 2 core yang dipakai bersama, jadi angka ini tidak mewakili produksi.

## 7. Keputusan pemilik produk

Pemilik produk menyetujui semua rekomendasi di bawah pada 26 Desember 2026. Keputusannya dicatat di spec terkait (bagian "Keputusan pemilik produk 26 Desember 2026"), dan butir spec yang bertentangan sudah diubah. **Semua sudah diterapkan di kode** (diperiksa 30 Desember 2026); nomor 35, 36, 43, dan 44 memang mempertahankan perilaku sekarang. Untuk yang menawarkan dua pilihan: nomor 9 memakai tarif efektif, 32 menyimpan urutannya, 37 menjalankan proses selesai yang sama, dan 44 tidak ditambah. Nomor yang rinciannya disamarkan dicatat di luar repo.

| No | Hal | ID | Rekomendasi |
|---|---|---|---|
| 1 | Bayar valuta asing selama `payment_allocation_enabled` mati | PUR-14, SAL-20 | Tolak dengan pesan jelas sampai sakelar dinyalakan |
| 2 | PPN yang bisa dikreditkan ikut menjadi nilai aset dan disusutkan (sesuai spec sekarang) | PUR-4, GAPC-A2 | Keluarkan PPN dari nilai aset |
| 3 | Batas hari laporan memakai UTC, bukan WIB | STK-60, REP-A4, GAPA-106 | Pakai zona waktu perusahaan |
| 4 | Tanggal ledger stok = waktu submit, bukan tanggal dokumen | STK-6 | Pakai tanggal dokumen |
| 5 | Kartu "Bulan Ini" menghitung dokumen batal dan draf; WO draf dihitung "Berjalan" | REP-2, REP-A5 | Kecualikan |
| 6 | PPN dan DPP laporan 0 sebelum Faktur Pajak dicatat | SAL-U9, PUR-16 | Tampilkan PPN faktur, beri tanda "belum dicatat" |
| 7 | Jurnal milik faktur bisa dibalik dari halaman Jurnal | CLS-7 | Larang; balikkan lewat dokumennya |
| 8 | Transfer tanpa jurnal bisa dibatalkan di periode tertutup | CLS-6 | Larang |
| 9 | Diskon "Grand Total" dengan DPP Nilai Lain; AC2 dan AC5 spec bertentangan | GAPB-10 | Tetapkan satu rumus, lalu ubah spec |
| 10 | Batal Asset Movement tidak mengembalikan lokasi dan status | AST-33, GAPC-A7 | Kembalikan |
| 11 | Jurnal scrap tidak mencatat rugi (sesuai spec sekarang) | AST-36 | Bebankan nilai buku ke akun rugi |
| 12 | PR bisa dibatalkan saat PO-nya aktif | PUR-25 | Tolak |
| 13 | Quotation kedaluwarsa bisa diajukan | CRM-15 | Beri peringatan |
| 14 | Format teks yang boleh di Text Section | CRM-16 | Izinkan heading dan link; buang `style` (bagian `style` diganti keputusan 27 Desember 2026, lihat spec `quotation-section-richtext`) |
| 15 | Hak akses | STK-34 | Rincian disamarkan |
| 16 | Hak akses | AST-19, AST-20, AST-21 | Rincian disamarkan |
| 17 | PO dari PR cabang lain tersimpan di cabang aktif | GAPA-503 | Pertahankan, tambah pemberitahuan |
| 18 | PR dari menu servis tidak dihitung "Covered" di Item Requests, jadi suku cadang bisa dipesan dua kali (sesuai spec sekarang) | catatan `gapc-service` | Hitung juga |
| 19 | Mengubah aktivitas membuka lagi servis yang sudah Completed | catatan `gapc-service` | Larang |
| 20 | Aset berjadwal perawatan tidak pernah kembali "Active" (sesuai syarat rinci, bertentangan dengan tujuan ceritanya) | W5C-A2 | Kembalikan ke Active di antara dua siklus |
| 21 | Posting Profile aktif walau akun 2214 salah pemetaan | W5C-C4 | Tolak saat aktivasi |
| 22 | Batal di periode soft closed: DN dan Receipt ditolak, Stock Entry boleh | W5C-B2 | Samakan dengan spec `finance-p6-closing-revaluation` Requirement 2 butir 5a, yang membolehkan pembatalan di periode soft closed |
| 23 | Penambahan umur dan biaya perbaikan tidak mengubah jadwal penyusutan | W5C-A11 | Hitung ulang jadwal |
| 24 | Tagihan sewa berikutnya tidak mengurangi periode yang sudah ditagih | W5B-35 | Isi awal hanya sisa periode |
| 25 | Tagihan perbaikan aset yang disewa dua pelanggan selalu ke penyewa terbaru | W5C-A19 | Minta pengguna memilih |
| 26 | Aset sama dua kali dalam satu Movement; asal sama dengan tujuan | W5C-A6 | Tolak |
| 27 | Cara pembuatan PDF lampiran | W5D-4 | Rincian disamarkan |
| 28 | Cabang pada ToDo | W9B-A1 | Rincian disamarkan |
| 29 | Penyesuaian nilai aset tidak mengubah jadwal penyusutan yang tersisa | W10A-8 | Hitung ulang sisa jadwal dari nilai buku baru |
| 30 | Nilai barang yang diterima melebihi faktur; dokumen spec `purchase-dual-flow` bertentangan (`tasks.md` butir 11: nilai 0; `requirements.md` FR2 dan `design.md`: harga PO) | catatan `w10a` | Pakai harga PO, lalu samakan ketiga dokumen |
| 31 | PR dan PO yang berasal dari Work Order tidak mengubah progres Work Order, jadi suku cadangnya bisa dipesan lagi | W11A-10 | Hitung sampai PO, sama seperti PO langsung dari Work Order |
| 32 | Urutan baris barang hasil geser tidak tersimpan | V-04 | Simpan urutannya, atau hilangkan tombol geser |
| 33 | Menyelesaikan satu servis langsung mengaktifkan aset walau servis lain pada aset itu masih berjalan; menambah tugas perawatan saat aset sedang diperbaiki menjawab 500 (di luar Requirement 6.2 spec `asset-maintenance-repair`) | W11A-17 | Pakai aturan yang sama dengan pembatalan: aset aktif sesudah servis terakhir selesai |
| 34 | Enter di `DatetimePicker` di dalam form | review 25 Desember | Kirim form, seperti isian tanggal bawaan. Berlaku untuk semua form |
| 35 | Batas tahun fiskal ditolak server, bukan browser | review 25 Desember | Terima |
| 36 | Pengguna cabang hanya bisa mengajukan perbaikan untuk aset yang lokasinya di cabang dokumen; aset tanpa lokasi ikut ditolak. Sudah dipasang sebagai pilihan yang aman, spec belum mengaturnya. Pemeriksaan terjadi saat pengajuan, jadi aset yang pindah cabang sebelum servisnya disetujui tetap diproses | W11A-14 (✓) | Pertahankan |
| 37 | Servis yang diberi status Completed lewat Add Activity: tanggal selesai kosong dan aset tetap berstatus rusak. Spec menunda kasus ini ("diabaikan sementara") | GAPC-S4 | Jalankan proses selesai yang sama dengan tombol Complete, atau hilangkan pilihan Completed dari dialog itu |
| 38 | Keamanan; rincian disamarkan | STK-33, CRM-12 | Lihat laporan lengkap |
| 39 | Isi laporan: Sparepart Usage memuat servis draf dan batal; CSV Purchase Invoice tanpa kolom status; kode PI tidak tampil bila nomor faktur pemasok kosong | STK-69, W7-B3, W5D-16 | Keluarkan draf dan batal seperti laporan lain, tambahkan status, dan pakai kode PI sebagai cadangan |
| 40 | Quotation tidak punya menu di desk mana pun | UIX-14 | Tambahkan ke desk Sales |
| 41 | Pengembalian aset tidak mengosongkan pemegangnya | GAPC-A5 | Kosongkan |
| 42 | Servis tanpa suku cadang tidak punya tombol Start Work | W11A-6 | Tampilkan |
| 43 | Nomor dokumen memakai bulan saat pengajuan, bukan tanggal dokumen | GAPA-109 | Tetap |
| 44 | Tidak ada tombol membuat Sales Invoice dari Delivery Note | SAL-4 | Terserah kebutuhan; alurnya bisa lewat Sales Invoice |

FIN-19 (severity 1) diputuskan 26 Desember 2026 dan sudah diterapkan: versi pajak dengan faktor DPP lebih dari 1 ditolak (spec `finance-p3-tax-engine`).

## 8. Yang lulus

- Jurnal SO dan PO jalur lurus seimbang. Akun 2214 kembali 0 untuk barang bersatuan dasar.
- PPN, PPh, alokasi pembayaran, selisih kurs, revaluasi, Faktur Pajak keluaran dan masukan, serta tutup tahun 2025 dan 2026. Laba 2026 Rp19.028.315,49 cocok dengan hitungan manual, dijalankan dan dibalik dua kali.
- Item Requests sampai menjadi PR dan PO; retur dan alokasi Purchase Invoice; revaluasi dan pembalik otomatis tanpa jurnal dobel; retry posting GL tanpa jurnal dobel.
- Penolakan periode tertutup, dengan dan tanpa izin `post_in_soft_closed`, kecuali W7-1 dan W5C-B2.
- Penjualan aset dengan akumulasi penyusutan: laba dan rugi cocok dengan hitungan manual, di atas dan di bawah nilai buku, garis lurus dan saldo menurun.
- Setelan modul berpengaruh benar pada dokumen baru: masa berlaku quotation, gudang, termin, pajak, jatuh tempo tiket, dan toleransi.
- Tautan reset sandi: ditolak bila kedaluwarsa atau dipakai dua kali.
- Kombinasi berpasangan tanpa selisih: Journal Voucher, Work Order, penyesuaian nilai aset, Item, Supplier, Account, Tax, User, Role, dan Warehouse.
- Menggeser kolom daftar dengan mouse, serta mengubah Chart di dashboard. Geser baris barang jalan di layar, tetapi urutannya tidak tersimpan (V-04).
- Di salinan tambalan, lalu sebagian besar diulang di kode asli: Import Items PR ke PO, WO ke PO, WO ke PR, dan WO ke SO; batal servis yang sedang berjalan; batal servis dan penyesuaian nilai di periode soft closed (boleh, sesuai spec) dan hard closed (penyesuaian nilai ditolak dengan pesan jelas selama penegakan periode menyala); hapus baris pertama, tengah, dan terakhir pada SO 25 baris (total layar, hitungan manual, dan database sama: Rp321.900), serta alur Maintenance sampai Work Order selesai.
- Persentase perubahan harian pada Number Card (jumlah, total, rata-rata) sama dengan hitungan SQL.
- Persetujuan dari layar pada 13 jenis dokumen: satu dan dua tingkat, tolak, ajukan ulang, batal saat menunggu, dan penyetuju yang bukan haknya (403). Jurnal dan stok baru terbentuk sesudah persetujuan akhir. Pengecualian: tiga jenis dokumen aset (akar P), penyetuju cabang lain (GAPA-201), dan PDF (W11C-18, W11C-20).
- Posting GL lewat antrean (kolom `posting_executions`, tidak ada tombolnya di layar).
- Klik ganda sungguhan pada Simpan dan Submit hanya mengirim satu permintaan.
- Penolakan 404 untuk baca, ubah, cetak, dan PDF lintas cabang pada 12 jenis dokumen, kecuali yang disebut di temuan.
- Trial Balance, Neraca, Laba Rugi, dan Arus Kas cocok dengan buku besar.
- Penyusutan garis lurus dan saldo menurun ganda dengan parameter wajar.
- Pembatasan percobaan login, undangan pengguna, penolakan berkas berbahaya, izin halaman per peran, dan penolakan tab basi (409).
- Menu Reports di tujuh desk sama dengan tabel di spec `modul-laporan` 17.5. Pengguna sales dan gudang hanya melihat laporan yang boleh mereka buka, tanpa grup kosong. Alamat laporan dari desk yang tidak memuatnya berpindah ke desk default.
- Persentase pada Number Card (nilai, arah, dan warna) cocok dengan database, kecuali perubahan 0% yang tampil sebagai kenaikan (W13-15).
- Alur lengkap di WebKit ukuran iPhone 15 (sentuhan), WebKit 1280, dan Firefox 1280: Purchase Request dan Sales Order diisi, ditolak bila kosong, lalu disimpan. Nilainya sama dengan database (12,5 x 123.456,75 + PPN 11% = 1.712.962,41).
- Di WebKit ukuran iPhone juga: menu samping, pencarian, daftar ke rincian dan kembali, pengajuan yang ditolak karena stok kurang, lampiran PDF, komentar dengan huruf é ñ 日本, halaman cetak, pemilih tanggal laporan, mode gelap, serta keluar lalu tombol Back.
- Pemeriksaan akhir (`finance:reconcile-*`):

| Pemeriksaan | `main` | `iso` |
|---|---|---|
| Buku besar | Lulus | Lulus |
| Saldo akun | Lulus | Lulus |
| Sub-ledger | **Melanggar**: 6 saldo per pihak dan 3 selisih pembayaran | Lulus |

Sebab pelanggaran di `main` sudah ditelusuri:

- Enam selisih saldo per pihak cocok, sampai pembulatan sen, dengan pembayaran USD yang masuk sebagai rupiah (akar L): tiga pelanggan (Rp355.177,80; Rp411.297.178,45; Rp2.730.231.049,36) dan tiga pemasok (Rp1.820.366,22; Rp390.620.622,26; Rp1.192.265.105,86). Angka ini per 31 Desember 2026, karena ada pembayaran uji yang bertanggal sampai hari itu.
- Tiga selisih pembayaran berasal dari faktur hasil amend yang membawa `paid_amount` lama (akar A): SalesInvoice-0021/26-1, SalesInvoice-0022/26-1, dan PurchaseINV-0005/26-1.

Angka "duplikasi posting" juga sudah ditelusuri: 3 kelompok di `main` dan 9 di `iso` adalah aset yang dijual dua kali (akar R); sepuluh lagi di `main` bukan dobel: delapan dari Journal Voucher uji yang memang berisi baris kembar, dan dua dari penerimaan stok yang nilai barang dan biaya tambahannya sama; 36 sisanya di `iso` adalah tutup tahun yang dijalankan dan dibalik. "Akun hilang" hanya baris tanpa akun lawan, bukan data rusak.

### Klaim agent yang dibatalkan atau diturunkan

| Klaim | Putusan |
|---|---|
| Menonaktifkan satu-satunya skema approval dibatalkan sistem (GAPA-207) | Dibantah; nilai tersimpan |
| Aktivitas servis bisa diubah lintas cabang (AST-16) | Dibantah; ditolak, walau dengan 500 |
| Saldo 1241, ledger, dan tabel stok tidak sama (STK-70) | Sesuai rancangan: barang diterima belum ditagih |
| PO dari PR cabang lain (GAPA-503) | Sesuai spec; lihat keputusan 17 |
| Aset tidak kembali Active sesudah perawatan (W5C-A2) | Sesuai syarat rinci spec; lihat keputusan 20 |
| Format angka mata uang tidak dipakai di mana pun (W5D-24) | Keliru: disalin ke format bawaan saat mata uang bawaan diganti. Yang benar hanya isiannya menerima teks bebas |
| Klik Simpan pertama tidak mengirim (SAL-23) | Tidak terulang di form yang sama; diturunkan ke 1 |

## 9. Yang tidak diuji

Pemilik produk menerima daftar ini sebagai batas pengujian (26 Desember 2026), termasuk WebKit sebagai pengganti Safari dan perangkat iPhone.

Baris "belum diuji" di catatan semua lane sudah ditelusuri dan dijalankan. Yang tersisa:

**Fiturnya tidak ada atau tertutup bug lain**

| Hal | Penghalang |
|---|---|
| NPWP pada Faktur Pajak masukan, cetak barcode, ganti nama filter | Fiturnya tidak ada |
| Hapus massal Items | Barang tidak bisa dihapus (INV-5) |
| `TimePicker` di layar | Tidak ada kolom bertipe jam di aplikasi |

**Terhalang lingkungan**

| Hal | Penghalang |
|---|---|
| Surel sampai ke kotak masuk, login Google, notifikasi langsung | Butuh layanan luar; surel diperiksa di log |
| Toast "Dokumen disimpan di cabang X" pada Delivery Note dan Sales Invoice dari layar | Dokumen cabang lain tidak bisa dipilih, dan pindah cabang di tengah pengisian ditolak 409. Pada Payment Entry sudah lulus dari layar |
| CSV dibuka di Excel | Tidak terpasang; berkas diperiksa dengan pembaca CSV standar |
| iPhone, Android, dan Safari macOS sungguhan | Tidak tersedia. Mesin WebKit diuji dengan emulasi ukuran dan sentuhan iPhone 15, jadi papan ketik layar, pembesaran halaman, dan kamera barcode belum terlihat |

**Dilewati**

| Hal | Alasan |
|---|---|
| Uji beban berat, simpan bersamaan dalam jumlah besar, data seukuran produksi, dan `range()` tanpa batas | Bisa menjatuhkan mesin 2 core ini, yang juga dipakai proyek lain. Beban ringan sudah diukur (bagian 6) |
| Kombinasi lima field atau lebih; empat field di luar dokumen uang dan stok | Pemilik produk menetapkan batas empat field sebagai cukup, 26 Desember 2026. Bug yang hanya muncul dari gabungan lima field tertentu masih bisa lolos |
| Sel baris baru pada tabel yang terus bertambah saat Tab | Dulu tidak pernah habis (W10B-1, sudah diperbaiki; Tab kini keluar dari tabel). Kolom lain di semua form dan dialog sudah pernah mendapat fokus; pada form yang macet, hanya sesudah kolom berikutnya diklik |

Suite Vitest dijalankan per folder sampai `fa107cfa` dan semuanya lulus. Sembilan test `SearchBar` sempat habis waktu saat mesin padat dan lulus ketika diulang sendiri. Sesudah perbaikan W15-3 dan GAPA-501, 4.216 test frontend yang terkait `NumberInput` dan diskon serta 495 test server yang terkait pencarian juga lulus. Suite PHPUnit lengkap tidak dijalankan, hanya test pada area yang berubah (aset, servis, dan pencarian data). Sembilan belas test di tiga berkas (`AssetItemsShowPartitionTest`, `AccountIsContraRemovedTest`, `InvoiceChildLookupBranchTest`) gagal karena PHP di mesin ini tidak punya `PDO::sqliteCreateFunction()`, bukan karena perubahan ini.

## 10. Urutan perbaikan yang disarankan

1. Celah keamanan: J, K, S, GAPA-401, AUTH-3.
2. Penjaga status, rujukan, dan kunci dokumen: A, B, H, P. Satu penjaga bersama menutup temuan paling banyak.
3. Kebenaran stok dan uang: C, D, E, F, G, I, L, M, Q, R, T, U.
4. Komponen isian: W5A-1, W5A-2, V-02, W5D-46, W7-3, W7-4. Satu perbaikan berlaku untuk semua form.
5. Kerusakan data master dan aset: N, V-01.
6. Halaman putih dan alur buntu: UIX-1, AST-30, W5C-A15 (akar O dan W5B-15 sudah selesai).
7. Penyaringan cabang, lalu cetakan dan laporan (W8-4, W8-5, W9C-1).
8. Severity 2 dan 1.

Sebaiknya setiap akar di bagian 3 mendapat test sebelum diperbaiki. Test otomatis baru hanya ada untuk perbaikan di bagian 2.5.

## 11. Sisa data uji

- Database `erp` dan `erp_test` berisi data uji. Isi lama ada di `/home/dev/projects/.qa-e2e-2026-12-24/backup-*-sebelum-reset.sql.gz`.
- Dari uji Safari dan Firefox, di `erp_test`: Purchase Request DRAFT/0076 sampai DRAFT/0080, Sales Order DRAFT/0119 sampai DRAFT/0121, serta satu lampiran PDF dan komentar pada DRAFT/0119.
- Langkah ulang, bukti, dan cakupan rinci setiap temuan ada di `/home/dev/projects/.qa-e2e-2026-12-24/notes/`, di luar repo. Ringkasan bukti severity 3 dan 4 ada di `rincian-sev-3-4.md` pada folder yang sama.

## 12. Backlog dari uji ulang 30 Desember 2026

Diuji pada branch `fix/qa-keamanan-2026-12-26` (commit `044b1aab`). Status perbaikan ada di subbagian bawah. RT30D-1 dan RT30D-2 juga ada di `main`; RT30D-3 tidak dibandingkan.

| ID | Severity | Temuan | Sebab (dari pembacaan kode) |
|---|---|---|---|
| RT30D-1 | 4 | Ajukan Purchase Request tanpa dokumen sumber berakhir 500 sesudah batas waktu 30 detik (2 dari 2 percobaan, tanpa skema persetujuan aktif). Status tetap Draf, tetapi nomor seri terpakai tiap percobaan. | `PurchaseRequestService::onApproved` memanggil `ModelConnection::search()` dengan daftar id kosong, sehingga filternya hilang dan semua baris `model_connections` diproses. |
| RT30D-2 | 3 | Sesudah dokumen baru dibuat, tombol Batal tidak jalan sampai halaman dimuat ulang, tanpa pesan (terbukti pada Quotation). | `onCancel` di `FormPage.jsx` memakai data dokumen yang basi. `amend` berpola sama, belum diuji. |
| RT30D-3 | 1 | Toast "Berhasil" muncul saat halaman dibuka tanpa aksi (terlihat pada Asset Movement). | Belum diketahui. |

### Uji ulang 31 dan status perbaikan (branch `backlog/rt30d`, 30 Desember 2026)

Test otomatis dijalankan GitHub Actions; belum diulang di browser.

| ID | Status | Keterangan |
|---|---|---|
| RT30D-1 | Diperbaiki | `ModelConnection::scopeSearch`: `[] == null` bernilai true. Sekarang id kosong tidak cocok dengan baris mana pun. |
| SAL-6 | Diperbaiki | Batal Sales Invoice mengurangi `billed_quantity` baris SO dan menghitung ulang status SO. Data yang sudah telanjur salah tidak diperbaiki otomatis. |
| RT31-2 | Diperbaiki | Mark Done PO/SO: daftar selisih dikirim sebagai string JSON dengan pesan terbaca di depan. |
| RT30D-2 | Diperbaiki | `onCancel` dan `amend` tidak lagi memakai data dokumen yang basi. |
| RT31-4 | Diperbaiki | Form Delivery Note tidak memuat baris yang sudah terkirim penuh. |
| RT30D-3 | Diperbaiki | GET latar (`<WhenVisible>`, `router.reload`) yang lambat memunculkan toast; sekarang tanpa toast loading/sukses (branch `fix/qa-e2e-backlog`). |
| RT31-1 | Diperbaiki | Lihat RT33-1. |
| RT32-1 | Diperbaiki | Rincian selisih Tandai Selesai PO memakai nama barang, termasuk barang yang sudah dihapus. |
| RT33-1 | Diperbaiki | Toast "Gagal" ganda (= RT31-1 dan RT32-2): reload GET async tidak lagi mereset penanda galat yang sudah ditampilkan. |
| RT33-2 | Diperbaiki | Tandai Selesai dan Sinkronkan Item ditolak untuk PO/SO draft, menunggu persetujuan, ditolak, atau batal; `submitted_at` tidak lagi tertulis ulang. |
| RT33-3 | Diperbaiki | PO batal atau ditolak melepas `ordered_quantity` baris Purchase Request (keputusan 31 Desember 2026). Baris yang sudah terlanjur tertahan baru terhitung ulang pada peristiwa PO berikutnya. |
| RT33-4 | Diperbaiki | PO (termasuk hasil amend) ditolak saat diajukan atau disetujui bila Purchase Request sumbernya batal atau tidak berlaku. |
| RT31-3 | Diperbaiki | Keputusan pemilik produk 30 Desember 2026: PO dan SO Selesai menolak penerimaan, pengiriman, dan faktur baru; retur tetap boleh. Ada tombol Buka Kembali dengan konfirmasi. Tandai Selesai ditolak selama ada dokumen draft atau menunggu persetujuan (retur draft tidak dihitung), dan untuk PO selama barang stok atau aset tetap di luar PO yang diterima tidak sama dengan yang difaktur, atau non-stok lain (jasa, ongkir) di luar PO diterima belum difaktur. Barang di luar SO ikut diperiksa dengan aturan yang sama sejak 31 Desember 2026, dan aset di luar SO yang sudah dikirim boleh difaktur atas SO yang sama. |

### Status sisa backlog (branch `fix/qa-e2e-backlog`, 31 Desember 2026)

Test sudah ditulis, belum dijalankan; belum diulang di browser.

| ID | Status | Keterangan |
|---|---|---|
| INV-1 | Diperbaiki | Varian dicocokkan per atribut dan nilai; simpan ulang tidak mengubah atau menambah varian. Varian yang rusak dipulihkan saat barang disimpan lagi. Barang yang sudah punya varian ganda tidak digabung otomatis. |
| GAPC-A1 | Diperbaiki | Nilai faktur dibagi ke pecahan aktif menurut unit terhadap qty diterima; bagian pecahan batal/ditolak tidak dialihkan; faktur parsial dialokasikan FIFO per penerimaan tanpa aset baru, unit belum ditagih memakai taksiran pesanan, batal faktur menghitung ulang aset draft. Pecahan bisa diedit tanpa nilainya kembali penuh. Data yang sudah dobel tidak diperbaiki otomatis. |
| W5C-A12 | Sudah beres | Model aset memakai `public static $service`; diuji `AssetApprovalDecisionTest`. |
| W5D-1 | Diperbaiki (cetak di browser) | Helper browser membaca angka menurut bahasa template. Render server sudah membaca dengan benar, karena angkanya selalu diformat gaya `id` di semua bahasa. |
| RT30D-3 | Diperbaiki | Lihat tabel di atas. |
| RT34-1 | Tidak diubah | Bawaan `goey-toast` 0.5.0: toast berisi rincian menutup rinciannya sekitar 3 detik sesudah tampil (`displayDuration` bawaan 4 detik), lalu animasi tutup 0,9 detik sebelum hilang. |

## 13. Status akhir severity 4 dan 3 (1 Januari 2027)

Severity 4 selesai lewat PR #431, #432, dan #433; severity 3 lewat PR #434, #435, #437, #438, #439, dan PR lanjutannya. Semua keputusan pemilik produk dicatat di spec masing-masing.

Dasar penilaian severity 3: 160 temuan terbuka dicocokkan dengan kode pada 31 Desember 2026 (43 sudah beres, 117 belum, sebagian, atau perlu diuji), lalu dikerjakan. Pada 1 Januari 2027, 40 temuan yang tidak disebut di commit atau PR diperiksa ulang di kode oleh reviewer independen: 39 selesai, satu sebagian (W5C-A17) dan langsung diperbaiki.

Uji ulang browser 1 Januari 2027 (dua lane, 19 butir, lalu 10 butir atas perbaikannya) menemukan 14 masalah baru, semua sudah diperbaiki:

| ID | Severity | Temuan | Perbaikan |
|---|---|---|---|
| Z1-1 | 1 | Pesan Required Date di PO memuat cap waktu mentah | Batas tanggal ditulis `d-m-Y` menurut zona perusahaan |
| Z1-2 | 3 | Cetak Quotation tersimpan masih membulatkan harga | Migrasi `2027_01_01_000002` |
| Z1-3 | 2 | Qty pecahan pada cetakan berbahasa Indonesia memakai titik | Pemisah angka mengikuti bahasa templat, sama di pratinjau dan PDF server |
| Z1-4 | 1 | Pesan tolak batal DN dan PR tidak menyebut dokumennya | Nomor faktur atau retur disebut |
| Z1-5 | 2 | PDF server berbahasa Inggris memakai pemisah angka Indonesia | Mengikuti bahasa templat |
| Z1-6 | 1 | Pesan tanggal sewa menyebut "tujuan"/"recipient" | Label awal dan akhir tanggal sewa; pesan tampil di bawah isiannya |
| Z1-7 | 3 | Rentang sewa Sales Order draft tidak bisa dimajukan | Tanggal akhir cukup tidak sebelum tanggal mulai; sewa yang terlambat dicatat boleh |
| Z2-1 | 2 | PDF laporan berbaris banyak menjawab 500 | Batas 1.000 baris dengan pesan; tabel dipecah supaya hemat memori |
| Z2-2 | 3 | Ringkasan penyusutan di dashboard tidak mengikuti Aturan Cabang | Mengikuti cabang aset |
| Z2-3 | 2 | Grafik General Ledger per Bulan selalu kosong | Kolom tanggal diperbaiki (migrasi `2027_01_01_000001`) |
| Z2-4 | 3 | Editor templat tidak mengirim simpan lagi sesudah satu simpan gagal | Adapter simpan sendiri (`templateStorage.js`) |
| Z2-5 | 2 | PDF laporan berkolom banyak memotong angka | Kolom memuat angka terpanjangnya; huruf mengecil bila perlu |
| Z2-6 | 1 | Judul tabel muncul di tengah halaman PDF | Judul digambar di atas tiap halaman |
| Z2-7 | 2 | Perubahan selagi simpan otomatis berjalan tidak tersimpan di editor templat | Dikirim sesudah simpan pertama selesai |

Temuan severity 2 dan 1: lihat bagian 14.

## 14. Status severity 2 dan 1 (1 Januari 2027)

Ke-424 baris temuan severity 2 dan 1 pada lampiran dicocokkan dengan kode pada 1 Januari 2027, lalu dikerjakan di PR #441:

| Hasil pencocokan | Jumlah |
|---|---|
| Masih ada, dikerjakan | 314 |
| Sudah beres lewat PR sebelumnya | 73 |
| Duplikat temuan lain | 14 |
| Butuh keputusan pemilik produk | 12 |
| Memang disengaja menurut spec | 7 |
| Diuji di browser, tidak ada lagi (CLS-10, FIN-16, SAL-23, W5D-37) | 4 |

Perilaku yang berubah dicatat di spec masing-masing (cari "1 Januari 2027").

Uji browser sesudah perbaikan (dua lane) menemukan masalah berikut, semuanya sudah diperbaiki:

| ID | Severity | Temuan | Perbaikan |
|---|---|---|---|
| Y1-1 | 3 | Back pada dialog form yang berubah menutup form walau memilih Batal | Penjaga Back didaftarkan sebelum Inertia (`setupBackGuard`) |
| Y1-2 | 4 | Mode ubah dashboard menjadi halaman kosong | Sumber terjemahan blok dashboard dilengkapi |
| Y1-3 | 2 | Filter kolom angka menolak format angka Indonesia | Filter membaca format angka pengguna |
| Y1-4 | 3 | Select dan Textarea wajib yang kosong menahan Simpan tanpa pesan (akar W5C-A9 dan W5D-22) | Pesan wajib tampil di isiannya |
| Y1-5 | 2 | Wizard PO menampilkan kunci terjemahan mentah | Galat diterjemahkan di satu tempat |
| Y2-1 | 2 | Dialog tambah memfokuskan tombol Batal | Fokus ke isian pertama yang bisa diisi |
| Y2-2, Y2-3 | 2 | Negara dan mata uang yang terpakai bisa dihapus atau dijawab 500 | Ditolak dengan pesan |
| Y2-4 | 3 | Form Asset Category meluber di semua lebar | Lebar grid dibatasi, juga di Approval Scheme dan Default Rules |
| Y2-5 | 1 | Simpan templat cetak dengan kiriman tak lengkap dijawab 500 | Modul dibaca dari daftar izin |
| Y2-6 | 2 | Pengguna tanpa peran tidak bisa mention di tiket | Mengikuti aturan tiket yang terbuka |
| Y2-7 | 2 | Saran mention di dialog kirim email berupa kunci mentah | Diterjemahkan |
| Y2-8, Y2-9 | 1 | Editor templat: gambar rusak tanpa pesan; label blok tidak ikut bahasa | Pesan tampil; label diterjemahkan |
| Y2-10 | 2 | Penolakan hapus hanya tampil sebagai toast 5 detik di belakang dialog hapus | Pesan menetap di dialog, tombol mati selama permintaan berjalan |
| Y2-11 | 1 | Fokus hilang sesudah "Abaikan" draf dan sesudah dialog bertumpuk ditutup | Fokus ke isian pertama, atau kembali ke isian pembuka |
| Y2-12 | 1 | Saran mention memuat kolom internal; kategori blok editor templat tetap Inggris | Kolom internal disaring; kategori diterjemahkan |

Yang belum selesai di PR #441:

- PUR-19 dan REP-10 belum dikerjakan. W5A-12, W5D-35, W9C-7, W9C-8, UIX-12, dan GAPC-H9 baru sebagian.
- Keputusan yang muncul selama pengerjaan (termasuk 12 baris di atas) sudah disetujui pemilik produk pada 1 Januari 2027. Penerapannya menyusul di PR berikutnya.
- UIX-19 (istilah yang seragam, mis. "Barang" dan "Kode Barang") dikerjakan di PR tersendiri.

## Lampiran: semua temuan

Kolom "Cek":

| Kode | Arti |
|---|---|
| B | Diulang pengawas di browser atau HTTP |
| K | Diperiksa pengawas di kode atau database |
| P | Terbukti oleh pemeriksa independen |
| P? | Pemeriksa tidak bisa memastikan |
| S | Seluruhnya atau sebagian sesuai spec sekarang; perlu keputusan |
| A | Terbukti oleh agent penemu, belum diperiksa pihak kedua |
| R | Akarnya sama dengan temuan lain yang sudah diperiksa pihak kedua |
| A? | Dugaan, atau baru terlihat sekali |

### Pengawas

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| V-01 | 3 | DATA/H5 | Instalasi baru hanya mempunyai 1 dari 7 pajak bawaan karena `PreferenceSeeder` tidak mengisi `tax_engine_calc_enabled` | B |
| V-02 | 3 | H5/H9 | Mengetik tanggal tanpa jam di `DatetimePicker` diam-diam kembali ke nilai lama | B |
| V-03 | 2 | H1/DATA | `wkhtmltopdf` tidak pernah terpakai: `PdfExportService` mengirim `mm` sebagai argumen terpisah sehingga selalu gagal dan diam-diam memakai `dompdf` | B |
| V-04 | 2 | H1/DATA | Baris barang bisa digeser dan Simpan menjawab "Success", tetapi urutannya tidak tersimpan; tabel item tidak punya kolom urutan (terlihat di Sales Order) | B+K |

### Inventory (master)

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| INV-1 | 4 | DATA/H5 | Simpan ulang barang dengan 2+ atribut (tanpa ubah atribut) merusak nilai varian dan melahirkan varian ganda | K+P |
| INV-2 | 3 | DATA/H1 | Ubah Kategori tidak tersimpan, tetapi muncul "Success" | P |
| INV-3 | 3 | DATA | Atribut numerik kehilangan nilai 0 | P |
| INV-5 | 3 | DATA/H3 | REGRESI V-24 - barang baru tanpa transaksi tidak bisa dihapus | P |
| INV-13 | 3 | DATA/H5/H9 | Barang yang punya foto tidak bisa disimpan dari form ("Isian gambar harus berupa sebuah array") | P |
| INV-14 | 3 | DATA/H5/H9 | Barcode di halaman varian tidak bisa disimpan (nama field tidak cocok; format lain 500) | P |
| INV-4 | 2 | H5/H9 | Atribut numerik dengan increment lebih besar dari rentang menghasilkan 500 | P |
| INV-6 | 2 | DATA/H5/KEAMANAN | Kode unik bisa dilewati lewat field `id` pada POST (Item, Gudang; juga Unit/Attribute menurut kode) | P |
| INV-7 | 2 | DATA/H5 | Barcode kembar antar-barang dan dalam satu barang diterima | P |
| INV-8 | 2 | H5/H9 | Deskripsi barang sangat panjang menghasilkan 500 | P |
| INV-9 | 2 | DATA/H5 | Kategori menerima `type` sembarang (`zzz<b>x</b>`) | P |
| INV-10 | 2 | DATA/H5 | Nilai varian di luar daftar atribut (termasuk HTML) diterima dan masuk kode SKU | P |
| INV-11 | 2 | DATA/H5 | PUT gudang tanpa `branch` memindahkan gudang ke cabang aktif; `pic: null` tidak mengosongkan PIC | P |
| INV-12 | 2 | H9/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| INV-15 | 2 | DATA/H5 | Barang alternatif kembar (termasuk arah terbalik) diterima | P |
| INV-17 | 2 | H5/H9 | Satu satuan master dengan faktor raksasa membuat SEMUA barang baru di grup itu gagal disimpan | P |
| INV-18 | 2 | DATA/H5 | Melepas nilai atau seluruh atribut dari barang meninggalkan varian lama tetap aktif | P |
| INV-19 | 2 | H1/H4 | Sesudah Simpan barang baru (tanpa atribut) form tetap di /items/create | P |
| INV-20 | 2 | DATA/H1/H5 | Unit Bawaan bisa diubah di form, tetapi server diam-diam mengabaikannya bila barang have_transactions | P |

### CRM, Supplier, Quotation

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| CRM-10 | 4 | DATA/KEAMANAN | Quotation Submitted/Canceled masih bisa diubah, di-amend saat draft, dan di-submit ulang lewat HTTP | K |
| CRM-1 | 3 | DATA | Nilai baris Quotation/order bergeser ±0,01 karena "diskon" pembulatan muncul padahal tidak ada diskon | P |
| CRM-2 | 3 | DATA/H1 | Referensi dokumen asal (referenceable) hilang saat simpan: Sales Order dari Quotation tidak tertaut | P |
| CRM-3 | 3 | DATA/H1/H9 | Sales Order dari Quotation: satuan baris tidak terbawa dan kolom "Unit" tidak tampil di tabel | P |
| CRM-4 | 3 | DATA/H2 | Cetak Quotation membulatkan qty desimal dan harga (qty 2,5 tercetak "3", harga 10.000,33 tercetak "10.000") | P |
| CRM-6 | 3 | DATA/H3 | Menghapus cabang pelanggan di form tidak pernah menghapusnya | P |
| CRM-8 | 3 | H5/H9 | Status Lead "Converted" bisa dipilih manual dari form; halaman rincian lalu kosong total | P |
| CRM-16 | 3 | DATA | Isian kaya Text Section menghapus heading/blockquote/link saat disimpan; style/class/id tetap lolos | P |
| CRM-21 | 3 | DATA/KEAMANAN | Mengubah Quotation memindahkan cabang dokumen ke cabang aktif sesi (melanggar Aturan Cabang) | P |
| CRM-5 | 2 | H2 | Cetak Quotation: baris pajak tanpa label (hanya angka 19.250) | P |
| CRM-7 | 2 | DATA | Provinsi tidak disalin ke cabang utama pelanggan | P |
| CRM-9 | 2 | H9 | Konversi Lead yang namanya sama dengan Customer lain menghasilkan 500 | P |
| CRM-11 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| CRM-12 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| CRM-13 | 2 | H9 | Nilai besar/teks panjang pada Quotation menghasilkan 500 | P |
| CRM-14 | 2 | DATA/H5 | Satuan milik barang lain diterima pada baris Quotation | P |
| CRM-15 | 2 | H5 | Quotation kedaluwarsa (valid_until lewat) bisa di-submit tanpa peringatan | P |
| CRM-19 | 2 | H2/H4 | Field "Jumlah" di form/rincian Quotation tanpa PPN, berbeda dengan daftar, cetak, dan DB | P |

### Finance (master, jurnal)

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| FIN-1 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| FIN-2 | 3 | DATA/H5 | Edit draft JV milik cabang lain oleh pengguna cabang utama memindahkan voucher ke cabang aktif | P |
| FIN-4 | 3 | DATA | Memindah grup akun ke root lain tidak mengubah jenis laporan akun turunannya | P |
| FIN-5 | 3 | DATA/H5 | Akun yang sudah punya jurnal bisa diubah menjadi grup | P |
| FIN-3 | 2 | DATA/KEAMANAN | Nomor akun bisa ganda dengan mengirim `id` di body | P |
| FIN-6 | 2 | H5/H9 | Akun induk tidak divalidasi (bukan grup diterima; diri sendiri/keturunan 500) | P |
| FIN-7 | 2 | DATA/H5 | Simpan termin pembayaran dengan id baris asing menghapus semua baris tetapi sukses | P |
| FIN-8 | 2 | H5/H9 | Termin: tempo > 255 hari galat 500, desimal dibulatkan diam-diam | P |
| FIN-9 | 2 | H5 | Termin menerima diskon minus dan jenis diskon sembarang; porsi 0% diterima | P |
| FIN-11 | 2 | H5/H9 | Metode Bayar menerima akun grup dan deskripsi terlalu panjang jadi 500; lookup `/model` salah tipe juga 500 | P |
| FIN-13 | 2 | H3/H5 | Akun tingkat teratas (root) tidak bisa disimpan karena induk diwajibkan | P |
| FIN-14 | 2 | H2/H4 | Kolom tanggal Buku Besar tampil sebagai kunci mentah `finances.generalLedger.columns.transaction_date` | P |
| FIN-15 | 2 | H10/H4 | Teks bantuan "Tambah Kurs" menjanjikan koreksi otomatis padahal kurs ganda ditolak | P |

### Finance (tutup buku, alokasi, valas)

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| CLS-7 | 3 | DATA/H5 | Jurnal milik Sales Invoice / Payment Entry bisa dibalik dari halaman Jurnal; status dokumen dan sub-ledger jadi tidak cocok | P |
| CLS-9 | 3 | DATA/H9 | Membatalkan alokasi yang jurnalnya sudah dibalik memberi galat 500 dan alokasi macet | P |
| CLS-1 | 2 | DATA/H5 | Retur bertahap tidak menjumlah kembali ke pajak faktur asal; sisa 0,01 menggantung di retur dan GL | P |
| CLS-2 | 2 | H1/H5/H9 | Preview revaluasi periode yang sudah diposting tetap menawarkan "Post revaluation", lalu ditolak server | P |
| CLS-3 | 2 | H2/H5/H8 | Filter "Cabang" di laporan keuangan memuat cabang alamat pelanggan/pemasok | P |
| CLS-4 | 2 | DATA/H5 | Submit Sales Invoice bertanggal di periode tertutup/tanpa periode gagal tetapi nomor faktur final sudah terpakai | P |
| CLS-5 | 2 | H1/H9 | Submit Payment Entry bertanggal di periode hard closed memberi galat 500 "Server Error" | P |
| CLS-6 | 2 | DATA/H5 | Stock Entry transfer tanpa jurnal bisa dibatalkan di periode hard closed | P |
| CLS-8 | 2 | DATA/H5 | Faktur bersisa di bawah 1 sen tidak bisa dilunasi; pembayaran sisa sangat kecil membuat alokasi tanpa jurnal | P |
| CLS-10 | 2 | H1/H3 | Sesudah Simpan Sales Invoice baru dari Sales Order, dokumen tetap "Not Saved" dan tombol Submit tidak ada sampai halaman dimuat ulang | P |
| CLS-11 | 2 | H9 | Submit Sales Invoice sesekali memberi 500 "SAVEPOINT trans2 does not exist" saat server sibuk | P |

### Purchase

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| PUR-1 | 4 | DATA/H1 | Penerimaan barang bersatuan lusin memakai satuan campur: stok dinilai 12x lipat (sebelum PI) dan PO jadi "Over Received" | K+P |
| PUR-2 | 4 | DATA | Sesudah PI, nilai stok barang bersatuan lusin tetap salah: hanya 2 dari 24 pcs dinilai, valuasi 595.000/pcs (seharusnya 45.000), dan stok berbeda dari GL 1241 | K+P |
| PUR-3 | 4 | DATA | Cancel Purchase Invoice membatalkan jurnal saja: billed_quantity PO, status PO "billed", dan penilaian stok tidak dikembalikan | K+P |
| PUR-5 | 4 | DATA/KEAMANAN | Dokumen PO/PR/Receipt submitted/canceled bisa di-PUT, di-submit ulang, dan di-amend saat draft/paid (kelanjutan CRM-10); amend PI paid + submit menghasilkan jurnal hutang ganda | K |
| PUR-10 | 4 | DATA | PO over_received/over_billed bisa dibatalkan walau Receipt dan PI aktif (hutang jalan) | K+P |
| PUR-11 | 4 | DATA/H5/KEAMANAN | Debit note menerima harga 3x lipat dari faktur asal; akun aset jadi minus dan faktur asal berstatus "paid" tanpa pembayaran | P |
| PUR-14 | 4 | DATA | Pada main (sakelar alokasi mati = default) membayar PI USD menjurnal angka USD sebagai rupiah: Dr 2211 58,28 / Cr Bank 58,28 (seharusnya 932.480) padahal PI "paid" | K |
| PUR-21 | 4 | DATA | Receipt sesudah PI dibatalkan tetap dinilai dan dijurnal dengan harga PI batal | P |
| PUR-22 | 4 | DATA | Retur Receipt sebelum ada PI menjurnal Dr 2214 / Cr 1241 padahal Receipt asal tak berjurnal | P |
| PUR-23 | 4 | DATA/H5 | Receipt dan PI bisa dibuat+submit atas PO masih Draft (stok dan GL terposting) | P |
| PUR-24 | 4 | DATA | Submit PI tunggal pernah 500 "There is no active transaction" dengan commit sebagian (hutang terjurnal, billed/SLE tidak) | P |
| PUR-6 | 3 | DATA/KEAMANAN | Update PO/PR memindahkan branch_id dokumen ke cabang sesi (kelanjutan CRM-21/FIN-2) | R |
| PUR-15 | 3 | DATA/H2 | Purchase Report menjumlahkan nilai USD sebagai rupiah (dan kuantitas lintas satuan) | P |
| PUR-16 | 3 | DATA | Purchase Invoice Report menghitung nota debit sebagai utang positif; kolom DPP/VAT selalu 0 sebelum Faktur Pajak dicatat | P |
| PUR-20 | 3 | DATA | Receipt bertahap setelah PI menilai barang dengan PI pertama yang sudah habis; 2214 tidak kembali 0 | P |
| PUR-25 | 3 | DATA | Cancel PR saat PO aktif diterima; cancel PO tidak mengembalikan ordered_quantity PR | S |
| PUR-26 | 3 | DATA | CRM-1 berlaku di pembelian: discount_amount -0,01/+0,01 tanpa diskon (terbawa ke PI) | R |
| PUR-4 | 2 | DATA | Nilai aset otomatis (gross) memasukkan PPN Masukan yang sudah dibukukan ke 1271, sehingga basis penyusutan tidak sama dengan GL aset tetap | S |
| PUR-7 | 2 | DATA | Submit PI paralel menghasilkan 500 (SAVEPOINT trans2) dan nomor resmi terpasang pada draft | P |
| PUR-8 | 2 | - | POST Purchase Request tanpa item.code -> 500; item_name PR disimpan dari nilai klien | P |
| PUR-12 | 2 | H1/H2/H5 | Status faktur asal setelah retur tanpa pembayaran tampil "Partially Paid"/"Paid", dan form retur menawarkan qty asal (bukan sisa) | P |
| PUR-18 | 2 | H1/H6 | Ringkasan "Qty PO / Diterima / Ditagih" di halaman PO menampilkan kolom Item kosong | P |
| PUR-27 | 2 | - | PI qty/rate 999999999999999 -> 500 RangeException (PO menolak 422) | P |
| PUR-28 | 2 | - | referenceable_type sembarang diterima saat simpan PO, submit 500 dengan nomor resmi di draft | P |

### Sales

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| SAL-3 | 4 | DATA/KEAMANAN | Credit note menerima harga jauh di atas faktur asal (2 x 10.000.000 atas faktur 1.887.000) | P |
| SAL-6 | 4 | DATA | Membatalkan Sales Invoice tidak mengembalikan qty tertagih Sales Order | K+P |
| SAL-8 | 4 | DATA/H5 | Submit Delivery Note dari dua tab mengeluarkan stok dua kali, jurnal HPP hanya sekali | K+P |
| SAL-9 | 4 | DATA/KEAMANAN | Sales Order (submitted/canceled) masih bisa diubah lewat PUT dan di-submit ulang; reservasi stok dobel | K |
| SAL-10 | 4 | DATA | Amend diterima untuk SO/DN/SI/PE/IO yang masih aktif; salinannya bisa di-submit sehingga tagihan dan stok dobel | K+P |
| SAL-11 | 4 | DATA/KEAMANAN | DN dan SI diterima atas Sales Order draft, canceled, atau milik pelanggan lain | P |
| SAL-12 | 4 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | K+P |
| SAL-20 | 4 | DATA | Pembayaran valuta asing diposting ke GL dalam angka mata uang asing sebagai rupiah (22,20 USD menjadi Rp22,20) | K |
| SAL-1 | 3 | DATA/H1 | Status pengiriman Sales Order dengan baris jasa tidak pernah "Delivered" walau semua barang stok sudah terkirim | P |
| SAL-2 | 3 | DATA/H5 | Ganti satuan baris di Delivery Note (lusin ke pcs) membuat SO dianggap "Delivered" padahal baru 1 dari 12 pcs terkirim | P |
| SAL-5 | 3 | H1/H6 | Form retur Delivery Note menampilkan teks mentah ":item" di kolom Item semua baris | P |
| SAL-7 | 3 | DATA | Sales Order berstatus over_billed/over_delivered bisa dibatalkan walau faktur masih aktif | R |
| SAL-13 | 3 | H9 | Submit Delivery Note 500 bila pengguna lain punya DN draft untuk SO yang sama | P |
| SAL-14 | 3 | DATA | Mengubah Sales Order / Internal Order memindahkan cabang dokumen ke cabang sesi | R |
| SAL-15 | 3 | DATA | Internal Order bisa di-submit ulang dan yang canceled hidup lagi | R |
| SAL-17 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| SAL-25 | 3 | DATA | Mark Done tidak melepas reservasi stok dan menerima SO yang belum dikirim sama sekali | P |
| SAL-26 | 3 | DATA | Dua baris barang sama melewati cek stok saat submit SO | P |
| SAL-U1 | 3 | H5/H9 | Memilih Source Warehouse di header form Internal Order baru membuat seluruh halaman putih | P |
| SAL-U2 | 3 | DATA/H5 | Internal Order yang sudah dikirim sebagian masih bisa dibatalkan, Delivery Note tetap aktif | P |
| SAL-U6 | 3 | DATA/H2 | Cetak Sales Order dan Delivery Note membulatkan qty desimal dan harga (qty 0,5 tercetak "1", qty 1,33 tercetak "1") | K |
| SAL-U7 | 3 | DATA/H2 | Cetak Sales Invoice tidak memuat baris PPN maupun Subtotal; nilai USD kehilangan sen | K |
| SAL-U8 | 3 | DATA/H2 | Laporan Sales dan Laporan Sales Invoice menjumlah nilai USD mentah sebagai rupiah | P |
| SAL-U9 | 3 | DATA/H1 | Kolom dan KPI PPN/DPP Laporan Sales Invoice 0 untuk faktur ber-PPN yang belum dicatat Faktur Pajaknya | P |
| SAL-U12 | 3 | DATA | Credit note aktif kemungkinan menambah Total Invoice di Laporan Sales Invoice | P |
| SAL-18 | 2 | H9 | 500 pada update SI tanpa payment_schedules dan pada submit paralel SI/PE | P |
| SAL-19 | 2 | DATA | Kurs Sales Order mata uang asing bisa diisi bebas tanpa override | P |
| SAL-21 | 2 | DATA/H5 | Kurs Payment Entry tidak diperbarui saat tanggal diganti (tetap 16.000, master tanggal bayar 16.500) | P? |
| SAL-22 | 2 | H2/H5 | "Available Quantity" di form SO tidak dikonversi ke satuan baris | P |
| SAL-24 | 2 | DATA | Satuan milik barang lain diterima di baris Sales Order | P |
| SAL-U3 | 2 | DATA/H5 | Sales Order menerima dan men-submit total termin 90% atau 200% (juga jatuh tempo sebelum tanggal order) | P |

### Stock

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| STK-1 | 4 | DATA | Pengeluaran yang melewati lebih dari satu layer FIFO merusak antrean stok dan nilai ledger | K+P |
| STK-2 | 4 | DATA/H5 | Membatalkan Stock Entry Completed membatalkan jurnal dan menghapus lunak ledger, tetapi stok tidak dibalik; reserved jadi minus sehingga stok hantu bisa dikeluarkan (gabungan dengan STK-76) | K+P |
| STK-3 | 4 | DATA | Jurnal pengeluaran memakai nilai saat Draft, bukan saat Submit, sehingga jurnal berbeda dari nilai stok yang keluar | P |
| STK-8 | 4 | DATA/KEAMANAN | Dokumen Stock Entry Completed/Canceled masih bisa diubah lewat PUT (varian CRM-10) | K |
| STK-9 | 4 | DATA/KEAMANAN | Submit ulang dokumen issue Completed menghasilkan 500 tetapi cadangan stok (reserved) tetap bertambah dan tidak pernah dilepas | K |
| STK-30 | 4 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | K+P |
| STK-36 | 4 | DATA/KEAMANAN | Amend diterima pada Stock Entry yang masih Completed; submit revisinya menggandakan stok dan jurnal (akar sama dengan CRM-10 / SALC-3, dampak stok) | K |
| STK-13 | 4 | DATA/KEAMANAN | Submit ulang Stock Entry yang sudah Completed atau Canceled menggerakkan stok lagi bila dokumen tidak berjurnal (transfer, nilai 0) | K |
| STK-4 | 3 | H5/H9 | Membuat issue/transfer dari gudang yang belum pernah punya stok barang itu menghasilkan 500 | P |
| STK-7 | 3 | DATA/H2/H5 | Barang jasa dan barang aset tetap diterima ke stok dan dijurnal sebagai persediaan | P |
| STK-10 | 3 | DATA/H5 | Satuan milik barang lain diterima (items.*.unit.id tidak dicek terhadap barang) | P |
| STK-31 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| STK-32 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| STK-34 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| STK-35 | 3 | DATA | Mengubah draft Stock Entry memindahkan branch_id dokumen ke cabang aktif sesi (akar sama dengan CRM-21 / FIN-2) | R |
| STK-56 | 3 | DATA/H1/H4 | Dropdown "Show" tidak membaca cookie datatable_show, sehingga halaman 2 kosong | P |
| STK-71 | 3 | DATA/H1 | Cetakan Stock Entry membulatkan qty desimal (1,5 pcs tercetak "2") | P |
| STK-72 | 3 | DATA/H1 | total_incoming_value / total_outgoing_value Stock Entry tidak pernah diisi; cetakan menulis "Nilai Masuk 0" | K |
| STK-50 | 3 | H5/H9 | Advanced builder: memilih kolom anak "Items > Item" membuat seluruh halaman putih | P |
| STK-5 | 2 | H5 | Transfer dengan gudang sumber = tujuan diterima | P |
| STK-6 | 2 | DATA | Tanggal transaksi ledger stok selalu waktu submit, bukan tanggal dokumen | P |
| STK-11 | 2 | H5/H9 | Qty sangat kecil (0.0000001) diterima; catatan/biaya tambahan terlalu panjang dan submit ulang menghasilkan 500 | P |
| STK-12 | 2 | H5 | item_consumption tanpa Work Order diterima server | P |
| STK-33 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| STK-59 | 2 | H3/H5 | Hapus filter tersimpan langsung terjadi tanpa konfirmasi dan tanpa undo | P |
| STK-60 | 2 | DATA/H2 | Filter tanggal memakai batas hari UTC, padahal zona perusahaan Asia/Jakarta | P |
| STK-62 | 2 | DATA/H5/H7 | Semua kolom angka Stock Ledger (tipe "numeric") tidak bisa difilter | P |
| STK-63 | 2 | DATA/H1/H6 | Daftar Stock Ledger tidak menampilkan tanggal transaksi dan gudang secara default | P |
| STK-65 | 2 | H1 | Kartu mobile Stock Entry tidak menampilkan status dan tanggal | P |
| STK-66 | 2 | H2/H6 | Ekspor CSV/PDF laporan menulis ID mentah pada baris Filter | P |
| STK-67 | 2 | H2 | KPI "Total Items On Hand" menghitung baris barang x gudang, bukan jumlah barang | P |
| STK-69 | 2 | DATA | Laporan Pemakaian Sparepart ikut menghitung Work Order draf dan belum dikonfirmasi | P |
| STK-73 | 2 | H2/H4 | Terjemahan Indonesia: "Total Amount" menjadi "Total Pembayaran" di Stock Entry, dan jenis transaksi laporan tetap "Stock Entry" | P |
| STK-74 | 2 | H8 | 375 px: field "Gudang Tujuan Default" (selebar tabel item, 592 px) keluar dari kartu form | P |
| STK-75 | 2 | H6 | Banyak tombol ikon tanpa nama aksesibel di daftar dan form Stock Entry | P |
| STK-77 | 2 | H1 | "Reset to Default" pada pemilih kolom tidak mengubah tabel sampai halaman dimuat ulang | P |
| STK-78 | 2 | DATA/H2 | Waktu "Generated at" pada ekspor laporan memakai UTC | P |
| STK-51 | 2 | DATA/H9 | Filter pada kolom relasi di dalam relasi (items.item) menghasilkan 500 | P |
| STK-52 | 2 | DATA/H1 | Filter "items matches X" diam-diam diabaikan dan mengembalikan semua baris | P |
| STK-53 | 2 | DATA/H5 | Karakter % dan _ pada pencarian dianggap wildcard SQL | P |
| STK-54 | 2 | H2/H6 | Pencarian tipe tidak menemukan label yang terlihat ("Item Issue") | P |

### Aset, Service, Helpdesk, ToDo

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| AST-1 | 4 | DATA | PUT /assets/assetServices/workOrders /{id}/submit tidak cek status: aset active submit ulang -> jadwal 3 jadi 6, scrapped hidup lagi (status [scrapped,active]) | P |
| AST-2 | 4 | DATA | PUT pada dokumen final diterima: aset active (harga 100->999999), value adjustment approved (jurnal tetap), movement submitted (submit ulang memindah lagi), service completed (sparepart terhapus) | P |
| AST-18 | 4 | KEAMANAN | Temuan keamanan; rincian disamarkan | B+P |
| AST-3 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K+P |
| AST-4 | 3 | DATA | Dua draft value adjustment 100->150 keduanya submit -> nilai 200; aset scrapped bisa direvaluasi | P |
| AST-5 | 3 | DATA | POST /assets/{id}/sell tanpa cek status (draft/scrapped -> sold) | P |
| AST-6 | 3 | DATA | startWork pada service draft -> in_progress tanpa approval; pada completed menimpa start_date | P |
| AST-7 | 3 | DATA | complete bisa diulang: umur aset 5->10, maintenance membuat 2 siklus berikutnya | P |
| AST-8 (✓) | 3 | H9 | Cancel Value Adjustment & Asset Service selalu 500 (service null) | P |
| AST-9 | 3 | DATA | PUT memindah cabang dokumen (service, WO CBU->PSN) ke cabang sesi (pola CRM-21) | R |
| AST-11 | 3 | DATA | Penyusutan: nilai sisa>harga -> nilai negatif; frekuensi 0 semua tanggal sama; mulai 31 Jan lompat Februari; 100/3 total 99,99; prorata total 88,71 dari 100; is_depreciable=false tetap dapat jadwal | P |
| AST-12 | 3 | DATA | Aset manual, value adjustment, movement ber-branch_id NULL (dampak: user cabang tidak melihat, DUGAAN) | P |
| AST-28 | 3 | DATA/H5 | Metode WDV dan Manual bisa dipilih di UI tetapi form tidak punya field tarif (rate_of_depreciation) / nominal manual / prorata harian; jadwal seluruhnya 0 dan tidak bisa diubah | P |
| AST-30 | 3 | H1/H9 | Tombol Cancel/Amend tidak bereaksi pada dokumen yang baru dibuat (tanpa reload) — LINTAS MODUL (FormPage.jsx) | K+P |
| AST-31 | 3 | - | Cancel Value Adjustment (sesudah reload) → 500 "An internal server error occurred" (konfirmasi UI AST-8) | P |
| AST-36 | 3 | DATA | Jurnal write-off scrap (Dr 1120, Cr 1110 sebesar nilai buku) tidak menghapus nilai buku dari neraca dan tidak mencatat rugi | S |
| AST-10 | 2 | DATA | WorkOrder start/complete jalan pada draft | P |
| AST-14 | 2 | DATA | Tim maintenance terpakai bisa dihapus; hapus task/maintenance menyisakan service pending lalu complete 500 | P |
| AST-15 | 2 | H9 | Galat aturan bisnis tampil halaman 500 (reactivate salah status, total kosong/10000, metode tak dikenal, lokasi induk diri) | P |
| AST-19 | 2 | DATA | Temuan keamanan; rincian disamarkan | P |
| AST-20 | 2 | DATA | PUT /tickets/{id} mengubah tiket tanpa riwayat TicketResponse | P |
| AST-21 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| AST-22 | 2 | DATA | buffered_assignees updateTicket tanpa validasi (id/type palsu tersimpan); assign_to.type tidak dicocokkan id | P |
| AST-23 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| AST-24 | 2 | H9 | 500: tahun 10000 (ToDo/tiket), description 70000, reference_type kelas tak ada / TicketResponse | P |
| AST-25 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| AST-29 | 2 | DATA/H1 | Jadwal bernilai 0 atau negatif ditandai "posted" tanpa jurnal satu pun | P |
| AST-32 | 2 | H9 | Value Adjustment bertanggal 01/01/0001 diterima saat Save, Submit → halaman "500: Server Error" | P |
| AST-33 | 2 | DATA | Cancel Asset Movement tidak mengembalikan lokasi aset | P |
| AST-35 | 2 | H9 | Add Activity: field Status tidak terisi dari status aktivitas terakhir dan Save dengan status kosong diam tanpa pesan galat | P |

### Aset, Service, Helpdesk, inti (lanjutan)

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| GAPC-A1 | 4 | DATA | Aset dari Receipt dipecah sebelum PI: hanya satu pecahan tertaut PI dan menerima nilai SELURUH baris PI, nilai aset jadi dobel | K |
| GAPC-A11 (✓) | 4 | H1/H9 | Halaman Work Order hasil Maintenance tampil kosong (crash JS), tugas perawatan tidak bisa dikonfirmasi/diselesaikan lewat UI | B |
| GAPC-H10 | 4 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| GAPC-A3 | 3 | DATA/H5 | Form Asset tidak punya field akumulasi penyusutan awal dan jumlah penyusutan yang sudah dibukukan, padahal semua aset manual berjenis Existing Asset | P |
| GAPC-A10 (✓) | 3 | DATA/H9 | Asset Maintenance dengan dua tugas gagal total dengan "An internal server error occurred" | P |
| GAPC-S3 | 3 | DATA | Harga suku cadang servis selalu 0 di Sales Order (dan biaya perbaikan dikapitalisasi 0) | P |
| GAPC-S4 | 3 | DATA/H3 | Status Completed lewat Add Activity membuat completion_date kosong dan aset tetap out_of_order, tanpa jalan keluar yang terlihat | P |
| GAPC-S5 | 3 | DATA/H1 | Status "Waiting Parts" tidak pernah terpasang: PR/PO dari servis tidak mengubah status | P |
| GAPC-H1 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| GAPC-H4 | 3 | DATA/H5 | Dialog "Update Ticket" terisi nilai bawaan (Task/Medium/New/0%), bukan nilai tiket, sehingga Simpan diam-diam menimpa data | B |
| GAPC-C1 | 3 | DATA/H5/H9 | Simpan yang gagal karena sesi habis / 419 menghapus draf lokal, sehingga seluruh isian hilang | K |
| GAPC-C3 | 3 | DATA/H1 | Pengguna cabang terbatas tidak bisa melihat aset cabangnya sendiri (daftar kosong, rincian 404); dampak AST-12 sekarang terbukti | P |
| GAPC-A2 | 2 | DATA | Nilai aset dari PI memasukkan PPN Masukan yang dapat dikreditkan, sehingga register aset lebih besar dari akun Aset Tetap di GL | R |
| GAPC-A4 | 2 | H9 | Submit Asset Movement dengan lokasi asal salah hanya menampilkan "An internal server error occurred" (pesan aturan bisnis hilang) | P |
| GAPC-A7 | 2 | DATA | Cancel Movement tidak mengembalikan status "issued" (perluasan AST-33 ke status) | P |
| GAPC-A8 | 2 | H2/H9 | SO sewa tanpa tanggal akhir sewa ditolak dengan pesan "The recipient field is required." | P |
| GAPC-A9 | 2 | H1/H6 | Retur sewa: kolom Item pada Delivery Note retur menampilkan teks mentah ":asset", bukan kode/nama aset | P |
| GAPC-A12 | 2 | H9 | Submit aset dengan riwayat beli belum lengkap hanya menampilkan "An internal server error occurred", bukan pesan yang jelas | P |
| GAPC-A14 | 2 | DATA/H1/H5/H9 | Nilai dan tanggal yang diketik diubah diam-diam di form Asset | P |
| GAPC-S1 | 2 | DATA/H5 | Dialog Add Activity tidak dikosongkan sesudah Simpan sukses; isian dan tanggal lama muncul lagi | P |
| GAPC-S2 | 2 | H5/H9 | Tombol Add Activity tetap tampil pada servis Completed; Simpan menampilkan halaman "500: Server Error" | P |
| GAPC-S6 | 2 | DATA | Jalur Hold dari dialog Confirm lalu dilanjutkan lewat Add Activity tidak pernah mengisi start_date | P |
| GAPC-H2 | 2 | DATA/H1/H3/H9 | Hapus komentar sendiri selalu gagal ("Data tidak dapat dihapus karena sudah memiliki transaksi atau status tidak mengizinkan") | P |
| GAPC-H3 | 2 | H1/H9 | Mention (@) tidak bisa dipakai pengguna tanpa izin baca modul User: endpoint 403, popup hanya "No results" | P |
| GAPC-H5 | 2 | H5/H9 | "Insert Image" di editor tiket selalu gagal ("Failed to upload image") | P |
| GAPC-H6 | 2 | H2/H8 | Deskripsi ToDo tampil sebagai tag HTML mentah ("<p>GAPC todo kasirb</p>") di kolom daftar ToDo dan di notifikasi | P |
| GAPC-H7 | 2 | H3/H4 | Saran mention tidak bisa diklik dengan mouse di dialog komentar (hanya keyboard) | P |
| GAPC-H8 | 2 | H1/H3 | Klik notifikasi mention (tiket) hanya menandai dibaca, tidak membuka dokumen | P |
| GAPC-C2 | 2 | H1/H4/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| GAPC-R1 | 2 | DATA/H1/H6 | Di halaman rincian log, sorotan kuning untuk field Input yang berubah tidak pernah terlihat, sehingga diff tampak sama dengan field biasa | P |
| GAPC-R2 | 2 | DATA/H1/H8 | Setiap kali daftar difilter, filter sementara ikut tercatat di Activity Log sebagai "Created" dengan kode teks mentah ":name" | P |
| GAPC-R3 | 2 | H7/H9 | Kotak "Search Activity Log…" selalu menghasilkan nol baris | P |
| GAPC-R5 | 2 | H10 | Manual Book merujuk puluhan screenshot yang tidak ada di repo (helpdesk, inventory, keuangan, pengaturan-umum, retur, hampir semua pembelian) | P |
| GAPC-R7 | 2 | H2/H4 | Panel filter Activity Log menampilkan kunci terjemahan mentah | P |
| GAPC-R9 | 2 | H1 | Sesudah "Bill to Renter" dicentang, checkbox tetap tampak kosong dan aktif sampai halaman dimuat ulang | P |

### Form PO/SO, daftar, cetak (lanjutan)

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| GAPB-5 | 4 | DATA/H5 | PO yang sudah Canceled masih menawarkan "Create Purchase Receipt/Invoice"; Receipt-nya bisa di-submit dan menambah stok | K |
| GAPB-13 (✓) | 4 | DATA/H3/H9 | Tombol "Duplicate" di dialog edit baris PO dan SO membuat seluruh halaman putih (React error #185, loop render) | B+K |
| GAPB-2 | 3 | DATA/H9 | Halaman Buat PO sekali menjadi putih total sesudah Save yang ditolak server | P? |
| GAPB-4 | 3 | DATA/H1/H5 | Dua tab mengubah draf yang sama: tab basi menimpa diam-diam perubahan tab lain | K |
| GAPB-10 | 3 | DATA/H2 | Diskon basis "Grand Total" salah hitung bila pajaknya memakai DPP Nilai Lain (PPN 12% x 11/12) | P |
| GAPB-20 | 3 | DATA/H3/H5 | "Save as New Template" di dialog section Quotation ikut menyimpan dokumen Quotation-nya | K |
| GAPB-21 | 3 | DATA/H1 | Retur sewa aset menambah delivered_quantity SO (bukan mengurangi), SO jadi "over_delivered" dengan undelivered -1 | P |
| GAPB-1 | 2 | H2/H4 | Dialog konfirmasi hapus menampilkan kunci terjemahan mentah (supplier dan customer) | P |
| GAPB-11 | 2 | DATA/H5 | Jatuh tempo termin tidak dihitung ulang saat tanggal dokumen diubah sesudah template dipilih | P |
| GAPB-12 | 2 | DATA/H1 | Di draf tersimpan, kolom Payment Amount tab Terms menampilkan angka lama sesudah total diubah | P |
| GAPB-14 | 2 | H3/H7 | "Set Column": menyembunyikan kolom yang tampil secara bawaan tidak tersimpan sesudah reload | P |
| GAPB-16 | 2 | H3/H4/H5 | Tombol Back browser meninggalkan form berisi perubahan belum tersimpan tanpa peringatan | P |
| GAPB-18 | 2 | DATA/H1 | Qty dengan desimal lebih dari 2 (0,00001) tampil "0.00" tetapi tersimpan dan bernilai uang | P |
| GAPB-22 | 2 | DATA/H9 | Submit aset yang gagal tetap memakai nomor final (nomor terbit, dokumen tetap draft) | P |
| GAPB-30 | 2 | H1/H5/H8 | Halaman Buat Purchase Receipt (juga Sales Invoice dan Purchase Invoice) dianggap "ada perubahan belum tersimpan" walau tidak disentuh sama sekali | P |
| GAPB-41 | 2 | H1/H9 | Galat validasi qty baris tidak terlihat bila form sudah digulir: banner ada di atas layar, tanpa toast, gulir, atau tanda pada sel | P |

### Pengaturan, approval, berkas, cabang

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| GAPA-203 | 4 | DATA/KEAMANAN | Isi PR bisa diubah saat menunggu atau sesudah disetujui, dan persetujuan lama tetap berlaku | P |
| GAPA-1 | 3 | H1/H5/H9 | Sesudah pindah cabang (menu cabang atau "Pindah dan buka"), semua aksi ubah data ditolak 409 "Cabang aktif berubah di tab lain" walau hanya satu tab | P |
| GAPA-106 | 3 | DATA/H5 | Reset nomor memakai tahun/bulan UTC dari `updated_at` vs tahun/bulan lokal; 1 Jan 00:00-07:00 WIB nomor terus kembali ke 1 | P |
| GAPA-107 | 3 | DATA/H5/H9 | Mengubah format bisa menghasilkan nomor yang sudah dipakai; submit menjawab 500 berulang tanpa pesan | P |
| GAPA-201 | 3 | DATA/H9 | Penyetuju yang cabangnya berbeda dari cabang dokumen mendapat 500 saat menyetujui/menolak, dokumen menggantung | P |
| GAPA-202 | 3 | DATA/H9 | Submit ulang dokumen yang sudah punya instance sesudah skema aktif diganti menghasilkan 500 dan nomor dokumen tetap berubah | P |
| GAPA-204 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| GAPA-208 | 3 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| GAPA-401 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| GAPA-404 | 3 | DATA/H1/H2 | Isian "Rentang Waktu" (timespan / from_date / to_date) pada Chart tidak pernah dipakai; chart selalu menampilkan seluruh data | P |
| GAPA-501 (✓) | 3 | H6/H7 | Mencari dengan nomor dokumen lengkap di kotak pilihan (LinkModel) menampilkan semua dokumen, bukan yang dicari | B+P |
| GAPA-502 | 3 | DATA/H1 | Filter kartu angka bawaan diabaikan diam-diam; "PR Menunggu Persetujuan" menampilkan seluruh PR (30) padahal yang menunggu 1 | P |
| GAPA-2 | 2 | H1/H4/H9 | Dashboard bawaan modul Pembelian menampilkan "Gagal memuat data" di semua widget untuk peran Purchasing Officer | P |
| GAPA-4 | 2 | DATA/H5 | Isian persen toleransi membuang tanda minus diam-diam: "-10" tersimpan sebagai 10% | P |
| GAPA-101 | 2 | DATA | Temuan keamanan; rincian disamarkan | P |
| GAPA-205 | 2 | H1/H5 | Skema dengan penyetuju terhapus atau tidak ada diterima, dokumen menunggu tanpa siapa pun yang bisa memutuskan dan tanpa peringatan | P |
| GAPA-304 | 2 | H3/H9 | Gudang yang pernah dipilih di aturan default atau default Inventory tidak bisa dihapus lagi, dengan alasan "sudah memiliki transaksi" | P |
| GAPA-402 | 2 | H1/H9 | "Kirim Test" Email Template menampilkan "Email test terkirim ke inbox Anda" padahal tidak ada surel yang dikirim | P |
| GAPA-403 | 2 | H1/H9 | Preview Template Filter gagal 500 untuk hampir semua model (kolom relasi/accessor ikut di SELECT); UI hanya kosong tanpa pesan | P |
| GAPA-405 | 2 | DATA/H5 | Kode Negara/Mata Uang berisi `/` diterima, lalu catatannya tidak bisa dibuka, diubah, atau dihapus satuan (404) | P |
| GAPA-406 | 2 | DATA/H5 | Nama perusahaan boleh disimpan kosong; nama cabang utama (PSN) ikut menjadi string kosong | P |
| GAPA-407 | 2 | H4/H5 | Peran dengan nama kembar (termasuk "System Manager") boleh dibuat | P |
| GAPA-408 | 2 | H4 | Semua kotak centang komponen proyek memakai `role="forminput"`, sehingga pembaca layar tidak mengenalinya sebagai checkbox | P |
| GAPA-409 | 2 | DATA/H3 | Peran yang pernah diberi aturan izin tidak bisa dihapus selamanya ("sudah memiliki transaksi"), walau tidak pernah dipakai | P |
| GAPA-504 | 2 | DATA/H4 | Chart "Purchase Order per Status" menampilkan beberapa irisan berlabel sama "Akan Diterima" | P |

### Autentikasi dan pengguna

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| AUTH-1 | 4 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | B+P |
| AUTH-3 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| AUTH-5 | 2 | DATA/H9 | Formating Series menerima placeholder tak dikenal lalu 500 saat dipakai | P |

### Laporan dan dashboard

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| REP-1 | 3 | DATA/H1/H2 | Filter status pada kartu dan daftar cepat bawaan diabaikan, sehingga kartu menghitung SEMUA dokumen | P |
| REP-2 | 3 | DATA/H2 | Kartu "… Bulan Ini" (SO, PO, Sales/Purchase Invoice) menjumlah dokumen dibatalkan dan draf | P |
| REP-4 | 3 | DATA/H2 | Kartu "Total Depresiasi Terakumulasi" menjumlah jadwal penyusutan yang belum jatuh tempo | P |
| REP-A1 | 3 | DATA/H1 | Filter tanggal di Monitoring Work Order membuang semua pekerjaan Maintenance Task (failure_date NULL) | P |
| REP-A6 | 3 | DATA | Kuantitas "over-bill" Purchase Invoice dihitung sebagai barang masuk di Laporan Mutasi padahal stok tidak bergerak | P |
| REP-A7 | 3 | DATA/H1 | Aktivitas "Completed" mengubah status Asset Service menjadi completed tanpa mengisi completion_date, sehingga laporan WO tetap "Berjalan" | P |
| REP-S2 | 3 | H4/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| REP-3 | 2 | DATA/H2 | Kartu "Total Branches" menghitung alamat pelanggan sebagai cabang | P |
| REP-5 | 2 | H3/H5 | Pindah halaman saat mengedit dashboard membuang perubahan tanpa peringatan | P |
| REP-6 | 2 | H4/H7 | Tombol kontrol blok dashboard tidak punya nama aksesibel, tombol sisip hanya muncul saat hover | P |
| REP-8 | 2 | H2/H4 | Pencarian Ctrl+K menampilkan judul mentah ":referenceTo" (Payment Schedule) dan ":asset" (Asset Maintenance) | P |
| REP-9 | 2 | H1/H9 | Halaman rincian Desk: Penanggung Jawab, Lampiran, Tag, dan Aktivitas "Loading ..." selamanya; komentar tersimpan tidak pernah tampil | P |
| REP-10 | 2 | H7 | Halaman login memuat 245 berkas JS (4,9 MB): impor wajib 2,7 MB karena FormPage, sisanya prefetch semua chunk | P |
| REP-A2 | 2 | DATA/H4 | Tanggal di ekspor CSV laporan operasional ditulis dalam UTC, laporan keuangan dalam WIB | P |
| REP-A3 | 2 | H5/H9 | Filter tanggal laporan operasional menerima tanggal ngawur dan rentang terbalik tanpa peringatan, lalu tersimpan di session | P |
| REP-A4 | 2 | DATA | Batas hari filter laporan operasional dan grafik per tanggal memakai UTC, bukan WIB | P |

### Matriks isian dan komponen

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W5A-1 | 3 | DATA/H5 | NumberInput diam-diam mengubah angka berformat lain menjadi 10x sampai 1.000.000x beda (ketik atau tempel) | P |
| W5A-2 | 3 | DATA/H5/H9 | DatetimePicker: tahun dua digit menjadi tahun 19xx dan masukan tidak sah dikembalikan diam-diam | P |
| W5A-5 | 3 | DATA/H5/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W5A-3 | 2 | H2/H4 | Dialog hapus menampilkan kunci terjemahan mentah (`sales.salesOrder.delete...`) pada banyak modul | P |
| W5A-7 | 2 | H5/H9 | `rules.*.level` peran di luar 0..255 menghasilkan 500 | P |
| W5A-8 | 2 | H9 | POST /files menghasilkan 500 untuk nama/ekstensi panjang dan indeks `name` yang tidak cocok | P |
| W5A-9 | 2 | DATA/H5 | tanggal tahun 10000 diterima dan diam-diam disimpan sebagai 2000-01-01 | P |
| W5A-10 | 2 | DATA/H9 | 500 pada Number Card, Chart, dan Desk meninggalkan baris setengah jadi | P |
| W5A-11 | 2 | H5/H9 | `null` / kosong / field hilang pada boolean dan angka menghasilkan 500 "Column cannot be null" | P |
| W5A-12 | 2 | H9 | kunci hilang atau tipe salah menghasilkan 500 | P |
| W5A-13 | 2 | H9 | teks panjang dan angka di luar rentang menghasilkan 500 di banyak modul (sama dengan PUR-27/CRM-13/INV-8/AST-24, cakupan baru) | P |
| W5A-14 | 2 | DATA/H5 | `account_type` akun dan `type` kategori menerima nilai sembarang | P |
| W5A-16 | 2 | DATA/H5 | angka tak masuk akal diterima tanpa batas | P |
| W5A-18 | 2 | DATA/H5/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W5A-19 | 2 | DATA/H5 | id data terhapus atau nonaktif diterima sebagai referensi | P |
| W5A-20 | 2 | H9 | DeadlockException tidak ikut ditangani V-27, pengguna mendapat 500 (bukan 409) | P |
| W5A-21 | 2 | DATA/H5 | qty/harga 0.00001 dan pemakaian suku cadang 0 diterima pada dokumen | P |
| W5A-22 | 2 | DATA/H9 | array/objek pada field relasi diam-diam disimpan NULL (tanpa pesan) | P |
| W5A-23 | 2 | DATA/H5 | Asset Movement dan Value Adjustment tersimpan tanpa cabang | P |

### Sisa purchase, sales, aset jual/sewa

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W5B-11 | 4 | DATA/H5 | Sales Invoice asal bisa dibatalkan saat returnya menunggu persetujuan, lalu retur tetap bisa disetujui (dugaan 2: TERBUKTI) | P |
| W5B-30 | 4 | DATA/H5 | Sales Invoice sewa ikut memposting pelepasan aset | K+P |
| W5B-32 | 4 | DATA/H5 | Aset bisa dijual dua kali | K+P |
| W5B-38 | 4 | DATA | Submit Stock Entry menulis sebagian lalu gagal 500 | K |
| W5B-1 | 3 | DATA/H5 | Debit note pembelian bisa dibuat atas nama pemasok yang berbeda dari PI asal | P |
| W5B-4 | 3 | DATA/H5/KEAMANAN | Receipt dan Purchase Invoice atas PO A menerima baris milik PO B dari pemasok lain | K+P |
| W5B-5 | 3 | DATA/KEAMANAN | PO bisa menulis ordered_quantity ke baris Purchase Request mana pun, termasuk cabang lain | K+P |
| W5B-6 | 3 | DATA/H5 | Pemasok Receipt tidak harus sama dengan pemasok PO | P |
| W5B-10 | 3 | DATA/H5 | Retur Delivery Note bisa menunjuk baris SO yang berbeda dari baris DN asal (dugaan 1: TERBUKTI) | P |
| W5B-12 | 3 | H2/H5 | Internal Order berisi barang jasa tidak bisa diajukan (dugaan 3: TERBUKTI) | P |
| W5B-15 (✓) | 3 | H1/H9 | "Import Items" tidak memasukkan baris apa pun (PO, PR, SO), tanpa pesan | P |
| W5B-16 (✓) | 3 | DATA/H9 | Memilih tampilan "Items" di dialog Import Items membuat seluruh halaman putih | K+P |
| W5B-18 | 3 | DATA/H1 | PDF lampiran surel tidak memuat baris barang dan nama pelanggan | P |
| W5B-31 | 3 | H3 | Cancel Sales Invoice dan Delivery Note penjualan aset saling mengunci | P |
| W5B-33 | 3 | DATA/H5 | Aset yang sedang disewa, diservis, atau rusak bisa dijual | P |
| W5B-36 | 3 | DATA/H1/H5 | Purchase Request hasil Amend tidak mencatat coverage Item Request | P |
| W5B-2 | 2 | H5/H9 | Tanggal Faktur Pajak masukan sebelum 1970 dijawab 500 | P |
| W5B-8 | 2 | DATA | Import Work Order ke SO dan Stock Entry dari Work Order kehilangan tautan sumber | P |
| W5B-13 | 2 | DATA/H1 | Membatalkan dokumen yang menunggu persetujuan meninggalkan approval instance "pending" | P |
| W5B-17 | 2 | H5 | Dialog Import Items PO menampilkan Purchase Request berstatus Canceled | P |
| W5B-19 | 2 | DATA/H3 | Induk pemasok tidak bisa dihapus setelah anaknya dihapus atau dipindah | P |
| W5B-20 | 2 | H9 | Send Email dengan Body kosong gagal tanpa pesan di dialog | P |
| W5B-21 | 2 | H2/H6 | Filter Status Lead hanya Set/Not Set, ketik "qualified" ikut menampilkan Unqualified | P |
| W5B-22 | 2 | H5 | Cari teks berisi "\" di Customers tidak menemukan data yang ada | P |
| W5B-23 | 2 | H2/H4 | Panel cari menampilkan kunci mentah (inventory.item.columns.*, sales.customer.columns.id) | P |
| W5B-34 | 2 | H9 | Submit Delivery Note untuk aset terjual/disewa dijawab 500 generik, nomor final terpakai | P |
| W5B-35 | 2 | DATA/H5 | Isian awal SI sewa tidak mengurangi periode yang sudah ditagih | P |
| W5B-37 | 2 | DATA | Amend menyalin qty progres (ordered_quantity) | P |
| W5B-39 | 2 | H5 | Mengosongkan isian jumlah lalu mengetik "15" menghasilkan 0,0015 | P |

### Tutup buku, perawatan, approval

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W5C-A12 | 4 | DATA/H1 | Keputusan setuju/tolak di /approvals tidak pernah diterapkan ke dokumen modul Aset | K+P |
| W5C-1 | 3 | DATA/H1/H5 | Halaman Finance Settings yang dibuka sebelum penegakan periode diubah, lalu disimpan, mengembalikan nilai lama (penegakan mati diam-diam) | P |
| W5C-A10 | 3 | DATA/H5/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W5C-A13 | 3 | DATA/H9 | Aset yang sedang disewa penuh tidak bisa diajukan perbaikan (500), sehingga tagihan perbaikan ke penyewa tidak bisa dibuat | P |
| W5C-A14 | 3 | DATA/H1 | Aset yang sedang diperbaiki tetap bisa disewakan; status jadi kontradiktif, dan selesai perbaikan menandai aset disewa penuh sebagai active | P |
| W5C-A15 | 3 | DATA/H9 | Purchase Order yang dibuat dari Work Order tidak bisa disubmit (500), pengadaan suku cadang dari servis terhenti | K+P |
| W5C-A17 | 3 | DATA/H1 | Laporan Work Order Monitoring dan Team Member Report mengosongkan nama aset untuk semua servis perawatan | P |
| W5C-A18 | 3 | DATA/H9 | Retur sewa dari satu penyewa aset bulk membuat tagihan ke penyewa lain yang masih menyewa ditolak | P |
| W5C-3 | 2 | H5/H9 | Simpan skema approval dengan baris tingkat tanpa penyetuju menghasilkan galat 500 | P |
| W5C-5 | 2 | DATA/H1 | `todos:remind` dijalankan lagi di hari yang sama mengirim pengingat overdue lagi (spec 5.3: harus identik) | P |
| W5C-6 | 2 | DATA/H1/H2 | `changelog:sync` menimpa `deployed_at` semua versi dengan waktu sync, sehingga tanggal dan urutan halaman Changelog salah | P |
| W5C-8 | 2 | DATA/H9 | Akun laba rugi yang sudah berjurnal lalu dijadikan grup memblokir tutup tahun (dampak lanjutan FIN-5) | P |
| W5C-A1 | 2 | DATA/H2 | Tanggal selesai terakhir dan jatuh tempo berikutnya tugas perawatan dihitung dengan tanggal UTC, mundur sehari antara 00:00-07:00 WIB | P |
| W5C-A3 | 2 | DATA/H5 | completion_date servis perawatan menerima tahun 0001 dan 2099 | P |
| W5C-A4 | 2 | DATA/H1/H9 | Membuat Asset Maintenance untuk aset yang sudah punya jadwal "berhasil" diam-diam, tim yang dipilih dibuang | P |
| W5C-A6 | 2 | DATA/H5 | Satu movement boleh memuat aset yang sama dua kali dengan tujuan berbeda, dan asal boleh sama dengan tujuan | P |
| W5C-A8 | 2 | DATA/H5/H9 | Periodicity sangat besar diterima, lalu tugas tidak bisa diselesaikan (500) dan aset tertahan in_maintenance | P |
| W5C-A11 | 2 | DATA/H2 | increase_in_asset_life tersimpan di aset tetapi jadwal penyusutan tidak berubah | P |
| W5C-B1 | 2 | DATA/H5 | Submit Asset Value Adjustment bertanggal di periode tertutup ditolak, tetapi nomor final sudah terpakai dan draft berganti kode | P |
| W5C-B2 | 2 | DATA/H4 | Pembatalan di periode soft closed tidak konsisten: DN dan Receipt ditolak, Stock Entry boleh (pengguna tanpa post_in_soft_closed) | P |
| W5C-C1 | 2 | DATA/H5 | Metode Bayar menerima nama ganda ("Tunai" kedua tersimpan lewat form tanpa peringatan) | P |
| W5C-C2 | 2 | H3/H9 | Akun yang hanya pernah dipakai draft Journal Voucher tetap tidak bisa dihapus setelah draft itu dihapus | P |
| W5C-C4 | 2 | DATA/H5 | Posting Profile dengan akun penampung 2214 dipetakan salah tetap bisa diaktifkan (Payable=2214; atau Expense dan GRNI sama-sama ke akun Bank 1221) | P |
| W5C-C5 | 2 | H1/H6 | Dialog "Correct Rate" menampilkan From Currency dan To Currency kosong, pasangan yang dikoreksi tidak terlihat | P |
| W5C-D1 | 2 | H5/H9 | Pilihan aset di form Asset Movement menawarkan aset scrapped, terjual, dan masih draft; draft movement dengan aset scrapped bisa disimpan | P |

### PDF, CSV, pengaturan, Firefox

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W5D-1 | 4 | DATA/H2/H5 | Cetak/PDF berbahasa Inggris membaca nilai bulat 1.000 sampai 999.999 sebagai 1000 kali lebih kecil (PO, SO, PI, Quotation) | K+P |
| W5D-4 | 4 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | K+P |
| W5D-7 | 3 | DATA/H1/H9 | Komentar, tag, lampiran, penugasan, dan kirim surel pada Aset selalu 404 untuk semua pengguna (rute `/assets/{asset}/{action}` menimpa rute generik) (asal S1) | P |
| W5D-8 | 3 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W5D-10 | 3 | DATA/H1/H9 | Pratinjau surel (GET /{dokumen}/{id}/email) pada Sales Invoice, Sales Order, Delivery Note, Purchase Invoice, Purchase Receipt tidak menjawab; pada Sales Invoice memori 512 MB habis (asal S6) | P |
| W5D-13 | 3 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W5D-14 | 3 | DATA | Teks angka bertitik (kode barang, no. faktur pemasok) diubah jadi angka 2 desimal di ekspor (asal R2) | P |
| W5D-15 | 3 | DATA/H1/H9 | PDF Buku Besar penuh (±1.400 baris, di bawah batas 2.000) gagal: memori PHP 512 MB habis di dompdf (asal R4) | P |
| W5D-36 | 3 | H9 | Ubah Filter Template dari layar selalu gagal 500, nama tidak tersimpan (asal P17) | P |
| W5D-46 | 3 | DATA/H1/H5 | Menekan Tab melewati field Currency yang kosong diam-diam memilih mata uang pertama (AED) dan tersimpan (asal U6) | K+P |
| W5D-47 | 3 | H3/H7 | Perangkap fokus keyboard: sesudah Tab-autocomplete, Tab dan Shift+Tab macet selamanya di tombol "buka record" pada LinkModel (asal U7) | P |
| W5D-2 | 2 | DATA/H2 | PDF dokumen (dompdf) mengganti Ω, huruf CJK, dan emoji dengan "?" | P |
| W5D-3 | 2 | H4/H8 | Kolom DESCRIPTION di PDF jauh lebih sempit daripada di layar cetak sehingga 40 baris menjadi 4 halaman | P |
| W5D-11 | 2 | H9 | Cetak Journal Voucher 500 karena tidak ada print template bawaan (PDF tidak bisa diuji: tidak ada id template) (asal S7) | P |
| W5D-18 | 2 | DATA/H2 | Huruf CJK dan emoji menjadi kotak kosong di PDF laporan (asal R7) | P |
| W5D-19 | 2 | DATA/H2 | Angka negatif di PDF terpotong, tanda minus pindah ke baris sendiri (asal R8) | P |
| W5D-22 | 2 | H1/H9 | Galat "wajib diisi" tidak tampil di bawah field Textarea (Street cabang); hanya toast umum (asal P1) | P |
| W5D-34 | 2 | DATA/H5 | Print Template menerima ukuran kertas 0/negatif/sangat besar (asal P15) | P |
| W5D-37 | 2 | H9 | Editor Print Template yang sudah dihapus menampilkan halaman putih kosong (asal P18) | P |
| W5D-39 | 2 | DATA/H5 | Tag boleh ganda (sama persis atau beda huruf besar/kecil) (asal P20) | P |
| W5D-40 | 2 | H1/H9 | Tag yang ditolak server tetap tampil sebagai chip di dokumen (asal P21) | P |
| W5D-43 | 2 | H3/H4/H5 | Ctrl+B di editor teks kaya juga membuka/menutup sidebar; di 375px fokus direbut sheet sidebar dan ketikan hilang (asal U2) | P |
| W5D-44 | 2 | H3/H8 | Di 375px tombol "Print" di halaman cetak berada di luar layar (x=384..449) (asal U4) | P |
| W5D-48 | 2 | H1/H4/H5 | Ctrl+S pada form Sales Order baru yang kosong menampilkan "Submit Confirmation" yang tidak melakukan apa pun; di luar <form> Ctrl+S jatuh ke dialog simpan browser (asal U8) | P |
| W5D-49 | 2 | H5/H9 | Nama Tim Maintenance yang sama menghasilkan 500 (bukan pesan validasi) (asal U9) | P |

### Sisa uji layar dan laporan

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W7-2 (✓) | 4 | DATA/H3/H9 | Menghapus baris pertama barang di draft PO, SO, atau PI membuat seluruh halaman putih (React error #185) | B |
| W6-5 | 3 | DATA/H9 | Pelanggan yang punya cabang selain cabang utama tidak bisa disimpan lagi dari layar ("The billing address field is required") | P |
| W7-A3 | 3 | KEAMANAN | Temuan keamanan; rincian disamarkan | K |
| W7-3 | 3 | DATA/H1/H5 | Kurs manual PO/SO yang tersimpan diganti diam-diam oleh kurs tabel saat form dibuka, lalu ikut tersimpan | K |
| W7-4 | 3 | DATA/H1 | Total di form Sales Invoice tidak ikut berubah saat harga/qty diubah, dan diskon persen yang diisi sesudahnya tersimpan salah | K |
| W8-4 | 3 | DATA/H1/H4 | ekspor CSV dan PDF laporan operasional mengabaikan filter tabel; PDF bahkan menulis "Filter: none" | P |
| W8-5 | 3 | DATA/H1 | paginasi laporan tanpa pemecah seri, baris ganda dan hilang di layar | P |
| W6-1 | 2 | DATA/H1/H3 | Menghapus tugas perawatan tidak menutup Work Order terbukanya; aset tetap in_maintenance tanpa tugas | P |
| W6-2 | 2 | H1 | Lampiran yang ditambahkan di dialog Edit Activity tidak muncul di daftar dialog sampai dialog/halaman dimuat ulang | P |
| W6-4 | 2 | DATA | Menyimpan ubahan Sales Order non-sewa mengisi start_date dan end_date dengan waktu sekarang | P |
| W6-7 | 2 | DATA/H1 | "Total Asset Cost" di form aset menggabungkan dua angka sebagai teks ("1000.000.00") | P |
| W6-B1 | 2 | DATA/H5/H9 | Blok quick_list dengan `config.model_id` berupa array tersimpan (204), lalu halaman dashboard 500 terus-menerus | P |
| W7-1 | 2 | H9 | Submit Payment Entry di periode soft closed tanpa izin `post_in_soft_closed` menjawab 500, bukan pesan validasi | P |
| W7-A1 | 2 | H9 | Menyetujui dokumen saat akun peran posting tidak bisa dipakai menjawab 500 "Server Error", bukan pesan | P |
| W7-5 | 2 | H1/H4 | "Amount" di form Quotation (sebelum pajak) berbeda dengan "Amount" di daftar (termasuk pajak) | P |
| W7-6 | 2 | H3/H4 | Deskripsi termin pembayaran tidak pernah bisa diisi atau diubah di form (selalu disabled) | P |
| W8-1 | 2 | H1/H9 | Retry posting GL yang gagal lagi tetap menampilkan toast "Success" | P |
| W8-2 | 2 | DATA/H1 | Retry bersamaan bisa meninggalkan status `failed` padahal jurnal sudah diposting | K |

### Setelan, inti, dan layar (akhir)

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W9A-2 | 3 | DATA | Delivery Note diterima dan disubmit atas Internal Order yang masih DRAFT (gagal submit) | P |
| W9A-3 | 3 | DATA/H5/H9 | Menghapus Formating Series bawaan lewat aplikasi membuat pembuatan dan submit dokumen jenis itu 500, tanpa cara membuat ulang | K |
| W9B-6 | 3 | DATA/H3/H5 | Menghapus tag, lampiran, atau penugasan (tombol ×) ikut menyimpan seluruh dokumen, termasuk isian yang belum disimpan | K |
| W9B-11 (✓) | 3 | H1/H5 | Sesudah menghapus baris 1 di draft SO tersimpan, form tidak ditandai berubah: tombol Save tidak muncul | P |
| W9C-1 | 3 | H1/H7 | Laporan Penjualan, Pembelian, Invoice Penjualan/Pembelian, Work Order: tabel terjepit sampai 0 px dan tidak bisa digulir (perluasan W8-7) | B |
| W9C-9 | 3 | DATA/H5 | "Continue" pada draf lokal basi menimpa data server yang lebih baru tanpa peringatan | K |
| W9C-4 | 3 | H3/H7 | Sesudah memilih Negara dengan Enter di dialog Customer, Tab dan Shift+Tab macet di kolom itu; Simpan hanya bisa lewat Ctrl+S (perluasan W5D-47) | K |
| W9A-4 | 2 | H5/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W9A-101 | 2 | KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W9B-3 | 2 | H4/H7/H8 | Notifikasi selain ToDo (mis. tiket "Report has a problem") tidak pernah membuka dokumen | P |
| W9B-5 | 2 | H6/H7 | Ctrl+K tidak menemukan barang/dokumen walau diketik kode atau nomor persis (kandidat dipotong 240 baris urut abjad sebelum diberi peringkat) | K |
| W9B-9 | 2 | H7 | Filter kolom Priority di daftar ToDo dan Tiket hanya menawarkan "Set / Not Set" | P |
| W9B-12 | 2 | DATA/H3 | Number Card/Chart yang pernah dipasang di dashboard tidak bisa dihapus lagi, walau Desk-nya sudah dihapus | P |
| W9B-A1 | 2 | DATA/KEAMANAN | Temuan keamanan; rincian disamarkan | P |
| W9B-A2 | 2 | DATA/H5 | Lampiran dan penugasan diterima untuk id dokumen yang tidak ada (perluasan FIN-12) | P |
| W9B-A3 | 2 | DATA/H1 | Melepas tag, lampiran, atau penugasan lewat dokumen tidak meninggalkan jejak log | P |
| W9B-A8 | 2 | H6/H7 | /logs tidak bisa difilter per modul/tipe dokumen, padahal spec mewajibkannya | P |
| W9B-A9 | 2 | DATA/H1 | Filter Document di /logs tidak menemukan log dokumen yang sudah dihapus | P |
| W9B-A10 | 2 | DATA/H2 | Judul/kolom Code log menampilkan jam UTC tanpa keterangan | P |
| W9B-B1 | 2 | DATA/H4 | Pengguna cabang utama yang cabang aktifnya cabang lain mendapat 404 saat Submit SI/PI/Payment Entry cabang CBU, padahal Aturan Cabang butir 3 membolehkan | P |
| W9B-B2 | 2 | DATA/H2 | Nomor draft dokumen turunan memakai kode cabang AKTIF, bukan cabang dokumen | P |
| W9C-2 | 2 | H3 | Tombol halaman berikutnya di luar layar juga pada /journals dan /gl-posting-statuses (perluasan UIX-5) | P |
| W9C-3 | 2 | H1/H5 | Sebagian form dianggap berubah padahal belum disentuh (draf lokal dan peringatan "Leave Page" palsu) | P |
| W9C-5 | 2 | H5/H7 | Di pemilih barang, sorotan awal bukan barang (judul grup atau "Advanced Search"), sehingga Enter membuka Advanced Search | P |
| W9C-6 | 2 | H7 | Sesudah memilih Type di Stock Entry dengan Enter, fokus jatuh ke body | P |
| W9C-7 | 2 | H4 | Format tanggal ISO dan teks Inggris tertinggal di UI | P |
| W9C-8 | 2 | - | Kontras tambahan di bawah 4,5:1 (mode terang) | P |

### Kombinasi field dan urutan Tab

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W10A-1 | 4 | DATA/H5 | Transfer dengan gudang sumber = tujuan menambah stok dari ketiadaan. | K |
| W10A-2 | 3 | DATA/H1 | Receipt ke gudang selain gudang PO tidak melepas "incoming" di gudang PO | K |
| W10A-3 | 3 | DATA/H1/H5 | menyetujui Purchase Request tanpa dokumen sumber memproses SELURUH `model_connections`, makan 70-90 detik dan membuat PR lain gagal | K |
| W10A-4 | 3 | H5/H9 | Nama master yang masih dalam batas 255 karakter membuat simpan gagal 500. | K |
| W10A-5 | 3 | DATA/H1 | External Note Internal Order hilang karena kolomnya tidak ada. | K |
| W10A-6 | 3 | DATA/H1 | Uraian baris item Stock Entry dan Internal Order tidak pernah tersimpan. | K |
| W10A-7 | 3 | DATA | Nominal jurnal mulai sekitar Rp1 triliun dengan sen dipotong diam-diam. | K |
| W10A-8 | 3 | DATA | Value Adjustment tidak mengubah jadwal penyusutan yang belum diposting. | K |
| W10B-2 (✓) | 3 | DATA/H3/H5 | Di /tickets/create, sekadar melewati Type dan Priority dengan Tab mengganti nilai bawaan yang sudah terisi ("Task" jadi "Bug / Problem", "Medium" jadi "Low") | P |
| W10B-3 | 3 | H4/H9 | Cookie kolom tabel menumpuk (1 cookie per halaman daftar, path "/") sampai 15 KB dan ikut di setiap request | K |
| W10B-7 (✓) | 3 | H3/H7 | Dialog "Import Items" (Select Model) lebih tinggi dari layar dan tidak bisa digulir, tombol Select/Cancel tidak terjangkau mouse | P |
| W10B-9 | 3 | H3/H7 | Di dialog New ToDo, Tab maju pada Reminder (MultiSelect) kosong memilih "H-1" lalu fokus terkurung di tombol x (hapus pilihan); Tab dan Shift+Tab tidak keluar | K |
| W10A-9 | 2 | DATA/H1 | `base_paid_amount` Payment Entry tidak pernah diisi, total panel pembayaran di faktur selalu 0 | P |
| W10A-10 | 2 | DATA/H1 | Centang "using transit" pada transfer tidak pernah tersimpan. | K |
| W10B-1 (✓) | 2 | H3/H5/H7 | Di /assetMaintenances/create, Tab saja (tanpa mengetik apa pun) terus menambah baris kosong di tabel tugas sehingga Tab tidak pernah keluar dari tabel | P |
| W10B-5 | 2 | H1/H4 | Sesudah Simpan Attribute baru, halaman tetap di /attributes/create dengan isian lama; Simpan kedua gagal "name has already been taken" | P |
| W10B-6 | 2 | DATA/H1 | Riwayat persetujuan "Multiple Approvers" menampilkan "Diproses oleh" tanpa nama dan inisial | P |
| W10B-8 | 2 | DATA/H5 | Klik Select saat tampilan "Items" masih dimuat memasukkan baris kosong sebanyak dokumen yang dicentang | P |

### Di balik penghalang, tiga field, persetujuan

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W11C-14 | 4 | DATA/H5 | Purchase Invoice yang PO-nya dipilih di form tersimpan IDR kurs 1 walau PO bermata uang asing | B+K |
| W11A-3 (✓) | 3 | DATA/H1 | Membatalkan Asset Value Adjustment tidak mengembalikan nilai aset | K |
| W11A-7 | 3 | DATA | Impor Work Order ke Sales Order kehilangan rujukan sumber saat disimpan | K |
| W11A-9 | 3 | DATA/H5/H9 | Tugas perawatan: isian terlalu panjang/besar dijawab 500, tanggal 10000-01-01 tersimpan sebagai 2000-01-01 | K |
| W11A-14 (✓) | 3 | H5/H9 | Mengajukan perbaikan atas aset tanpa cabang oleh pengguna cabang menjawab 500 | R |
| W11B-1 | 3 | DATA/H5 | Faktur Pembelian barang aset yang disetujui sebelum Penerimaan membuat aset dobel, dan keduanya tidak bisa diaktifkan | K |
| W11B-2 | 3 | DATA/H5 | Membatalkan Faktur Pembelian tidak melepas tautan faktur di aset | K |
| W11B-3 | 3 | DATA | Purchase Invoice menilai stok baris PO lain bila barangnya sama | K |
| W11C-3 | 3 | DATA/H1 | Pembuat menerima notifikasi "Document Approved" sesudah tingkat 1, padahal dokumen masih menunggu tingkat 2; bila kedua tingkat diputus berdekatan, PDF hasil persetujuan terlampir dua kali | K |
| W11C-9 | 3 | DATA/H5 | Spasi di sekitar teks tebal/miring/placeholder hilang pada editor teks (surel, bagian teks Quotation, komentar); simpan ulang menempelkan kata | K |
| W11C-10 | 3 | DATA/H1 | Placeholder di ISI surel tidak pernah diganti data dokumen; penerima mendapat teks `{{ $doc->code }}` | K |
| W11C-11 | 3 | H4/H7 | Tombol "Send Email" tidak memakai template default; bila hanya ada satu template, template itu tidak bisa dipakai sama sekali | K |
| W11C-18 | 3 | H1/H5 | PDF lampiran persetujuan mengosongkan isian dari relasi (akun di Payment Entry, satuan di Delivery Note), padahal Print manual benar | K |
| W11A-1 | 2 | H5/H7 | Import Items di PO tidak mengisi Target Warehouse dari header, dan impor ulang menghapus gudang per baris | P |
| W11A-2 | 2 | DATA/H5 | Sumber yang sudah habis dipesan diimpor sebagai baris berjumlah 0,00; PR draft/batal juga bisa dipilih dan diimpor | P |
| W11A-5 | 2 | H9 | Complete Asset Service dengan checklist belum selesai dijawab 500, bukan pesan validasi | P |
| W11A-10 | 2 | DATA | PR dari WO yang lalu dibuat PO tidak mengubah progres WO | P |
| W11A-11 (✓) | 2 | H5 | Impor WO ke Sales Order untuk barang stok tidak bisa disimpan dari layar | P |
| W11A-12 | 2 | DATA | Sumber yang dibatalkan sesudah diimpor tetap diterima saat simpan dan submit | P |
| W11C-1 | 2 | H1/H4 | Sesudah Save skema persetujuan berhasil, halaman tetap di /create dengan isian lama; Save lagi menampilkan "The name has already been taken" | P |
| W11C-2 | 2 | H1/H5 | "Mark Done" bisa dijalankan dan dijawab "Success" pada PO dan SO yang masih menunggu persetujuan (perluasan UIX-6 dan SAL-25) | P |
| W11C-4 (✓) | 2 | H3/H7 | Di dialog Add Country, Tab maju tidak pernah sampai ke Cancel dan Save | P |
| W11C-8 | 2 | H2/H4 | Daftar placeholder (@) di editor isi Email Template menampilkan kunci terjemahan mentah dan isian internal | P |
| W11C-12 | 2 | DATA | Mengubah format Seri Penomoran saat ada Submit bersamaan memundurkan counter; Submit berikutnya gagal 500 (nomor ganda) | K |
| W11C-15 | 2 | H1/H9 | Form buat-dari-PO dengan cabang aktif berbeda dari cabang PO tampil kosong tanpa penjelasan | P |
| W11C-16 | 2 | H2 | PDF persetujuan Purchase Request menampilkan tanggal mentah ISO | P |
| W11C-17 | 2 | H2/H9 | Daftar /approvals penyetuju cabang lain menampilkan teks mentah ":document" sebagai nomor dokumen | P |
| W11C-20 | 2 | H1/H4 | Dokumen yang disetujui otomatis (pembuat = penyetuju) tidak mendapat lampiran PDF | K |

### Komponen pengganti dan layar sisa

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W12C-4 (✓) | 3 | DATA/H3/H5 | Kalender DatetimePicker tetap terbuka sesudah fokus pindah dengan Tab dan menutupi isian di bawahnya; klik pada isian itu memilih tanggal lain | K |
| W12C-1 (✓) | 2 | H4/H7 | Select proyek pengganti <select> tidak bisa diganti dengan panah keyboard bila sudah berisi nilai | P |
| W12C-12 | 2 | H1 | Custom Mode tabel relasi: sesudah Activate, saklar tetap mati dan panel belum berubah sampai komponen dipilih ulang | P |
| W12C-15 | 2 | H1/H5 | Filter kolom "Period…" nilai satu periode tidak langsung diterapkan | P |
| W12C-16 (✓) | 2 | H3 | Select dengan pencarian lokal tidak bisa ditutup dengan Esc | B |
| W13-2 | 2 | H5/H9 | PO dari beberapa PR: pajak kosong lolos pemeriksaan langkah 2 dan baru ditolak saat simpan | K |
| W13-4 | 2 | H1/H9 | PO dari beberapa PR: sesudah token kedaluwarsa (2 jam) simpan gagal tanpa alasan | K |
| W13-6 | 2 | H2/H6 | Sesudah "Filter by this document", isian "Source document" berisi ID mentah, bukan nomor dokumen | K |
| W13-7 | 2 | H4/H6 | Dialog ubah baris PI yang dibuat dari PO tidak memuat isian Item | K |
| W13-8 | 2 | H1/H6 | Halaman Work Order hasil Maintenance menampilkan "Task Name" kosong | K |
| W13-9 | 2 | H1/H6 | Kolom "Tanggal" di dialog Import Items kosong untuk semua Work Order | K |
| W13-11 | 2 | DATA | Dua perbaikan aset yang diselesaikan bersamaan bisa saling menimpa umur dan biaya aset | K |
| W13-16 | 2 | H1/H5/H7 | Kanvas template kosong hanya menerima blok di strip setinggi 8px | K |
| W13-17 | 2 | H1/H6 | Panel Custom Mode tidak menampilkan satu pun kolom relasi ("No relation variables.") | K |

### Safari, Firefox, dan beban

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| W15-1 (✓) | 4 | DATA/H1/H5 | Angka yang diketik di tabel barang berubah sendiri dan tersimpan salah | B |
| W15-2 (✓) | 4 | H5/H9 | Mengetik jumlah atau harga di Sales Order membuat halaman putih, atau ketikan hilang | B |
| W15-3 (✓) | 3 | DATA/H1/H5 | Diskon persen berubah menjadi nominal tetap hanya karena kursor melewati isian "Jumlah Diskon" | B |
| W15-4 | 2 | H7/H8 | Isian berhuruf 12px di ponsel; iOS akan memperbesar halaman setiap kali isian disentuh | B |

### UI/UX lintas halaman

| ID | Sev | Heuristik | Temuan | Cek |
|---|---|---|---|---|
| UIX-1 | 3 | H1/H9 | Halaman error 403/404/500 tampil putih kosong saat dimuat penuh (ketik URL, muat ulang, tab baru) | B+P |
| UIX-2 | 2 | H9 | /tags/{id} menjawab 200 dengan badan kosong (halaman putih) | P |
| UIX-3 | 2 | H1/H8 | Kolom tanggal di daftar/laporan terpotong ("24 Desem…") sehingga tanggal dan tahun tidak terbaca | P |
| UIX-4 | 2 | H3/H8 | Di 375px halaman rincian/ubah, tombol breadcrumb "More" tertimpa tombol pencarian/notifikasi dan nama dokumen terpotong | P |
| UIX-5 | 2 | H3 | Di 375px tombol "Selanjutnya/Next" paginasi berada di luar layar (/logs, /generalLedgers; juga 768) | P |
| UIX-6 | 2 | H5 | Dokumen SO berstatus Dibatalkan masih menampilkan tombol "Tandai Selesai" dan "Sinkronkan Item" | P |
| UIX-7 | 2 | H3/H7 | Dialog "Tambah": fokus awal di Batal, Escape tidak menutup, Tab maju macet di Simpan | P |
| UIX-9 | 2 | H6/H8 | Label total/diskon dan header tabel baris terpotong tanpa tooltip pada form dokumen | P |
| UIX-10 | 2 | H8 | Kontras teks abu-abu di bawah 4,5:1 (mode gelap) dan placeholder sangat samar (kedua mode) | P |
| UIX-11 | 2 | H2 | Kunci terjemahan mentah "core.formatingSeries.new" sebagai judul halaman dan judul tab | P |
| UIX-12 | 2 | H2/H4 | Teks bahasa campur di mode id (dan sebagian mode en) | P |
| UIX-13 | 2 | H6 | Tombol ikon tanpa nama aksesibel dan input tanpa label pada hampir semua halaman | P |
| UIX-17 | 2 | H2/H5 | Dialog Submit dan Batal menulis "Tindakan ini tidak dapat dibatalkan" tanpa menyebut dokumen, padahal ada Batal dan Revisi (Amend) | P |
| UIX-18 | 2 | H5 | Konfirmasi hapus tidak menyebut nama/nomor data dan tombol Hapus bergaya utama (hitam), bukan destructive | P |
| UIX-20 | 2 | H8 | Halaman bergeser horizontal (tata letak melebar) pada form/daftar di 375 dan 768 | P |
| UIX-21 | 2 | H9 | GET /files/{id} menghasilkan 500 (FileController::show tidak ada) | P |
| UIX-22 | 2 | H1/H2 | Menu sidebar "File" tidak membuka apa pun, diam-diam kembali ke dashboard | P |

### Severity 1 (kecil)

- INV-16: Kategori/atribut: kunci terjemahan mentah dan hitungan paginasi daftar berkelompok
- INV-21: Flag have_transactions master GOLD tidak konsisten
- CRM-17: Pesan tolak hapus data terpakai ditulis langsung dalam Indonesia (tampil Indonesia pada UI Inggris)
- CRM-18: Nomor rekening pemasok: aturan `numeric/min:5` membaca nilai, bukan panjang
- CRM-20: Hapus pelanggan tidak ikut menghapus cabangnya (baris `branches` yatim)
- CRM-22: Pemasok dengan induk dirinya sendiri menghasilkan 500
- CRM-23: Temuan keamanan; rincian disamarkan
- FIN-10: Nominal JV 4 desimal diterima tetapi diposting 2 desimal
- FIN-12: Komentar/tag pada id tidak ada tersimpan sebagai baris yatim
- FIN-16: Tombol "Add Payment Term Template" terpotong di layar 375 px
- FIN-17: Kolom "Akun Lawan" jurnal manual dua baris selalu "Beberapa akun"
- FIN-18: Ganti bahasa Indonesia ke Inggris menyisakan remah roti bahasa Indonesia sampai pindah halaman
- FIN-19: Faktor DPP lebih dari 1 (12/11) diterima
- FIN-20: Akun bawaan metode bayar bisa dinonaktifkan; kurs bertanggal 2999 diterima
- PUR-9: GET /model/select-data tanpa `select` -> 500
- PUR-17: Placeholder "Select a item" (salah tata bahasa)
- PUR-19: Cetakan PO campur bahasa (Order No/Delivery Date vs HARGA BARANG/Potongan) dan tanpa baris subtotal/PPN di ringkasan
- PUR-29: payment_amount termin tidak dibulatkan (mis. 36996.303333)
- SAL-4: Sales Invoice tidak bisa dibuat dari Delivery Note lewat UI
- SAL-23: Klik Save pertama sesudah mengetik di sel angka tidak mengirim apa pun
- SAL-U4: Server menyimpan diskon 100% tetapi total tidak berkurang bila discount_amount 0
- SAL-U5: Jumlah baris termin template 34/33/33 di layar kurang 0,01 dari Grand Total
- SAL-U10: Pesan galat diskon melebihi basis berbahasa Indonesia saat bahasa antarmuka Inggris
- SAL-U11: Cetak dokumen dengan id yang tidak ada menghasilkan 500, bukan 404
- STK-57: PATCH saved filter dengan sort sangat panjang menghasilkan 500
- STK-58: Nama filter tersimpan boleh kembar dalam satu model
- STK-37: Parameter tidak terduga menghasilkan 500 (`?sort[]=a` pada daftar/laporan stok; GET /stockEntries/create/workOrder tanpa id)
- STK-64: Valuation Rate tampil dengan 10 desimal (3,341.6666666667) di daftar dan kartu Stock Ledger
- STK-68: CSV laporan stok: angka KPI tak dibulatkan dan judul kolom beda dari layar
- STK-55: Kunci terjemahan mentah di pemilih kolom filter
- AST-13 (✓): POST /assetMaintenances/{id}/tasks 500; PUT task sukses tapi tidak mengubah
- AST-17: increase_in_asset_life=-500 dan failure_date 0001 diterima; salvage_value_percentage diabaikan
- AST-26: Temuan keamanan; rincian disamarkan
- AST-34: Klik ganda Save pada dialog Add Activity (Work Order) membuat 2 aktivitas identik
- AST-37: Label "Progress (0%)" tiket tidak diperbarui sesudah Mark Done sampai halaman dimuat ulang
- AST-38: Tombol "Tambah Penyesuaian Nilai" terpotong di luar layar 375px
- AUTH-2: `DELETE /files/{id}` dan `DELETE /files` menghasilkan 500
- AUTH-6: `permission.model` pada Print Template menerima nama class App apa pun tanpa whitelist (DUGAAN, dampak terbatas)
- GAPA-5: Pesan validasi Pengaturan Modul memakai nama kolom mentah dan muncul sebagai dua toast
- GAPA-6: Halaman /invitation berbahasa Indonesia menampilkan "Requirement met / not met" berbahasa Inggris
- GAPA-102: Temuan keamanan; rincian disamarkan
- GAPA-103: Temuan keamanan; rincian disamarkan
- GAPA-104: Pesan unggah server menyebut batas 20 MB, padahal batas aplikasi 10 MB
- GAPA-105: `POST /files` tidak atomik: 500 di tengah meninggalkan sebagian berkas / berkas yatim di disk
- GAPA-109: Nomor reset bulanan/tahunan mengikuti waktu penerbitan, bukan tanggal dokumen
- GAPA-110: Format seri yang sama diterima untuk dua jenis dokumen
- GAPA-206: Dokumen dibatalkan meninggalkan instance approval berstatus pending
- GAPA-302: POST /purchaseInvoices tanpa kunci `purchase_order` (baris memakai purchase_order_item) berakhir 500
- GAPA-303: Galat validasi Aturan Default dari server menampilkan kunci terjemahan mentah
- REP-7: Notifikasi simpan dashboard tertulis Bahasa Indonesia pada UI Inggris
- REP-11: Halaman 404 berupa halaman polos Laravel tanpa jalan kembali dan selalu berbahasa Inggris
- REP-12: Sisa teks Inggris di UI Indonesia: "Approvals", "ToDo", "Manual Book" di sidebar; "Grup Custom" di form Desk pada UI Inggris; /approvals kosong tanpa pesan "tidak ada data"
- REP-A5: Monitoring Work Order menghitung WO draf sebagai "Berjalan"
- UIX-8: Form Item: checkbox "Merupakan Barang Stok" dan "Merupakan Aset Tetap" menempel tanpa jarak dan tidak sebaris dengan checkbox lain; alasan nonaktif tidak bisa dibaca keyboard
- UIX-14: Breadcrumb/sidebar menampilkan desk yang salah saat halaman dibuka lewat alamat
- UIX-15: Angka kartu ringkasan laporan melewati batas kartu di 1024px
- UIX-16 (✓): Input tanggal/bulan/angka bawaan browser terlihat dengan format browser, bukan format aplikasi
- UIX-19: Kurang konsisten istilah dan konfirmasi (baca kode)
- UIX-23: "Faktor Konversi" (Satuan) memakai input teks biasa, tidak mengikuti format angka bahasa (desimal koma)
- GAPB-3: Pesan validasi Required Date menampilkan waktu ISO UTC mentah dan tampil dua kali
- GAPB-15: Dialog "Import Items" menampilkan nama sumber mentah "PurchaseRequest" (tanpa spasi/terjemahan)
- GAPB-17: Dialog edit baris PO tidak punya isian Tax padahal Tax wajib per baris
- GAPB-32: Halaman Print Preview menampilkan label salah eja "Languange"
- GAPB-40: Kelompok "Status" pada daftar Customers menampilkan nilai "No/Yes" (sebenarnya is_disabled)
- GAPC-A5: Movement Receipt (pengembalian) tidak mengosongkan pemegang (custodian) aset
- GAPC-A6: Kolom Target Custodian tidak tampak di tabel Movement, hanya lewat dialog edit baris (ikon pensil)
- GAPC-A13: Di lebar 1024 px tombol "+" panel Assigned To / Attachments / Tags terpotong di luar layar
- GAPC-H9: Hal kecil
- GAPC-R4: 403 lewat navigasi dalam aplikasi menampilkan halaman 403 yang benar, tetapi disertai toast "Failed" bertombol "Retry" dan breadcrumb kosong
- GAPC-R8: Rincian tiket berbahasa id memuat judul campur "Riwayat Tickets"
- W5A-4: Tombol ikon baris FormTable tanpa label dan geser urutan hanya lewat mouse/sentuh
- W5A-15: rute simpan yang tidak berfungsi
- W5A-17: ColorInput menerima teks apa pun sebagai warna
- W5A-24 (✓): Escape tidak menutup daftar pilihan bernilai-banyak (nilai atribut Item)
- W5A-25: isian gaya di editor templat cetak diam saja atas nilai tak sah
- W5B-3: Penolakan batal PI menampilkan halaman 422 generik tanpa alasan
- W5B-7: Approve PR dengan 2 baris bersumber hanya membuat koneksi untuk baris pertama
- W5B-24: Server menerima pemasok tiga tingkat, UI hanya menawarkan induk tingkat atas
- W5B-26: Pesan tolak hapus berbahasa Indonesia saat UI Inggris; filter Status PO memuat status modul lain; filter Status Customers Yes/No
- W5B-40: Draf PO dari permintaan ber-"Required Date" hari ini, padahal semua baris 28 Desember
- W5C-2 (✓): NumberInput bilangan bulat di Finance Settings menampilkan 3 tetapi mengirim 2.5 bila nilai ditempel
- W5C-4: Temuan keamanan; rincian disamarkan
- W5C-7: Halaman Changelog di 375 px terpotong bila isi memuat kata panjang tanpa spasi (mis. URL)
- W5C-A7: Tanggal Asset Movement menerima tahun 0001 dan 9999
- W5C-A9: Form Movement kosong: Purpose dan Asset wajib tidak diberi tanda galat, hanya Transaction Date
- W5C-A19: billToRenter pada aset yang disewa dua pelanggan tidak bisa memilih penyewa
- W5C-B4: Penolakan cancel DN/Receipt berbunyi "The document cannot be approved..."
- W5C-C3: Form versi aturan pajak menyatakan "hanya faktor DPP 11/12 yang bisa diaktifkan" padahal mesin hitung pajak sudah aktif dan 1/1 diterima
- W5D-5: Cetak Payment Entry dan Asset menampilkan nilai enum mentah ("receive", "Existing Asset") pada versi Indonesia
- W5D-6: Filter laporan menerima nilai status tak dikenal dan menulis kunci mentah di baris Filter CSV
- W5D-9: Cetak Aset yang tidak terlihat menjawab 500, bukan 404 (asal S4)
- W5D-16: Laporan Invoice Pembelian tidak punya nomor PI; baris tanpa no. faktur pemasok tidak bisa dikenali atau dibuka (asal R5)
- W5D-17: PDF laporan memformat hitungan dengan 2 desimal ("Transactions 115.00") dan tanggal mentah "2026-12-01 00:00:00" (asal R6)
- W5D-21: Jenis transaksi di Mutasi Stock versi Indonesia masih "Delivery Note" dan "Stock Entry" (asal R10)
- W5D-23: Server Desk menerima ikon dan warna apa saja; ikon tak dikenal tampil sebagai kotak kosong (asal P3)
- W5D-24: Format angka mata uang menerima teks bebas tanpa pemeriksaan
- W5D-26: Field bertanda wajib (Email di Pengguna) tidak punya pesan di bawah field (asal P6)
- W5D-28: Filter Template tetap "Not Saved" setelah "Set as Default" yang sudah tersimpan (asal P8)
- W5D-29: Kolom "Model" daftar Filter Template menampilkan nama class PHP mentah (asal P9)
- W5D-30: Galat server Number Card menyebut nama kolom mentah saat Function kosong (asal P10)
- W5D-31: Label "Bagikan ke Role/User" tetap bahasa Indonesia pada UI Inggris (Number Card, Chart) (asal P11)
- W5D-32: Breadcrumb memotong judul record yang mengandung tag HTML (asal P12)
- W5D-35: Teks Inggris tertinggal pada UI Indonesia (pengaturan) (asal P16)
- W5D-38: Halaman rincian Negara dan Mata Uang tidak punya tombol Delete (asal P19)
- W5D-41: Pratinjau template cetak bawaan Sales Order memberi peringatan "Relation 'customer_branch' does not exist on model" (asal P23)
- W5D-45: Di 375px angka KPI Laporan Penjualan meluber keluar kartu (asal U5)
- W6-3: Galat validasi dialog aktivitas hanya berupa toast (muncul dua kali), isian yang salah tidak ditandai
- W6-8: Escape tidak menutup daftar saran isian satuan; Tab sesudahnya tetap memilih saran
- W6-A1: Temuan keamanan; rincian disamarkan
- W6-B2: POST /dashboard-view/widgets menjawab 500 untuk tipe isian yang salah dan untuk lebih dari 128 blok
- W7-B2: Urutan baris CSV laporan Sales/Purchase/Sales Invoice/Purchase Invoice terbalik dari layar
- W7-B3: CSV laporan Purchase Invoice tidak memuat kolom status pembayaran yang tampil di layar
- W8-3: Kolom Retry Count tampil "1.00"/"0.00"
- W9A-1: Sandi SMTP yang sudah tersimpan tidak bisa dikosongkan lewat aplikasi
- W9B-1: Blok "Latest Logs" dashboard Core menampilkan baris komentar dengan kolom Action kosong
- W9B-2: Klik notifikasi ToDo yang sudah dihapus membuka 404 dalam aplikasi dengan toast "Failed", notifikasi tetap ada
- W9B-4: Isi notifikasi memakai bahasa pelaku, bukan bahasa penerima
- W9B-8: Tautan https di isi tiket kehilangan target/rel di halaman rincian (terbuka di tab yang sama)
- W9B-A4: POST /{dok}/tag dengan id tag tidak ada atau tanpa id menjawab 500
- W9B-A5: Tag yang sama bisa ditautkan dua kali ke satu dokumen
- W9B-A6: Komentar kosong `<p></p>` dan `<script>..</script>` diterima, tersimpan sebagai komentar tanpa isi
- W9B-A7: Temuan keamanan; rincian disamarkan
- W9B-A11: Temuan keamanan; rincian disamarkan
- W9C-10: 46 halaman form punya dua elemen h1
- W10A-11: Diskon dokumen nominal atas basis 0 diterima dan tersimpan.
- W11A-6: Servis perawatan tanpa suku cadang tidak punya "Mulai pekerjaan"; satu-satunya jalan lewat "Hold"; startWork lewat HTTP 500
- W11A-8: Judul kolom mentah "purchase.purchaseRequest.columns.purchase_request" di dialog Import Items tampilan Items
- W11A-16: Kunci terjemahan mentah di dialog impor per item, Advanced Search Warehouse, dan LinkModel barang
- W11A-17: Menambah tugas perawatan saat aset sedang diperbaiki menjawab 500, bukan pesan galat
- W11C-13: ganti cabang lewat menu di form "buat dari dokumen asal" berakhir di halaman 404
- W12C-3: Filter Posting Parity Logs: tombol Reset turun ke baris kedua di 1280x800
- W12C-7 (✓): Blok Quick List "Items per page": begitu dikosongkan langsung jadi 5, ketik 10 menjadi 510 lalu dipotong 20
- W12C-10 (✓): Panel Style: kotak Margin/Padding lebar isinya 0px (input 24px, padding 12px kiri-kanan), angka tidak terlihat; kolom L terpotong tepi panel
- W12C-11: Panel Style, isian satu kolom: mengosongkan isi (Backspace) atau mengetik "-" di atas nilai membuat unit jadi auto, isian mati, fokus hilang
- W13-1: Pesan rentang tanggal terbalik di laporan memakai nama kolom mentah
- W13-3: Pesan galat PO dari beberapa PR memakai nama kolom mentah dan teks Inggris tetap
- W13-5: Penghalang Tutup Tahun hanya menyebut 5 periode terbuka pertama tanpa menyebut sisanya
- W13-12: Sesudah dialog Tutup Tahun ditutup, fokus jatuh ke body
- W13-13: Kolom waktu tutup di daftar "Closed years" menampilkan timestamp ISO mentah
- W13-14: Tombol X di dialog tetap berlabel "Close" dalam bahasa Indonesia
- W13-15: Number Card dengan perubahan 0% ditampilkan sebagai kenaikan (hijau, panah naik)
- W13-18: Daftar variabel Print Template menampilkan kunci terjemahan mentah
- W13-19: Unggah berkas bukan gambar berakhiran .png gagal tanpa pesan
- W15-5: Daftar semua rute dikirim ulang di setiap perpindahan halaman
- W15-7: Ekor huruf g, p, y pada label form terpotong
- W15-8: Penolakan stok kurang di Sales Order dan Delivery Note selalu berbahasa Inggris
- V-05: Kartu bawaan "Aktivitas Hari Ini" disetel menampilkan persentase, tetapi selalu kosong: filter "hari ini" digabung pembanding "sampai kemarin" selalu bernilai 0

## Perbaikan temuan uji ulang 35a (31 Desember 2026)

Belum diuji ulang di browser; test dijalankan GitHub Actions.

| Temuan | Perbaikan |
|---|---|
| RT35A-1 batal Aset 500 | Controller tanpa service menjawab 422; `AssetController` mengisi service sehingga Batal Aset berjalan |
| RT35A-2 faktur jual aset tanpa akun kategori 500 | 422 yang menyebut kategori dan cabang, saat ajukan dan setujui |
| RT35A-3 pesan batal faktur ber-retur umum | Pesan menyebut nomor retur yang harus dibatalkan dulu |
| RT35A-4 Status Posting memuat semua status | Hanya `pending` dan `failed`; Retry Count bilangan bulat |
| RT35A-5 aset dari pembelian tanpa tombol Ajukan | Pembuat kosong: tombol mengikuti izin |
