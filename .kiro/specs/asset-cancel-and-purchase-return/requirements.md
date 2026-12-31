# Requirements: Pembatalan Asset dan Retur Pembelian Aset

**Status:** DISETUJUI pemilik produk 31 Desember 2026 (Requirement 1, 2, dan 3), dikerjakan sebagai PR terpisah.

## Latar belakang

Tiga jalan buntu di alur aset saat ini:

1. Asset yang sudah disetujui tidak bisa dibatalkan (`asset-management-core` Requirement 8.5), sehingga data yang salah tidak bisa diperbaiki lewat amend. Alasan kriteria itu, "konsisten dengan ERPNext", keliru: ERPNext v15 mengizinkan pembatalan Asset berstatus Submitted, Partially Depreciated, dan Fully Depreciated, lalu membalik jurnalnya (`asset.py`, `on_cancel` dan `validate_cancellation`).
2. Purchase Receipt berisi aset hanya bisa dibatalkan bila asetnya sudah batal, jadi tidak pernah bisa. Retur pembelian aset diterima sistem, tetapi asetnya tetap aktif dan tetap disusutkan.
3. Penjualan aset lewat Sales Order: pembatalan Sales Invoice ditolak karena Delivery Note masih berlaku, dan pembatalan Delivery Note ditolak karena Sales Invoice masih berlaku. Keduanya saling menahan.

## Istilah

- **Unit bersih diterima**: qty baris Purchase Receipt dikurangi qty retur Purchase Receipt yang disetujui dan tidak batal.
- **Unit bersih faktur**: qty baris Purchase Invoice dikurangi qty retur faktur yang disetujui dan tidak batal; dipakai untuk aset tanpa penerimaan.
- **Aset tanpa penerimaan**: aset yang dibuat langsung dari baris faktur (tidak punya tautan baris penerimaan, dan barisnya tidak beralokasi ke penerimaan).
- Unit aset dari sebuah baris = unit bersih dibulatkan ke bawah, paling sedikit 1 selama unit bersih lebih dari 0; nilainya tetap menurut qty sebenarnya.
- **Aset hidup**: aset yang tidak batal, tidak ditolak, dan tidak dihapus.

## Requirement 1: Membatalkan Asset

**User Story:** Sebagai staf aset, saya ingin membatalkan aset yang datanya salah, supaya saya bisa memperbaikinya lewat amend.

1. THE Asset SHALL bisa dibatalkan bila berstatus submitted, active, partially depreciated, atau fully depreciated, oleh pengguna dengan izin `cancel` atas Asset dan menurut Aturan Cabang butir 3.
2. THE pembatalan SHALL ditolak (422, pesan menyebut penyebabnya) bila aset sedang disewakan, terjual sebagian atau seluruhnya, scrapped, issued, in maintenance, atau out of order.
3. THE pembatalan SHALL ditolak bila masih ada dokumen berlaku (bukan draft, ditolak, atau batal) yang memakai aset itu: Asset Movement, Asset Value Adjustment, Asset Service, Sales Order, Delivery Note, atau Sales Invoice. Pesan menyebut nomor dokumen pertama. Pengguna membatalkan dokumen itu dulu. Pesan SHALL tetap menyebut nomor itu walau dokumennya milik cabang lain (disengaja, disetujui pemilik produk 31 Desember 2026: pengguna harus tahu dokumen mana yang dibatalkan). Batas yang disengaja: aset yang pernah disewakan, dipindahkan, atau diservis tetap tertahan selama dokumennya berlaku; bila dokumen itu tidak bisa dibatalkan, asetnya tidak bisa dibatalkan.
4. WHEN aset dibatalkan, THE sistem SHALL dalam satu transaksi: membalik jurnal penyusutan yang sudah terposting, menghentikan jadwal yang belum terposting, menonaktifkan jadwal perawatannya, dan mengubah status menjadi canceled. Jurnal pembalik bertanggal hari pembatalan; bila periodenya tertutup, pembatalan ditolak 422.
5. THE pembatalan SHALL TIDAK mengubah jurnal Purchase Invoice. Tautan pembelian pada aset yang batal tetap ada sebagai jejak.
6. THE aset yang batal SHALL bisa di-amend. Revisinya draft, terikat ke baris penerimaan yang sama, dan nilainya dihitung ulang dari faktur yang berlaku (`asset-management-purchase-integration` 4.4 dan 4.8). Aset tanpa penerimaan memakai nilai baris faktur menurut unit bersihnya (Requirement 2.5).
7. THE Asset SHALL tetap tidak bisa dihapus setelah diajukan.
8. THE Asset berstatus need_approval SHALL TIDAK bisa dibatalkan; alurnya lewat tolak persetujuan (batas yang disengaja, disetujui pemilik produk 31 Desember 2026).

## Requirement 2: Retur pembelian aset tetap

**User Story:** Sebagai staf gudang, saya ingin retur aset ke pemasok mengurangi aset yang tercatat, supaya barang yang sudah dikembalikan tidak terus disusutkan.

1. WHEN retur Purchase Receipt atas barang aset tetap diajukan atau disetujui, THE sistem SHALL menolak bila unit aset hidup NON-DRAFT dari baris itu melebihi unit aset dari baris itu sesudah retur (lihat Istilah: unit bersih dibulatkan ke bawah, minimal 1 selama sisanya lebih dari 0). Pesan meminta aset dibatalkan dulu dan menyebut kodenya, termasuk aset cabang lain (disengaja, disetujui pemilik produk 31 Desember 2026: pengguna harus tahu aset mana yang dibatalkan). (Sama dengan ERPNext v15, `validate_asset_return`.)
2. WHEN retur disetujui, THE aset DRAFT dari baris itu SHALL dikurangi unitnya sampai sama dengan unit bersih diterima, mulai dari aset terbaru. Aset draft yang unitnya menjadi 0 dibatalkan.
3. WHEN aset batal di-amend, THE `asset_quantity` revisi SHALL tidak melebihi unit bersih diterima yang belum dipegang aset hidup lain; bila sisanya 0, amend ditolak.
4. WHEN retur Purchase Receipt dibatalkan, THE unit bersih diterima SHALL naik kembali. Aset draft yang dulu dikurangi ditambah kembali; bila tidak ada, aset draft baru dibuat untuk unit itu. Pemulihan itu (juga untuk retur faktur, butir 5) tidak melewati unit bersih.
5. WHEN retur Purchase Invoice atas aset tanpa penerimaan diajukan atau disetujui, THE sistem SHALL memperlakukannya sama dengan retur penerimaan: unit aset draft baris faktur dikurangi sebanyak yang diretur (terbaru dulu, unit 0 dibatalkan) dan nilainya mengikuti unit bersih faktur; bila unit aset hidup non-draft melebihi unit bersih sesudah retur, retur ditolak 422 saat ajukan dan setujui dengan kode asetnya; pembatalan retur mengembalikan unit dan nilainya; amend aset batal dibatasi sisa unit bersih baris faktur. Keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk (alasan: barang yang sudah dikembalikan tidak boleh terus disusutkan). Jumlah unit aset draft yang diketik pengguna dibatasi unit baris itu dikurangi unit yang dipegang aset hidup lain (422 saat simpan dan saat ajukan), dan baris yang habis diretur tidak bisa ditautkan baru.
6. THE retur Purchase Invoice atas baris yang punya penerimaan SHALL TIDAK mengurangi unit aset (barangnya masih di tangan sampai ada retur penerimaan). Retur itu mengurangi unit tertagih baris asalnya pada `asset_purchase_allocations`, mulai dari penerimaan terakhir; nilai aset draft dihitung ulang, aset non-draft tidak berubah (koreksi lewat Asset Value Adjustment, sesuai 4.8), dan pembatalan retur mengembalikannya.
7. THE pembatalan Purchase Receipt SHALL berhasil bila semua asetnya draft atau batal: aset draft ikut dibatalkan. Bila ada aset yang sudah diajukan, ditolak seperti sekarang.
8. THE pembatalan Purchase Invoice (bukan retur) SHALL ditolak (422, pesan menyebut nomor asetnya, termasuk aset cabang lain) bila ada aset yang sudah diajukan (hidup dan bukan draft) yang (a) tertaut ke baris faktur itu, atau (b) berasal dari baris penerimaan yang ditagih faktur itu dan alokasinya sudah ada saat aset diajukan, sehingga nilainya ikut dibentuk faktur itu. Faktur yang dialokasikan sesudah aset diajukan tidak menahan. Aset draft yang dibuat langsung dari barisnya ikut dibatalkan di transaksi yang sama. Pemeriksaan berjalan di bawah kunci sebelum penulisan apa pun. Keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk (alasan: sama dengan batal Purchase Receipt; dokumen turunan dibatalkan lebih dulu).

## Requirement 3: Membatalkan Sales Invoice atas aset yang sudah dikirim

**User Story:** Sebagai staf penjualan, saya ingin bisa membatalkan faktur dan pengiriman aset yang salah, tanpa saling menahan.

1. THE pembatalan Sales Invoice atas baris Sales Order beraset SHALL diizinkan walau Delivery Note-nya masih berlaku. Jurnal pelepasan dibalik, aset tetap tercatat terjual oleh Delivery Note, dan Sales Order kembali berstatus terkirim tetapi belum ditagih (sama dengan keadaan bila pengiriman mendahului faktur).
2. THE pembatalan Delivery Note SHALL tetap ditolak selama ada Sales Invoice yang berlaku. Urutan pembatalan: faktur dulu, lalu pengiriman.
3. THE baris aset bebas (tanpa Sales Order) SHALL tetap ditolak seperti sekarang, karena pengirimannya tidak bisa ditelusuri dari faktur.
4. WHEN Delivery Note baris aset bebas dibatalkan lebih dulu lalu fakturnya dibatalkan, THE status aset SHALL dipulihkan dari terjual (selama Delivery Note dibatalkan, status tetap terjual karena jurnal pelepasan faktur masih berlaku).

## Requirement 4: Umum

1. Semua pemeriksaan SHALL diulang di bawah kunci saat persetujuan atau pembatalan, dengan urutan kunci: header sumber, baris pesanan, baris penerimaan, aset.
2. Pesan galat, tombol Batal, dan tombol Amend SHALL tersedia dalam bahasa Indonesia dan Inggris.
3. Test SHALL mencakup tiap kriteria, termasuk aset pecahan, aset bulk, cabang lain, dan periode tertutup.

## Dampak ke spec lain (diubah saat disetujui)

- `asset-management-core` Requirement 8.5: larangan cancel diganti rujukan ke spec ini.
- `asset-management-purchase-integration` Requirement 4.13: keterbatasan sementara ditutup.
- `asset-rental-migration`: aturan pembatalan Sales Invoice beraset yang sudah dikirim.

## Di luar cakupan

- Penggabungan aset (capitalization) dan pembatalan massal.
- Penyesuaian otomatis nilai aset aktif sesudah retur faktur.
