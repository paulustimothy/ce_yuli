# Panduan Instalasi, Operasional & Runbook Produksi (Windows / Laragon / XAMPP)

## 1. Instalasi Lokal Windows (Laragon / XAMPP)
1. Pastikan **PHP 8.3+**, **Composer**, dan **MySQL 8.0+ / MariaDB** aktif (melalui Laragon atau XAMPP).
2. Aktifkan ekstensi PHP berikut di `php.ini`: `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `gd`, `zip`, `bcmath` (opsional, disarankan). Untuk dataset besar, atur `memory_limit = 512M`.
3. Salin `.env.production.example` menjadi `.env`:
   ```bat
   copy .env.production.example .env
   ```
4. Sesuaikan kredensial database dan path utilitas di `.env`:
   ```env
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=http://localhost:8000
   SESSION_ENCRYPT=true
   LOG_STACK=daily

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=ce_yuli_stok
   DB_USERNAME=root
   DB_PASSWORD=

   BACKUP_MYSQLDUMP_PATH="C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin\mysqldump.exe"
   BACKUP_MYSQL_PATH="C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin\mysql.exe"
   BACKUP_EXTRA_PATH="D:\Backup_Sparepart"

   SEED_OWNER_NAME=Owner
   SEED_OWNER_EMAIL=owner@toko.local
   SEED_OWNER_PASSWORD=ganti-dengan-password-kuat
   ```
5. Buat database `ce_yuli_stok` di MySQL, lalu jalankan setup produksi:
   ```bat
   composer install --no-dev --optimize-autoloader
   php artisan key:generate
   php artisan storage:link
   php artisan migrate --force
   php artisan db:seed --force
   php artisan optimize
   ```
6. Login awal menggunakan akun **Owner** (`SEED_OWNER_EMAIL` dan `SEED_OWNER_PASSWORD`). Akses panel saat ini dibatasi **hanya untuk Owner**. Opsional: Owner dapat mengaktifkan **2FA (Authenticator App)** pada menu **Profile** (`/admin/profile`).

## 2. Penjadwalan Backup Otomatis (Windows Task Scheduler)
1. Buka **Task Scheduler** -> **Create Basic Task...** (atau **Create Task...**).
2. Trigger: **Daily**, lalu centang **Repeat task every: 1 minute** dengan durasi **Indefinitely** (atau jalankan tiap menit agar `schedule:run` Laravel mengeksekusi backup harian tepat pada jam di **Pengaturan Perusahaan**, default **17:30**, dengan proteksi `withoutOverlapping()`).
3. Action: **Start a program**
   - Program/script: `C:\laragon\bin\php\php-8.3\php.exe` *(sesuaikan path PHP)*
   - Add arguments: `artisan schedule:run`
   - Start in: `C:\laragon\www\ce_yuli` *(sesuaikan folder proyek)*
4. Pastikan opsi **Run whether user is logged on or not** (atau saat PC kantor aktif pada jam backup `17:30`) aktif. Jika PC kantor sempat mati saat jam backup, dashboard menampilkan banner peringatan (> 24 jam) beserta tombol **Backup sekarang**.

## 3. Prosedur Backup (Otomatis & Manual)
- **Backup Otomatis Harian (Hanya SQL):**
  Berjalan otomatis pada jam terkonfigurasi (default `17:30`) via `php artisan backup:run` dengan mode streaming langsung ke file `.sql` (hemat RAM) dan tercatat pada tabel `backup_logs`. Jika proses mati di tengah jalan atau berjalan > 30 menit, status otomatis ditandai `Gagal`.
- **Backup Manual (SQL, CSV, Excel):**
  - Lewat UI: buka menu **Sistem -> Backup Data**, pilih **Jalankan Backup Sekarang** (SQL), **Backup Manual CSV** (arsip `.zip` streaming), atau **Backup Manual Excel** (`.xlsx`, ditolak otomatis jika total baris > **200.000** dengan arahan memakai CSV/SQL).
  - Lewat terminal:
    ```bat
    php artisan backup:run --manual
    php artisan backup:run --manual --csv
    php artisan backup:run --manual --excel
    ```
- **Salinan Eksternal:** Jika `BACKUP_EXTRA_PATH` atau pengaturan folder salinan tambahan diisi (misal drive `D:\Backup_Sparepart` atau USB/NAS), folder backup otomatis disalin ke lokasi tersebut.

## 4. Prosedur Restore (UI & Artisan)
> **PENTING:** Restore akan menimpa seluruh data saat ini. Sistem selalu membuat **backup pengaman otomatis** sebelum menjalankan restore.

- **Via UI (File Kecil/Menengah):**
  Buka **Sistem -> Backup Data** -> klik **Restore** pada daftar backup `.sql`, atau klik **Restore dari Upload (.sql)**, unggah file `.sql`, dan ketik `RESTORE` untuk konfirmasi.
- **Via Artisan CLI (Disarankan untuk File Besar / > 100 MB):**
  ```bat
  php artisan backup:restore "storage\app\backups\YYYY-MM-DD_HHMMSS\database_YYYY-MM-DD_HHMMSS.sql"
  ```
  Perintah akan meminta konfirmasi interaktif, membuat backup pengaman otomatis, dan mengalirkan file `.sql` secara streaming ke `mysql` tanpa memuat seluruh file ke memori PHP. (Gunakan `--force` hanya pada skrip otomasi yang sudah terverifikasi.)
- **Cek / Rekonsiliasi Cache Stok Setelah Restore:**
  ```bat
  php artisan stock:reconcile
  php artisan stock:reconcile --fix
  ```

## 5. Cara Update Aplikasi
1. Buat backup database terlebih dahulu (`php artisan backup:run --manual`) dan pastikan tidak ada transaksi berjalan.
2. Ambil versi kode terbaru (`git pull` atau salin rilis baru tanpa menimpa `.env` dan folder `storage/`).
3. Jalankan perintah update secara berurutan:
   ```bat
   php artisan down
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan optimize:clear
   php artisan optimize
   php artisan up
   ```
4. Verifikasi akses `/admin`, buka salah satu halaman utama, dan cek log di `storage/logs/`.

## 6. Checklist Go-Live
- [ ] File `.env` produksi menggunakan `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `LOG_STACK=daily`, serta kredensial MySQL & `APP_KEY` yang valid.
- [ ] `composer install --no-dev --optimize-autoloader` sudah dijalankan (`laravel/boost` tidak terpasang di produksi).
- [ ] `php artisan storage:link` dan `php artisan migrate --force` berhasil tanpa error.
- [ ] Task Scheduler Windows untuk `artisan schedule:run` teruji berjalan dan `php artisan backup:run --manual` berhasil menulis file ke `storage/app/backups` serta `BACKUP_EXTRA_PATH`.
- [ ] Uji restore nyata menggunakan `php artisan backup:restore` berhasil di komputer target Windows.
- [ ] Verifikasi aturan bisnis **Faktur Cash**: saat diterbitkan, Faktur Cash tetap berstatus **Belum Lunas** (`belum_lunas`), masuk laporan piutang sampai pembayaran dicatat manual.
- [ ] **Pemeriksaan Manusia Wajib:** Akuntan memverifikasi tarif PPN & batas Bea Meterai Rp5.000.000; Owner/Admin melakukan uji cetak PDF langsung di printer klien.
