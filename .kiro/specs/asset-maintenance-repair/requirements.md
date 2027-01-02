# Requirements Document

## Introduction

Modul Asset Management (Spec 1-4) sudah menangani siklus hidup dasar Asset (master data, integrasi Purchase, depresiasi, perpindahan lokasi/custodian). Spec 5 menambahkan domain **perawatan (maintenance) dan perbaikan (repair)** — dua aktivitas operasional yang membuat Asset keluar dari status `active` sementara waktu, lalu kembali lagi setelah pekerjaan selesai.

Sistem lama untuk kebutuhan serupa (`App\Models\Service\WorkOrder`) berbasis `ItemVariant` generik, tidak terhubung ke Asset sama sekali, dan pipeline-nya ke dokumen turunan (SO/Invoice/DeliveryNote/PR/PO) sudah rusak — field tracking kuantitas (`ordered_quantity`, `received_quantity`, dst) ada tapi tidak diisi oleh proses otomatis manapun. Spec 5 TIDAK memperbaiki pipeline itu (didefer ke Spec 6); fokusnya membangun fondasi model Asset-based yang bersih untuk maintenance dan repair, sebagai pengganti WorkOrder untuk skenario yang melibatkan Asset.

Selama brainstorming, ditemukan bahwa preventive maintenance (terjadwal, tim internal) dan corrective repair (insidental, akibat kerusakan) memiliki bentuk kerja aktual yang sangat mirip — keduanya butuh log aktivitas (siapa, kapan, apa yang dikerjakan), progress berbentuk checklist, dan bahan/part yang dipakai. Kesamaan ini digabung ke satu dokumen kerja `AssetService` (dengan pembeda `type`), TAPI jalur pembuatannya tetap berbeda: maintenance bersifat terjadwal/berulang (butuh lapisan template jadwal `AssetMaintenanceTask` sebelum `AssetService` dibuat), sedangkan repair bersifat insidental (langsung tertaut ke Asset, tanpa template jadwal maupun container).

## Glossary

- **AssetMaintenanceTeam**: Kelompok teknisi yang menangani perawatan banyak Asset sekaligus (beda dari `custodian_id` yang individual per-Asset).
- **AssetMaintenance**: Wadah tunggal per Asset (unique constraint) yang menaungi seluruh `AssetMaintenanceTask` untuk Asset tersebut. Bukan dokumen transaksional — murni container/grouping. Hanya relevan untuk jalur maintenance, TIDAK terlibat pada jalur repair.
- **AssetMaintenanceTask**: Child dari `AssetMaintenance`, berperan sebagai TEMPLATE jadwal perawatan berulang (`periodicity`, `next_due_date`, `assign_to_id`, `certificate_required`). Bukan DataTable — tidak punya halaman index/show/route sendiri, hanya dapat dibuat/diedit inline dari halaman show `AssetMaintenance`. Tiap kali periode jatuh tempo, task ini men-generate satu `AssetService` (`type=maintenance_task`).
- **AssetService**: Dokumen Submitable yang merepresentasikan pekerjaan kerja aktual — `type=maintenance_task` (digenerate dari satu `AssetMaintenanceTask`, tertaut via `asset_maintenance_task_id`) atau `type=repair` (dibuat langsung oleh user, tertaut langsung ke `asset_id`, tanpa melalui AssetMaintenance/AssetMaintenanceTask).
- **AssetServiceActivity**: Baris log kerja pada satu `AssetService` — sekaligus berfungsi sebagai item checklist (`is_done`). Hanya terlihat/dapat diisi setelah `AssetService` submitted dan approved.
- **AssetServiceConsumedItem**: Baris pencatatan biaya part/bahan yang dipakai dalam satu `AssetService` — pencatatan biaya saja, TIDAK memotong stok gudang (lihat Non-Goals).
- **Auto-approve**: Untuk `type=maintenance_task`, `submit()` melewati `checkApproval()` (mekanisme approval chain milik trait `Submitable`) dan langsung menetapkan status ke kondisi disetujui, baik saat dokumen pertama kali digenerate dari AssetMaintenanceTask maupun saat dokumen siklus berikutnya di-generate otomatis.

## Requirements

### Requirement 1: AssetMaintenanceTeam sebagai master data tim

**User Story:** As an asset manager, I want mendaftarkan tim maintenance beserta anggotanya, so that AssetService type maintenance_task dapat ditugaskan ke tim yang tepat.

#### Acceptance Criteria

1. THE AssetMaintenanceTeam SHALL memiliki `team_name` (unik), `manager_id` (FK ke User, nullable), dan `branch_id`.
2. THE AssetMaintenanceTeam SHALL memiliki daftar anggota melalui child table `MaintenanceTeamMember` (field minimal `user_id`).
3. AssetMaintenanceTeam TIDAK menggunakan trait Submitable — merupakan master data CRUD biasa.

### Requirement 2: AssetMaintenance sebagai container per Asset (khusus jalur maintenance)

**User Story:** As an asset manager, I want setiap Asset memiliki satu wadah jadwal maintenance, so that seluruh AssetMaintenanceTask untuk Asset itu terkumpul dan mudah ditelusuri.

#### Acceptance Criteria

1. THE AssetMaintenance SHALL memiliki `asset_id` dengan constraint unique — satu Asset hanya boleh memiliki satu record AssetMaintenance.
2. THE AssetMaintenance SHALL memiliki `maintenance_team_id` (FK ke AssetMaintenanceTeam).
3. THE AssetMaintenance SHALL memiliki relasi hasMany ke AssetMaintenanceTask.
4. WHEN tugas dibuat untuk Asset yang belum memiliki AssetMaintenance, THE sistem SHALL membuatnya otomatis. Membuat AssetMaintenance untuk Asset yang sudah memilikinya SHALL ditolak 422 "sudah ada", supaya tim yang dipilih tidak dibuang diam-diam; jadwal yang pernah dihapus dipulihkan sebagai jadwal baru tanpa tugas lamanya (1 Januari 2027, disetujui pemilik produk; menggantikan get-or-create pada pembuatan lewat form).
5. AssetMaintenance TIDAK menggunakan trait Submitable — merupakan container, bukan dokumen transaksional.
6. AssetMaintenance TIDAK terlibat pada jalur `AssetService` type=repair — repair tertaut langsung ke Asset (lihat Requirement 4).

### Requirement 3: AssetMaintenanceTask sebagai template jadwal (child AssetMaintenance, bukan DataTable)

**User Story:** As an asset manager, I want mendefinisikan jadwal perawatan berulang (mis. servis oli tiap bulan) langsung dari halaman Asset Maintenance, so that AssetService untuk tiap periode dibuat otomatis tanpa saya mengulang input jadwal secara manual.

#### Acceptance Criteria

1. THE AssetMaintenanceTask SHALL memiliki `asset_maintenance_id` (FK ke AssetMaintenance, parent), `task_name`, `maintenance_type`, `periodicity`, `next_due_date`, `last_completion_date` (nullable), `assign_to_id` (FK ke User, nullable), `certificate_required` (boolean), dan `description`.
2. AssetMaintenanceTask SHALL TIDAK menggunakan trait `DataTable` — tidak memiliki controller/halaman index maupun show sendiri. Route `assetMaintenanceTasks.show` hanya mengalihkan tautan tugas (mis. dari halaman Work Order) ke halaman AssetMaintenance induknya, dengan izin `read` AssetMaintenance (temuan QA GAPC-A11, 25 Desember 2026).
3. THE AssetMaintenanceTask SHALL hanya dapat dibuat, diubah, atau dihapus melalui halaman show `AssetMaintenance` (nested form/table), bukan melalui endpoint mandiri.
3a. Menghapus tugas atau jadwalnya SHALL ditolak 422 (pesan menyebut kode servisnya) selama masih ada servis terbuka (belum selesai, dibatalkan, atau ditolak; draft termasuk), supaya aset tidak tertinggal berstatus perawatan tanpa tugas (1 Januari 2027, disetujui pemilik produk).
4. WHEN AssetMaintenanceTask baru dibuat oleh user, THE sistem SHALL langsung men-generate satu `AssetService` pertama dengan `type = maintenance_task`, tertaut ke AssetMaintenanceTask tersebut via `asset_maintenance_task_id`. Servis siklus berikutnya TIDAK disiapkan sebagai draft: ia dibuat dan diajukan oleh perintah terjadwal saat `next_due_date` tiba (Requirement 6.3; diputuskan pemilik produk 28 Desember 2026 ("buat saat jatuh tempo"): draft siklus yang menunggu berbulan-bulan tidak diperlukan dan menambah aturan perlindungan; disetujui pemilik produk).

### Requirement 4: AssetService sebagai dokumen kerja gabungan maintenance_task dan repair

**User Story:** As a maintenance technician atau asset manager, I want satu dokumen yang bisa merepresentasikan pekerjaan maintenance terjadwal maupun perbaikan insidental, so that alur kerja, log aktivitas, dan pelaporan konsisten untuk kedua jenis pekerjaan tanpa duplikasi struktur.

#### Acceptance Criteria

1. THE AssetService SHALL menggunakan trait Submitable dan field `type` (enum: `maintenance_task`, `repair`).
2. WHEN `type = maintenance_task`, THE AssetService SHALL memiliki `asset_maintenance_task_id` (FK ke AssetMaintenanceTask, wajib) DAN field `failure_date`/`capitalize_repair_cost` SHALL bernilai null. `asset_id` SHALL diturunkan dari `asset_maintenance_task_id.asset_maintenance.asset_id` (bukan diisi manual).
3. WHEN `type = repair`, THE AssetService SHALL memiliki `asset_id` (FK ke Asset, wajib, langsung — TIDAK melalui AssetMaintenance atau AssetMaintenanceTask) DAN field `failure_date` sebagai wajib (antara 1970-01-02 dan 2037-12-31, sama dengan tanggal dokumen lain; berlaku juga untuk `action_date` aktivitas), DAN field `asset_maintenance_task_id` SHALL bernilai null.
4. WHEN `type = repair` DAN AssetService `submit()` dipanggil, THE sistem SHALL memvalidasi Asset terkait TIDAK berstatus `work_in_progress`, `capitalized`, `fully_depreciated`, `sold`, `scrapped`, atau `canceled` — jika salah satu status tersebut aktif, submit SHALL ditolak dengan error.
5. WHEN `type = repair` DAN AssetService berhasil submit, THE sistem SHALL menjalankan approval chain normal (`checkApproval()`) DAN memanggil `Asset::setOutOfOrder()`.
6. WHEN `type = maintenance_task` DAN AssetService `submit()` dipanggil (saat pertama kali digenerate dari AssetMaintenanceTask, atau saat siklus berikutnya jatuh tempo, Requirement 6.3), THE sistem SHALL melewati `checkApproval()`, langsung menetapkan status ke kondisi disetujui, DAN memanggil `Asset::setInMaintenance()`. Bila Asset sudah `in_maintenance` (Asset itu punya tugas perawatan lain yang berjalan, temuan QA GAPC-A10, 25 Desember 2026) atau `out_of_order` (sedang diperbaiki, 26 Desember 2026, keputusan 33), statusnya tidak diubah dan AssetService tetap tersimpan sebagai pekerjaan yang berjalan; selesainya perbaikan mengembalikan `in_maintenance`.
6b. Perbaikan (repair) atas aset yang sedang disewa penuh SHALL bisa disetujui: status `in_rent` dipertahankan dan ditambah `out_of_order`; selesai atau batal mengembalikan status sewanya tanpa `active` (31 Desember 2026, temuan QA: servis atas barang sewaan tidak bisa berjalan).
6a. WHEN AssetService yang sudah disetujui dibatalkan, THE sistem SHALL memanggil `Asset::reactivate()`, lalu mengembalikan status `out_of_order` atau `in_maintenance` bila Asset itu masih punya AssetService lain yang berjalan, apa pun cabang pengguna yang membatalkan. Pembatalan AssetService yang belum disetujui tidak mengubah status Asset (25 Desember 2026). Status dokumen dibaca ulang di bawah kunci saat dibatalkan: yang sudah selesai ditolak 422.
6c. WHEN servis `maintenance_task` yang sudah disetujui dan belum selesai dibatalkan, THE sistem SHALL menetapkan `next_due_date` = hari pembatalan (zona `app.schedule_timezone`) ditambah `periodicity`, tanpa mengubah `last_completion_date` dan tanpa membuat servis (pembatalan tidak boleh menghentikan jadwal; diputuskan pemilik produk 28 Desember 2026 ("buat saat jatuh tempo"): draft siklus yang menunggu berbulan-bulan tidak diperlukan dan menambah aturan perlindungan; disetujui pemilik produk).
6b. WHEN pengguna selain cabang utama mengajukan AssetService `repair`, THE sistem SHALL menolak dengan pesan (422) bila cabang Asset (`assets.branch_id`: cabang lokasinya, atau cabang dokumen pembelian bila tanpa lokasi) bukan cabang dokumen, karena pengajuan mengubah status Asset (25 Desember 2026; **disetujui pemilik produk 26 Desember 2026, keputusan 36**; semula dipasang sebagai pilihan yang aman karena Aturan Cabang butir 3 mengatur cabang dokumen, bukan cabang Asset yang dirujuk). Asset tanpa cabang (tanpa lokasi dan tanpa dokumen pembelian) ikut ditolak. Pengguna cabang utama dikecualikan. (Diubah 29 Desember 2026 dari "cabang lokasi" mengikuti keputusan "Cabang dokumen" pada spec `asset-management-core`.)
7. IF `type = repair` DAN `capitalize_repair_cost = true` DAN AssetService dinyatakan selesai (lihat Requirement 6), THEN THE sistem SHALL menambahkan `total_repair_cost` ke `Asset.additional_asset_cost` DAN mengisi `Asset.increase_in_asset_life` jika disediakan, lalu menghitung ulang jadwal penyusutan yang belum diposting (diubah 26 Desember 2026, keputusan 23; aturan hitung ulang di `asset-management-depreciation` Requirement 5.3b).

### Requirement 5: AssetServiceActivity sebagai log kerja dan checklist

**User Story:** As a PIC/teknisi, I want mencatat setiap aktivitas yang dilakukan (tanggal, siapa, deskripsi) dan menandainya selesai satu per satu, so that progress pekerjaan transparan dan dapat dikonfirmasi sebelum dokumen ditutup.

#### Acceptance Criteria

1. THE AssetServiceActivity SHALL memiliki field `action_date`, `pic_id` (FK ke User), `description`, dan `is_done` (boolean, default false).
2. THE AssetServiceActivity SHALL hanya dapat diisi/diubah setelah AssetService berstatus submitted dan approved (baik `maintenance_task` yang auto-approve maupun `repair` yang melalui approval manual) — sebelum itu tab/section Activity Log SHALL tidak dapat diakses.
3. WHEN seluruh baris AssetServiceActivity pada satu AssetService memiliki `is_done = true`, THE sistem SHALL menampilkan dialog konfirmasi kepada user untuk menyatakan AssetService tersebut selesai.
4. THE AssetService SHALL dinyatakan selesai HANYA setelah user mengonfirmasi dialog pada Acceptance Criteria 3 — mencentang seluruh checklist saja TIDAK otomatis menyelesaikan dokumen tanpa konfirmasi eksplisit.

### Requirement 6: Penyelesaian AssetService dan efek ke Asset serta AssetMaintenanceTask

**User Story:** As an asset manager, I want status Asset otomatis kembali normal begitu pekerjaan maintenance/repair selesai dikonfirmasi, dan jadwal periode berikutnya otomatis terbentuk untuk maintenance, so that saya tidak perlu mengubah status Asset atau membuat AssetService berikutnya secara manual.

#### Acceptance Criteria

1. WHEN AssetService dikonfirmasi selesai (Requirement 5.4), THE sistem SHALL men-dispatch event `AssetServiceCompleted`.
2. THE sistem SHALL mendaftarkan listener sinkron (bukan queued) untuk `AssetServiceCompleted` yang memakai aturan status yang sama dengan pembatalan (Requirement 4.6a): `Asset::reactivate()`, lalu `out_of_order` atau `in_maintenance` bila Asset itu masih punya AssetService lain yang berjalan, apa pun cabang pengguna (diubah 26 Desember 2026, keputusan 33). AssetService yang sudah selesai atau dibatalkan SHALL ditolak 422 bila dinyatakan selesai lagi.
3. WHEN `type = maintenance_task` DAN AssetService dikonfirmasi selesai, THE sistem SHALL memperbarui `AssetMaintenanceTask.last_completion_date` (waktu konfirmasi) dan `next_due_date` (`last_completion_date` ditambah `periodicity`), tanpa membuat AssetService; sampai jatuh tempo Asset tetap `active`. Perintah terjadwal harian `assets:activate-maintenance` SHALL, untuk tiap tugas dengan `next_due_date` <= hari ini (zona `app.schedule_timezone`) yang belum dihapus (tugas maupun `AssetMaintenance`), tidak punya servis terbuka (draft, termasuk buatan pengguna, atau berjalan), dan asetnya tidak `scrapped`/`sold`: membuat lalu mengajukan (auto-approve, Requirement 4.6) satu AssetService dalam satu transaksi berkunci aset, sehingga tidak dobel dan tidak menyisakan draft bila pengajuan gagal. Kegagalan satu tugas dicatat tanpa menghentikan yang lain. Draft buatan pengguna tidak diajukan otomatis (diputuskan pemilik produk 28 Desember 2026 ("buat saat jatuh tempo"): draft siklus yang menunggu berbulan-bulan tidak diperlukan dan menambah aturan perlindungan; disetujui pemilik produk).
4. WHEN `type = repair` DAN AssetService dikonfirmasi selesai, THE sistem TIDAK men-generate AssetService baru maupun AssetMaintenanceTask — repair adalah kejadian tunggal, bukan siklus berulang.

### Requirement 7: AssetServiceConsumedItem sebagai pencatatan biaya part

**User Story:** As an asset manager, I want mencatat item/part apa saja yang dipakai dalam satu pekerjaan maintenance atau repair beserta biayanya, so that saya dapat melihat total biaya pekerjaan meski belum ada integrasi stok penuh.

#### Acceptance Criteria

1. THE AssetServiceConsumedItem SHALL memiliki field `item_id` (FK ke Item), `quantity`, `valuation_rate`, dan `total_value` (computed = quantity × valuation_rate). `valuation_rate` diisi saat simpan dari rata-rata tertimbang valuation rate stok barang itu di gudang cabang servis, per satuan baris; 0 bila belum ada stok (31 Desember 2026, temuan QA: harga selalu 0).
2. THE AssetServiceConsumedItem SHALL tersedia untuk kedua `type` (`maintenance_task` dan `repair`).
3. THE sistem TIDAK membuat StockLedgerEntry atau memotong stok gudang saat AssetServiceConsumedItem ditambahkan — murni pencatatan biaya (lihat Non-Goals).

### Requirement 8: Form dan tampilan FE mengikuti struktur dan type

**User Story:** As a user, I want form dan tabel menampilkan field yang relevan sesuai jenis pekerjaan dan level hierarki (AssetMaintenance/AssetMaintenanceTask/AssetService), so that saya tidak melihat field yang membingungkan/tidak relevan dan alur input mengikuti struktur data yang benar.

#### Acceptance Criteria

1. THE halaman show AssetMaintenance SHALL menampilkan nested form/table untuk mengelola AssetMaintenanceTask (create/edit/delete inline), sesuai Requirement 3.3 — TIDAK ada halaman/route index atau show terpisah untuk AssetMaintenanceTask.
2. THE Form AssetService SHALL menampilkan field secara kondisional berdasarkan `type` — field khusus `maintenance_task` (ditampilkan read-only dari AssetMaintenanceTask terkait: periodicity, next_due_date, assign_to_id, certificate_required) disembunyikan saat `type=repair`, dan sebaliknya field khusus `repair` (asset_id, failure_date, completion_date, capitalize_repair_cost) disembunyikan saat `type=maintenance_task`.
3. THE Activity Log SHALL ditampilkan dalam bentuk card yang dapat dibuka sebagai dialog, sesuai keputusan desain (lihat Requirement 5.2 untuk gating akses).

## Non-Goals (Di Luar Cakupan Spec 5)

Requirement berikut secara eksplisit TIDAK termasuk dalam Spec 5, didefer ke Spec 6:

1. **Integrasi SalesOrder/Invoice/DeliveryNote** untuk penagihan repair/maintenance ke customer.
2. **Integrasi InternalOrder/DeliveryNote** untuk permintaan internal.
3. **Integrasi PurchaseRequest/PurchaseOrder** untuk pengadaan part yang kurang stok.
4. **Pemotongan stok riil (StockLedgerEntry)** untuk AssetServiceConsumedItem — Spec 5 hanya mencatat biaya.
5. **Migrasi/penggantian `App\Models\Service\WorkOrder`** — WorkOrder existing tetap ada dan tidak disentuh Spec 5; investigasi root cause pipeline yang rusak dan desain penggantinya dilakukan di Spec 6.

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu. Penerapan di kode diperiksa 30 Desember 2026; keadaan tiap keputusan ada di kolom Status.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 20 | Sesudah servis perawatan selesai, aset kembali `active` sampai siklus berikutnya jatuh tempo (Requirement 6.3 diubah). Diubah 28 Desember 2026: servis siklus berikutnya dibuat saat jatuh tempo, bukan disiapkan sebagai draft. | Aset berjadwal perawatan tidak pernah kembali aktif | W5C-A2 | Selesai 28 Desember 2026 |
| 33 | Menyelesaikan servis memakai aturan yang sama dengan pembatalan: aset aktif sesudah servis terakhir yang berjalan selesai (Requirement 6.2 diubah). Menambah tugas perawatan saat aset diperbaiki tidak lagi menjawab 500. | Aset aktif padahal servis lain masih berjalan | W11A-17 | Selesai 26 Desember 2026 |
| 36 | Pengguna cabang hanya bisa mengajukan perbaikan untuk aset yang lokasinya di cabang dokumen; aset tanpa lokasi ditolak. Pemeriksaan terjadi saat pengajuan. | Pilihan yang aman; dipertahankan | W11A-14 | Sudah berlaku |

Keputusan 28 Desember 2026 ("buat saat jatuh tempo", disetujui pemilik produk), menggantikan draft siklus buatan jadwal (26 Desember) dan penanda `generated_by_schedule` (27 Desember): tidak ada draft siklus; `assets:activate-maintenance` membuat dan mengajukan servis saat tugas jatuh tempo (Requirement 6.3). Alasan: draft yang menunggu memerlukan aturan perlindungan hapus/ubah dan bisa tertinggal. Draft buatan pengguna tetap tidak diajukan otomatis. Pengajuan servis tetap memeriksa ulang status draf di bawah kunci.

Keputusan 28 Desember 2026 (disetujui pemilik produk): bila aset tidak bisa masuk perawatan saat jatuh tempo (mis. disewa penuh), kegagalan cukup dicatat di log dan dicoba lagi tiap hari; tidak ada notifikasi ke pengguna. Alasan: servis dibuat otomatis begitu aset bisa masuk perawatan, dan tanggal jatuh tempo tugas tetap terlihat lewat.

Keputusan 29 Desember 2026 (disetujui pemilik produk):

- AssetService `maintenance_task`, dari mana pun dibuat, SHALL memakai cabang lokasi asetnya (mengalahkan cabang aktif yang dikirim form). Asset tanpa lokasi: servis buatan pengguna memakai cabang aktifnya, buatan jadwal tetap tanpa cabang (koreksi 29 Desember 2026, disetujui pemilik produk: servis manual tanpa cabang tidak bisa dibuka pembuatnya). Servis lama yang kosong diisi migrasi `2026_12_29_100001`. Alasan: tanpa cabang, pengguna selain cabang utama mendapat 404. Pemeriksaan cabang pada pengajuan `repair` (Requirement 6b) tidak berubah.
- Servis buatan `assets:activate-maintenance` SHALL mengisi `created_by_id` dengan `assign_to_id` tugas, bila kosong pembuat servis terakhir tugas itu. Alasan: di console tidak ada pengguna login.
- Pengguna selain cabang utama yang menyimpan (buat atau ubah) AssetService `maintenance_task` untuk aset yang lokasinya di cabang lain SHALL ditolak 422, sama dengan aturan `repair` (Requirement 6b); pengguna cabang utama dikecualikan. Alasan: dokumennya mengikuti cabang aset sehingga tidak bisa dibuka pembuatnya.
- Pengguna selain cabang utama yang menambah tugas perawatan untuk aset yang lokasinya di cabang lain SHALL ditolak 422 dengan pesan yang sama, tanpa baris tugas maupun servis tersisa ("Tolak juga", disetujui pemilik produk 29 Desember 2026); lewat halaman, permintaan atas jadwal cabang lain sudah dijawab 404 oleh aturan jadwal di bawah, dan 422 berlaku saat membuat jadwal baru untuk aset cabang lain. Aset tugas mengikuti `AssetMaintenance` dan tidak bisa diubah lewat tugas. Servis pertama tugas yang dibuat pengguna memakai cabang aktif bila asetnya tanpa lokasi; yang tanpa cabang hanya servis buatan `assets:activate-maintenance`.
- Jadwal perawatan (`AssetMaintenance`) dan tugasnya SHALL mengikuti Aturan Cabang (`CLAUDE.md`) dengan cabang = cabang lokasi asetnya ("Terapkan", disetujui pemilik produk 29 Desember 2026; hasil uji browser RT29-6): daftar menurut cabang aktif, rincian dengan konfirmasi pindah cabang atau 404, aksi ubah 404 (pengguna cabang utama boleh), berlaku juga untuk lookup, pencarian, dan log. `asset_maintenances.branch_id` adalah salinan cabang asetnya (migrasi `2026_12_29_100002` dan `100004`), ikut berubah saat cabang aset berubah. Aset tanpa lokasi memakai cabang dokumen pembeliannya (spec `asset-management-core`, 29 Desember 2026); tanpa dokumen asal jadwalnya tidak bercabang dan hanya pengguna cabang utama yang bisa membukanya. Proses atas servis yang sudah ada tetap membaca jadwalnya walau asetnya sudah pindah cabang.
- Servis perawatan SHALL memakai cabang asetnya, termasuk aset tanpa lokasi (cabang dokumen pembelian), juga servis buatan jadwal ("Ikut cabang aset", disetujui pemilik produk 29 Desember 2026); menggantikan ketentuan sebelumnya bahwa servis buatan jadwal untuk aset tanpa lokasi tidak bercabang. Servis lama yang kosong diisi migrasi `2026_12_29_100005`. Hanya aset tanpa lokasi dan tanpa dokumen asal yang mengikuti ketentuan lama.

### Perbaikan temuan QA (1 Januari 2027)

- Tim maintenance yang dipakai jadwal tidak dapat dihapus, dan nama tim harus unik (AST-14, W5D-49).
- Aktivitas yang sama persis (waktu, status, deskripsi) ditolak, aktivitas `in_progress` pertama mengisi tanggal mulai, dan penolakan aktivitas dijawab 422 (AST-34, GAPC-S6, GAPC-S2, W11A-5).

## Perbaikan 1 Januari 2027 (QA sev 2/1)

- Cabang tim harus cabang perusahaan yang boleh dipakai pengguna. Kuantitas suku cadang minimum 0,0001. `capitalize_repair_cost`, `certificate_required`, atau `consumedItems` bernilai null diperlakukan sama dengan tidak dikirim (W5A-18, W5A-21, W5A-11).

## Keputusan pemilik produk 2 Januari 2027

- Tim maintenance SHALL mengikuti cabang aktif: daftar, pilihan pada form, pencarian, dan rincian memakai Aturan Cabang (`CLAUDE.md`) dengan `asset_maintenance_teams.branch_id`. Tim tanpa cabang berlaku untuk semua cabang. Alasan: kolom cabang tim sebelumnya hanya keterangan, sehingga tim cabang lain ikut bisa dipilih.
- Jadwal perawatan hanya menerima tim tanpa cabang atau tim di cabang yang boleh dipakai pengguna (422 bila bukan); tim yang sudah tersimpan pada jadwal tetap diterima, dan namanya tetap tampil.
- Izin "hanya milik sendiri" tidak mencakup tugas jadwal perawatan, karena jadwal tidak menyimpan pembuatnya: aksi atas tugas dijawab 403.
