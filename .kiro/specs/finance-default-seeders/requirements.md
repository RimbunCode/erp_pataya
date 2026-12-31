# Data Keuangan Bawaan

## Latar

Pemilik produk memutuskan pada 24 Desember 2026 (jawaban langsung di chat): perusahaan tidak punya akuntan, jadi pengaturan akun mengikuti praktik umum ERP (Odoo, ERPNext, SAP) dan aturan Indonesia, dan datanya disediakan seeder supaya pengguna tidak mengisi manual. Keputusan ini menggantikan butir "dipilih akuntan, tidak otomatis" pada D-20, D-24, Q-P2-4, dan catatan 21 Desember 2026 di `docs/prd/finance-decision-log.md`.

Akar masalah QA V-01: akun beban bawaan pada profil posting menunjuk Beban Penyusutan (5210). Barang yang dibeli lewat PO tercatat dua kali, sebagai persediaan dan sebagai beban, sedangkan akun perantara 2214 (Stock Diterima Tapi Belum Dibayar) tidak pernah kembali nol.

## Requirement 1: Barang non-stok tidak masuk persediaan

Barang non-stok adalah varian dengan `is_stock_item = false`: aset tetap dan jasa.

1. WHEN Purchase Receipt disetujui, THE baris non-stok SHALL hanya memperbarui pemenuhan PO (`received_quantity`, porsi yang digantikan, dan alokasi faktur yang datang lebih dulu), tanpa `stocks`, kartu stok, layer FIFO, dan jurnal Persediaan.
2. WHEN Purchase Invoice disetujui, THE baris non-stok SHALL tidak menghasilkan jurnal `stock`; biayanya didebit jurnal `expense` menurut aturan akun.
3. THE retur dan pembatalan Purchase Receipt SHALL membalik pemenuhan itu tanpa menyentuh stok. Dokumen lama yang terlanjur masuk stok (punya kartu stok) SHALL tetap membalik stoknya.
4. THE pembuatan aset otomatis (`FixedAssetItemApproved`) SHALL tidak berubah untuk penerimaan dan faktur biasa; dokumen retur SHALL tidak membuat aset baru.
5. THE barang pengganti di luar PO SHALL sejenis dengan barang PO yang digantikan: sama-sama barang stok, atau sama-sama non-stok. Ditolak di form dan saat persetujuan, karena faktur mengikuti barang PO sedangkan penerimaan mengikuti barang pengganti. Barang beda jenis dapat dicatat sebagai baris tambahan tanpa mengganti PO Item.

## Requirement 2: Bagan akun

1. THE `AccountSeeder` SHALL menyediakan akun untuk setiap peran posting, dan akun umum lain (kas kecil, uang muka, pajak dibayar di muka, utang gaji, utang PPh, modal, dividen, pendapatan jasa dan sewa, beban operasional, bunga, administrasi bank, beban pajak).
2. THE akun yang sudah ada SHALL tidak diubah, termasuk namanya. Pada pemasangan baru akun 2310 bernama "PPN Keluaran" (sebelumnya "VAT").
3. THE kategori arus kas akun neraca bawaan SHALL diisi hanya selama belum ada satu akun pun yang berkategori.

## Requirement 3: Pajak

1. THE `StandardTaxSeeder` SHALL menyediakan, di samping PPN 12% dengan DPP 11/12 dari `TaxSeeder`:

| Pajak | Tarif | Sifat | Dasar |
|---|---|---|---|
| PPN 12% (Barang Mewah) | 12%, DPP penuh, berlaku sejak 1 Januari 2025 | penambah | PMK 131/2024, PMK 11/2025 |
| PPN 0% (Ekspor) | 0% | penambah | UU PPN Pasal 7 |
| Tanpa PPN | 0% | penambah | setiap baris faktur wajib punya pajak |
| PPh 23 2% (Jasa dan Sewa) | 2% | dipotong | UU PPh Pasal 23 |
| PPh 23 15% (Dividen, Bunga, dan Royalti) | 15% | dipotong | UU PPh Pasal 23 |
| PPh 4(2) 10% (Sewa Tanah dan Bangunan) | 10% | dipotong | PP 34/2017 |

2. THE seeder SHALL melewati kelompok yang sudah punya pajak sejenis (termasuk yang dihapus lunak), dan melewati semuanya selama perhitungan Tax Engine dimatikan.
3. PPh Final UMKM 0,5% dan tarif ganda untuk pihak tanpa NPWP tidak dibuat otomatis: syaratnya bergantung wajib pajaknya.

## Requirement 4: Metode pembayaran, termin, dan tahun buku

1. THE `PaymentMethodSeeder` (tunai, kas kecil, transfer, QRIS, kartu, cek/giro) dan `PaymentTermTemplateSeeder` (tunai, net 7/14/30/45/60, DP 50%, DP 30%, cicilan 3 kali) SHALL hanya berjalan bila tabelnya kosong, termasuk baris yang dihapus lunak.
2. THE `FiscalYearSeeder` SHALL membuat tahun buku Januari sampai Desember untuk tahun ini dan tahun depan, kecuali rentangnya sudah tercakup tahun buku lain, dan tidak membuat apa pun bila perusahaan punya tahun buku yang bukan Januari sampai Desember.

## Requirement 5: Profil posting

1. THE `PostingProfileSeeder` SHALL hanya berjalan bila belum ada profil posting berstatus apa pun.
2. THE peran yang punya tepat satu calon di bagan akun perusahaan SHALL memakai calon itu; peran lain memakai nomor akun bawaan. Bila satu akun saja tidak ditemukan, profil SHALL tetap draft.
3. THE peran `expense` SHALL sama dengan `stock_received_but_not_billed` (2214), seperti "Stock Received But Not Billed" di ERPNext dan akun GR/IR di SAP.
4. THE aturan bawaan SHALL: pembelian jasa ke 5270 Beban Jasa Pihak Ketiga; pembelian barang non-stok lain, apa pun tipenya, ke 1110 Aset Tetap; penjualan jasa ke 4140 Pendapatan Jasa; retur penjualan ke 4120 Retur Penjualan.
5. WHEN profil diaktifkan seeder, THE cutover pemisahan pajak (`tax_split_from`) yang masih kosong SHALL diisi: sejak awal profil bila belum ada transaksi, atau sejak hari itu bila sudah ada. Tanpa pemisahan, PPN ikut tertanam di akun 2214 dan akun itu tidak kembali nol.
6. THE seeder SHALL tidak mengubah sakelar jurnal pelunasan, penegakan periode, dan pemisahan diskon.
7. WHEN profil buatan sendiri diaktifkan, THE sistem SHALL menolaknya bila faktur atau retur pembelian barang non-stok masih memakai akun `stock_received_but_not_billed`, dengan pesan yang menyebut tipe barangnya. Tipe yang diperiksa: tipe baku dan tipe lain yang ada pada data barang non-stok. Penerimaan barang non-stok tidak mengkredit akun itu (Requirement 1), jadi tagihannya akan mengendap di sana (keputusan pemilik produk 24 Desember 2026). `finance:init-posting-profile --report` SHALL selalu mengusulkan aturan ini.

## Requirement 6: Menjalankan

1. THE seeder SHALL dijalankan `DatabaseSeeder` dan daftar per kelas di `.scripts/deploy-staging.sh` dan `.scripts/deploy-production.sh`; menjalankannya lagi tidak mengubah data apa pun.

## Batasan yang diketahui

- Pajak yang dipotong pelanggan selalu masuk satu akun, 1272 PPh Dibayar di Muka. PPh 4(2) yang dipotong pelanggan bersifat final, jadi seharusnya menjadi beban; pindahkan dengan jurnal umum ke 5410 bila terjadi.
- Aturan aset tetap memakai satu akun 1110. Kategori aset yang memakai akun aset tetap lain perlu aturan per kategori barang di profil posting.
- Barang non-stok yang diterima sebelum perubahan ini dan baru ditagih sesudahnya: nilai kartu stok lamanya tetap kosong, karena faktur mencatatnya ke aset atau beban.
- Pajak lama yang belum diklasifikasi tidak dikenali seeder, jadi pajak bernama mirip bisa muncul dua kali; hapus salah satunya.
- Profil yang sudah aktif tanpa aturan non-stok tidak diblokir; tagihan jasa dan aset di profil itu tetap masuk 2214 sampai versi baru dengan aturannya diaktifkan.
- Profil yang sudah aktif, jurnal lama, dan stok barang non-stok yang terlanjur tercatat tidak dikoreksi.

## Uji

`tests/Feature/Finances/Seeders/FinanceDefaultSeedersTest.php`: pembelian barang, jasa, dan aset dengan PPN pada dua urutan (penerimaan dulu dan faktur dulu) membuat 2214 kembali nol; seeder diulang tidak mengubah data.

## Sakelar Tax Engine pada instalasi baru (31 Desember 2026)

`PreferenceSeeder` mengisi `tax_engine_calc_enabled = true` hanya saat membuat `finance_settings`, sehingga `StandardTaxSeeder` membuat seluruh pajak standar di instalasi baru. Baris yang sudah ada tidak diubah. Alasan (temuan QA): instalasi baru hanya mempunyai satu dari tujuh pajak bawaan.
