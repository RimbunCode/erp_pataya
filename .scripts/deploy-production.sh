#!/bin/bash
set -e

DOMAIN=https://erp.ptpsn.co.id

# Get the directory where the script is located and its parent (Project Root)
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BASE_DIR="$(dirname "$SCRIPT_DIR")"
DIR=$BASE_DIR/production
TEMP=$BASE_DIR/tmp
RELEASES=$DIR/releases
CURRENT=$DIR/current
SHARED=$DIR/shared

# 0. Cegah dua deploy lingkungan yang sama berjalan bersamaan (seeder "buat bila belum ada" tanpa unique index bisa
# menghasilkan duplikat bila berbarengan). Dilewati (dengan peringatan) bila flock tidak tersedia. fd 9 diwarisi proses anak;
# aman selama skrip tidak meluncurkan proses latar berumur panjang (kunci dilepas otomatis saat skrip keluar).
if command -v flock > /dev/null 2>&1; then
  mkdir -p "$DIR"
  exec 9> "$DIR/.deploy.lock"
  if ! flock -n 9; then
    echo "❌ Deploy lain sedang berjalan, dibatalkan"
    exit 1
  fi
else
  echo "⚠️ flock tidak tersedia: deploy bersamaan tidak dicegah di server ini (hanya workflow GitHub yang membatasi)"
fi

# 1. Pengecekan file source
if [ ! -f "$TEMP/release.tar.gz" ]; then
  echo "❌ Error: $TEMP/release.tar.gz tidak ditemukan!"
  exit 1
fi

mkdir -p "$RELEASES"

# `readlink -f` mengembalikan path walau symlink belum ada, jadi pastikan `current` benar-benar symlink.
PREVIOUS=$([ -L "$CURRENT" ] && readlink -f "$CURRENT" 2>/dev/null || echo "")

RELEASE_NAME=$(stat -c %Y "$TEMP/release.tar.gz")
NEW_RELEASE="$RELEASES/$RELEASE_NAME"

if [ "$PREVIOUS" = "$(readlink -f "$NEW_RELEASE" 2>/dev/null || echo "")" ]; then
  echo "⚠️ Same release, skipping deploy"
  exit 0
fi

mkdir -p "$NEW_RELEASE"

echo "Deploying to $NEW_RELEASE"

# 2. Extract
tar -xzf "$TEMP/release.tar.gz" -C "$NEW_RELEASE"

# 3. Setup Shared Storage (Sinkronisasi folder otomatis)
echo "🏠 Symlinking shared files & folders..."
mkdir -p "$SHARED/storage"
# Copy struktur storage rilis ke shared (hanya yang belum ada, jangan menimpa yang sudah ada)
cp -rn "$NEW_RELEASE/storage/." "$SHARED/storage/" 2>/dev/null || true

# 4. Linking
ln -sfn "$SHARED/.env" "$NEW_RELEASE/.env"
rm -rf "$NEW_RELEASE/storage"
ln -sfn "$SHARED/storage" "$NEW_RELEASE/storage"

cd "$NEW_RELEASE"

# 5. Build
composer install --no-dev --optimize-autoloader
composer dump-autoload -o

# 6. Database & Cache
# Migrasi dijalankan lebih dulu. Seed penuh HANYA dipicu oleh `deploy:is-fresh-database` (database tanpa baris users, kode
# keluar 0). `$PREVIOUS` tidak ikut menentukan: dipakai hanya untuk rollback health check. Dengan begitu percobaan ulang
# deploy pertama yang gagal, atau `current` berupa direktori nyata, tidak menjalankan seed penuh pada database berisi.
# Bila command itu gagal atau melempar galat (kode keluar bukan 0), skrip jatuh ke jalur aman: seeder per kelas saja.
echo "🔄 Running migrations..."
php artisan migrate --force

if php artisan deploy:is-fresh-database --quiet; then
  echo "🌱 Fresh database detected! Running full seed..."
  php artisan db:seed --force
else
  # Deploy berikutnya TIDAK menjalankan seed penuh: seed penuh bisa menimpa pengetatan akses atau data yang diubah admin.
  # Hanya seeder per kelas yang bersifat "buat bila belum ada" (tidak menimpa yang sudah ada), urut seperti DatabaseSeeder.
  # CountrySeeder sengaja TIDAK di sini: butuh API eksternal dan jarang berubah; jalankan manual bila perlu.
  for SEEDER in \
    ErrorLensConfigurationSeeder PermissionSeeder UnitSeeder PreferenceSeeder AdministratorSeeder \
    ModuleSettingPermissionSeeder GlPostingStatusPermissionSeeder AccountSeeder TaxSeeder \
    StandardTaxSeeder PaymentMethodSeeder PaymentTermTemplateSeeder FiscalYearSeeder PostingProfileSeeder DeskSeeder \
    QuotationSectionTemplateSeeder QuotationPrintTemplateSeeder StandardPrintTemplateSeeder; do
    php artisan db:seed --class="$SEEDER" --force
  done
fi

php artisan optimize:clear
php artisan optimize
php artisan model:cache --strict

# 7. Switch Symlink
ln -sfn "$NEW_RELEASE" "$CURRENT"
ln -sfn "$SHARED/storage/app/public" "$CURRENT/public/storage"

# 8. Health check production
if ! curl -f "$DOMAIN/health" > /dev/null 2>&1; then
  echo "❌ Health check failed"

  if [ -n "$PREVIOUS" ]; then
    ln -sfn "$PREVIOUS" "$CURRENT"
    echo "🔁 Rolled back"
  fi

  exit 1
fi

echo "✅ Production deploy success"

# 🔥 Cleanup old releases (keep last 3)
if [ -d "$RELEASES" ]; then
  cd "$RELEASES"
  if [[ "$(pwd)" == */releases ]]; then
    ls -dt */ | tail -n +4 | xargs -r rm -rf
    echo "🧹 Old releases cleaned up (kept last 3)"
  else
    echo "❌ Cleanup failed: Current directory $(pwd) does not look like a releases folder"
    exit 1
  fi
else
  echo "⚠️ Cleanup skipped: $RELEASES directory not found"
fi
