# Requirements Document

## Introduction

Saat alur ini dirancang, `UserController::store()` belum diimplementasikan. Model `User` sudah punya dukungan tidak langsung untuk alur invite: transisi `status` ke `FormStatus::INVITED` di `User::booted()` otomatis mengirim `UserInvitedNotification`. Sejak 2026-12-06 email itu berisi tautan aktivasi bertanda tangan, bukan link ke `/setup` (SEC-12 di `docs/prd/finance-decision-log.md`, 2026-12-06, disetujui pemilik produk).

Fitur ini menyambungkan potongan yang sudah ada menjadi alur "Invite User": form Tambah User dibatasi hanya field **Email** (untuk mengirim undangan) dan **Nama**, ditambah tab **Roles and Permission** yang sudah ada di `Form.jsx` (berisi pemilihan Roles dan Branches). Nama pengguna dan kata sandi dibuat sendiri oleh orang yang diundang lewat tautan aktivasi di email; field profil lain bisa dilengkapi sesudahnya. _(Diubah 2026-12-06, SEC-12 di `docs/prd/finance-decision-log.md`, 2026-12-06, disetujui pemilik produk.)_

Pembatasan berlaku di dua level: UI (form hanya menampilkan field yang diizinkan) dan backend validation (field di luar itu ditolak eksplisit, bukan sekadar diabaikan).

## Glossary

- **Invite User**: alur membuat `User` baru dengan `status = FormStatus::INVITED`, tanpa password, memicu email undangan.
- **Aktivasi Akun**: orang yang diundang membuka tautan bertanda tangan di email, membuat nama pengguna dan kata sandi, lalu `status` menjadi `ACTIVE`. `SetupUserController` (`/setup`) tidak mengaktifkan akun undangan. _(Diubah 2026-12-06, SEC-12 di `docs/prd/finance-decision-log.md`, 2026-12-06, disetujui pemilik produk.)_
- **Tab Roles and Permission**: tab pada `Form.jsx` (`value="roles_and_permissions"`) yang berisi dua seksi: pemilihan Roles dan pemilihan Branches (termasuk `default_branch_id`).

## Requirements

### Requirement 1: Form Invite User dibatasi field

**User Story:** As an admin dengan akses create user, I want form Tambah User hanya menampilkan Email, Nama, dan tab Roles and Permission, so that saya tidak salah mengisi data profil yang seharusnya diisi sendiri oleh user yang diundang.

#### Acceptance Criteria

1. WHEN admin membuka halaman Create User, THE sistem SHALL menampilkan hanya field Email dan Nama sebagai input identitas, tanpa field username, gender, birthdate, phone.
2. THE sistem SHALL menampilkan tab Roles and Permission (Roles dan Branches) pada form Create User, mengikuti hak akses `manage_roles` dan `manage_branches` yang sudah ada.
3. IF admin tidak memiliki permission `manage_roles`, THEN THE sistem SHALL menyembunyikan seksi Roles pada tab tersebut, mengikuti perilaku existing di `Form.jsx`.
4. IF admin tidak memiliki permission `manage_branches`, THEN THE sistem SHALL menyembunyikan seksi Branches pada tab tersebut, mengikuti perilaku existing di `Form.jsx`.

### Requirement 2: Validasi backend membatasi field yang diterima saat invite

**User Story:** As a developer/system, I want backend menolak field di luar Email, Nama, Roles, dan Branches saat request Create User, so that pembatasan tidak bisa dilewati lewat manipulasi request langsung ke endpoint.

#### Acceptance Criteria

1. WHEN request `store()` diterima pada `UserController`, THE sistem SHALL memvalidasi hanya `name`, `email`, `roles`, `branches`, `default_branch_id` sebagai field yang diizinkan.
2. IF request menyertakan field lain di luar daftar yang diizinkan (mis. `username`, `gender`, `birthdate`, `phone`, `password`), THEN THE sistem SHALL menolak field tersebut (tidak diteruskan ke proses create, baik lewat validasi eksplisit maupun `validated()` yang scoped).
3. THE sistem SHALL mewajibkan `name` dan `email` (format email valid, unique terhadap user yang belum di-soft-delete).
4. THE sistem SHALL memperlakukan `roles` dan `branches` sebagai opsional (array of id yang valid, sama seperti rule existing di `UserRequest`). Setiap `branches` baru SHALL cabang perusahaan, bukan alamat pelanggan/pemasok. _(Diubah 2026-12-05, SEC-11 di `docs/prd/finance-decision-log.md`, disetujui pemilik produk: afiliasi menentukan akses cabang.)_

### Requirement 3: Proses invite membuat User dengan status INVITED

**User Story:** As an admin, I want submit form Invite User langsung membuat akun berstatus diundang dan mengirim email undangan, so that user baru bisa langsung setup akunnya sendiri.

#### Acceptance Criteria

1. WHEN `UserController::store()` menerima data valid, THE sistem SHALL membuat record `User` baru dengan `name`, `email`, `status = FormStatus::INVITED`, `password = null`, `username = null`.
2. WHEN `User` dibuat dengan `status = FormStatus::INVITED`, THE sistem SHALL memicu pengiriman `UserInvitedNotification` melalui `User::booted()`, dan email itu SHALL berisi tautan aktivasi menurut Requirement 5. _(Diubah 2026-12-06, SEC-12 di `docs/prd/finance-decision-log.md`, 2026-12-06, disetujui pemilik produk.)_
3. IF `roles` disertakan pada request, THEN THE sistem SHALL menyimpan relasi `user_role` hanya bila pelaku punya `manage_roles` (tanpa izin itu `roles` diabaikan), sama seperti `update()`. _(Diubah 2026-12-06, SEC-13 di `docs/prd/finance-decision-log.md`, disetujui pemilik produk: pemegang izin buat pengguna bisa mengundang dengan peran apa pun.)_
4. IF `branches` dan/atau `default_branch_id` disertakan pada request, THEN THE sistem SHALL menyimpan relasi branches hanya bila pelaku punya `manage_branches` (tanpa izin itu `branches` diabaikan), dan menyimpan `default_branch_id` sesuai yang dipilih. `default_branch_id` SHALL salah satu `branches` yang disimpan, kecuali `branches` itu memuat cabang utama perusahaan (maka boleh cabang perusahaan mana pun); selain itu request ditolak. _(Diubah 2026-12-05, keputusan SEC-8 dan SEC-11 di `docs/prd/finance-decision-log.md`, disetujui pemilik produk: afiliasi dan cabang bawaan menentukan akses, jadi tidak boleh diisi tanpa izin atau dipilih bebas.)_
5. WHEN proses create berhasil, THE sistem SHALL redirect admin ke halaman Index User (atau halaman Show user yang baru dibuat) dengan pesan sukses, mengikuti konvensi flash message controller lain.

### Requirement 4: Penanganan error dan duplikasi

**User Story:** As an admin, I want mendapat pesan jelas kalau email yang saya undang sudah terdaftar, so that saya tidak membuat duplikasi user.

#### Acceptance Criteria

1. IF email yang diinput sudah terdaftar pada user aktif (belum di-soft-delete), THEN THE sistem SHALL menolak request dengan pesan validasi pada field `email`.
2. IF proses create gagal (mis. constraint DB, error notifikasi email), THEN THE sistem SHALL tidak meninggalkan record `User` parsial — proses create dan sync roles/branches SHALL dibungkus dalam transaksi database.

### Requirement 5: Akun hanya lewat undangan

_(Ditambahkan 2026-12-06, SEC-12 di `docs/prd/finance-decision-log.md`, 2026-12-06, disetujui pemilik produk: pendaftaran bebas membuat akun aktif untuk email apa pun dan memungkinkan akun undangan diambil alih.)_

**User Story:** As an admin, I want hanya orang yang menerima email undangan yang bisa mengaktifkan akunnya, so that tidak ada orang lain yang bisa membuat atau mengambil alih akun.

#### Acceptance Criteria

1. THE sistem SHALL tidak menyediakan pendaftaran bebas: tidak ada route `/register` dan tidak ada tautan daftar di halaman login.
2. THE email undangan SHALL berisi URL bertanda tangan yang berlaku 7 hari (`auth.invitation.expire_days`) dan mengikat pengguna serta email yang diundang.
3. WHEN tautan sah dibuka, THE sistem SHALL hanya menampilkan form aktivasi tanpa mengubah data dan tanpa login. WHEN form dikirim dan valid, THE sistem SHALL mengisi nama, nama pengguna, dan kata sandi, menandai email terverifikasi, mengubah status menjadi `ACTIVE`, dan memasukkan pengguna itu. Email tidak bisa diubah lewat form ini.
4. IF tanda tangan tidak ada, diubah, atau kedaluwarsa, email pengguna sudah berganti, pengguna sudah dihapus, atau akun tidak lagi berstatus diundang tanpa kata sandi (termasuk tautan yang sudah dipakai), THEN THE sistem SHALL mengarahkan ke halaman login dengan pesan galat tanpa membuat atau mengubah apa pun.
5. THE sistem SHALL tidak membuat akun lewat login Google, tidak memasukkan akun diundang lewat SSO legacy, tidak memberi akun diundang kata sandi lewat lupa/reset kata sandi atau `/setup`, dan tidak mengaktifkan akun undangan tanpa kata sandi ketika admin menyimpannya.
6. WHEN pelaku dengan izin `create` pengguna meminta kirim ulang untuk akun berstatus diundang tanpa kata sandi, THE sistem SHALL mengirim email undangan baru; untuk akun lain SHALL menolaknya.

## Aturan tambahan, 31 Desember 2026

- Keputusan pemilik produk 31 Desember 2026 ("Verifikasi ulang", disetujui pemilik produk; alasan: email dipakai sebagai bukti identitas untuk masuk dan reset kata sandi). Bila email pengguna diganti, oleh pengguna sendiri atau admin: alamat baru harus diverifikasi ulang; sesi lain pengguna itu diakhiri (sesi yang mengganti email sendiri tetap); tautan reset untuk alamat lama dihapus; alamat lama diberi tahu. Perubahan huruf besar/kecil saja tidak dihitung.
- Selama belum diverifikasi, alamat baru tidak dipakai untuk reset kata sandi, pencocokan akun Google lewat email, dan SSO aplikasi lama. Login dengan kata sandi tetap bisa, lalu pengguna membuka tautan verifikasi. Akun lama yang belum terverifikasi tanpa pergantian email tidak terpengaruh (penanda `users.email_changed_at`).
- Akun undangan: undangan baru dikirim otomatis ke alamat baru bila pelaku berizin `create`; selain itu lewat tombol kirim ulang undangan.
- Admin berizin write User bisa membetulkan email pengguna lain lewat form. Email wajib unik saat mengubah pengguna (selain dirinya sendiri; pengguna terhapus tidak dihitung), sama dengan saat membuat.
- Keputusan pemilik produk 31 Desember 2026 (disetujui pemilik produk; alasan: sesi yang sudah ada tidak boleh bertahan sesudah kata sandi diganti). Ganti kata sandi sendiri (profil atau setup) mengakhiri sesi lain pengguna itu; sesi yang dipakai tetap masuk. Reset lewat tautan dan `users:set-password` mengakhiri semua sesinya. `remember_token` diputar (`UserSessionService`). Mengubah profil tanpa mengubah kata sandi tidak memutus sesi. Aplikasi tidak memakai token API sebagai login. Pemutusan sesi mengandalkan `SESSION_DRIVER=database` (bawaan `.env.example`); driver lain hanya memutar `remember_token`.
- `PUT /setup` dibatasi 6 permintaan per menit (31 Desember 2026).
- Disetujui pemilik produk 31 Desember 2026 (alasan: tautan lama tidak boleh mengganti kata sandi yang baru). Saat kata sandi berubah, tautan reset yang belum dipakai dihapus. Akun Google yang terhubung tetap berlaku (disengaja).

## Pengguna nonaktif sebagai pilihan (1 Januari 2027, disetujui pemilik produk)

- Pengguna berstatus nonaktif SHALL ditolak (422) untuk pilihan baru di semua form yang memilih pengguna: CRM (Lead, aktivitasnya, Opportunity), PIC gudang, kustodian aset dan mutasi aset, manajer dan anggota tim perawatan, penanggung jawab tugas perawatan, PIC aktivitas servis, penyetuju skema persetujuan, penerima ToDo dan tiket, termasuk penugasan yang dikirim bersama dokumen baru, serta pembagian Chart, Number Card, dan Desk. Alasan: pengguna nonaktif tidak bisa masuk untuk menindaklanjuti.
- Nilai yang sudah tersimpan pada dokumen itu tetap diterima. Pengguna berstatus diundang tidak terpengaruh. Satu aturan bersama: `App\Rules\NotInactiveUser`.

## System Manager dan peran pengguna terhapus (1 Januari 2027)

- Disetujui pemilik produk (alasan: aplikasi tidak boleh kehilangan pengelolanya). Perubahan peran, penonaktifan, atau penghapusan pengguna yang membuat tidak ada lagi System Manager aktif ditolak. Peran bawaan System Manager tidak bisa dihapus, dinonaktifkan, atau diganti namanya. Aktif berarti tidak terhapus dan bukan berstatus nonaktif, diundang, atau pra-daftar.
- Disetujui pemilik produk. Peran yang hanya dirujuk pengguna terhapus boleh dihapus; rujukannya di `user_role` ikut dilepas sehingga pemulihan pengguna tidak galat.
- Menghapus pengguna System Manager, tunggal maupun massal, hanya boleh oleh System Manager aktif atau pemegang `manage_roles`, sama dengan aturan menonaktifkan; izin hapus saja tidak cukup (422 pada `delete`, dan hapus massal dibatalkan seluruhnya). Penjaga System Manager aktif terakhir tetap berlaku (disetujui pemilik produk, 2 Januari 2027).

## Menonaktifkan dan mengaktifkan pengguna (1 Januari 2027, disetujui pemilik produk)

- Rincian pengguna menyediakan tombol "Nonaktifkan" atau "Aktifkan" dengan konfirmasi (`PUT /users/{user}/active`, `UserController::setActive`). Alasan: akses karyawan yang keluar harus bisa ditutup tanpa menghapus datanya.
- Pelaku wajib punya izin `write` pengguna. Akun sendiri, akun yang belum menyelesaikan pendaftaran (diundang atau pra-daftar), dan System Manager aktif terakhir ditolak (422). Status System Manager hanya bisa diubah oleh System Manager lain atau pelaku berizin `manage_roles` (disetujui pemilik produk, 1 Januari 2027; alasan: izin ubah pengguna saja tidak boleh cukup untuk mengunci pengelola aplikasi).
- Mengubah email pengguna lain mengikuti syarat yang sama (System Manager atau `manage_roles`) bila akunnya System Manager, atau akun yang masih menunggu aktivasi undangan dan sudah diberi peran atau cabang. Mengubah email sendiri tetap boleh (2 Januari 2027, perbaikan temuan review).
- Saat dinonaktifkan, semua sesi pengguna itu diakhiri, `remember_token` diputar, dan tautan reset kata sandi dihapus (`UserSessionService`). Selama nonaktif, tautan reset baru tidak dikirim dan reset kata sandi ditolak dengan jawaban yang sama seperti email tak dikenal (disetujui pemilik produk, 1 Januari 2027; alasan: kata sandi akun tertutup tidak boleh berubah). Login dengan kata sandi, Google, dan SSO aplikasi lama ditolak selama nonaktif. Sesi yang masih tersisa (mis. login tepat saat penonaktifan, atau driver sesi selain database) dikeluarkan pada permintaan berikutnya (`EnsureUserIsActive`).
- Mengaktifkan hanya membatalkan penonaktifan, sehingga aktivasi undangan dan `/setup` tidak bisa dilewati lewat nonaktif lalu aktif.
- Kata sandi, peran, cabang, dan data pengguna tidak berubah, sehingga pengguna yang diaktifkan kembali langsung bisa masuk.
