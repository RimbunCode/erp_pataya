# Requirements Document

## Introduction

Modul Asset Management (Spec 1: `asset-management-core`) sudah menyediakan model `Asset` dengan field depresiasi flat (`calculate_depreciation`, `depreciation_method`, `frequency_of_depreciation`, `total_number_of_depreciations`, `expected_value_after_useful_life`, dst) tapi belum ada mekanisme yang benar-benar menghitung dan memposting depresiasi tersebut. Spec ini (Spec 3 dari 4 fase modul Asset Management) menambahkan:

1. **Kalkulasi depresiasi otomatis** — mendukung 4 metode (Straight Line, Double Declining Balance, Written Down Value, Manual), dijadwalkan lewat `AssetDepreciationSchedule` (baris pre-computed per periode) yang digenerate saat Asset disetujui (`onApproved()`).
2. **Posting jurnal berkala** — Artisan command terjadwal harian yang memposting baris schedule yang jatuh tempo ke `GeneralLedger`, mengikuti pola posting existing (`StockEntryService`).
3. **Write-off saat scrap** — saat Asset di-`scrap()`, sisa baris schedule yang belum posting dibatalkan dan diposting 1 jurnal write-off final.
4. **Revaluasi manual** (`AssetValueAdjustment`) — dokumen submittable terpisah untuk koreksi nilai buku Asset di luar siklus depresiasi normal (mis. appraisal ulang), dengan jejak audit jurnal.

Spec ini murni backend + posting akuntansi — TIDAK termasuk halaman FE baru kecuali ditentukan lain di task (lihat catatan scope di Requirement 7).

## Glossary

- **Depreciation Schedule**: rangkaian baris (`AssetDepreciationSchedule`) yang merepresentasikan proyeksi jumlah depresiasi per periode ke depan untuk 1 Asset, digenerate sekali saat Asset disetujui.
- **Posting**: proses membuat pasangan entri `GeneralLedger` (debit + credit) yang saling seimbang untuk 1 transaksi akuntansi.
- **Write-off**: jurnal penghapusan harga perolehan Asset (Accumulated Depreciation dan rugi pelepasan vs Fixed Asset account) saat Asset di-scrap sebelum masa depresiasi selesai.
- **Nilai buku (book value)**: `total_asset_cost - accumulated_depreciation_amount` pada suatu titik waktu.
- **Salvage value**: `expected_value_after_useful_life` — nilai sisa minimum yang tidak boleh dilewati oleh akumulasi depresiasi.
- **AssetCategoryAccount**: child table `AssetCategory` (sudah ada dari Spec 1) yang menyimpan akun GL per branch, termasuk `accumulated_depreciation_account_id` dan `depreciation_expense_account_id`.

## Requirements

### Requirement 1: Generate Depreciation Schedule saat Asset Disetujui

**User Story:** As a Finance staff, I want jadwal depresiasi otomatis terbentuk begitu Asset disetujui, so that saya bisa melihat proyeksi susut nilai Asset ke depan tanpa hitung manual.

#### Acceptance Criteria

1. WHEN `Asset.onApproved()` dipanggil AND `calculate_depreciation === true`, THE system SHALL generate baris `AssetDepreciationSchedule` sejumlah `total_number_of_depreciations` (kecuali periode bernilai 0, butir 1a), masing-masing dengan `schedule_date` berjarak `frequency_of_depreciation` bulan dari `depreciation_start_date` (atau `available_for_use_date` jika `depreciation_start_date` kosong). Tanggal dihitung dari tanggal mulai tanpa melompati bulan pendek (31 Jan, 28 Feb, 31 Mar). Aset `is_depreciable = false` tidak mendapat jadwal; `is_depreciable` diturunkan dari kategori saat kategori pertama kali diisi, termasuk aset dari pembelian (31 Desember 2026, temuan QA).
1a. Periode bernilai 0 SHALL tidak dibuat barisnya, karena tidak ada jurnal yang bisa diposting (1 Januari 2027, disetujui pemilik produk). Saat hitung ulang, baris belum terposting yang menjadi 0 dihapus permanen; bila nilai naik lagi, hanya periode yang tanggalnya belum lewat (dan periode tambahan umur) yang dibuat. Jadwal asli yang lengkap dan sudah terposting semua tidak diubah. Aset berbiaya lebih dari 0 tanpa sisa nilai untuk disusutkan berstatus `fully_depreciated`, dan status itu dicabut bila baris bernilai muncul lagi.
2. WHEN `Asset.onApproved()` dipanggil AND `calculate_depreciation === false`, THE system SHALL NOT generate baris schedule apapun.
3. THE system SHALL menghitung `depreciation_amount` tiap baris sesuai `depreciation_method` yang dipilih (lihat Requirement 2).
4. THE system SHALL memastikan akumulasi `accumulated_depreciation_amount` pada baris terakhir TIDAK melebihi `total_asset_cost - expected_value_after_useful_life` (salvage value floor).
4a. Nilai sisa dan akumulasi awal dibandingkan dengan nilai perolehan di form hanya bila `gross_purchase_amount` lebih dari 0 (0 = belum diketahui); saat aset diajukan keduanya selalu diperiksa (31 Desember 2026, temuan review).
5. THE system SHALL mulai perhitungan dari `opening_accumulated_depreciation` dan `opening_number_of_booked_depreciations` bila terisi: periode yang sudah dibukukan tidak dibuat barisnya dan tanggal baris pertama bergeser sebanyak periode itu. Form menampilkan kedua isian untuk `existing_asset` (`asset-management-core` 6.3). Penyimpanan menolak nilai sisa melebihi biaya aset, akumulasi awal melebihi nilai yang dapat disusutkan, dan jumlah awal yang tidak lebih kecil dari total (31 Desember 2026, temuan QA; menggantikan syarat lama "bukan existing_asset").
6. EACH baris `AssetDepreciationSchedule` SHALL disimpan dengan `posted = false` secara default.

### Requirement 2: Kalkulasi 4 Metode Depresiasi

**User Story:** As a Finance staff, I want sistem mendukung berbagai metode depresiasi standar akuntansi, so that saya bisa memilih metode yang sesuai kebijakan perusahaan per kategori Asset.

#### Acceptance Criteria

1. IF `depreciation_method === 'straight_line'`, THEN THE system SHALL menghitung `depreciation_amount` sama besar tiap periode = `(total_asset_cost - expected_value_after_useful_life - opening_accumulated_depreciation) / (total_number_of_depreciations - opening_number_of_booked_depreciations)`; baris terakhir menampung sisa pembulatan dan sisa prorata, sehingga jumlahnya tepat sebesar nilai yang dapat disusutkan.
2. IF `depreciation_method === 'double_declining_balance'`, THEN THE system SHALL menghitung `depreciation_amount` = `nilai_buku_awal_periode * (2 / total_number_of_depreciations)`, dengan `nilai_buku_awal_periode` menurun tiap periode.
3. IF `depreciation_method === 'written_down_value'`, THEN THE system SHALL menghitung `depreciation_amount` = `nilai_buku_awal_periode * tarif_periode`, dengan `tarif_periode = min(100%, rate_of_depreciation / 100 * frequency_of_depreciation / 12)`. Tarif diisi di form dalam persen PER TAHUN (0 sampai 100) dan wajib untuk metode ini (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: sama dengan ERPNext dan cara tarif biasa ditulis). Tarif lama per periode dikonversi migrasi `2026_12_31_200001` (x 12 / frekuensi, maksimum 100); jadwal yang sudah ada tidak diubah. Hasil kali dibulatkan ke 2 desimal dengan setengah sen ke atas (48.870,375 menjadi 48.870,38).
4. IF `depreciation_method === 'manual'`, THEN THE system SHALL memakai `manual_depreciation_amount` (nominal per periode, diisi di form dan wajib) untuk tiap baris, dibatasi sisa nilai yang dapat disusutkan (keputusan pemilik produk 31 Desember 2026, disetujui pemilik produk; alasan: tanpa isian jadwalnya 0 dan tidak bisa diubah, pola ERPNext).
5. THE system SHALL menyediakan calculator terpisah per metode (mis. class/strategy per method) agar tiap metode dapat diuji secara independen.
6. IF `daily_prorata_based === true` AND periode pertama tidak dimulai tepat di awal bulan, THEN THE system SHALL menghitung `depreciation_amount` periode pertama secara pro-rata harian.

### Requirement 3: Posting Berkala ke General Ledger

**User Story:** As a Finance staff, I want jurnal depresiasi terposting otomatis sesuai jadwal, so that laporan keuangan selalu mencerminkan nilai buku Asset terkini tanpa kerja manual berulang.

#### Acceptance Criteria

1. THE system SHALL menyediakan Artisan command terjadwal (harian) yang mencari semua baris `AssetDepreciationSchedule` dengan `posted = false AND schedule_date <= today`.
2. FOR EACH baris due, THE system SHALL memposting sepasang `GeneralLedger` (debit `depreciationExpenseAccount`, credit `accumulatedDepreciationAccount`) sebesar `depreciation_amount`, mengikuti pola `referenceable_type`/`referenceable_id` menunjuk `AssetDepreciationSchedule`.
3. THE system SHALL mengambil akun GL dari `Asset.assetCategory.accounts` (`AssetCategoryAccount`) yang sesuai `Asset.branch`.
4. IF `AssetCategoryAccount` untuk branch Asset tidak ditemukan, THEN THE system SHALL skip baris tersebut, mencatat log peringatan, DAN TIDAK menghentikan pemrosesan baris/Asset lain dalam batch yang sama.
5. WHEN posting berhasil, THE system SHALL menandai baris `posted = true` DAN mengisi `journal_entry_id`.
6. THE system SHALL memposting TANPA melalui approval workflow (`checkApproval()`) — posting berjalan langsung dalam 1 database transaction per baris.
7. WHEN seluruh baris schedule milik 1 Asset berstatus `posted = true` (atau tidak ada baris dan nilai buku sudah di nilai sisa, Requirement 1.1a), THE system SHALL mengubah `Asset.status` menjadi `FULLY_DEPRECIATED` DAN memperbarui `Asset.is_fully_depreciated = true`.
8. THE command SHALL bersifat idempotent — dijalankan berkali-kali pada hari yang sama TIDAK menghasilkan posting duplikat.

### Requirement 4: Write-off saat Scrap

**User Story:** As a Finance staff, I want sisa nilai buku Asset otomatis dihapuskan secara akuntansi saat Asset di-scrap, so that laporan keuangan tidak menyisakan nilai buku aset yang sudah tidak ada.

#### Acceptance Criteria

1. WHEN `Asset::scrap()` dipanggil AND terdapat baris `AssetDepreciationSchedule` dengan `posted = false`, THE system SHALL membatalkan (menghapus atau menandai canceled) seluruh baris tersebut.
2. WHEN `Asset::scrap()` dipanggil AND `is_depreciable === true` AND sisa nilai buku > 0, THE system SHALL memposting 1 jurnal write-off: debit `accumulatedDepreciationAccount` sebesar akumulasi penyusutan, debit `gainLossDisposalAccount` sebesar sisa nilai buku, credit `fixedAssetAccount` sebesar harga perolehan; untuk aset yang sebagian sudah terjual, ketiganya dihitung menurut porsi yang belum terjual (diubah 26 Desember 2026, keputusan 11). Qty terjual = nilai terbesar antara `sold_quantity` (Delivery Note) dan qty baris Sales Invoice yang jurnal pelepasannya sudah `posted` (temuan review, 26 Desember 2026).
3. THE system SHALL menyimpan referensi jurnal write-off ke `Asset.journal_entry_for_scrap_id`.
4. IF `is_depreciable === false` ATAU sisa nilai buku = 0, THEN THE system SHALL TIDAK memposting jurnal write-off apapun.
5. IF akun kategori untuk cabang Asset belum lengkap (scrap: akun aset tetap, akumulasi penyusutan, dan laba rugi pelepasan, hanya bila jurnal write-off akan dibuat; Value Adjustment dengan selisih bukan nol: akun aset tetap, saat submit dan saat approve), THEN THE system SHALL menolak aksi sebelum status berubah dengan pesan validasi yang menyebut kategori dan cabang (23 Desember 2026, temuan QA V-08). Penyusutan terjadwal tetap mengikuti Requirement 3.4.

### Requirement 5: Asset Value Adjustment (Revaluasi Manual)

**User Story:** As a Finance staff, I want mencatat revaluasi nilai Asset secara manual dengan jejak audit, so that koreksi nilai buku (appraisal, kerusakan mendadak) tercatat resmi di General Ledger tanpa mengubah histori transaksi lama.

#### Acceptance Criteria

1. THE system SHALL menyediakan model `AssetValueAdjustment` submittable dengan field: `asset_id`, `date`, `current_asset_value` (read-only, snapshot saat draft dibuat), `new_asset_value`, `difference_amount` (computed = `new_asset_value - current_asset_value`), `difference_account_id`, `journal_entry_id` (read-only), `branch_id`. `new_asset_value` wajib diisi dan tidak negatif; nilai 0 diterima sebagai penurunan nilai penuh (30 Desember 2026, disetujui pemilik produk; alasan: aset dapat kehilangan seluruh nilainya).
2. WHEN `AssetValueAdjustment.submit()` dipanggil, THE system SHALL memposting 1 pasang jurnal (`difference_amount` antara `difference_account_id` dan akun nilai Asset terkait) DAN mengisi `journal_entry_id`.
3. WHEN `AssetValueAdjustment` berhasil submit, THE system SHALL memperbarui nilai buku Asset terkait sesuai `new_asset_value` DAN menghitung ulang baris jadwal penyusutan yang belum diposting dari nilai buku itu (diubah 26 Desember 2026, keputusan 29).
3a. WHEN `AssetValueAdjustment` yang sudah diposting dibatalkan, THE system SHALL mengurangi kembali `gross_purchase_amount` Asset sebesar `difference_amount` dalam transaksi yang sama dengan pembatalan jurnalnya, sekali saja; penyesuaian yang belum diposting tidak mengubah nilai Asset (temuan QA AST-8 dan W11A-3, disetujui pemilik produk 25 Desember 2026). Jadwal yang belum diposting dihitung ulang juga sesudah pembatalan.
3b. THE hitung ulang jadwal (sesudah perbaikan dikapitalisasi, Value Adjustment diposting, atau dibatalkan) SHALL: tidak mengubah baris yang sudah diposting; memperbarui baris belum diposting di tempat dan menambah baris bila umur bertambah (`total_number_of_depreciations` + `increase_in_asset_life` bulan dibagi `frequency_of_depreciation`, sisa bulan diabaikan); memakai nilai buku dikurangi nilai sisa sebagai dasar (garis lurus: dibagi rata sisa periode, baris terakhir menampung pembulatan; saldo menurun ganda: nilai buku x 2 / umur total baru, baris terakhir menyapu sisa yang belum tersusutkan (27 Desember 2026, disetujui pemilik produk); written down value: nilai buku x tarif periode (Requirement 1.3); manual: jumlah isian dipertahankan tetapi dibatasi sisa yang dapat disusutkan, baris yang pernah terpotong kembali ke `manual_depreciation_amount` saat sisanya naik lagi, baris tambahan umur 0; 2 Januari 2027, perbaikan temuan review). Aset yang belum disetujui, dibuang, terjual habis, tidak menyusut, atau yang jadwal aslinya lengkap dan sudah diposting semua tidak diubah (26 Desember 2026, keputusan 23 dan 29, disetujui pemilik produk). `opening_number_of_booked_depreciations` mengurangi sisa periode, sama dengan kalkulator jadwal (Requirement 1.5; 31 Desember 2026, menggantikan butir 27 Desember 2026 yang berdasar kalkulator belum memakainya). Batasan: written down value tidak menyapu sisa di baris terakhir, dan pembuatan jadwal pertama tidak diubah.
4. THE system SHALL TIDAK mengizinkan field `gross_purchase_amount`/nilai buku Asset diubah langsung di luar jalur `AssetValueAdjustment` setelah Asset submitted (di luar scope validasi baru — dicatat sebagai referensi arsitektur, bukan constraint teknis baru di spec ini).

### Requirement 6: Non-Scope — Amend Asset

**User Story:** As a staf akuntansi, I want penyusutan aset batal dibalik, so that buku besar sesuai dengan daftar aset.

#### Acceptance Criteria

1. WHEN aset dibatalkan, THE system SHALL membalik penyusutan terposting dan menghentikan jadwalnya, dan revisi (amend) SHALL mulai tanpa jadwal lama (spec `asset-cancel-and-purchase-return`, Requirement 1; disetujui pemilik produk 31 Desember 2026).

### Requirement 7: Scope Frontend

**User Story:** As a developer, I want batasan scope FE jelas, so that implementasi tidak melebar ke luar kebutuhan inti (posting otomatis backend).

#### Acceptance Criteria

1. THE system SHALL TIDAK menambahkan halaman Inertia baru untuk `AssetDepreciationSchedule` (read-only, cukup ditampilkan sebagai bagian relasi di `Asset/Assets/Show.jsx` jika diperlukan pada task implementasi).
2. THE system SHALL menyediakan minimal 1 halaman Inertia untuk `AssetValueAdjustment` (Index + Form/Show) mengikuti pola submittable existing, KARENA ini dokumen yang dibuat manual oleh user (bukan hasil generate otomatis).
3. THE rincian Asset SHALL menampilkan jadwal penyusutan baca-saja (tanggal, nilai, akumulasi, status posting; 23 Desember 2026, temuan QA T-ASSET-7). Aksi scrap dan jadwalkan perawatan SHALL meminta konfirmasi lebih dulu (temuan QA T-APPR-3, T-LIFE-1).

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 11 | Write-off saat scrap membebankan sisa nilai buku ke akun rugi (Requirement 4.2 diubah). | Jurnal lama tidak mencatat rugi, padahal tujuan Requirement 4 tidak menyisakan nilai buku | AST-36 | Selesai 26 Desember 2026 |
| 23 | Penambahan umur aset dan biaya perbaikan yang dikapitalisasi menghitung ulang jadwal penyusutan yang belum diposting. | Tersimpan di aset tetapi tidak berpengaruh | W5C-A11 | Selesai 26 Desember 2026 |
| 29 | Asset Value Adjustment menghitung ulang sisa jadwal penyusutan dari nilai buku baru (Requirement 5.3 diubah). | Jadwal lama tidak lagi sama dengan nilai buku | W10A-8 | Selesai 26 Desember 2026 |

### Perbaikan temuan QA (1 Januari 2027)

- Metode penyusutan hanya `straight_line`, `double_declining_balance`, `written_down_value`, atau `manual` (AST-15).

## Perbaikan temuan review (2 Januari 2027)

- Pembatalan Asset Value Adjustment yang nilainya sudah diterapkan ditolak (422) bila asetnya sudah dibuang, terjual (juga sebagian), atau dibatalkan, atau bila (untuk penyesuaian yang menaikkan nilai) nilai buku sesudah pembatalan turun di bawah nilai sisa. Dokumen pelepasannya dibatalkan lebih dulu.
- Aset yang masih punya unit disewakan tidak bisa di-scrap. Aksi status aset, persetujuan sewa, dan retur sewa mengunci baris aset sebelum memeriksanya.
