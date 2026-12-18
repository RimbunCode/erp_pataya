# Artisan Commands

> Referensi semua custom Artisan commands dan scheduled tasks.

## Daftar Isi

- [Custom Commands](#custom-commands)
  - [make:feature](#makefeature)
  - [commands:index](#commandsindex)
  - [have-transactions:sync](#have-transactionssync)
  - [users:set-password](#usersset-password)
  - [deploy:is-fresh-database](#deployis-fresh-database)
  - [finance:normalize-tax-invoice-serials](#financenormalize-tax-invoice-serials)
  - [make:migrator](#makemigrator)
  - [run-legacy-migration](#run-legacy-migration)
- [Scheduled Commands](#scheduled-commands)
- [Commands Bawaan Laravel yang Sering Dipakai](#commands-bawaan-laravel-yang-sering-dipakai)

---

## Custom Commands

### make:feature

**File:** `app/Console/Commands/Feature.php`

**Signature:**
```
php artisan make:feature {name} {--M|module=} {--S|service} {--F|force}
```

**Deskripsi:** Generator scaffolding untuk membuat semua file yang diperlukan untuk sebuah feature/module sekaligus.

**Arguments & Options:**

| Argument/Option | Tipe | Deskripsi |
|---|---|---|
| `name` | argument | Nama feature/class dasar (mis. `Item`, `SalesOrder`) |
| `--module` / `-M` | option (wajib) | Nama module (mis. `Inventory`, `Sales`) |
| `--service` / `-S` | flag | Generate juga Service class |
| `--force` / `-F` | flag | Overwrite file yang sudah ada |

**File yang di-generate:**

| File | Path |
|---|---|
| Model + Migration | `app/Models/{Module}/{Name}.php` + `database/migrations/...` |
| Controller (resource) | `app/Http/Controllers/{Module}/{Name}Controller.php` |
| FormRequest | `app/Http/Requests/{Module}/{Name}Request.php` |
| Service (opsional) | `app/Services/{Module}/{Name}Service.php` |

**Contoh Penggunaan:**

```bash
# Buat Item di modul Inventory (tanpa service)
php artisan make:feature Item --module=Inventory

# Buat SalesOrder di modul Sales dengan service
php artisan make:feature SalesOrder --module=Sales --service

# Singkat
php artisan make:feature Item -M Inventory -S

# Overwrite file yang ada
php artisan make:feature Item -M Inventory --force
```

**Output:**
```
INFO  Model [app/Models/Inventory/Item.php] created successfully.
INFO  Migration [database/migrations/..._create_items_table.php] created successfully.
INFO  Controller [app/Http/Controllers/Inventory/ItemController.php] created successfully.
INFO  Request [app/Http/Requests/Inventory/ItemRequest.php] created successfully.
INFO  Class [app/Services/Inventory/ItemService.php] created successfully.
✅ Selesai. Files utama sudah dibuat.
```

**Catatan:**
- Setelah generate, tambahkan trait `DataTable`, `HasUlids`, `SoftDeletes` ke model secara manual
- Tambahkan route `Route::resourceDetail(...)` di `routes/web.php`
- Buat file lang di `lang/en/{module}/{entity}.php` dan `lang/id/{module}/{entity}.php`
- Jalankan `php artisan migrate` setelah membuat migration

---

### commands:index

**File:** `app/Console/Commands/CommandsIndexCommand.php`

**Signature:**
```
php artisan commands:index {--rebuild}
```

**Deskripsi:** Build atau rebuild search index untuk Command Palette (navigasi + record search).

**Options:**

| Option | Deskripsi |
|---|---|
| `--rebuild` | Full rebuild — hapus semua dan buat ulang dari awal |

**Kapan Dijalankan:**
- Otomatis setiap hari pukul 01:20 (scheduled)
- Manual setelah menambahkan model baru atau mengubah label dokumen
- Manual setelah seed data awal

**Contoh:**

```bash
# Incremental update (hanya yang baru/berubah)
php artisan commands:index

# Full rebuild (setelah major changes)
php artisan commands:index --rebuild
```

**Output:**
```
Mode: FULL REBUILD
+------------+-------+
| Type       | Count |
+------------+-------+
| Navigation | 45    |
| Records    | 1203  |
| Total      | 1248  |
+------------+-------+
```

---

### have-transactions:sync

**File:** `app/Console/Commands/HaveTransactionsSyncCommand.php`

**Signature:**
```
php artisan have-transactions:sync {--dry-run} {--only=} {--chunk=1000}
```

**Deskripsi:** Sinkronisasi kolom `have_transactions` di semua tabel. Kolom ini menandai apakah record memiliki relasi aktif (digunakan untuk proteksi delete data yang sedang dipakai).

**Options:**

| Option | Default | Deskripsi |
|---|---|---|
| `--dry-run` | false | Simulasi tanpa mengubah data |
| `--only` | — | Batasi ke model class atau nama tabel tertentu |
| `--chunk` | 1000 | Jumlah baris per chunk |

**Kapan Dijalankan:**
- Otomatis setiap hari pukul 01:00 (scheduled)
- Manual setelah data migration atau import massal
- Manual jika ada inkonsistensi data `have_transactions`

**Contoh:**

```bash
# Dry run untuk preview perubahan
php artisan have-transactions:sync --dry-run

# Sync hanya tabel items
php artisan have-transactions:sync --only=items

# Sync hanya model tertentu
php artisan have-transactions:sync --only="App\\Models\\Inventory\\Item"

# Chunk lebih kecil untuk server dengan memori terbatas
php artisan have-transactions:sync --chunk=500
```

**Output:**
```
Mode: APPLY
Target tables: items, categories, units, ...
Scanned tables: 24
References detected: 1847

+------------+-------+--------+
| Table      | Reset | Marked |
+------------+-------+--------+
| items      | 150   | 89     |
| categories | 30    | 18     |
+------------+-------+--------+
```

---

### users:set-password

**File:** `app/Console/Commands/User/SetUserPasswordCommand.php`

Mengatur sandi pengguna dari terminal server. Dipakai operator setelah deploy pertama bila akun `admin` dibuat dengan
sandi acak (env `ADMIN_INITIAL_PASSWORD` kosong): seeder tidak pernah mencetak sandi ke log.

```
php artisan users:set-password {username=admin} {--generate}
```

- Tanpa opsi: sandi dibaca lewat prompt tersembunyi (minimal 12 karakter, dengan konfirmasi). Butuh terminal interaktif.
- Sandi harus lolos `Password::min(12)`; sesi aktif pengguna dicabut hanya untuk driver sesi `database` (driver file/redis tidak; aplikasi tidak memakai token Sanctum), dan perubahan dicatat di log tanpa nilai sandi.
- `--generate`: membuat sandi acak dan menampilkannya sekali di terminal itu. Jangan dijalankan dari pipeline CI karena keluarannya tercatat.

### deploy:is-fresh-database

**File:** `app/Console/Commands/Core/IsFreshDatabaseCommand.php`

Dipakai skrip deploy setelah `migrate`. Kode keluar `0` bila tabel `users` belum ada atau tidak berisi baris apa pun
(termasuk yang terhapus lunak), `1` bila database sudah dipakai. Menjadi SATU-SATUNYA penentu seed penuh di skrip deploy
(symlink `current` tidak ikut menentukan, hanya untuk rollback). Bila command gagal atau melempar galat (kode keluar bukan 0),
skrip jatuh ke jalur aman tanpa seed penuh.

---

### finance:normalize-tax-invoice-serials

**File:** `app/Console/Commands/Finances/NormalizeTaxInvoiceSerialsCommand.php` (logika di `app/Services/Finances/TaxInvoice/TaxInvoiceSerialNormalizer.php`)

**Signature:**
```
php artisan finance:normalize-tax-invoice-serials {--dry-run} {--force}
```

Perintah satu kali (keputusan pemilik produk 18 Desember 2026): merapikan nomor Faktur Pajak lama yang tersimpan dengan titik, strip, atau spasi menjadi angka saja, sama dengan hasil `TaxInvoiceRules::normalizeSerial`. Mencakup `sales_invoices.tax_invoice_serial_number`, `sales_invoice_tax_invoices.serial_number`, dan `purchase_invoices.tax_invoice_serial_number`.

- Bawaan (tanpa `--force`, atau dengan `--dry-run`) hanya melaporkan jumlah yang akan dirapikan; `--force` menulis.
- Idempoten: nomor yang sudah angka saja tidak disentuh, jadi aman dijalankan ulang.
- Baris yang bila dirapikan bentrok dengan nomor lain (dokumen lain, atau baris lain pada tabel yang sama) TIDAK diubah dan dilaporkan satu per satu; tidak ada nomor yang ditimpa. Nomor tanpa satu pun angka juga dilewati dan dilaporkan.
- Hanya titik, strip, dan spasi yang dibuang. Nomor yang berisi karakter lain (mis. huruf) dilewati dan dilaporkan, tidak dibuang diam-diam.
- Seluruh penulisan berjalan dalam satu transaksi. Bila ada nomor yang diterbitkan di sela analisis dan penulisan (pelanggaran kunci unik), transaksi dibatalkan, tidak ada yang tertulis, dan perintah mencetak pesan agar diulang (kode keluar tetap sukses supaya deploy tidak terhenti).
- Ditulis lewat query builder (tanpa event model dan tanpa mengubah `updated_at`). Disarankan menjalankan tanpa `--force` lebih dulu, memeriksa daftar bentrok, lalu menjalankan dengan `--force`.

---

### make:migrator

**File:** `app/Console/Commands/MakeMigratorCommand.php`

**Signature:**
```
php artisan make:migrator {name}
```

**Deskripsi:** Membuat file migrator untuk migrasi legacy database.

**Kapan Dipakai:** Saat perlu migrasi data dari sistem lama ke ERP baru.

---

### run-legacy-migration

**File:** `app/Console/Commands/RunLegacyMigrationCommand.php`

**Signature:**
```
php artisan erp:migrate-legacy {--step=}
```

**Deskripsi:** Master runner yang menjalankan seluruh migrator legacy database secara terpusat dan berurutan (Master data dulu, baru data turunan/transaksi). Digunakan untuk one-time data migration dari sistem lama ke ERP baru. Lihat detail strategi lengkap: [Planning Migrator](planning-migrator-from-old-database.md).

**Options:**

| Option | Tipe | Deskripsi |
|---|---|---|
| `--step` | option | Jalankan **satu migrator saja** pada index tertentu di array `$migrators` (mulai dari `0`). Harus berupa angka non-negatif — jika tidak, command gagal dengan pesan error. Jika index tidak ada di array, command gagal. |

**Migrator yang aktif terdaftar (Tahap 0 — Master Data Utama):**

| Index | Migrator |
|---|---|
| 0 | `UserMigrator` |
| 1 | `RoleMigrator` |
| 2 | `RolePermissionMigrator` |
| 3 | `UserRoleMigrator` |
| 4 | `UnitMigrator` |
| 5 | `CategoryMigrator` |
| 6 | `WarehouseMigrator` |
| 7 | `CustomerMigrator` |
| 8 | `SupplierMigrator` |
| 9 | `ItemMigrator` |

> **Roadmap Tahap 1-5** (Master Data Turunan, Transaksi Header+Item, Replay Approval, Generate Invoice, Koneksi Antar Dokumen) — migrator-migratornya **belum ditulis**, hanya ter-comment sebagai rencana di `$migrators`. Lihat status detail & koreksi terbaru: [Planning Migrator · Koreksi Status](planning-migrator-from-old-database.md#koreksi-status-migrator-25-juli-2026).

**Kapan Dijalankan:**
- Manual, satu kali, saat proses migrasi data dari sistem lama ke ERP baru.
- Gunakan `--step=N` untuk menguji satu migrator saja sebelum menjalankan seluruh rangkaian — terutama berguna saat menambah migrator baru atau debug kegagalan migrasi.
- Jika migrator gagal di tengah proses (mis. karena chunk besar), migrator yang sama bisa dijalankan ulang — proses lanjut otomatis dari checkpoint terakhir (`migration_checkpoints`), bukan dari awal.

**Contoh Penggunaan:**

```bash
# Jalankan seluruh migrator terdaftar secara berurutan
php artisan erp:migrate-legacy

# Uji satu migrator saja (index 0 = UserMigrator)
php artisan erp:migrate-legacy --step=0

# Uji migrator RolePermission saja (index 2)
php artisan erp:migrate-legacy --step=2
```

**Output:**
```
Memulai proses migrasi data legacy...
Total skenario migrasi: 10

[1/10] Menyiapkan: App\Services\Migration\Migrators\User\Authentication\UserMigrator...
Selesai: App\Services\Migration\Migrators\User\Authentication\UserMigrator

[2/10] Menyiapkan: App\Services\Migration\Migrators\User\Roles\RoleMigrator...
Selesai: App\Services\Migration\Migrators\User\Roles\RoleMigrator

...

Semua proses migrasi selesai!
```

---

## Scheduled Commands

Didefinisikan di `routes/console.php`:

```php
Schedule::command('have-transactions:sync')
    ->dailyAt('01:00')
    ->withoutOverlapping();

Schedule::command('commands:index --rebuild')
    ->dailyAt('01:20')
    ->withoutOverlapping();
```

| Command | Jadwal | Fungsi |
|---|---|---|
| `have-transactions:sync` | Setiap hari pukul 01:00 | Sinkronisasi `have_transactions` di semua model |
| `commands:index --rebuild` | Setiap hari pukul 01:20 | Rebuild Command Palette search index |

**Catatan:** Queue worker (`php artisan queue:listen`) dijalankan sebagai proses terpisah dan harus aktif agar scheduled jobs berjalan.

---

## Commands Bawaan Laravel yang Sering Dipakai

```bash
# Jalankan semua dev services sekaligus (rekomendasi)
composer run dev

# Jalankan dev (hanya server + vite)
composer run dev:simple

# Jalankan dev dengan Xdebug
composer run dev:debug

# Run test
php artisan test --compact

# Run test dengan filter
php artisan test --compact --filter=SalesOrderTest

# Lihat semua routes
php artisan route:list --except-vendor

# Lihat routes modul tertentu
php artisan route:list --path=salesOrders

# Jalankan migration
php artisan migrate

# Rollback migration
php artisan migrate:rollback

# Seed database. Skrip deploy menjalankannya penuh hanya bila `deploy:is-fresh-database` sukses (database
# tanpa pengguna); deploy berikutnya menjalankan daftar seeder per kelas yang "buat bila belum ada"
# (tidak menimpa data yang diubah admin), kecuali CountrySeeder (manual). Sandi awal admin non-lokal: env
# ADMIN_INITIAL_PASSWORD (min. 12 karakter) di .env server, atau acak lalu `php artisan users:set-password admin`.
# Rincian: docs/prd/finance-decision-log.md bagian pengetatan akses 17 Desember 2026.
php artisan db:seed

# Clear semua cache
php artisan optimize:clear

# Generate permission (setelah tambah model baru)
php artisan tinker --execute 'App\Models\Inventory\Item::initPermissions();'

# Lihat konfigurasi
php artisan config:show app
php artisan config:show database.default

# Format PHP dengan Pint
./vendor/bin/pint --dirty

# Generate TypeScript types dari FormRequest (via laravel-zodgen)
npm run zodgen
```

---

## Dev Logs

**File:** `app/Console/Commands/DevLogs.php`

Command `php artisan dev:logs` dijalankan otomatis oleh `composer run dev`. Menampilkan log aplikasi di terminal dengan format yang lebih readable selama development.

---

*Lihat juga: [Arsitektur](architecture.md) | [Routes](routes.md)*
