# Panduan Hosting & Deployment (Shared Hosting cPanel)

Panduan ini disusun untuk deployment di shared hosting cPanel (PHP 8.3+, MySQL, SSH, Composer 2, kuota 2 GB NVMe, batas 50 NPROC, tanpa bergantung pada backup otomatis hosting).

## a. Struktur Folder & Document Root

- Simpan seluruh project **di luar** `public_html`, misalnya: `/home/USER/ce_yuli`.
- Arahkan **Document Root** domain melalui menu cPanel **Domains** ke `/home/USER/ce_yuli/public`.
- Jangan menaruh `.env`, `storage/`, `vendor/`, atau folder backup di dalam `public_html`.
- Buat symlink penyimpanan publik lewat SSH:
  ```bash
  cd /home/USER/ce_yuli
  /opt/cpanel/ea-php83/root/usr/bin/php artisan storage:link
  ```
- Folder backup berada di `/home/USER/ce_yuli/storage/app/backups` (di luar `public/`) dan otomatis dilindungi `.htaccess` (`Require all denied` + `Deny from all`) serta `index.html` kosong.

## b. Cron cPanel (PHP 8.3 Lengkap)

Tambahkan 1 cron job di cPanel yang berjalan **setiap menit** (`* * * * *`) dengan path lengkap binary PHP 8.3 (verifikasi path di server lewat `which ea-php83` atau menu cPanel / admin hosting):

```bash
* * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home/USER/ce_yuli/artisan schedule:run >> /dev/null 2>&1
```

*(Contoh path alternatif di beberapa server cPanel: `/usr/local/bin/ea-php83` atau `/usr/bin/php83`.)*

Scheduler menjalankan dua tugas ringan setiap menit:
1. Heartbeat cron (`storage/app/cron-heartbeat.json`) mencatat waktu, `PHP_VERSION`, dan `PHP_SAPI`.
2. `backup:run --if-due` (dengan `withoutOverlapping(60)`), yang mengeksekusi backup SQL terkompresi `.sql.gz` sekali sehari setelah jam backup (`17:30` default).

**Cara memverifikasi versi PHP cron:** buka panel admin → **Sistem → Diagnostik Server** → klik **Jalankan Cek**, lalu periksa bagian **Cron Heartbeat** (pastikan timestamp segar < 30 menit dan versi PHP cron sama dengan versi PHP web serta ≥ 8.3).

## c. Nilai PHP yang Disarankan

Atur lewat cPanel **MultiPHP INI Editor** (atau file `.user.ini` di folder `public/`):

```ini
memory_limit = 256M
max_execution_time = 300
upload_max_filesize = 64M
post_max_size = 64M
```

Pastikan ekstensi berikut aktif: `bcmath`, `mbstring`, `zip`, `gd`, `pdo_mysql`, `fileinfo`, `openssl`, `dom`, `xml`.

## d. Prosedur Update Lewat SSH

Gunakan skrip bantu manual [deploy.sh](../scripts/deploy.sh) atau jalankan langkah berikut secara berurutan:

```bash
cd /home/USER/ce_yuli
PHP_BIN=/opt/cpanel/ea-php83/root/usr/bin/php

$PHP_BIN artisan down
$PHP_BIN artisan backup:run
# Unduh file backup terbaru dari storage/app/backups/ (atau lewat halaman Backup Data) ke komputer lokal sebelum lanjut!

git pull --ff-only   # atau upload kode baru (lihat daftar pengecualian di bawah)
composer install --no-dev --optimize-autoloader
$PHP_BIN artisan migrate --force
$PHP_BIN artisan optimize
$PHP_BIN artisan filament:optimize   # jika tersedia pada versi Filament terpasang
$PHP_BIN artisan up
```

Setelah selesai, buka **Diagnostik Server** dan klik **Jalankan Cek** untuk memastikan tidak ada status `Gagal` (termasuk `Migration Tertunda = 0`, `mysqldump` ditemukan, dan paparan publik aman).

### Prosedur Rollback

1. Aktifkan maintenance mode: `$PHP_BIN artisan down`.
2. Kembalikan kode ke versi/commit sebelumnya (`git checkout <commit-lama>` atau ekstrak arsip rilis lama) dan jalankan `composer install --no-dev --optimize-autoloader`.
3. Jika migrasi/data perlu dikembalikan, restore backup pra-update:
   ```bash
   $PHP_BIN artisan backup:restore storage/app/backups/<FOLDER>/database_<FOLDER>.sql.gz
   ```
   Perhatikan bahwa semua sesi login akan berakhir setelah restore.
4. Jalankan `$PHP_BIN artisan optimize` dan `$PHP_BIN artisan up`.

## e. File yang JANGAN Di-upload ke Server Produksi

- `review-tmp/`
- `review.md`
- `note.txt`
- `plan.md`
- `.env.example`, `.env.production.example` (serta jangan menimpa `.env` asli di server!)
- `tests/`
- `.git/`

Daftar ini juga ditandai `export-ignore` di `.gitattributes` sehingga tidak ikut saat menggunakan `git archive`.

## f. Saran Subdomain Staging

Mengingat kuota total hanya **2 GB** (termasuk database, email, dan backup) dan aplikasi menyimpan data sensitif toko:
- Untuk mencoba pembaruan besar, buat subdomain staging sementara (mis. `staging.domain-anda.example`) dengan **database MySQL terpisah** dan lindungi seluruh akses dengan **Directory Privacy / Basic Auth** di cPanel.
- Gunakan data dummy atau salinan sementara yang langsung dihapus setelah pengujian selesai agar kuota 2 GB tidak cepat penuh.

## Mitigasi Dependency Audit

- `openspout/openspout` terkunci di `^4.23` (`v4.33.0`) oleh `filament/actions v5.12.6`, sehingga versi perbaikan `>5.16.0` belum kompatibel dengan Filament 5.
- **Mitigasi:** Advisory `GHSA-84qc-g7hh-cwgg` hanya memengaruhi **Reader** ODS/XLSX OpenSpout. Aplikasi ini **hanya memakai OpenSpout sebagai Writer** (`BackupService` dan `ReportService`), tidak pernah membaca file menggunakan OpenSpout.

## Pemulihan 2FA Owner (Jika Diaktifkan)

Jika Owner mengaktifkan autentikasi dua faktor (2FA) dan kehilangan akses ke aplikasi authenticator maupun kode pemulihan, jalankan lewat SSH:

```bash
/opt/cpanel/ea-php83/root/usr/bin/php /home/USER/ce_yuli/artisan user:reset-2fa email-owner@contoh.com
```
