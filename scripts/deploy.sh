#!/usr/bin/env bash
set -euo pipefail

PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

cd "$APP_DIR"

MAINTENANCE_ACTIVE=0
cleanup() {
    if [[ "$MAINTENANCE_ACTIVE" -eq 1 ]]; then
        echo "[deploy] Memastikan aplikasi kembali aktif (php artisan up)..."
        "$PHP_BIN" artisan up || true
    fi
}
trap cleanup EXIT

echo "[deploy] Mengaktifkan maintenance mode..."
"$PHP_BIN" artisan down
MAINTENANCE_ACTIVE=1

echo "[deploy] Menjalankan backup pra-update..."
"$PHP_BIN" artisan backup:run

echo "[deploy] PENTING: Pastikan file backup terbaru di storage/app/backups/ sudah diunduh ke komputer/penyimpanan luar server."
read -r -p "Lanjutkan update kode dan composer install? [y/N] " confirm_code
if [[ ! "$confirm_code" =~ ^[Yy]$ ]]; then
    echo "[deploy] Update dibatalkan."
    exit 0
fi

if [[ -d .git ]]; then
    echo "[deploy] Menarik kode terbaru (git pull --ff-only)..."
    git pull --ff-only
fi

echo "[deploy] Menjalankan composer install --no-dev --optimize-autoloader..."
"$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction

read -r -p "Jalankan php artisan migrate --force sekarang? [y/N] " confirm_migrate
if [[ ! "$confirm_migrate" =~ ^[Yy]$ ]]; then
    echo "[deploy] Migration dilewati atas permintaan pengguna. Aplikasi akan diaktifkan kembali."
    exit 0
fi

echo "[deploy] Menjalankan migration..."
if ! "$PHP_BIN" artisan migrate --force; then
    MAINTENANCE_ACTIVE=0
    echo "[deploy] GAGAL: migrate gagal. Aplikasi tetap dalam maintenance mode; periksa error/backup sebelum menjalankan php artisan up." >&2
    exit 1
fi

echo "[deploy] Membangun ulang cache konfigurasi, route, view..."
"$PHP_BIN" artisan optimize

if "$PHP_BIN" artisan list --raw | grep -q '^filament:optimize'; then
    echo "[deploy] Menjalankan filament:optimize..."
    "$PHP_BIN" artisan filament:optimize
fi

echo "[deploy] Selesai. Silakan buka halaman Diagnostik Server dan klik 'Jalankan Cek'."
