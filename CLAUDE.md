# Project Instructions

Laravel 12 + Inertia.js v2 + React 19 ERP application. See `CLAUDE.md` for full Laravel Boost guidelines.

## Terminal Shell

Semua terminal command harus Bash-compatible (`C:/Program Files/Git/usr/bin/bash.exe`). Jangan gunakan PowerShell/cmd.
Gunakan: `ls`, `cp`, `mv`, `rm`, `export VAR=value`, forward slashes di path.

## Development Commands

**Start dev environment** (recommended):

```bash
composer run dev
```

Runs: PHP server (port 8000) + queue worker + logs + Vite dev server concurrently.

**Simple dev** (server + Vite only):

```bash
composer run dev:simple
```

**Debug mode** (with Xdebug):

```bash
composer run dev:debug
```

**Frontend only**:

```bash
npm run dev
```

**Production build** (client + SSR):

```bash
npm run build
```

Runs both `vite build` and `vite build --ssr`.

## Code Quality

**Run before finalizing PHP changes**:

```bash
vendor/bin/pint --dirty --format agent
```

**Lint JavaScript/React**:

```bash
npm run lint          # Check only
npm run lint:fix      # Auto-fix
```

**Run tests** (focused):

```bash
php artisan test --compact --filter=testName
php artisan test --compact tests/Feature/ExampleTest.php
```

## Architecture Notes

**Inertia Pages**: `resources/js/Pages/` organized by domain (Auth, Dashboard, Finances, Inventory, Purchase, Sales, Services, Settings, Users).

**SSR**: Enabled. Entry points: `resources/js/app.jsx` (client), `resources/js/ssr.jsx` (server).

**Custom ESLint Rules**:

- `local/case-sensitive-import-paths` - Enforces exact file casing in imports (critical on case-sensitive systems)
- `local/no-unused-vars-fixer` - Auto-removes unused imports, prefixes unused vars with `_`

**Laravel 12 Structure**:

- Middleware: `bootstrap/app.php` (not `app/Http/Kernel.php`)
- Console: Commands auto-discovered in `app/Console/Commands/`
- Service Providers: `bootstrap/providers.php`

## Kiro Spec Workflow

When implementing features from `.kiro/specs/<name>/`:

1. **Read first**: `requirements.md` (behavior), `design.md` (architecture), `tasks.md` (checklist)
2. **Task states**: `[ ]` todo, `[~]` queued, `[-]` in progress, `[x]` done
3. **Work one task at a time**: Mark `[-]` when starting, implement, validate, mark `[x]` only if tests pass
4. **Checkpoints**: Stop and run full test suite when indicated
5. **Lint/Pint**: Run only after all tasks complete, not per-task
6. **Optional tasks**: Marked with `- [ ]* <id> ...` - ask user whether to include before starting

## Uji Visual Browser — Kredensial Login

Saat login ke app lokal (dev server) buat verifikasi browser, gunakan **admin/admin** (username/password). Akun ini (`test@example.com`, username `admin`) sudah di-set password `admin` secara permanen — **jangan pernah ganti password akun ini ke nilai lain**, walau lagi reset/seed data uji lain.

## Aturan Cabang (Branch)

Keputusan pemilik produk 12 Desember 2026 (final; berlaku untuk SEMUA model yang punya cabang, termasuk finance; menggantikan keputusan lama yang bertentangan). Jangan bertanya lagi soal ini; ikuti aturan ini untuk semua model ber-cabang.

<<<<<<< HEAD
1. **Daftar (index)**: (pengecualian: log berkas mengikuti izin membuka berkasnya untuk semua pengguna, termasuk cabang utama; spec `file-access`, 28 Desember 2026.) Selalu menurut cabang aktif; pengguna cabang utama (admin) melihat semua cabang yang ia punya. Log aktivitas (`/logs`) juga memakai aturan daftar ini (log dokumen cabang lain tidak tampil; rinciannya mengikuti aturan rincian di bawah: cabang yang boleh dipakai pengguna mendapat konfirmasi pindah cabang, cabang yang tidak boleh dijawab 404; `CommandBranchScope::constrainMorphed`, `BranchAccess::confirmLoggedDocumentBranch`, 18 Desember 2026; daftar cepat, kartu, dan grafik dashboard memakai penyaringan yang sama, 24 Desember 2026; log data anak tanpa cabang sendiri (persetujuan dan langkahnya, status posting GL, kartu stok, jadwal pembayaran, alokasi pembayaran) dinilai lewat dokumen induknya, `CommandBranchScope::CHILD_DOCUMENTS`; alokasi juga menuntut Payment Entry-nya terlihat, 23 Desember 2026; tugas perawatan aset dinilai lewat jadwal induknya, dan cabang jadwal perawatan = cabang asetnya (cabang lokasi; tanpa lokasi, cabang dokumen pembeliannya), 29 Desember 2026), begitu pula id dokumen contoh pada rincian pemeriksaan Tutup Periode (`PeriodCloseDetailScope`; hitungan pemeriksaan tetap semua cabang; yang terlihat tersaring hanya daftar datar id jurnal `legacy_unbalanced`, karena peta id bersarang `pending_documents` dan `unclassified_tax` memang tidak ditampilkan oleh `safeDetails`; jenis dokumen yang belum terdaftar dikosongkan). Lookup generik (`/model`, `/model/datatable`, `/model/select-data`) menolak model Log dengan 404. Lookup generik (`/model`) untuk ToDo memakai aturan daftar ini terhadap cabang dokumen rujukannya (27 Desember 2026). Pencarian command dan daftar "terakhir dibuka" memakai aturan daftar ini (`CommandBranchScope`): dokumen cabang lain tidak tampil (13 Desember 2026, lanjutan SEC-10).
2. **Rincian lewat tautan (GET/HEAD: show, edit, print, lihat)**: bila cabang dokumen sama dengan cabang aktif (atau pengguna cabang utama), buka langsung. Bila cabang dokumen berbeda dari cabang aktif tetapi boleh dipakai pengguna (afiliasi dan tidak nonaktif, `BranchAccess::canSwitchTo`), cabang aktif TIDAK berpindah otomatis: tampil halaman KONFIRMASI "Dokumen ini ada di cabang X. Pindah dari cabang Y ke cabang X untuk membukanya?" (tombol "Pindah dan buka" dan "Batal"). Berlaku sama untuk semua sumber tautan (surel web, aplikasi, bookmark, ketikan). Pengecualian: alamat berkas (`/files/{id}/*`) selalu 404 untuk cabang lain, tanpa halaman konfirmasi (keputusan pemilik produk 28 Desember 2026, spec `file-access`). Cabang di luar jangkauan, nonaktif, atau dokumen tanpa cabang (bagi pengguna berbatas; kecuali model yang menampilkannya di daftar, `branchFilterIncludesUnassigned`) dijawab 404 seragam tanpa nama cabang; halaman konfirmasi hanya menyebut cabang yang boleh dijangkau pengguna.
3. **Aksi yang mengubah data (POST/PUT/PATCH/DELETE)** tidak pernah memindahkan cabang: cabang aktif di sesi wajib sama dengan cabang dokumen (pengguna memindahkannya lewat halaman konfirmasi atau menu cabang); selain itu 404 seragam. Satu-satunya pengecualian: **pengguna cabang utama boleh mengubah dokumen cabang lain** tanpa berpindah cabang (keputusan pemilik produk 21 Desember 2026; `BranchAccess::assertDocumentsAccessible` melewatkan pengguna cabang utama). Untuk pengguna lain tidak ada pengecualian: dokumen turunan (SI/PI/PE/DN/PR) yang disimpan di cabang dokumen asalnya juga TIDAK memindahkan cabang aktif; pengguna hanya mendapat pemberitahuan "Dokumen disimpan di cabang X" dan membukanya lewat konfirmasi (keputusan pemilik produk 12 Desember 2026).
=======
1. **Daftar (index)**: selalu menurut cabang aktif; pengguna cabang utama (admin) melihat semua cabang yang ia punya. Log aktivitas (`/logs`) juga memakai aturan daftar ini (log dokumen cabang lain tidak tampil; rinciannya mengikuti aturan rincian di bawah: cabang yang boleh dipakai pengguna mendapat konfirmasi pindah cabang, cabang yang tidak boleh dijawab 404; `CommandBranchScope::constrainMorphed`, `BranchAccess::confirmLoggedDocumentBranch`, 18 Desember 2026; daftar cepat, kartu, dan grafik dashboard memakai penyaringan yang sama, 24 Desember 2026; log data anak tanpa cabang sendiri (persetujuan dan langkahnya, status posting GL, kartu stok, jadwal pembayaran, alokasi pembayaran) dinilai lewat dokumen induknya, `CommandBranchScope::CHILD_DOCUMENTS`; alokasi juga menuntut Payment Entry-nya terlihat, 23 Desember 2026; tugas perawatan aset dinilai lewat jadwal induknya, dan cabang jadwal perawatan = cabang asetnya (cabang lokasi; tanpa lokasi, cabang dokumen pembeliannya), 29 Desember 2026); servis perawatan, termasuk buatan jadwal, memakai cabang asetnya dengan aturan yang sama (29 Desember 2026), begitu pula id dokumen contoh pada rincian pemeriksaan Tutup Periode (`PeriodCloseDetailScope`; hitungan pemeriksaan tetap semua cabang; yang terlihat tersaring hanya daftar datar id jurnal `legacy_unbalanced`, karena peta id bersarang `pending_documents` dan `unclassified_tax` memang tidak ditampilkan oleh `safeDetails`; jenis dokumen yang belum terdaftar dikosongkan). Lookup generik (`/model`, `/model/datatable`, `/model/select-data`) menolak model Log dengan 404. Pencarian command dan daftar "terakhir dibuka" memakai aturan daftar ini (`CommandBranchScope`): dokumen cabang lain tidak tampil (13 Desember 2026, lanjutan SEC-10).
2. **Rincian lewat tautan (GET/HEAD: show, edit, print, lihat)**: bila cabang dokumen sama dengan cabang aktif (atau pengguna cabang utama), buka langsung. Bila cabang dokumen berbeda dari cabang aktif tetapi boleh dipakai pengguna (afiliasi dan tidak nonaktif, `BranchAccess::canSwitchTo`), cabang aktif TIDAK berpindah otomatis: tampil halaman KONFIRMASI "Dokumen ini ada di cabang X. Pindah dari cabang Y ke cabang X untuk membukanya?" (tombol "Pindah dan buka" dan "Batal"). Berlaku sama untuk semua sumber tautan (surel web, aplikasi, bookmark, ketikan). Cabang di luar jangkauan, nonaktif, atau dokumen tanpa cabang (bagi pengguna berbatas; kecuali model yang menampilkannya di daftar, `branchFilterIncludesUnassigned`) dijawab 404 seragam tanpa nama cabang; halaman konfirmasi hanya menyebut cabang yang boleh dijangkau pengguna.
3. **Aksi yang mengubah data (POST/PUT/PATCH/DELETE)** tidak pernah memindahkan cabang: cabang aktif di sesi wajib sama dengan cabang dokumen (pengguna memindahkannya lewat halaman konfirmasi atau menu cabang); selain itu 404 seragam. Satu-satunya pengecualian: **pengguna cabang utama boleh mengubah dokumen cabang lain** tanpa berpindah cabang (keputusan pemilik produk 21 Desember 2026; `BranchAccess::assertDocumentsAccessible` melewatkan pengguna cabang utama). Untuk pengguna lain tidak ada pengecualian: dokumen turunan (SI/PI/PE/DN/PR) yang disimpan di cabang dokumen asalnya juga TIDAK memindahkan cabang aktif; pengguna hanya mendapat pemberitahuan "Dokumen disimpan di cabang X" dan membukanya lewat konfirmasi (keputusan pemilik produk 12 Desember 2026). Isian Asset Movement: lokasi tujuan harus cabang yang boleh dipakai pengguna (`BranchAccess::canSwitchTo`; pengguna cabang utama bebas), selain itu 422 (keputusan pemilik produk 29 Desember 2026).
>>>>>>> test/e2e-browser-modules
4. **Perpindahan cabang selalu eksplisit** (keputusan pemilik produk 12 Desember 2026, "kasih konfirmasi saja ... user tidak langsung pindah branch tanpa disadari"): lewat menu cabang atau tombol "Pindah dan buka" pada halaman konfirmasi, yang memanggil `branch.switch` (PUT, CSRF seperti biasa) dengan tujuan pengalihan berupa path internal dokumen (`BranchAccess::internalRedirect`: tanpa skema, host, `//`, atau backslash, jadi tanpa open redirect). Hanya cabang yang lolos `canSwitchTo`; dicatat di log. Cabang dokumen dibaca dari tabel, bukan dari parameter yang bisa dipalsukan. Titik: `BranchAccess::confirmDocumentBranch` (dipicu `AppMiddleware`, sebelum route-model binding; halaman `Core/BranchConfirm`) dan `BranchAccess::assertDocumentsAccessible` (penjaga di `Controller`). Halaman konfirmasi adalah GET tanpa efek samping, jadi prefetch aman.
5. **Multi-tab (tab basi)**: halaman membawa cabang yang tampil saat dimuat (prop bersama `activeBranchId`); klien mengirimnya sebagai header `X-Branch-Id` pada setiap permintaan ubah data (satu titik: `resources/js/lib/branchHeader.js`). Server menolak dengan 409 dan pesan jelas bila header berbeda dengan cabang aktif sesi (`BranchAccess::rejectStaleBranchTab`); tanpa header (klien non-browser, tes lama) perilaku tetap memakai cabang sesi.
6. **Tidak ada perpindahan otomatis dari sumber mana pun, tanpa pengecualian** (menggantikan aturan `Sec-Fetch-Site`/cross-site dan perpindahan setelah simpan dokumen turunan): semua sumber tautan diperlakukan sama oleh halaman konfirmasi pada butir 2.
7. **Ticket Helpdesk dikecualikan** dari Aturan Cabang: lintas cabang, tanpa `HasBranch` (keputusan pemilik produk 12 Desember 2026).
8. **Cabang utama perusahaan tidak boleh dinonaktifkan** (keputusan pemilik produk 13 Desember 2026): ditolak di model `Branch` (422), checkbox nonaktif di form dinonaktifkan; cabang nonaktif juga tidak boleh menjadi cabang bawaan pengguna (`BranchAccess::canBeDefault`).
9. **Pengguna yang semua cabangnya nonaktif atau terhapus ditolak penuh di semua modul** (keputusan pemilik produk 13 Desember 2026, sisa SEC-19): pengguna yang punya afiliasi cabang tetapi tidak satu pun cabang PERUSAHAANNYA aktif (afiliasi hanya alamat pelanggan/pemasok tidak dihitung) mendapat halaman pemberitahuan "tidak ada cabang aktif, hubungi admin" (403 untuk permintaan non-halaman) untuk daftar, rincian, aksi ubah, lookup, dan dasbor (`BranchAccess::rejectWhenNoUsableBranch`, dipanggil `AppMiddleware` dan middleware `branch.active`). Login, keluar, profil sendiri, notifikasi, dan Ticket Helpdesk tetap bisa; pengguna cabang utama, pengguna dengan satu cabang aktif, dan pengguna tanpa afiliasi sama sekali tidak terpengaruh.
10. **ToDo pada dokumen mengikuti cabang dokumennya** (keputusan pemilik produk 26 Desember 2026), juga bagi penerima tugasnya: daftar, rincian (konfirmasi pindah), dan semua aksi per ToDo memakai aturan dokumen rujukannya (`TodoController::guardReferenceBranch`, spec `todo-feature` 6.4).
11. **Lookup `Stock` dan `StockLedgerEntry` disaring menurut cabang gudangnya** (26 Desember 2026; `LookupParentScope`), dan kolom yang tidak boleh dilihat tidak boleh dipakai menyaring, mencari, atau mengurutkan di lookup umum (`LookupFilterGate`, spec `linkmodel-column-security` 6.4). Kolom baru yang disaring form lewat `filters` perlu `linkable`, `valueTrans`, atau tipe penyaring (relasi, id, tanggal, ya/tidak, status).

## Verifikasi Sebelum Klaim Teknis

Jangan berasumsi atau menjawab pertanyaan arsitektur/desain (misalnya "kenapa X begini" atau "apakah Y akan konflik dengan Z") dari ingatan umum. Telusuri implementasi konkret dan pola serupa di codebase sebelum menyampaikan fakta. Jika masih ambigu, jelaskan ketidakpastian dan konfirmasikan kepada user.

# Spec-Driven Development Workflow

## Evaluasi Request

- Bug fix sederhana (1–3 file), perubahan kecil, refactor minor, dan pertanyaan kode dapat langsung dikerjakan tanpa spec.
- Fitur baru, perubahan arsitektur, integrasi API baru, perubahan 4+ file, dan bug kompleks memerlukan spec; tanyakan sebelum memulai workflow spec.
- Untuk kasus abu-abu, tawarkan pilihan langsung dikerjakan atau dibuatkan spec.

## Struktur Spec

Semua spec berada di `.kiro/specs/<nama-spec>/` dan dapat memuat `.config.kiro` (metadata JSON), `requirements.md`, `design.md`, dan `tasks.md`.

```json
{
  "specId": "<uuid>",
  "workflowType": "requirements-first | design-first",
  "specType": "feature | bugfix",
  "description": "..."
}
```

## Workflow Spec

Tentukan tipe (`feature`/`bugfix`), nama kebab-case, dan alur sebelum menulis spec.

- Requirement-first: requirements → design → tasks
- Design-first: design → requirements → tasks
- Command yang tersedia: `/spec`, `/spec-read`, `/spec-req`, `/spec-design`, `/spec-task`, `/spec-list`, `/spec-status`
- Command yang tersedia: `/spec`, `/spec-read`, `/spec-req`, `/spec-design`, `/spec-task`, `/spec-list`, `/spec-status`

## Aturan Implementasi Spec

- Baca `requirements.md`, `design.md`, dan `tasks.md` sebelum coding jika tersedia.
- Kerjakan satu task pada satu waktu; tandai `[-]` saat mulai dan `[x]` hanya setelah implementasi serta validasi berhasil.
- Jangan mengerjakan di luar task aktif. Catat file yang berubah saat task selesai.
- Saat checkpoint, hentikan progres dan jalankan validasi yang diminta sebelum lanjut.
- Lakukan lint/Pint setelah seluruh task selesai jika workflow spec project mensyaratkannya.
- Task opsional bertanda `- [ ]*` perlu dikonfirmasi cakupannya sebelum dikerjakan.
- Masukkan ide baru ke spec sebelum memperluas scope.

## Git Worktree

Saat menggunakan git worktree (via `EnterWorktree` atau manual), wajib pastikan branch sumber sudah up-to-date dari remote yang benar sebelum membuat worktree. Jangan melakukan fetch/pull tanpa memastikan branch dan remote yang dituju sesuai konteks task.

```bash
git fetch origin
git pull origin <nama-branch>
```

Melewati langkah ini dapat membuat worktree berasal dari commit lama sehingga push ditolak (non-fast-forward) dan rebase menghasilkan konflik.

## CI/CD — Skip Deploy Otomatis saat Merge PR

Workflow [`deploy-cpanel.yml`](.github/workflows/deploy-cpanel.yml) auto-deploy ke staging setiap PR yang di-merge ke branch `dev-1`. Untuk menunda deploy PR tertentu, tambahkan label **`skip-deploy`** (case-sensitive) sebelum merge; periksa kondisi workflow sebelum mengandalkan perilaku ini.

Saat user meminta membuat atau mengubah PR dengan skip deploy, gunakan `gh pr create ... --label skip-deploy` atau `gh pr edit <PR> --add-label skip-deploy`.

## Struktur Folder `{Domain}/{Feature}` (lintas layer)

Berlaku pada seluruh layer aplikasi, termasuk `Services`, `Models`, `Jobs`, `Events`, `Listeners`, dan `Controllers`. Gunakan folder `{Domain}/{Feature}` saat fitur terdiri dari beberapa file terkait atau diperkirakan akan berkembang menjadi beberapa file; file tunggal yang berdiri sendiri dapat tetap berada langsung di folder domain. File yang saling berhubungan tidak wajib berada di feature folder yang sama; nilai kebutuhan pengelompokan per file berdasarkan tanggung jawab dan kemungkinan pertumbuhannya.

Domain yang umum: `Core`, `Sales`, `Purchase`, `Inventory`, `Finances`, `Service`, `Helpdesk`, `User`, dan `Migration`.

Kapan folder `{Feature}` di-nested ditentukan oleh jumlah file terkait dan prediksi pertumbuhannya:

- Fitur satu file dapat tetap flat di `{Domain}/NamaFile.php`.
- Fitur dengan beberapa file terkait menggunakan `{Domain}/{Feature}/`.
- Nested folder boleh dibuat sejak file pertama jika fitur diperkirakan segera membutuhkan file pendamping.
- Event, listener, job, dan service yang berhubungan tidak wajib berada di feature folder yang sama; evaluasi tiap file berdasarkan tanggung jawabnya sendiri.

## Testing Frontend (Vitest)

Detail lengkap tersedia di [`docs/frontend.md#testing`](docs/frontend.md#testing). Aturan ringkas:

- Letakkan test berdekatan dengan source, bukan di folder `__tests__`.
- Utamakan unit test fungsi murni (`.test.js`, environment `node`).
- Untuk interaksi UI, gunakan React Testing Library dengan suffix `.rtl.test.jsx` agar masuk project `jsdom` di `vitest.config.js`; render komponen sungguhan dan gunakan query berbasis role bila sesuai.
- Hindari source-assertion test berbasis regex untuk komponen baru; gunakan hanya ketika perilaku sulit diuji dengan render.
- Penamaan `.rtl.test.jsx` wajib untuk test yang me-render komponen karena `vitest.config.js` memakai `test.projects` untuk memilih environment `jsdom`.
- Pada property-based test `fast-check`, pastikan precondition `fc.pre()`/`.filter()` sama persis dengan validasi source.
- Workflow `.github/workflows/tests.yml` menjalankan backend dan frontend test; periksa workflow aktual jika detail CI berubah.

## graphify

Project ini memiliki knowledge graph di `graphify-out/`.

- Untuk pertanyaan tentang codebase, gunakan `graphify query "<pertanyaan>"` jika `graphify-out/graph.json` tersedia; gunakan `graphify path` untuk relasi dan `graphify explain` untuk konsep tertentu.
- Jika `graphify-out/wiki/index.md` tersedia, gunakan sebagai navigasi umum.
- Baca `graphify-out/GRAPH_REPORT.md` untuk tinjauan arsitektur luas atau jika query/path/explain tidak cukup.
- Setelah mengubah kode, jalankan `graphify update .` untuk memperbarui graph bila tool tersedia.

## Terminal Shell

Git Bash on Windows: `C:/Program Files/Git/usr/bin/bash.exe`

Use Bash commands: `ls`, `cp`, `mv`, `rm`, `export VAR=value`
NOT PowerShell: `dir`, `Copy-Item`, `Move-Item`, `Remove-Item`, `$env:VAR="value"`

## Terminal Shell

Git Bash on Windows: `C:/Program Files/Git/usr/bin/bash.exe`

Use Bash commands: `ls`, `cp`, `mv`, `rm`, `export VAR=value`
NOT PowerShell: `dir`, `Copy-Item`, `Move-Item`, `Remove-Item`, `$env:VAR="value"`

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.4
- inertiajs/inertia-laravel (INERTIA_LARAVEL) - v3
- laravel/breeze (BREEZE) - v2
- laravel/framework (LARAVEL) - v12
- laravel/prompts (PROMPTS) - v0
- laravel/sanctum (SANCTUM) - v4
- laravel/socialite (SOCIALITE) - v5
- tightenco/ziggy (ZIGGY) - v2
- larastan/larastan (LARASTAN) - v3
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- laravel/pail (PAIL) - v1
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- phpunit/phpunit (PHPUNIT) - v11
- @inertiajs/react (INERTIA_REACT) - v3
- @laravel/echo-react (ECHO_REACT) - v2
- eslint (ESLINT) - v9
- laravel-echo (ECHO) - v2
- prettier (PRETTIER) - v3
- react (REACT) - v19
- tailwindcss (TAILWINDCSS) - v4

## Skills Activation

This project has domain-specific skills available. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

- `laravel-best-practices` — Apply this skill whenever writing, reviewing, or refactoring Laravel PHP code. This includes creating or modifying controllers, models, migrations, form requests, policies, jobs, scheduled commands, service classes, and Eloquent queries. Triggers for N+1 and query performance issues, caching strategies, authorization and security patterns, validation, error handling, queue and job configuration, route definitions, and architectural decisions. Also use for Laravel code reviews and refactoring existing Laravel code to follow best practices. Covers any task involving Laravel backend PHP code patterns.
- `socialite-development` — Manages OAuth social authentication with Laravel Socialite. Activate when adding social login providers; configuring OAuth redirect/callback flows; retrieving authenticated user details; customizing scopes or parameters; setting up community providers; testing with Socialite fakes; or when the user mentions social login, OAuth, Socialite, or third-party authentication.
- `inertia-react-development` — Develops Inertia.js v3 React client-side applications. Activates when creating React pages, forms, or navigation; using <Link>, <Form>, useForm, useHttp, setLayoutProps, or router; working with deferred props, prefetching, optimistic updates, instant visits, or polling; or when user mentions React with Inertia, React pages, React forms, or React navigation.
- `echo-react-development` — Develops real-time broadcasting in React applications with Laravel Echo. Activates when configuring Echo in React (configureEcho); using hooks (useEcho, useEchoPublic, useEchoPresence, useEchoModel, useEchoNotification, useConnectionStatus); listening for broadcast events in React components; implementing client events (whisper) in React; or when the user mentions Echo with React, real-time React hooks, or broadcasting in React components.
- `echo-development` — Develops real-time broadcasting with Laravel Echo. Activates when setting up broadcasting (Reverb, Pusher, Ably); creating ShouldBroadcast events; defining broadcast channels (public, private, presence, encrypted); authorizing channels; configuring Echo; listening for events; implementing client events (whisper); setting up model broadcasting; broadcasting notifications; or when the user mentions broadcasting, Echo, WebSockets, real-time events, Reverb, or presence channels.
- `tailwindcss-development` — Always invoke when the user's message includes 'tailwind' in any form. Also invoke for: building responsive grid layouts (multi-column card grids, product grids), flex/grid page structures (dashboards with sidebars, fixed topbars, mobile-toggle navs), styling UI components (cards, tables, navbars, pricing sections, forms, inputs, badges), adding dark mode variants, fixing spacing or typography, and Tailwind v3/v4 work. The core use case: writing or fixing Tailwind utility classes in HTML templates (Blade, JSX, Vue). Skip for backend PHP logic, database queries, API routes, JavaScript with no HTML/CSS component, CSS file audits, build tool configuration, and vanilla CSS.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.
- To check environment variables, read the `.env` file directly.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/Pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-react-development` when working with Inertia client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== laravel/v12 rules ===

# Laravel 12

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- Since Laravel 11, Laravel has a new streamlined file structure which this project uses.

## Laravel 12 Structure

- In Laravel 12, middleware are no longer registered in `app\Http/Kernel.php`.
- Middleware are configured declaratively in `bootstrap/app.php` using `Application::configure()->withMiddleware()`.
- `bootstrap/app.php` is the file to register middleware, exceptions, and routing files.
- `bootstrap/providers.php` contains application specific service providers.
- The `app\Console/Kernel.php` file no longer exists; use `bootstrap/app.php` or `routes/console.php` for console configuration.
- Console commands in `app\Console/Commands/` are automatically available and do not require manual registration.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 12 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit {name}` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).

=== inertia-react/core rules ===

# Inertia + React

- IMPORTANT: Activate `inertia-react-development` when working with Inertia React client-side patterns.

</laravel-boost-guidelines>
