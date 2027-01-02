# Requirements Document

## Introduction

Fitur **Ticket Helpdesk** adalah modul baru (`Helpdesk`) yang memungkinkan pengguna membuat, mengelola, dan melacak ticket permasalahan atau permintaan di dalam aplikasi ERP. Ticket bersifat non-submitable (tidak melalui approval workflow), statusnya dikelola secara mandiri (New → In Progress → Resolved → Done). Setiap pembaruan ticket disimpan sebagai **TicketResponse** yang berfungsi sebagai riwayat perubahan.

## Glossary

| Istilah            | Definisi                                                                                     |
| ------------------ | -------------------------------------------------------------------------------------------- |
| **Ticket**         | Dokumen permintaan/permasalahan yang dibuat oleh pengguna                                    |
| **TicketResponse** | Rekaman setiap pembaruan ticket (balasan/update) termasuk perubahan status/progress/assignee |
| **Assign To**      | Pengguna yang bertanggung jawab menyelesaikan ticket                                         |
| **Creator**        | Pengguna yang pertama kali membuat ticket                                                    |
| **Mark Done**      | Aksi cepat untuk menutup ticket (status = Done, progress = 100%, catat end_date)             |
| **Update Ticket**  | Aksi untuk membalas/memperbarui ticket melalui AlertDialog, disimpan sebagai TicketResponse  |
| **Content**        | Field rich text (TiptapEditor) untuk isi ticket atau isi response                            |

---

## Requirements

### Requirement 1: Pembuatan Ticket

**User Story:** As a user, I want to create a ticket with type, priority, subject, assignee, start date, and content, so that issues or requests can be tracked systematically.

#### Acceptance Criteria

1. THE form SHALL include field: `type` (select: Bug/Problem, Task, Question, Other)
2. THE form SHALL include field: `subject` (text, required)
3. THE form SHALL include field: `assign_to` (UserLinkModel, nullable)
4. THE form SHALL include field: `start_date` (DatetimePicker, default = now)
5. THE form SHALL include field: `due_date` (DatetimePicker, nullable) — tanggal target selesai
6. THE form SHALL include field: `priority` (select: Low, Medium, High, Critical)
7. THE form SHALL include field: `status` (select: New, In Progress, On Hold, Resolved, Done, default = New)
8. THE form SHALL include field: `progress` (Slider 0–100%, default = 0)
9. THE form SHALL include field: `content` (TiptapEditor tanpa dialog, dengan extension insert gambar langsung)
10. WHEN content mengandung gambar yang diupload, THE system SHALL simpan gambar ke model `File` (polymorphic ke Ticket)
11. THE form SHALL auto-generate `code` via `FormatingSeries`
12. THE system SHALL set `created_by_id` = authenticated user saat create
13. WHEN ticket disimpan, THE system SHALL redirect ke halaman show ticket

---

### Requirement 2: Daftar Ticket

**User Story:** As a user, I want to see a list of all tickets with filtering and sorting, so that I can find and manage tickets efficiently.

#### Acceptance Criteria

1. THE index page SHALL menampilkan DataTable2 dengan kolom: code, type, subject, assign_to, status, progress, priority, start_date, due_date, created_by
2. THE DataTable2 SHALL support server-side pagination, sorting, dan filtering
3. THE DataTable2 SHALL support bulk delete
4. THE status SHALL ditampilkan sebagai BadgeStatus dengan warna berbeda per status

---

### Requirement 3: Detail Ticket

**User Story:** As a user, I want to view ticket details with action buttons, so that I can take actions on the ticket.

#### Acceptance Criteria

1. THE show page SHALL render `FormPage` dengan `disabled` saat status = Done
2. THE show page SHALL menampilkan semua field ticket dalam read-only mode
3. THE show page SHALL menampilkan daftar TicketResponse sebagai history di bawah detail
4. WHEN ticket berstatus selain Done dan pengguna boleh mengubahnya (Requirement 8.4), THE show page SHALL menampilkan tombol **"Mark Done"** dan **"Update Ticket"** di area `controls`
5. WHEN ticket berstatus Done, THE show page SHALL menyembunyikan tombol action

---

### Requirement 4: Mark Done

**User Story:** As a user, I want to mark a ticket as done with one click, so that I can close completed tickets quickly.

#### Acceptance Criteria

1. WHEN tombol "Mark Done" ditekan, THE system SHALL menampilkan Dialog konfirmasi
2. WHEN dikonfirmasi, THE system SHALL mengubah `status` = Done, `progress` = 100, `end_date` = now()
3. THE system SHALL membuat TicketResponse baru dengan `status` = Done, `progress` = 100
4. THE system SHALL memanggil `logForUpdated()` pada model Ticket
5. WHEN berhasil, THE page SHALL refresh (back())

---

### Requirement 5: Update Ticket (AlertDialog)

**User Story:** As a user, I want to reply or update a ticket through a dialog, so that I can add progress notes or reassign the ticket.

#### Acceptance Criteria

1. WHEN tombol "Update Ticket" ditekan, THE system SHALL menampilkan AlertDialog
2. THE dialog SHALL include field: `assign_to` (UserLinkModel)
3. WHEN user yang sedang login bukan creator ticket, THE dialog SHALL menampilkan tombol "Assign to Creator" di sebelah field assign_to
4. WHEN "Assign to Creator" ditekan, THE field assign_to SHALL terisi dengan creator ticket
5. THE dialog SHALL include field: `status` (default = status ticket saat ini)
6. THE dialog SHALL include field: `progress` (Slider, default = progress ticket saat ini)
7. THE dialog SHALL include field: `content` (TiptapEditor tanpa dialog, dengan insert gambar)
8. THE dialog SHALL include field: `end_date` (DatetimePicker, nullable) — opsional
9. WHEN disimpan dengan minimal satu nilai tiket berubah atau isi komentar (`content`) tidak kosong secara visual, THE system SHALL membuat TicketResponse baru; bila tidak ada perubahan nilai maupun isi komentar, THE system SHALL tidak membuat TicketResponse (1 Januari 2027, disetujui pemilik produk; alasan: menghindari riwayat duplikat tanpa perubahan saat dialog disimpan).
10. WHEN disimpan, THE system SHALL mengupdate field `assign_to_id`, `status`, `progress` pada model Ticket
11. WHEN content mengandung gambar, THE system SHALL simpan ke model File (polymorphic ke TicketResponse)
12. THE system SHALL memanggil `logForUpdated()` pada model Ticket
13. WHEN berhasil, THE page SHALL refresh (back())

---

### Requirement 6: TicketResponse sebagai History

**User Story:** As a user, I want to see the full history of ticket updates, so that I can track what changed and when.

#### Acceptance Criteria

1. THE show page SHALL menampilkan daftar TicketResponse diurutkan dari terbaru ke terlama
2. SETIAP TicketResponse SHALL menampilkan: user (yang membuat response), created_at, status, progress, assign_to, content (rendered HTML)
3. THE list SHALL auto-refresh setelah Mark Done atau Update Ticket berhasil
4. Perubahan lewat `PUT /tickets/{id}` SHALL juga membuat TicketResponse (tanpa komentar) bila penerima tugas, jenis, prioritas, subjek, status, progress, atau tanggal berubah; tanpa perubahan itu tidak ada riwayat baru (1 Januari 2027, disetujui pemilik produk; alasan: riwayat harus lengkap).
5. Dialog "Update Ticket" (`PUT /tickets/{id}/updateTicket`) memakai aturan deteksi perubahan yang sama: bila tidak ada nilai tiket yang berubah dan isi komentar (`content`) kosong secara visual (mis. `""`, `<p></p>`, `<p><br></p>`, spasi/`&nbsp;`), tidak ada TicketResponse baru yang dibuat; bila ada isi komentar (termasuk gambar) atau minimal satu nilai berubah, riwayat tetap dicatat (1 Januari 2027, disetujui pemilik produk; alasan: konsisten dengan jalur PUT dan mencegah riwayat kosong).

---

### Requirement 7: Gambar dalam TiptapEditor

**User Story:** As a user, I want to insert images directly in the ticket content, so that I can attach visual context without leaving the editor.

#### Acceptance Criteria

1. THE TiptapEditor SHALL memiliki extension untuk upload gambar (Image extension + custom upload handler)
2. WHEN gambar diupload via editor, THE system SHALL POST ke endpoint upload file
3. THE uploaded file SHALL disimpan di model `File` dengan polymorphic ke Ticket atau TicketResponse
4. WHEN gambar berhasil diupload, THE editor SHALL insert gambar inline dengan src = URL file. Endpoint `tickets.addFile` menjawab `{url}` relatif untuk permintaan JSON: hanya gambar PNG, JPG, GIF, atau WebP, maksimal 10 MB, dengan izin yang sama dengan lampiran tiket lain (keputusan pemilik produk 28 Desember 2026, disetujui pemilik produk: tombol unggah belum pernah berfungsi).
5. Gambar pada `content` dan `content_json` SHALL berasal dari alamat aplikasi sendiri (termasuk berkas unggahan); gambar dari luar dan `data:` ditolak dengan galat validasi, juga saat tempel, jatuhkan, atau sisip di editor (keputusan pemilik produk 28 Desember 2026).

---

### Requirement 8: Permissions

**User Story:** As an admin, I want to control who can create, read, update, and delete tickets, so that access is properly managed.

#### Acceptance Criteria

1. THE permission record SHALL dibuat untuk `App\Models\Helpdesk\Ticket` dengan permission: select, create, read, write, delete
2. THE controller SHALL memanggil `parent::__construct($request, Ticket::class)` sehingga permission check otomatis
3. Tiket mengabaikan izin peran untuk melihat dan membuat: semua pengguna yang login boleh membuka dan membuat tiket.
4. THE aksi mengubah (Update Ticket, Mark Done, `PUT /tickets/{id}`), menghapus, dan melepas lampiran, tag, atau penerima tugas SHALL hanya boleh dilakukan pembuat tiket, penerima tugas (langsung atau lewat peran), dan admin. Admin = pemegang izin `write` atas Ticket (bawaan: System Manager). Pengguna lain mendapat 403 (`Ticket::canBeChangedBy`).
5. THE show page SHALL menyembunyikan tombol "Mark Done" dan "Update Ticket" bagi pengguna yang tidak boleh mengubah (`canChange`).
6. Menambah komentar, tag, lampiran, dan penerima tugas tetap terbuka bagi pembaca tiket, sama dengan dokumen lain. Mention di komentarnya juga terbuka, dengan nama pengguna saja (1 Januari 2027, QA Y2-6); dokumen lain tetap menuntut izin `select`.

---

### Requirement 9: Internasionalisasi (i18n)

#### Acceptance Criteria

1. SEMUA label, placeholder, dan pesan SHALL menggunakan key i18n
2. FILE translasi SHALL dibuat di: `lang/en/helpdesk/ticket.php` dan `lang/id/helpdesk/ticket.php`
3. KEY pattern SHALL mengikuti konvensi: `helpdesk.ticket.{section}.{field}`

## Keputusan pemilik produk 26 Desember 2026 (temuan QA)

Nomor mengikuti bagian 7 `docs/qa-e2e-browser-2026-12-24.md`. Pemilik produk menyetujui semua rekomendasi pada bagian itu.

| No | Keputusan | Alasan | Temuan | Status |
|---|---|---|---|---|
| 16 | Hanya pembuat, penerima tugas, dan admin yang bisa mengubah atau menghapus tiket (Requirement 3.4 dan 8 diubah). | Siapa pun yang login bisa mengubah tiket orang lain, juga tanpa peran | AST-19, AST-20, AST-21 | Selesai 26 Desember 2026 |

## Keputusan pemilik produk 28 Desember 2026

Disetujui pemilik produk. Berlaku untuk tiket dan balasan tiket (Requirement 7).

| Keputusan | Alasan | Status |
|---|---|---|
| Gambar pada isian editor hanya boleh dari alamat aplikasi sendiri (`APP_URL` atau path relatif, termasuk berkas unggahan). Gambar dari domain lain, `data:`, dan bentuk yang menyamarkan host ditolak dengan galat validasi (`OwnImageGuard`, HTML dan `content_json`), dan editor menolaknya saat tempel, jatuhkan, atau sisip. | Membuka dokumen tidak boleh memuat sumber dari luar | Selesai |

## Aturan tambahan, 31 Desember 2026

- Disetujui pemilik produk 31 Desember 2026 (alasan: isi tiket dirender sebagai HTML). Isi tiket dan balasannya memakai aturan yang sama dengan komentar (`CommentHtmlSanitizer`, di klien `sanitizeCommentHTML`), untuk HTML dan JSON editor: hanya tag dan atribut yang ditulis editor (heading, daftar, kutipan, blok kode, garis, tebal, miring, garis bawah, coret, tautan, gambar, perataan); `class` hanya mention dan tautan, `style` hanya perataan teks, tanpa `id`. Komentar ikut mempertahankan format editor yang sama. JSON editor yang sudah tersimpan tidak ditulis ulang.

### Perbaikan temuan QA (1 Januari 2027)

- Tiket berstatus Done ditolak diubah di server, penerima tugas harus sesuai jenisnya, dan tenggat tidak boleh sebelum tanggal mulai (AST-19, AST-22, AST-26).
- Tautan di tiket, balasan, dan komentar juga menyimpan `target` dan `rel`, selalu dijadikan `_blank` dan `noopener noreferrer`.

## Perbaikan temuan review (2 Januari 2027)

- Tiket yang menjadi Done lewat jalur mana pun berprogres 100 dan punya tanggal selesai. Status Done diperiksa di bawah kunci baris tiket, termasuk pada "Mark Done": tiket yang sudah Done ditolak.
- Riwayat dengan waktu yang sama diurutkan menurut id.
