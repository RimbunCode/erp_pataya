# Requirements Document: Varian barang

## Nilai atribut yang dilepas (1 Januari 2027, disetujui pemilik produk)

- WHEN sebuah nilai atribut (atau seluruh atribut) dilepas dari barang, THE sistem SHALL menghapus varian yang memakai nilai itu bila belum pernah dipakai, dan menonaktifkannya bila sudah pernah dipakai. Alasan: varian lama tidak boleh tetap aktif, dan riwayat transaksi tidak boleh hilang (pola Odoo).
- "Dipakai" = dirujuk data lain (`have_transactions`); baris nilai atribut dan barcode milik varian sendiri tidak dihitung.
- WHEN nilai itu dipasang lagi, varian yang dinonaktifkan SHALL aktif kembali. Simpan biasa tidak mengaktifkan varian yang dinonaktifkan pengguna.

## Atribut baru pada barang (1 Januari 2027, disetujui pemilik produk)

- WHEN barang diberi atribut baru, THE sistem SHALL menghapus (soft delete) varian lama yang tidak memiliki atribut itu bila belum pernah dipakai, termasuk varian dasar barang. Varian lama yang sudah pernah dipakai dibiarkan apa adanya: tidak dihapus dan tidak dinonaktifkan. Alasan: varian tanpa atribut baru tidak boleh tertinggal bila belum ada riwayatnya.

## Varian nonaktif pada dokumen (1 Januari 2027, disetujui pemilik produk)

- THE sistem SHALL menolak varian nonaktif di baris dokumen baru (Sales Order, Internal Order, Quotation, Delivery Note, Sales Invoice, Purchase Request, Purchase Order, Purchase Receipt, Purchase Invoice, Stock Entry, Work Order, dan servis aset) dengan 422, dan menyembunyikannya dari pemilih barang. Varian yang `is_disabled`-nya kosong mengikuti barang induknya.
- Varian yang sudah tersimpan di dokumen itu, dan baris yang berasal dari dokumen sumber (mis. faktur dari pesanan, pesanan dari penawaran atau Work Order, retur), SHALL tetap diterima. Baris dianggap bersumber hanya bila varian yang sama memang ada di baris atau dokumen sumber yang ditautkan. Alasan: pesanan yang sedang berjalan harus bisa diselesaikan (pola Odoo).
- Pemilih barang di luar dokumen itu (master Item Alternative) tetap menampilkan varian nonaktif.
- Batasan yang disetujui (1 Januari 2027, disetujui pemilik produk; ditunda ke backlog): pencocokan dokumen sumber hanya memeriksa bahwa varian yang sama ada di baris sumber yang ditautkan; jenis dokumen sumber pada Purchase Request belum divalidasi lebih ketat. Alasan: dampaknya hanya aturan bisnis.
