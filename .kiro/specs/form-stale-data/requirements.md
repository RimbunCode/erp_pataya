# Requirements — Simpan form atas data basi dan draf

## Introduction

Berlaku untuk semua form berbasis `FormPage` / `useDraftForm`.

Disetujui pemilik produk (31 Desember 2026; alasan: perubahan orang lain tidak boleh tertimpa tanpa diketahui, sama dengan ERPNext): (a) simpan atas data yang sudah berubah di server ditolak 409 untuk semua form (R1.1); (b) draf dari versi lama boleh dilanjutkan sesudah peringatan (R2.2). Butir lain adalah perilaku teknis.

## Requirements

### Requirement 1: Simpan atas data basi

1. WHEN form menyimpan data yang barisnya sudah berubah di server sejak dimuat (`updated_at` berbeda), THE sistem SHALL menolak dengan 409 dan pesan jelas, untuk semua form.
2. THE pemeriksaan SHALL berjalan sesudah pemeriksaan izin: pengguna tanpa hak mendapat 403, bukan 409.
3. WHEN klien tidak mengirim `updated_at`, THE sistem SHALL menerima simpan seperti sebelumnya.
4. WHEN simpan berhasil, THE form SHALL langsung memakai `updated_at` baru, dan isian yang diketik selagi simpan berjalan SHALL TIDAK hilang. Kecuali form buat baru: halaman langsung pindah ke dokumen yang baru dibuat, dan ketikan selama simpan berjalan tidak dibawa (disengaja; disetujui pemilik produk 31 Desember 2026, alasan: jedanya sekitar satu detik dan membawanya menambah kerumitan).
5. Batasan: perubahan yang hanya menyentuh baris anak (tanpa mengubah `updated_at` induk) tidak terdeteksi.

### Requirement 2: Draf tersimpan

1. THE draf SHALL dipertahankan sampai simpan berhasil (galat, sesi habis, atau jaringan putus tidak menghapusnya).
2. WHEN draf dibuat dari versi dokumen yang sudah berubah di server, THE sistem SHALL memperingatkan pengguna; pengguna boleh melanjutkannya sesudah peringatan, dan simpan sesudahnya memakai versi server saat ini.
