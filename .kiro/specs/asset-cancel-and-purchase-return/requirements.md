# Requirements: Pembatalan Asset dan Retur Pembelian Aset

**Status:** DRAF, menunggu persetujuan pemilik produk. Pengerjaan sebagai PR terpisah disetujui pemilik produk 31 Desember 2026.

## Latar belakang

Tiga jalan buntu di alur aset saat ini:

1. Asset yang sudah disetujui tidak bisa dibatalkan (`asset-management-core` Requirement 8.5), sehingga data yang salah tidak bisa diperbaiki lewat amend. Alasan kriteria itu, "konsisten dengan ERPNext", keliru: ERPNext v15 mengizinkan pembatalan Asset berstatus Submitted, Partially Depreciated, dan Fully Depreciated, lalu membalik jurnalnya (`asset.py`, `on_cancel` dan `validate_cancellation`).
2. Purchase Receipt berisi aset hanya bisa dibatalkan bila asetnya sudah batal, jadi tidak pernah bisa. Retur pembelian aset diterima sistem, tetapi asetnya tetap aktif dan tetap disusutkan.
3. Penjualan aset lewat Sales Order: pembatalan Sales Invoice ditolak karena Delivery Note masih berlaku, dan pembatalan Delivery Note ditolak karena Sales Invoice masih berlaku. Keduanya saling menahan.

## Istilah

- **Unit bersih diterima**: qty baris Purchase Receipt dikurangi qty retur Purchase Receipt yang disetujui dan tidak batal.
- **Aset hidup**: aset yang tidak batal, tidak ditolak, dan tidak dihapus.

## Requirement 1: Membatalkan Asset

**User Story:** Sebagai staf aset, saya ingin membatalkan aset yang datanya salah, supaya saya bisa memperbaikinya lewat amend.

1. THE Asset SHALL bisa dibatalkan bila berstatus submitted, active, partially depreciated, atau fully depreciated, oleh pengguna dengan izin `cancel` atas Asset dan menurut Aturan Cabang butir 3.
2. THE pembatalan SHALL ditolak (422, pesan menyebut penyebabnya) bila aset sedang disewakan, terjual sebagian atau seluruhnya, scrapped, issued, in maintenance, atau out of order.
3. THE pembatalan SHALL ditolak bila masih ada dokumen berlaku (bukan draft, ditolak, atau batal) yang memakai aset itu: Asset Movement, Asset Value Adjustment, Asset Service, Sales Order, Delivery Note, atau Sales Invoice. Pesan menyebut nomor dokumen pertama. Pengguna membatalkan dokumen itu dulu.
4. WHEN aset dibatalkan, THE sistem SHALL dalam satu transaksi: membalik jurnal penyusutan yang sudah terposting, menghentikan jadwal yang belum terposting, menonaktifkan jadwal perawatannya, dan mengubah status menjadi canceled. Jurnal pembalik bertanggal hari pembatalan; bila periodenya tertutup, pembatalan ditolak 422.
5. THE pembatalan SHALL TIDAK mengubah jurnal Purchase Invoice. Tautan pembelian pada aset yang batal tetap ada sebagai jejak.
6. THE aset yang batal SHALL bisa di-amend. Revisinya draft, terikat ke baris penerimaan yang sama, dan nilainya dihitung ulang dari faktur yang berlaku (`asset-management-purchase-integration` 4.4 dan 4.8).
7. THE Asset SHALL tetap tidak bisa dihapus setelah diajukan.

## Requirement 2: Retur pembelian aset tetap

**User Story:** Sebagai staf gudang, saya ingin retur aset ke pemasok mengurangi aset yang tercatat, supaya barang yang sudah dikembalikan tidak terus disusutkan.

1. WHEN retur Purchase Receipt atas barang aset tetap diajukan atau disetujui, THE sistem SHALL menolak bila unit aset hidup NON-DRAFT dari baris itu melebihi unit bersih diterima sesudah retur. Pesan meminta aset dibatalkan dulu dan menyebut kodenya. (Sama dengan ERPNext v15, `validate_asset_return`.)
2. WHEN retur disetujui, THE aset DRAFT dari baris itu SHALL dikurangi unitnya sampai sama dengan unit bersih diterima, mulai dari aset terbaru. Aset draft yang unitnya menjadi 0 dibatalkan.
3. WHEN aset batal di-amend, THE `asset_quantity` revisi SHALL tidak melebihi unit bersih diterima yang belum dipegang aset hidup lain; bila sisanya 0, amend ditolak.
4. WHEN retur Purchase Receipt dibatalkan, THE unit bersih diterima SHALL naik kembali. Aset draft yang dulu dikurangi ditambah kembali; bila tidak ada, aset draft baru dibuat untuk unit itu.
5. THE retur Purchase Invoice yang disetujui SHALL mengurangi unit tertagih baris asalnya pada `asset_purchase_allocations`, mulai dari penerimaan terakhir. Nilai aset draft dihitung ulang; aset non-draft tidak berubah (koreksi lewat Asset Value Adjustment, sesuai 4.8). Pembatalan retur mengembalikannya.
6. THE retur Purchase Invoice tanpa retur Purchase Receipt SHALL TIDAK mengurangi unit aset: barangnya masih di tangan.
7. THE pembatalan Purchase Receipt SHALL berhasil bila semua asetnya draft atau batal: aset draft ikut dibatalkan. Bila ada aset yang sudah diajukan, ditolak seperti sekarang.

## Requirement 3: Membatalkan Sales Invoice atas aset yang sudah dikirim

**User Story:** Sebagai staf penjualan, saya ingin bisa membatalkan faktur dan pengiriman aset yang salah, tanpa saling menahan.

1. THE pembatalan Sales Invoice atas baris Sales Order beraset SHALL diizinkan walau Delivery Note-nya masih berlaku. Jurnal pelepasan dibalik, aset tetap tercatat terjual oleh Delivery Note, dan Sales Order kembali berstatus terkirim tetapi belum ditagih (sama dengan keadaan bila pengiriman mendahului faktur).
2. THE pembatalan Delivery Note SHALL tetap ditolak selama ada Sales Invoice yang berlaku. Urutan pembatalan: faktur dulu, lalu pengiriman.
3. THE baris aset bebas (tanpa Sales Order) SHALL tetap ditolak seperti sekarang, karena pengirimannya tidak bisa ditelusuri dari faktur.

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
