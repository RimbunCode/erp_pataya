# Requirements Document: Varian barang

## Nilai atribut yang dilepas (1 Januari 2027, disetujui pemilik produk)

- WHEN sebuah nilai atribut (atau seluruh atribut) dilepas dari barang, THE sistem SHALL menghapus varian yang memakai nilai itu bila belum pernah dipakai, dan menonaktifkannya bila sudah pernah dipakai. Alasan: varian lama tidak boleh tetap aktif, dan riwayat transaksi tidak boleh hilang (pola Odoo).
- "Dipakai" = dirujuk data lain (`have_transactions`); baris nilai atribut dan barcode milik varian sendiri tidak dihitung.
- WHEN nilai itu dipasang lagi, varian yang dinonaktifkan SHALL aktif kembali. Simpan biasa tidak mengaktifkan varian yang dinonaktifkan pengguna.
- Varian tanpa nilai atribut (varian dasar barang) tidak terpengaruh.
