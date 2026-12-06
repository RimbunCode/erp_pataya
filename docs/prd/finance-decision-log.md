# Decision Log — Finance Engine Fase 0

| | |
|---|---|
| **Status dokumen** | Laporan audit disetujui pemilik produk (2026-11-03); decision log belum disetujui secara eksplisit; Fase 0 belum selesai |
| **Tanggal entri** | 2026-11-03 |
| **Spec** | [`finance-p0-foundation-audit`](../../.kiro/specs/finance-p0-foundation-audit/requirements.md) (Requirement 7.2 dan 7.5; Task 7.3) |
| **Dokumen terkait** | [`finance-engine-prd.md`](finance-engine-prd.md) (sumber keputusan: Bagian 7 dan 16); [`finance-audit-report.md`](finance-audit-report.md) (laporan audit, sedang disusun) |

> Dokumen ini **disahkan sebagian** oleh pemilik produk pada 2026-11-03: BR-2 s.d. BR-5, DV-A, dan DV-B disahkan; DV-C diterima; Q1 versi PRD dan Q-P0-1 dijawab; D-1 dan D-11 ditunda; laporan audit ([`finance-audit-report.md`](finance-audit-report.md)) disetujui (lihat AP-1). Fase 0 **belum selesai**. Yang masih menunggu: (1) persetujuan decision log ini oleh pemilik produk; (2) keputusan penanganan per bug (F-04, F-10, F-11, F-16, N-1 s.d. N-9); (3) sisa Req 6.2 (skema aktual staging) dan konfirmasi `APP_ENV`; (4) keputusan DV-D, dibutuhkan sebelum Task 8; (5) Task 8 (checkpoint akhir Fase 0); (6) konfirmasi apakah tambahan staging (angka dan N-4…N-9) memerlukan persetujuan ulang untuk Req 7.5. Keputusan berstatus PENDING atau PROPOSED belum berlaku sebelum disahkan. Fase 1 mensyaratkan Fase 0 selesai dan disetujui. Sumber lengkap ada di [`finance-engine-prd.md`](finance-engine-prd.md) Bagian 7 (ADR), Bagian 10 (indeks spec dan aturan branch), dan Bagian 16 (pertanyaan terbuka).

## Ringkasan

| ID | Topik | Fase | Status | Tanggal |
|---|---|---|---|---|
| D-1 | Mode posting: antrian vs sinkron | 2 | DITUNDA (2026-11-03); rekomendasi tetap B | 2026-11-03 |
| D-4 | Satu perusahaan | 1 | DECIDED | 2026-10-18 |
| D-11 | Standar akuntansi acuan | 0 | DITUNDA (2026-11-03), menunggu Q2 | 2026-11-03 |
| D-12 | Pajak dalam jurnal | 3 | PROPOSED (validasi akuntan) | 2026-11-03 |
| D-25 | Penyimpanan setting keuangan | S, 1–6 | DECIDED | 2026-10-18 |
| D-26 | Akun transaksi hanya dari konfigurasi | 2 | DECIDED | 2026-10-18 |
| BR-1 | Branch baru dari `origin/dev-1` terbaru untuk setiap tahapan | Proses | DECIDED | 2026-11-03 |
| BR-2 s.d. BR-5 | Konvensi turunan: cara membuat, pola nama, PR dan penggabungan dev-1, definisi tahapan | Proses | DECIDED (disahkan 2026-11-03) | 2026-11-03 |
| DV-A | Rumus snapshot saldo (penyimpangan dari Requirement 3.2 dan 3.5) | 0 | DECIDED (disahkan 2026-11-03) | 2026-11-03 |
| DV-B | Cakupan characterization test Task 5.3, 5.4, 5.6 (penyimpangan dari Requirement 4) | 0 | DECIDED (disahkan 2026-11-03) | 2026-11-03 |
| DV-C | Penanganan bug di luar opsi Requirement 7.3 (hotfix, Fase 1, Fase 2, atau fase terkait) | 0 | DECIDED (diterima 2026-11-03); penanganan per bug menunggu | 2026-11-03 |
| DV-D | Auditor cakupan dokumen tidak mengenali status pasca-approve (Req 2.2; N-9) | 0 | PENDING; dibutuhkan sebelum Task 8 | 2026-11-03 |
| Q1–Q7, Q-P0-1 | Pertanyaan terbuka | 0–6 | Terbuka (Q1 versi PRD, Q4, dan Q-P0-1 dijawab; Q2, Q3, Q5–Q7 terbuka) | Lihat tabel |
| Q-P1-1 s.d. Q-P6-3 | 21 pertanyaan per fase dari spec Fase 1–6 | 1–6 | PENDING | 2026-11-03 |
| AP-1 | Laporan audit Fase 0 (`finance-audit-report.md`) disetujui; Task 6.5 selesai di staging | 0 | DECIDED (disetujui 2026-11-03) | 2026-11-03 |
| SEC-1 | Izin dan cabang untuk buku besar dan baris laporan di endpoint lookup | Keamanan | DECIDED | 2026-12-05 |
| SEC-2 | Daftar-izin relasi, kolom, dan `joins` untuk nama dari request atau isi buatan pengguna | Keamanan | DECIDED | 2026-12-05 |
| SEC-3 | Baris GL tanpa cabang tetap terlihat bagi pengguna dengan cabang aktif yang sah (SEC-5); pengisian `branch_id` jadi tugas lanjutan | Keamanan | DECIDED (sementara) | 2026-12-05 |
| SEC-4 | Kebocoran data keuangan lewat dropdown dan `id` menjadi tugas terpisah | Keamanan | DECIDED (ditunda) | 2026-12-05 |
| SEC-5 | Pindah cabang hanya ke cabang milik pengguna; listing cabang gagal-tertutup | Keamanan | DECIDED | 2026-12-05 |
| SEC-6 | `select-data` pada model baris tanpa trait `DataTable` diperbaiki | Bug | DECIDED | 2026-12-05 |
| SEC-7 | Kode mati `Utils::findRelationsTo()` dihapus | Keamanan | DECIDED | 2026-12-05 |
| SEC-8 | Afiliasi cabang pengguna lama diisi dari cabang bawaan lewat perintah artisan; cabang bawaan dibatasi ke cabang yang boleh bagi pengguna | Keamanan | DECIDED | 2026-12-05 |
| SEC-9 | Cabang aktif yang kosong atau bukan milik pengguna dipilih otomatis | Keamanan | DECIDED | 2026-12-05 |
| SEC-10 | Halaman rincian yang masih mempercayai `currentBranch` lama (`HasBranch`) menjadi tugas lanjutan | Keamanan | DECIDED (ditunda) | 2026-12-05 |
| SEC-11 | Afiliasi cabang hanya disimpan dengan `manage_branches`; "cabang utama" hanya cabang perusahaan; afiliasi baru hanya ke cabang perusahaan | Keamanan | DECIDED | 2026-12-05 |
| SEC-12 | Akun hanya lewat undangan: pendaftaran bebas ditutup; aktivasi hanya lewat tautan bertanda tangan dan berjangka di email undangan | Keamanan | DECIDED | 2026-12-06 |
| SEC-13 | Peran saat membuat pengguna hanya disimpan dengan `manage_roles` | Keamanan | DECIDED | 2026-12-06 |
| SEC-14 | Webhook deploy menolak semua permintaan bila token server kosong | Keamanan | DECIDED | 2026-12-06 |
| SEC-15 | Pilihan alur undangan disetujui; login SSO untuk akun `pre_registered` ditinjau dulu | Keamanan | DECIDED | 2026-12-06 |
| SEC-18 | Pengerasan izin dan validasi input Number Card dan Chart | Keamanan | DECIDED | 2026-12-06 |

## Persetujuan Laporan Audit

### AP-1 — Laporan audit Fase 0 disetujui

**Keputusan 2026-11-03: disetujui** oleh pemilik produk: [`finance-audit-report.md`](finance-audit-report.md), versi hasil PR #272 dan #273. Angka staging ditambahkan sesudah persetujuan. Apakah tambahan staging (angka dan N-4…N-9) memerlukan persetujuan ulang untuk Req 7.5 menunggu konfirmasi pemilik produk. Keputusan penanganan per bug (F-04, F-10, F-11, F-16, N-1 s.d. N-9) tidak termasuk persetujuan ini dan tetap MENUNGGU.

**Dasar.** Task 6.5 selesai 2026-11-03 oleh pemilik produk di staging (lingkungan diasumsikan staging, sesuai Q-P0-1; penyerahan tidak menyebut lingkungan secara eksplisit). Berkas yang diserahkan: `audit-20261103-155516.json` dan `baseline-20261103-155540.csv`, disimpan di `storage/app/finance-audit/` (ter-ignore git). Ringkasan JSON yang diserahkan: 60 baris GL, 28 kelompok, Σdebit = Σkredit; semua kategori anomali 0, kecuali 4 baris soft-delete yang diharapkan.

**Alasan.** Tidak dinyatakan pemilik produk; yang tercatat hanya persetujuan laporan.

**Belum diserahkan.** Konfirmasi `APP_ENV` staging dan hasil query skema Req 6.2. Keduanya masih diperlukan untuk Task 7.1.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Disetujui (dipilih). | — | Pemilik produk | DECIDED (disetujui 2026-11-03) | 2026-11-03 |

**Sumber:** `finance-audit-report.md`; `tasks.md` (Task 6.5, 7.1, 7.2); catatan pemilik produk 2026-11-03.

## Keputusan Arsitektur (ADR)

### D-1 — Mode posting

**Konteks.** Spec `event-listener-migration-phase-3` memindahkan posting GL ke queue dan menetapkannya sebagai keputusan kunci. Dokumen dapat berstatus `UNPAID`/`APPROVED` sementara GL-nya masih `pending` atau `failed`; Payment Entry masih sinkron (F-05). Invarian jurnal seimbang ditegakkan di `JournalService` dan tidak bergantung pada keputusan ini, sehingga Fase 1 tidak terblokir. Keputusan ini mengikat Fase 2.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| A: pertahankan queue untuk semua; jadikan `JournalService::post()` atomik di dalam job. B: A ditambah pengamanan (penutupan periode diblokir selama ada posting `pending`/`failed`; laporan menampilkan indikator posting lag; Payment dan Asset boleh sinkron). C: semua sinkron dalam satu transaksi dengan dokumen. | B (rekomendasi PRD) | Pemilik produk | DITUNDA (2026-11-03) | 2026-11-03 |

**Sumber:** PRD Bagian 7 (D-1, R-8) dan Bagian 16 (Q5).

**Keputusan 2026-11-03: ditunda** oleh pemilik produk. Alasan: keputusan ini baru mengikat pada Fase 2; invarian jurnal seimbang tidak bergantung padanya, sehingga Fase 1 tidak terblokir. Rekomendasi tetap opsi B. Keputusan wajib sebelum Fase 2. Q5 tetap Terbuka.

### D-4 — Satu perusahaan

**Konteks.** Satu entitas hukum; cabang (`branches`) adalah dimensi, bukan perusahaan terpisah. Akibatnya Posting Profile, aturan akun, dan setting keuangan bersifat global. Cabang tetap menjadi dimensi pada `journals.branch_id` dan laporan. Multi-company berada di luar cakupan (Non-Tujuan 3.2). Q4 dijawab pada tanggal yang sama.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Satu perusahaan dengan cabang sebagai dimensi (dipilih). Multi-company tidak dicakup. PRD tidak merinci opsi alternatif tertulis. | Tidak ada (sudah diputuskan) | Pemilik produk | DECIDED | 2026-10-18 |

**Sumber:** PRD Bagian 7 (D-4) dan Bagian 16 (Q4).

### D-11 — Standar akuntansi acuan

**Konteks.** Dokumen rancangan merujuk IAS/IFRS, sedangkan perusahaan di Indonesia umumnya mengikuti SAK/PSAK. Pilihan ini memengaruhi struktur laporan (Fase 5), kebijakan FX (Fase 4 dan 6), dan penyajian pajak. Masukan akuntan dibutuhkan sebelum desain Fase 5 difinalkan.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| A: SAK/PSAK. B: IFRS penuh. | Tidak ada di PRD; menunggu masukan akuntan (R-4, Q2) | Pemilik produk, dengan masukan akuntan | DITUNDA (2026-11-03) | 2026-11-03 |

**Sumber:** PRD Bagian 7 (D-11, ADR tabel), Bagian 13 (R-4), Bagian 16 (Q2).

**Keputusan 2026-11-03: ditunda** oleh pemilik produk. Alasan: menunggu akuntan (Q2); paling lambat sebelum desain Fase 5 difinalkan (PRD); berdampak juga ke Fase 4/6. Q2 tetap Terbuka.

### D-12 — Pajak dalam jurnal

**Konteks.** PPN Masukan dan PPN Keluaran dipisahkan sebagai akun sendiri; PPh dicatat sebagai utang atau piutang pajak (FR-T3). Usulan ini belum divalidasi akuntan dan berkaitan dengan risiko kesalahan kebijakan pajak (R-2).

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Usulan tunggal PRD: PPN Masukan dan Keluaran sebagai akun terpisah; PPh sebagai utang atau piutang pajak. PRD tidak mencantumkan alternatif tertulis. | Usulan PRD; perlu persetujuan akuntan (R-4) | Pemilik produk, setelah validasi akuntan | PROPOSED, validasi akuntan | 2026-11-03 |

**Sumber:** PRD Bagian 7 (D-12, ADR tabel), Bagian 8.3 (FR-T3), Bagian 13 (R-2, R-4).

### D-25 — Penyimpanan setting keuangan

**Konteks.** Tabel `preferences` (key/value JSON) tidak dipakai untuk setting baru karena tidak mendukung foreign key (akun, pajak, gudang) dan validasi bertipe. Setting keuangan dibaca lewat service setting Finances dari spec `module-settings-foundation`, yang menjadi prasyarat Fase 1.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Tabel `preferences` (ditolak untuk setting baru). Tabel setting modul bertipe dari spec `module-settings-foundation` (dipilih). | Tidak ada (sudah diputuskan) | Pemilik produk | DECIDED | 2026-10-18 |

**Sumber:** PRD Bagian 7 (D-25); Revisi v1.1 pada header PRD.

### D-26 — Akun transaksi hanya dari konfigurasi

**Konteks.** Pemilih akun pada form dokumen dihapus setelah jenis dokumen tersebut berada pada mode `on` (Fase 2 Requirement 13). Engine mencatat akun pada kolom dokumen yang sudah ada dan pada kolom baru per baris item. Kolom `accounts.is_contra` dihapus setelah pemakaiannya dibersihkan (Fase 2 Task 14.2).

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| PRD tidak merinci opsi alternatif tertulis. Akun hanya dari konfigurasi (dipilih). | Tidak ada (sudah diputuskan) | Pemilik produk | DECIDED | 2026-10-18 |

**Sumber:** PRD Bagian 3.1 (G7), Bagian 7 (D-26), Bagian 8.2 (FR-P5).

## Keputusan dan Konvensi Proses

### BR-1 — Branch baru dari `origin/dev-1` untuk setiap tahapan

**Konteks.** Branch tahapan yang lama tertinggal dari `dev-1` setelah PR-nya di-merge. Contoh nyata: setelah PR #271 di-merge, branch `feat/finance-p0-foundation-audit` tertinggal 3 commit dari `dev-1` (perbaikan template cetak PR #270 beserta merge #270 dan #271). Tahapan berikutnya yang berangkat dari basis basi memicu konflik atau push yang ditolak.

**Keputusan pemilik produk (2026-11-03).** Setiap tahapan dikerjakan di branch baru dari `origin/dev-1` terbaru. Konvensi turunannya dicatat terpisah di BR-2 s.d. BR-5 dan juga disahkan pada 2026-11-03.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Branch baru dari `origin/dev-1` terbaru untuk setiap tahapan (dipilih). Melanjutkan branch tahapan sebelumnya, termasuk yang sudah di-merge (tidak diizinkan). | Tidak ada (sudah diputuskan) | Pemilik produk | DECIDED | 2026-11-03 |

**Sumber:** PRD Bagian 10 ("Aturan branch per tahapan").

### BR-2 — Cara membuat branch tahapan

**Konvensi turunan, disahkan pemilik produk (2026-11-03).** `git fetch origin`, pastikan working tree bersih, lalu `git switch --no-track -c <branch> origin/dev-1`. Alasan: rincian pelaksanaan BR-1.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Konvensi di atas (dipilih). PRD tidak mencantumkan alternatif tertulis. | Disahkan (usulan PRD Bagian 10) | Pemilik produk | DECIDED (disahkan 2026-11-03) | 2026-11-03 |

**Sumber:** PRD Bagian 10 (butir 1 "Aturan branch per tahapan").

### BR-3 — Pola nama branch

**Konvensi turunan, disahkan pemilik produk (2026-11-03).** Pola `<tipe>/finance-p<N>-<nama>`, dengan tipe `feat`, `docs`, atau `fix` sesuai isi pekerjaan. Contoh sisa Fase 0: `docs/finance-p0-audit-report`.

**Keputusan 2026-11-03: opsi A.** Alasan: pola mengikuti isi tahapan (usulan PRD Bagian 10). PRD Bagian 10 mengusulkan opsi A; rumusan sebelumnya (putaran review 2026-11-03) hanya `feat/…`. Opsi B akan mewajibkan rename branch.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| A (dipilih): pola dengan tipe `feat`, `docs`, atau `fix` sesuai isi (contoh `docs/finance-p0-audit-report`). B (tidak dipilih): hanya `feat/finance-p<N>-<nama>`; branch saat ini harus di-rename. | A (usulan PRD Bagian 10, disahkan) | Pemilik produk | DECIDED (disahkan 2026-11-03) | 2026-11-03 |

**Sumber:** PRD Bagian 10 (butir 2 "Aturan branch per tahapan"); branch aktual per git.

### BR-4 — PR dan penggabungan `dev-1`

**Konvensi turunan, disahkan pemilik produk (2026-11-03).** PR selalu ber-base `dev-1`. Bila `dev-1` bergerak sebelum PR dibuka atau diperbarui, `origin/dev-1` digabung ke branch. Alasan: rincian pelaksanaan BR-1.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Konvensi di atas (dipilih). PRD tidak mencantumkan alternatif tertulis. | Disahkan (usulan PRD Bagian 10) | Pemilik produk | DECIDED (disahkan 2026-11-03) | 2026-11-03 |

**Sumber:** PRD Bagian 10 (butir 3 "Aturan branch per tahapan").

### BR-5 — Definisi tahapan

**Konvensi turunan, disahkan pemilik produk (2026-11-03).** Satu tahapan = satu fase, atau satu bagian fase yang dikirim sebagai PR tersendiri (contoh: sisa Fase 0 setelah PR #271). Alasan: rincian pelaksanaan BR-1.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| Definisi di atas (dipilih). PRD tidak mencantumkan alternatif tertulis. | Disahkan (usulan PRD Bagian 10) | Pemilik produk | DECIDED (disahkan 2026-11-03) | 2026-11-03 |

**Sumber:** PRD Bagian 10 (paragraf pembuka "Aturan branch per tahapan").

## Keputusan Keamanan Endpoint Lookup (2026-12-05)

Perbaikan di branch `fix/lookup-permission-ledger`. Semua butir diputuskan pemilik produk pada 2026-12-05.

| ID | Keputusan | Alasan singkat | Status |
|---|---|---|---|
| SEC-1 | General Ledger dan model baris laporan wajib memeriksa izin modul sumber di endpoint lookup; GL dibatasi cabang aktif (daftar, detail, lookup, quick list). `model.datatable` wajib `select` penuh untuk data keuangan dan sumber laporan, serta mengabaikan `with`. | Baris buku besar bisa dibaca tanpa izin, lintas cabang. | DECIDED (pembatasan tambahan disetujui) |
| SEC-2 | Nama relasi dari request (`select`, `with`) hanya boleh relasi yang dideklarasikan model; nama kolom dari request atau widget hanya kolom model yang tidak `$hidden`; `joins` hanya ke tabel yang berelasi, tanpa alias dan tanpa memilih kolom, tidak ke tabel kredensial atau keuangan. Termasuk: relasi pada template cetak dan token email, kolom chart dan number card, `token`/`refresh_token` `UserProvider` disembunyikan (`$hidden`), dan relasi `Item::variants` dideklarasikan untuk form Aset. Relasi yang tidak dideklarasikan kini tidak dimuat. Diperketat 2026-12-05 sesudah review independen: operator `column` pada `joins` hanya menerima satu nama kolom (bentuk array ditolak), dan `recipient_path` templat email dibaca dengan pemeriksaan yang sama dengan token email (hasilnya harus teks). | Nama method dari request dan isi template dipanggil bebas (tabel bisa dikosongkan); `joins`, token email, dan `recipient_path` bisa membaca hash password. | DECIDED (diperbaiki sekarang) |
| SEC-3 | Baris GL tanpa `branch_id` tetap terlihat oleh cabang mana pun untuk sekarang, asalkan pengguna punya cabang aktif yang sah (diperketat SEC-5: tanpa cabang aktif miliknya, pengguna bukan cabang utama tidak melihat baris apa pun, termasuk baris tanpa cabang). Pengisian `branch_id` pada GL (saat posting dan data lama) menjadi tugas lanjutan. | Proses posting di basis ini tidak mengisi `branch_id`; menyembunyikannya mengosongkan halaman buku besar bagi cabang. | DECIDED (sementara) |
| SEC-4 | Kebocoran data keuangan lewat dropdown dan pengambilan record dengan `id` pada `POST /model` ditangani sebagai tugas terpisah. | Jalur itu dipakai form lintas modul. | DECIDED (ditunda ke tugas terpisah) |
| SEC-5 | `branch.switch` hanya mengizinkan cabang milik pengguna (pivot `user_branch`); pengguna cabang utama (terafiliasi ke cabang perusahaan `is_main_branch`, lihat SEC-11) boleh ke semua cabang perusahaan, tidak ke alamat pelanggan/pemasok. Pembatasan cabang listing (`DataTableScope::constrainToActiveBranch`: DataTable, `select-data`, laporan, buku besar, lookup data keuangan) gagal-tertutup: pengguna login yang bukan pengguna cabang utama tanpa cabang aktif miliknya tidak mendapat baris apa pun, termasuk baris GL tanpa cabang. `default_branch_id` tidak dihitung sebagai kepemilikan karena nilainya bisa berasal dari data lama (sebelum SEC-8 pengguna bisa mengubahnya sendiri lewat profil). Tanpa pengguna (console, queue, scheduler, seeder) tidak berubah. Pengguna hasil migrasi legacy yang belum punya baris `user_branch` terdampak sampai cabangnya diisi lewat perintah SEC-8 atau manual. | Pengguna bisa pindah ke cabang mana pun lewat URL, dan sesi tanpa cabang sah menampilkan data semua cabang. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |
| SEC-6 | Macro listing tidak lagi memanggil method milik trait `DataTable` pada model baris (mis. `PurchaseRequestItem`); dipakai nilai bawaan (urut `created_at` terbaru, tanpa grup bawaan, tanpa kolom pencarian bawaan). | `select-data` dan impor item dari dokumen gagal 500. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |
| SEC-7 | `Utils::findRelationsTo()` dihapus. | Tidak punya pemanggil dan memanggil semua method publik tanpa parameter sebuah model, termasuk yang merusak data. | DECIDED (disetujui pemilik produk) |
| SEC-8 | Pengguna lama tanpa afiliasi sah diisi ke cabang bawaannya (pivot `user_branch`) lewat `php artisan users:backfill-branches` (ada `--dry-run`, aman diulang, dengan daftar per pengguna dan cabang). "Afiliasi sah" = cabang perusahaan (bukan alamat pelanggan/pemasok) yang belum dihapus. Perintah tidak pernah memberi cabang utama, cabang pelanggan/pemasok, cabang terhapus, atau cabang nonaktif; kasus itu dan cabang bawaan kosong dilaporkan untuk diisi manual. Pengguna nonaktif atau terhapus dilewati. `default_branch_id` di form dan profil hanya boleh cabang milik pengguna yang diedit (pengguna cabang utama: cabang perusahaan mana pun); bila `branches` ikut disimpan, yang dipakai afiliasi baru. Nilai lama yang tidak diubah tetap bisa disimpan, termasuk cabang bawaan yang sudah dihapus. Pesan galatnya tampil di isian cabang bawaan. `UserMigrator` tidak mengisi pivot dan melaporkan penggunanya (lihat "Prasyarat migrasi data lama"). | SEC-5 membuat pengguna tanpa afiliasi tidak melihat data. Cabang bawaan sebelumnya bisa diubah pengguna sendiri ke cabang mana pun, jadi pengisian otomatis perlu pengaman. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |
| SEC-9 | Saat login (password, SSO legacy, Google) dan di `AppMiddleware`: bila cabang aktif kosong atau bukan milik pengguna (bukan pengguna cabang utama), cabang dipilih otomatis dari cabang perusahaan yang tidak nonaktif: cabang bawaan bila ada di pivot, kalau tidak yang pertama di pivot menurut nama lalu id. Cabang bawaan pengguna cabang utama dipakai walau di luar pivot (asal cabang perusahaan yang aktif); selain itu pemilihan otomatis tidak pernah mengambil cabang di luar pivot. Cabang aktif yang sudah sah dipertahankan, termasuk cabang di luar pivot hasil pindah cabang pengguna cabang utama. Pemeriksaan ini berjalan di tiap request (query id cabang pengguna), jadi `ResolveActiveDeskTest` kini hanya melarang query daftar cabang `branchSettings` pada partial reload, bukan semua query ke `branches`. | Pengguna dengan cabang bawaan atau session yang tidak sah melihat daftar kosong walaupun punya cabang. Cabang bawaan pengguna cabang utama boleh dipilih bebas (SEC-8), jadi harus dipakai. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |
| SEC-10 | Sisa celah halaman rincian: `HasBranch` masih mempercayai `currentBranch` lama, dan tidak memfilter sama sekali bila nilainya kosong. Termasuk di sini: pengguna tanpa cabang perusahaan yang bisa dipilih di pivot (tidak punya, atau semuanya nonaktif) tetap memakai nilai lama (cabang aktif sekarang atau cabang bawaan), karena mengosongkannya akan membuka semua baris; daftar sudah gagal-tertutup bagi mereka (SEC-5). Dikerjakan sebagai tugas lanjutan bersama pembatasan daftar dan rincian per cabang. | Perlu perubahan pembatasan rincian di banyak modul. | DECIDED (ditunda ke tugas lanjutan, disetujui pemilik produk) |
| SEC-11 | Dua jalan akses penuh ditutup. (a) `UserController::store` menyimpan `branches` hanya dengan izin `manage_branches`, sama seperti `update`; tanpa izin itu `branches` diabaikan dan `default_branch_id` ditolak. (b) Status "pengguna cabang utama" dan "cabang aktif utama" hanya dihitung dari cabang perusahaan, bukan alamat pelanggan/pemasok yang ditandai `is_main_branch` (mis. hasil `CustomerMigrator`): `BranchAccess` (juga dipakai `HasBranch`), `DataTableScope`, `UserHasBranchAccess`, `MentionAudienceResolver`, panel stok `ItemVariant`, dan nilai `is_main_branch` yang dikirim ke browser. Afiliasi pengguna yang baru hanya boleh ke cabang perusahaan; afiliasi lama ke alamat pelanggan/pemasok tetap bisa disimpan ulang. Data pelanggan tidak diubah. | Pemegang izin buat pengguna bisa mengundang orang dengan cabang utama, dan pengguna yang dipasangi alamat utama pelanggan dianggap melihat semua cabang. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |
| SEC-12 | (2026-12-06) Akun hanya lewat undangan. `GET/POST /register` dihapus beserta tautan daftar di halaman login. Akun undangan diaktifkan hanya lewat `invitation/{user}/{hash}`: URL bertanda tangan, berlaku 7 hari (`auth.invitation.expire_days`), mengikat id pengguna dan hash email, hanya untuk akun berstatus diundang yang belum punya kata sandi, sehingga tidak bisa dipakai dua kali. Aktivasi mengisi nama, nama pengguna, dan kata sandi, menandai email terverifikasi, dan membuat status aktif (seperti pendaftaran lama, tanpa syarat cabang; daftar tetap dibatasi SEC-5). Jalur lain ditutup dengan aturan yang sama: login Google tidak lagi membuat akun untuk email yang belum terdaftar; SSO legacy menolak akun berstatus diundang; lupa dan reset kata sandi mengecualikan akun diundang; halaman `/setup` tidak mengaktifkan akun undangan dan menolak perubahan untuk akun undangan tanpa kata sandi; admin yang menyimpan akun undangan tanpa kata sandi tidak mengubah statusnya (persetujuan akun `pre_registered` tetap seperti semula). Undangan bisa dikirim ulang dari halaman pengguna (`users.resendInvitation`, izin `create`); tautan lama tetap berlaku sampai kedaluwarsa, akun aktif, atau email diganti. | `POST /register` publik membuat akun aktif untuk email apa pun, dan siapa pun yang tahu email undangan bisa mengambil alih akun beserta peran dan cabangnya. Jalur lain di atas membuat atau mengaktifkan akun tanpa bukti undangan. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |
| SEC-13 | (2026-12-06) `UserController::store` menyimpan `roles` hanya dengan izin `manage_roles`, sama seperti `update`; tanpa izin itu `roles` diabaikan. | Pemegang izin buat pengguna bisa mengundang pengguna dengan peran apa pun. | DECIDED (diperbaiki sekarang, disetujui pemilik produk) |

| SEC-14 | (2026-12-06) `DeployWebhookController` menolak semua permintaan bila `services.deploy.webhook_token` kosong, dan membandingkan token dengan `hash_equals`. | Tanpa token server, permintaan tanpa header lolos (`null === null`) sehingga siapa pun bisa menulis changelog dan menandai tiket selesai. | DECIDED (disetujui pemilik produk) |
| SEC-15 | (2026-12-06) Alur undangan: tautan berlaku 7 hari; aktivasi langsung aktif walau belum punya cabang (daftar tetap dibatasi SEC-5); akun diundang yang sudah punya kata sandi tidak memakai tautan dan disetujui admin lewat simpan pengguna; mengganti email akun diundang mematikan tautan lama dan dikirim ulang lewat tombol. Login SSO legacy untuk akun `pre_registered` dibiarkan sampai daftar akunnya ditinjau di staging (tugas lanjutan). Menutup bagian "menunggu konfirmasi" SEC-12. | Pilihan paling sederhana dengan akses tetap dibatasi cabang dan izin. | DECIDED (disetujui pemilik produk) |
| SEC-18 | (2026-12-06) Number Card dan Chart. (a) Model sumber hanya model aplikasi yang terdaftar di tabel izin, dan nama kelasnya selalu diambil dari baris izin yang dipilih (bukan dari isian terpisah). Menyimpan atau mengubah kartu/chart mewajibkan izin baca atas model sumber; model buku besar, baris laporan, dan data keuangan mewajibkan izin `select` penuh (bukan hanya `only_creator`; ditolak eksplisit untuk semua model terbatas, termasuk model terjaga lain) dan aturan lookup yang sama (`LookupGuard`, `ReportAccess`). (b) Nilai kartu dan data chart hanya dihitung untuk pengguna yang boleh membaca model sumbernya, termasuk kartu yang dibagikan. Kartu lama yang sudah tersimpan atas model yang tidak boleh dibaca pengguna tetap ada di database, tetapi nilainya ditolak (403), kartunya tidak tampil di daftar, dan detail serta ubahnya ditolak. Pembatasan cabang pada model terjaga mengikuti aturan lookup. (c) Izin `only_creator` pada model biasa: angka dihitung hanya dari data buatan pengguna itu (`created_by_id`, pola yang sama dengan `quickList`), cache dipisah per pengguna; model tanpa kolom pembuat ditolak (403). (d) Kolom yang tersimpan (agregat, tanggal, nilai, pengelompokan) hanya kolom model sumber yang tidak `$hidden`; isian lain ditolak saat disimpan, dan isian yang tidak dipakai jenisnya dikosongkan (ganti ke sumber custom mengosongkan seluruh konfigurasi model lama). (e) Filter disaring ke kolom model sumber (kolom lain diabaikan). Filter yang menjangkau model lain mewajibkan izin baca penuh atas model itu (model terbatas: aturan model terbatas); bila tidak ada ditolak (403 saat dihitung, 422 saat disimpan). Label relasi pada chart pengelompokan memakai aturan yang sama. Isian `filters` dan `config` diperiksa bentuknya. (f) Nama kolom di SQL dikutip lewat grammar database. (g) Kunci cache hasil dipisah per cabang untuk model ber-cabang, dan per pengguna untuk model terbatas, izin `only_creator`, atau filter yang menjangkau model lain; kartu dan chart model terbatas tidak di-warm tanpa pengguna, dan warming memakai filter yang sama dengan endpoint. (h) Kartu dan chart yang model sumbernya tidak boleh dibaca pengguna tidak tampil di dasbor (disaring di server) dan tidak ikut terhapus saat pengguna itu menyimpan dasbor; letaknya (section dan urutan) tetap seperti semula, dan bila section-nya dibuang pengguna itu, widget tersembunyi pindah ke tingkat atas. Pengguna tidak bisa menambah baris baru atas kartu/chart yang tidak boleh ia pakai (422). (i) Aturan OR-gate Requirement 8 spec `number-card-chart-redesign` diubah: izin baca model sumber kini wajib walau kartu dibagikan. | Izin atas model sumber tidak diperiksa saat kartu atau chart dibuat dan saat nilainya dihitung, dan hasil cache dipakai bersama lintas pengguna dan cabang. | DECIDED (disetujui pemilik produk 2026-12-06) |

### Perubahan yang terasa oleh pengguna (SEC-18)

Disetujui pemilik produk 2026-12-06.

- Kartu dan chart yang dibagikan ke semua pengguna tidak lagi menampilkan nilai bagi pengguna yang tidak punya izin `select` atas model sumbernya. Kartunya tidak muncul di daftar maupun di dasbor (tidak ada kotak galat); bila endpoint nilainya dipanggil langsung hasilnya 403.
- Kartu dan chart atas buku besar, baris laporan, dan data keuangan (termasuk faktur penjualan dan pembelian, akun, pesanan penjualan dan pembelian, work order aset) hanya bisa dipakai pengguna yang punya izin `select` penuh; izin `only_creator` saja tidak cukup.
- Pengguna dengan izin `select` hanya untuk data buatannya sendiri (`only_creator`) pada model biasa (mis. Customer, Internal Order) melihat angka kartu dan chart yang dihitung hanya dari data buatannya. Model tanpa kolom pembuat tidak bisa dipakai (403).
- Filter kartu atau chart yang menjangkau model lain (mis. memfilter lewat relasi) mewajibkan izin baca penuh atas model itu; tanpa izin, kartu ditolak (403) dan menyimpannya ditolak (422).
- Menyimpan kartu atau chart atas model yang tidak boleh dibaca pengguna ditolak (403); kolom yang bukan kolom model sumber ditolak (422).
- Saat pengguna menyimpan dasbor, kartu dan chart yang disembunyikan darinya tetap tersimpan (tidak ikut terhapus), tetap berada di section dan urutan semula sehingga tata letak pengguna lain tidak berubah. Bila pengguna itu membuang sebuah section, kartu dan chart tersembunyi di dalamnya dipindah ke tingkat atas (bagian bawah).
- Pengguna tidak bisa menambahkan kartu atau chart baru ke dasbor bila model sumbernya tidak boleh ia pakai (422).
- Menyimpan dasbor kini memperbarui widget yang sudah ada di tempatnya (id tetap) dan hanya membuat widget yang benar-benar baru; penyimpanan berulang tanpa memuat ulang halaman tidak mengacak tata letak. Membaca dan menulis dasbor satu transaksi dengan kunci baris dasbor, dan permintaan yang ditolak tidak meninggalkan dasbor kosong.
- Disetujui pemilik produk 2026-12-06: (1) bila pengguna yang tidak bisa melihat semua widget membuang sebuah section, kartu dan chart tersembunyi di dalamnya pindah ke tingkat atas di bagian bawah (alasan: kartu milik orang lain tidak hilang diam-diam); (2) pesan galat 422 untuk kartu atau chart atas sumber terlarang cukup pesan umum (alasan: tidak membocorkan bahwa kartu atau datanya ada).
- Keterbatasan yang diketahui: widget yang baru ditambahkan memakai id sementara sampai halaman dimuat ulang, jadi bila ada widget tersembunyi tepat di belakangnya, posisinya bisa bergeser satu tempat pada simpan berikutnya. Memuat ulang props dasbor setelah simpan adalah tugas lanjutan frontend.
- Kartu bawaan (seeder desk) yang tersembunyi bagi pengguna tanpa izin atas modelnya:
  - Desk Finances: "Sales Invoice Bulan Ini", "Purchase Invoice Bulan Ini", "Total Saldo Account", chart "General Ledger per Bulan", dan chart "Sales Invoice per Status" (izin `select` penuh).
  - Desk Sales dan Purchase: kartu dan chart atas Sales Order dan Purchase Order (izin `select` penuh); atas Customer, Internal Order, Purchase Request (izin `select`).
  - Desk Aset: kartu dan chart atas Work Order (`AssetService`, izin `select` penuh); atas Asset, Value Adjustment, dan jadwal penyusutan (izin `select`).
  - Desk Inventory, Users, Helpdesk, dan Core: kartu atas Item, Warehouse, User, Role, Ticket, Branch, File, dan Log (izin `select`).
  - Kartu bawaan tidak dihapus dari database.

### Prasyarat migrasi data lama (SEC-8)

Diputuskan pemilik produk 2026-12-05: aturan pengisian cabang untuk pengguna hasil migrasi legacy diputuskan saat pemindahan data lama direncanakan, sesudah skema legacy diperiksa. Alasan: `UserMigrator` tidak memetakan kolom cabang apa pun dari `users` legacy (skema sumber belum diperiksa), dan cabang bawaan yang diisinya hanyalah cadangan ke cabang utama, sehingga tidak boleh dijadikan afiliasi. Sampai aturan itu ada, migrator hanya melaporkan penggunanya, perintah SEC-8 tidak mengisi mereka (cabang bawaannya cabang utama), dan mereka tidak melihat data di daftar sampai diisi manual. Tidak ada perubahan kode.

### Langkah deploy SEC-8 dan SEC-9

1. Deploy kode (tidak ada migrasi database). Sejak ini pengguna tidak bisa lagi memindahkan cabang bawaannya ke cabang yang bukan miliknya, dan pengguna yang selama ini dianggap cabang utama hanya karena alamat pelanggan/pemasok kehilangan akses semua cabang (SEC-11).
2. Jalankan `php artisan users:backfill-branches --dry-run`.
3. Tinjau daftar "akan ditambahkan" per pengguna dan cabang; cabang bawaan bisa pernah diubah pengguna sendiri sebelum deploy. Untuk baris yang salah, isi cabang yang benar lewat menu Pengguna (pengguna itu lalu dilewati perintah). Perintah tidak punya opsi pengecualian.
4. Jalankan `php artisan users:backfill-branches`.
5. Isi manual pengguna di daftar "perlu diisi manual" (cabang bawaan kosong, cabang utama, pelanggan/pemasok, terhapus, atau nonaktif). Pengguna hasil migrasi legacy umumnya masuk daftar ini.

### Rincian alur undangan pada SEC-12 (disetujui pemilik produk 2026-12-06, lihat SEC-15)

Selain keputusan pokok SEC-12 dan SEC-13, rincian berikut yang dipilih saat implementasi sudah disetujui; butir SSO legacy disetujui sebagai "ditinjau dulu", dan butir pengalihan browser yang sedang login adalah perilaku bawaan middleware `guest`:

- Masa berlaku tautan 7 hari.
- Aktivasi membuat status aktif tanpa syarat punya cabang (sama dengan pendaftaran lama; `/setup` dulu mensyaratkan cabang).
- Akun diundang yang sudah punya kata sandi tidak bisa memakai tautan atau dikirimi ulang; menunggu disetujui admin.
- Mengganti email akun diundang mematikan tautan lama tanpa mengirim yang baru secara otomatis.
- SSO legacy masih memasukkan akun `pre_registered` yang sudah ada (bukan akun undangan).
- Browser yang sedang login dan membuka tautan diarahkan ke dashboard (middleware `guest`).

### Catatan review akhir keamanan (2026-12-06)

- `users:backfill-branches` memakai cabang bawaan yang dulu dapat diubah pengguna sendiri lewat profil, sehingga bisa mendaftarkan pengguna ke cabang perusahaan (bukan cabang utama) yang bukan miliknya. Langkah tinjau dry-run wajib, tidak boleh dilewati.
- Akun diundang yang diberi kata sandi oleh admin lewat simpan pengguna tidak lagi dianggap menunggu aktivasi dan bisa login walau statusnya masih diundang. Ini kendali admin; dicatat, tidak diubah.
- Halaman undangan mengirim `Referrer-Policy: no-referrer` (`NoReferrer`).

### Langkah deploy SEC-12 dan SEC-13

1. Pastikan `APP_URL` di server sama persis dengan alamat publik (skema dan host); tautan undangan ditandatangani atas URL itu. Pastikan queue worker jalan karena email undangan dikirim lewat queue.
2. Deploy kode (tidak ada migrasi database), lalu build frontend dan muat ulang cache config dan route.
3. Kirim ulang semua undangan yang belum diterima: buka tiap pengguna berstatus diundang, tombol "Kirim Ulang Undangan". Email undangan lama menunjuk ke `/setup` dan tidak bisa mengaktifkan akun lagi. Pengguna diundang yang sudah punya kata sandi (sisa alur `/setup` lama) tidak bisa dikirimi ulang; setujui lewat menu Pengguna (simpan).
4. Pengguna yang berstatus diundang tetapi pernah disimpan admin sudah berstatus aktif tanpa kata sandi (perilaku lama); mereka tidak bisa dikirimi ulang. Cari dengan `status = 'active' AND password IS NULL` lalu tangani manual.
5. Tinjau akun yang mungkin dibuat lewat jalur lama: berstatus `pre_registered` (login Google bebas), dan akun aktif yang tidak dikenal (pendaftaran bebas atau pengambilalihan undangan tidak bisa dibedakan dari data).

### Tugas lanjutan "pembatasan daftar dan rincian per cabang" (SEC-10, belum diperbaiki)

- Halaman rincian dan query model ber-`HasBranch` memakai `currentBranch` tanpa memeriksa kepemilikannya.
- `HasBranch` tidak memfilter bila `currentBranch` kosong.
- Pengguna tanpa cabang perusahaan yang bisa dipilih di pivot tetap memakai nilai lama, walau di luar pivot (disetujui pemilik produk 2026-12-05 sampai tugas ini dikerjakan).
- Route-model binding berjalan sebelum `AppMiddleware`, sehingga pada request pertama dengan nilai lama atau kosong (mis. masuk lagi lewat cookie "ingat saya") binding memakai nilai sebelum diperbaiki SEC-9.

### Tugas lanjutan "kebocoran data lewat dropdown/id" (bagian SEC-4, belum diperbaiki)

Temuan review independen 2026-12-05 yang sengaja belum dikerjakan:

- `POST /model` dengan `id` mengembalikan semua kolom record, termasuk mis. `token` pada `PurchaseOrderBatchSubmission`.
- `model.datatable` untuk model non-keuangan tidak memeriksa izin.
- `filterTemplates.preview` tidak memeriksa izin `select` model sasaran.
- Route per-record General Ledger selain `show` tidak memakai filter cabang.
- ~~Chart dan number card menghitung agregat General Ledger lintas cabang, dan card yang dibagikan tidak mensyaratkan izin `select`.~~ Selesai di SEC-18 (2026-12-06). Catatan sinkron ke `feat/finance-engine`: cabang itu sudah memakai SEC-16 dan SEC-17, dan kalimat SEC-17 "chart dan number card ... tetap lintas cabang" perlu diselaraskan dengan SEC-18 (kartu dan chart sudah dibatasi cabang aktif dan izin). `AccountBalance` di cabang itu tidak punya `getColumns`, jadi kartu atasnya bernilai 0 (aman). Route warisan `resourceDetail` milik kartu dan chart (hapus, komentar, tag, file, penerima tugas) hanya menyentuh catatan kartu itu sendiri, bukan data sumber, dan tidak diubah.

## Penyimpangan dan Usulan Perubahan Spec

Empat butir berikut: DV-A dan DV-B disahkan, DV-C diterima, DV-D PENDING (usulan, dicatat 2026-11-03, menunggu keputusan). DV-C diterima sebagai bentuk usulan; keputusan penanganan per bug tetap menunggu. Teks spec yang terdampak (Requirement 3.2, 3.5, 4, dan 7.3) sudah disesuaikan pada tanggal perubahan masing-masing.

### DV-A — Rumus snapshot saldo (Requirement 3.2 dan 3.5)

**Konteks.** Rumus awal menyesuaikan arah `net` menurut `balance_type`. Verifikasi kode pada Task 3.1 (2026-11-01) menunjukkan bahwa satu-satunya penulis `accounts.balance_amount` adalah `StockEntryService`, yang menulis sisi debit dengan `+` dan sisi kredit dengan `−` tanpa melihat `balance_type`. Dengan demikian `balance_amount` bertanda debit − kredit untuk semua akun. Rumus baru: `net` = Σdebit − Σkredit (baris GL aktif), `difference` = `net` − `balance_amount`. Rumus awal akan membuat akun berjenis kredit tampak selisih 2 × (debit − kredit) padahal datanya konsisten. Status verifikasi staging: **terkonfirmasi sebagian (2026-11-03)**; lihat keputusan di bawah.

**Teks spec.** Requirement 3.2 dan 3.5 di `requirements.md` sudah memakai rumus baru, dan `design.md` (bagian 4) mengunci rumus yang sama.

**Keputusan 2026-11-03: disahkan** oleh pemilik produk. Alasan: mengikuti konvensi tanda `balance_amount` yang ditulis `StockEntryService`. Verifikasi terhadap data staging: **terkonfirmasi sebagian (2026-11-03):** sesuai untuk akun ber-`balance_type` debit yang ditulis `StockEntryService` (5110, 1241); akun ber-`balance_type` kredit tidak punya cache di staging, sehingga belum teruji data. Fakta dari CSV baseline: 5110 `balance_amount` −11.341.940.000 = net (`difference` 0); 1241 cache 11.341.940.000.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| A (dipilih, disahkan 2026-11-03): rumus baru, mengikuti tanda `balance_amount` yang ditulis kode saat ini. B (tidak dipilih): rumus awal, arah `net` menurut `balance_type`. | A (rumus yang dikunci `design.md` dari kode saat ini); verifikasi staging: terkonfirmasi sebagian (2026-11-03) | Pemilik produk | DECIDED (disahkan 2026-11-03) | 2026-11-03 (perubahan spec 2026-11-01) |

**Sumber:** `.kiro/specs/finance-p0-foundation-audit/requirements.md` (Requirement 3.2, 3.5), `design.md` (bagian 4), `tasks.md` (Task 3.1).

### DV-B — Cakupan characterization test Task 5.3, 5.4, 5.6 (Requirement 4.1–4.2)

**Konteks.** Requirement 4 meminta characterization test untuk setiap titik posting, termasuk jalur stok/SRNB, retur, dan aset. Tiga task dipersempit ke batas event dan listener asli, bukan jalur service penuh, karena nilai yang diuji berasal dari valuasi stok (SLE) untuk Task 5.3 dan 5.4, serta dari dokumen penyesuaian dan nilai buku aset untuk Task 5.6. Valuasi stok berada di luar refactor posting:

- **Task 5.3** (Purchase Invoice cabang stok/SRNB): nilai `totalStockGL` berasal dari valuasi SLE. Cakupan valuasinya sudah ada di `PurchaseInvoicePendingSlesFifoOrderTest`.
- **Task 5.4** (Purchase Receipt dan Delivery Note): `totalRatesForGL` dan `totalPicked` adalah keluaran valuasi stok. Jalur rental Delivery Note tidak dibuat di task ini; posting rental ada di `PostAssetDisposalGainLoss` (Task 5.6).
- **Task 5.6** (Asset): penyesuaian nilai dan disposal diuji di batas event dan listener asli. Depresiasi dan scrap tetap lewat jalur penuh.

**Temuan terkait (belum dikonfirmasi sebagai F-xx, tidak diperbaiki, Requirement 5.7):**

- Task 5.3: `onApproved` tanpa PO gagal dengan `TypeError`, karena event rekalkulasi PO membutuhkan PO non-null.
- Task 5.6: tanda laba/rugi disposal tampak terbalik terhadap konvensi umum (lihat docblock test).

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| A (dipilih, disahkan 2026-11-03): cakupan dipersempit seperti sekarang, dengan batas yang dicatat di test. B (tidak dipilih): kembali ke cakupan Requirement 4.1–4.2 penuh (jalur service), dengan test tambahan pada task terkait. | Tidak ada rekomendasi tertulis di sumber; keputusan pemilik produk | Pemilik produk | DECIDED (disahkan 2026-11-03) | 2026-11-03 (perubahan task 2026-11-01) |

**Sumber:** `tasks.md` (catatan Task 5.3, 5.4, 5.6), `requirements.md` (Requirement 4.1–4.2, 5.7).

**Keputusan 2026-11-03: disahkan** oleh pemilik produk. Alasan: (a) Purchase Receipt, Delivery Note, dan cabang stok/SRNB Purchase Invoice: nilai debit/kredit berasal dari valuasi stok (SLE), yang berada di luar cakupan refactor posting. (b) Penyesuaian nilai aset: nilai berasal dari selisih dokumen penyesuaian (`difference_amount`, `PostValueAdjustmentEntry`). Disposal aset: nilai berasal dari harga jual proporsional dikurangi nilai buku proporsional (`bookValue()` di `app/Models/Asset/Asset.php`, dipakai oleh `app/Listeners/Asset/Rental/PostAssetDisposalGainLoss.php` baris 33–39). Jalur service Sales Invoice dan dokumen penyesuaian dikunci terpisah oleh characterization test Sales Invoice (`SalesInvoicePostingTest`) dan oleh test listener (`PostValueAdjustmentEntryTest`). Batas ini dicatat sebagai Requirement 4.6 di `requirements.md`.

### DV-C — Penanganan bug di luar opsi Requirement 7.3 (usulan)

**Konteks.** Requirement 7.3 meminta setiap bug terkonfirmasi dilengkapi usulan penanganan berupa "hotfix terpisah, Fase 1, atau Fase 2". Laporan audit (`finance-audit-report.md`) mengusulkan F-11 ditangani di Fase 4 (D-16 dan D-17, tipe kurs dan selisih kurs) dan bagian `balance_amount` dari F-04 di Fase 2 atau Fase 5 (FR-R2, `accounts.balance_amount` dipensiunkan sebagai sumber). Fase 5 berada di luar opsi Req 7.3.

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| A (dipilih, diterima 2026-11-03): terima, lalu Requirement 7.3 diubah menjadi "…atau fase terkait". B (tidak dipilih): tolak, dan pilih salah satu dari hotfix, Fase 1, atau Fase 2. | A, karena sejalan dengan PRD (D-16 dan D-17 di Fase 4; FR-R2 di Fase 5) | Pemilik produk | DECIDED (diterima 2026-11-03) | 2026-11-03 |

**Sumber:** `requirements.md` (Requirement 7.3); PRD Bagian 7 (D-16, D-17), Bagian 8.5 (FR-R2); `finance-audit-report.md` Bagian 3.1 (F-04), Bagian 3.3 (F-11).

**Keputusan 2026-11-03: diterima** oleh pemilik produk, sebagai bentuk usulan saja. Requirement 7.3 sudah diubah. Keputusan penanganan per bug (F-04, F-10, F-11, F-16, N-1 s.d. N-3) tetap MENUNGGU pemilik produk.

### DV-D — Auditor cakupan dokumen tidak mengenali status pasca-approve (usulan)

**Konteks.** Laporan audit (Bagian 3.13, N-9) menemukan bahwa `DocumentCoverageMatrix` menghitung dokumen `approved` dengan `whereJsonContains('status', 'approved')`. Padahal `onApproved` setiap service menimpa status menjadi `unpaid`, `returned`, `received`, `delivered`, `completed`, atau `paid`. Akibatnya Requirement 2.2 (menandai dokumen `approved` yang `GlPostingStatus`-nya bukan `posted`) tidak terpenuhi pada data nyata: `posting_not_posted` dan `posting_missing` bernilai 0 atas himpunan kosong, sehingga nol tidak menjadi bukti bahwa tidak ada posting `pending`, `failed`, atau hilang. Pengecualiannya `asset_depreciation_schedule`, yang tidak memiliki kolom status. Test auditor lulus karena fixture menyetel status `approved` secara manual. Dampaknya terbatas pada alat audit, bukan perilaku produksi; kolom `canceled*` tidak terdampak.

**Catatan fixture.** Fixture test Payment Entry (`makePaymentEntry`) memakai kas sebagai `paid_from`, yang tidak sesuai filter form. Akibatnya arah terbalik N-4 tidak terlihat di test (laporan audit Bagian 5.2 butir 7).

**Dibutuhkan sebelum:** Task 8 (checkpoint akhir Fase 0).

| Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal |
|---|---|---|---|---|
| (a) Perbaiki auditor di Fase 0 sebelum Task 8: hitung dokumen berstatus pasca-`onApproved` (`unpaid`, `partially_paid`, `paid`, `overdue`, `returned`, `received`, `delivered`, `completed`), atau dokumen yang memiliki `GlPostingStatus`/GL, lalu perbarui test auditor. Status pra-persetujuan (`submitted`, `need_approval`, `pending`, `waiting`) belum melewati `onApproved`, sehingga akan terhitung `posting_missing` palsu jika ikut dihitung. (b) Ubah teks Req 2.2 dan terima keterbatasan ini. | (a), karena auditor dipakai sebagai alat verifikasi Fase 1–2 | Pemilik produk | PENDING | 2026-11-03 |

**Sumber:** `finance-audit-report.md` Bagian 3.13 (N-9), Bagian 5.2 butir 7; `requirements.md` Req 2.2; `tasks.md` Task 2.3 dan 2.5.

## Pertanyaan Terbuka

| ID | Pertanyaan | Opsi | Rekomendasi | Pemilik keputusan | Status | Tanggal | Dibutuhkan sebelum |
|---|---|---|---|---|---|---|---|
| Q1 | Apakah GL sudah berisi data **produksi** nyata (hanya staging yang terlihat)? | — | — | Pemilik produk | Dijawab 2026-11-03: belum ada data sama sekali (GL produksi kosong) (versi spec: untuk sekarang staging saja) | 2026-11-03 | Fase 1 |
| Q2 | Siapa penanggung jawab akuntansi yang menyetujui kebijakan (D-11, D-12)? | — | — | Pemilik produk (PRD tidak merinci) | Terbuka | 2026-11-03 | Fase 0 |
| Q3 | Berapa developer yang tersedia, dan apakah ada tenggat bisnis (mis. audit atau pajak tertentu)? | — | — | Pemilik produk | Terbuka | 2026-11-03 | Fase 0 |
| Q4 | ~~Apakah multi-company direncanakan dalam 12 bulan (D-4)?~~ Dijawab: satu perusahaan (lihat D-4). | — | — | Pemilik produk | Dijawab | 2026-10-18 | — |
| Q5 | D-1: opsi A, B, atau C? | A, B, atau C (lihat D-1) | B (rekomendasi D-1) | Pemilik produk | Terbuka | 2026-11-03 | Fase 2 |
| Q6 | Format laporan resmi yang dibutuhkan (SAK/PSAK, format e-Faktur/SPT)? | — | — | Pemilik produk | Terbuka | 2026-11-03 | Fase 5 |
| Q7 | Apakah ada laporan keuangan eksternal yang saat ini dibuat manual di luar ERP dan harus direplikasi? | — | — | Pemilik produk | Terbuka | 2026-11-03 | Fase 5 |
| Q-P0-1 | Siapa yang menjalankan perintah audit (`finance:audit-gl`, `finance:snapshot-balances`) di staging dan produksi, lalu mengirim hasilnya? **Dijawab: pemilik produk menjalankan di staging; produksi tidak untuk sekarang. Task 6.5 selesai 2026-11-03 (lihat AP-1).** | — | — | Pemilik produk | Dijawab | 2026-11-03 | Task 6.5 (Fase 0) |

Keterangan: "—" berarti PRD atau spec tidak mencantumkan opsi atau rekomendasi tertulis.

**Sumber:** PRD Bagian 16 (Q1–Q7). Q-P0-1 dari `requirements.md` dan `design.md` (bukan PRD).

**Catatan Q1.** Q1 versi PRD (apakah GL sudah berisi data produksi nyata?) dijawab pemilik produk pada 2026-11-03: belum ada data sama sekali (GL produksi kosong). Konsekuensi (bukan keputusan baru): beban backfill produksi per 2026-11-03 nol (GL produksi kosong); estimasi backfill di laporan audit Bagian 4 berlaku untuk staging sebagai uji coba migrasi. Q1 versi spec (apakah audit boleh dijalankan pada DB produksi) dijawab 2026-11-03: untuk sekarang hanya staging. Persetujuan laporan versi PR #272/#273 tercatat (AP-1); apakah tambahan staging (angka dan N-4…N-9) memerlukan persetujuan ulang untuk Req 7.5 menunggu konfirmasi pemilik produk.

## Pertanyaan per Fase (Q-P1 s.d. Q-P6)

Dirangkum dari bagian "Pertanyaan yang Menunggu Konfirmasi" di akhir `requirements.md` tiap fase. Tidak ada sumber yang menyebut pertanyaan ini sudah terjawab, sehingga semuanya PENDING. Kolom "Dibutuhkan sebelum" diambil dari sumber: prasyarat `tasks.md` bila ada, atau Requirement yang disebut tabel pertanyaan. Bila sumber tidak merinci task, hal itu ditulis.

| ID | Pertanyaan | Fase | Dibutuhkan sebelum | Status | Tanggal |
|---|---|---|---|---|---|
| Q-P1-1 | Boleh membuat jendela pemeliharaan untuk `ALTER TABLE general_ledgers` di MySQL produksi? | 1 | Requirement 13 (task tidak dirinci) | PENDING | 2026-11-03 |
| Q-P1-2 | Penegakan periode diaktifkan kapan (setelah berapa periode terisi)? | 1 | Requirement 6.4 (task tidak dirinci) | PENDING | 2026-11-03 |
| Q-P2-1 | Siapa yang menyetujui perpindahan mode `on` per jenis dokumen? | 2 | Requirement 6.8, 7.2 (task tidak dirinci) | PENDING | 2026-11-03 |
| Q-P2-2 | Apakah COA saat ini sudah memisah akun PPN Masukan/Keluaran (seeder hanya memiliki `account_type = tax`)? Menentukan peta peran `tax_*` di profil default | 2 | Requirement 1; sebelum Fase 3 | PENDING | 2026-11-03 |
| Q-P2-3 | Apakah F-10 (Payment kumulatif) diperbaiki saat migrasi Payment atau sebagai hotfix terpisah? | 2 | Task 7.2 (`tasks.md`); Requirement 7 | PENDING | 2026-11-03 |
| Q-P2-4 | Daftar awal aturan akun bersyarat (barang non-stok, retur, kategori) disusun bersama akuntan saat `init-posting-profile` | 2 | Requirement 12.7 (task tidak dirinci) | PENDING | 2026-11-03 |
| Q-P2-5 | Perlakuan diskon pembelian untuk baris stok (net ke persediaan) dan non-stok (potongan pembelian) | 2 | Task 13 (GATED Q-P2-5); Requirement 14.3 | PENDING | 2026-11-03 |
| Q-P3-1 | Semantik `taxes.rate` di data produksi: apakah 11 dengan DPP 11/12 (≈10,08%), atau seharusnya 12? Apakah invoice historis bernilai benar? | 3 | Task 1.1 (`tasks.md`); Requirement 6.3; prasyarat fase (`tasks.md`) | PENDING | 2026-11-03 |
| Q-P3-2 | Apakah perusahaan PKP? Apakah PPN Masukan seluruhnya dapat dikreditkan? | 3 | Task 6 (`tasks.md`); Requirement 7.2, 7.9; prasyarat fase (`tasks.md`) | PENDING | 2026-11-03 |
| Q-P3-3 | Tanggal cutover pemisahan pajak per jenis dokumen (awal bulan/periode terbuka) | 3 | Requirement 7.5; prasyarat fase (`tasks.md`) | PENDING | 2026-11-03 |
| Q-P3-4 | Akun COA PPN Keluaran/Masukan/PPh yang akan dipakai (akuntan melengkapi COA) | 3 | Task 1.4 dan Task 6 (`tasks.md`); Requirement 7.7–7.8; prasyarat fase (`tasks.md`) | PENDING | 2026-11-03 |
| Q-P4-1 | Apakah transaksi tiga mata uang berbeda perlu didukung nanti? | 4 | Prasyarat fase (`tasks.md`); Requirement 7.7 | PENDING | 2026-11-03 |
| Q-P4-2 | Bagaimana pembayaran dalam mata uang asing diterima di bank (rekening valas atau dikonversi bank ke IDR)? Menentukan mata uang `payment_entries` | 4 | Prasyarat fase (`tasks.md`); Requirement 7.2, 11.2 | PENDING | 2026-11-03 |
| Q-P4-3 | Apakah uang muka dipakai sekarang (proses bisnis nyata)? Menentukan prioritas Requirement 5.8 | 4 | Requirement 5; prasyarat fase (`tasks.md`) | PENDING | 2026-11-03 |
| Q-P4-4 | F-10: apakah dikonfirmasi sebagai bug oleh Fase 0? Tentukan apakah hotfix terpisah lebih dulu | 4 | Prasyarat fase (`tasks.md`); Requirement 7.1 | PENDING | 2026-11-03 |
| Q-P5-1 | Aturan default jatuh tempo untuk invoice tanpa termin (tunai? 30 hari?) | 5 | Requirement 7.2; fallback `AgingBuilder` (`design.md`) | PENDING | 2026-11-03 |
| Q-P5-2 | Siapa pemakai laporan (hak akses cabang vs gabungan) dan apakah ada laporan eksternal yang saat ini dibuat manual dan harus direplikasi (Q7) | 5 | Requirement 11 (task tidak dirinci) | PENDING | 2026-11-03 |
| Q-P5-3 | Apakah akun HPP (`cost_of_goods_sold`, yang di seeder berada di bawah root `income`) harus ditampilkan sebagai beban pada Laba Rugi? | 5 | Task 1.2 (`tasks.md`); Requirement 4.1 | PENDING | 2026-11-03 |
| Q-P6-1 | Frekuensi revaluasi (bulanan/triwulan/tahunan) dan kurs closing mana yang dipakai (BI JISDOR, kurs pajak) | 6 | Task 6 (`tasks.md`); Requirement 4.3 | PENDING | 2026-11-03 |
| Q-P6-2 | Pos moneter lain yang perlu direvaluasi (mis. pinjaman valas, uang muka valas) | 6 | Requirement 4.2 (task tidak dirinci) | PENDING | 2026-11-03 |
| Q-P6-3 | Perlukah periode penyesuaian ke-13 untuk jurnal audit pasca-tutup? | 6 | Requirement 6 (task tidak dirinci) | PENDING | 2026-11-03 |

**Catatan jumlah.** Jumlah per fase: Fase 1 (2), Fase 2 (5), Fase 3 (4), Fase 4 (4), Fase 5 (3), Fase 6 (3), total 21. Fase 3 perlu perhatian: prasyarat `requirements.md` menyebut "Q-P3-1…3", sedangkan `tasks.md` menyebut "Q-P3-1…4" dan tabel memuat empat pertanyaan. Tabel diikuti, sehingga Q-P3-4 tetap dicantumkan.

**Catatan D-xx belum tercatat.** Tabel "Pertanyaan yang Menunggu Konfirmasi" di spec Fase 1–6 juga memuat keputusan D-xx berikut yang belum punya entri di log ini, dan tidak dimasukkan di sini karena di luar cakupan: D-3, D-13, D-14, D-15, D-16, D-17, D-18, D-19, D-20, D-21, D-22, D-23, D-24.

## Catatan Sumber

Butir berikut tidak ditemukan secara tertulis di sumber dan ditandai "—" atau "tidak ada" di atas:

- Opsi alternatif untuk D-4, D-25, dan D-26 (PRD hanya mencatat keputusan yang dipilih).
- Opsi alternatif untuk D-12, BR-2, BR-4, dan BR-5 (PRD hanya memuat satu usulan).
- Rekomendasi untuk D-11 (PRD meminta masukan akuntan).
- Pemilik keputusan untuk Q1–Q3, Q6, dan Q7 (PRD dan spec tidak merinci; ditulis sebagai pemilik produk).
- Task yang membutuhkan Q-P1-1, Q-P1-2, Q-P2-1, Q-P2-4, Q-P5-2, Q-P6-2, dan Q-P6-3 tidak dirinci di `tasks.md`.
