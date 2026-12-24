# Sistem Stok & Faktur Sparepart

Aplikasi manajemen stok, penawaran, surat jalan, faktur penjualan, pembayaran piutang, laporan usaha, diagnostik server, dan backup/restore berbasis **Laravel 13**, **Filament 5**, **MySQL**, dan **DomPDF**.

## Ringkasan Fitur & Aturan Bisnis Utama

- **Master Data:** Item Sparepart (kode, kode alternatif, merk/model kendaraan, foto produk, stok minimum), Pelanggan, Supplier.
- **Alur Penjualan:** Surat Penawaran -> Surat Jalan -> Faktur -> Pencatatan Pembayaran.
- **Faktur Cash & Piutang:** Faktur **Cash** tidak otomatis lunas saat diterbitkan; status awal tetap **Belum Lunas** (`belum_lunas`), masuk ke laporan piutang, dan pelunasannya dicatat manual melalui tombol **Catat Pembayaran / Bayar**.
- **Penomoran Dokumen:** Reset otomatis per tahun kalender dengan `doc_year` + `UNIQUE(doc_year, number)` dan penguncian counter bebas deadlock.
- **Akses Panel & Keamanan:** Panel `/admin` dibatasi **hanya untuk role Owner** (`$this->role === 'owner'`), 2FA opsional (authenticator + kode pemulihan dengan pemulihan CLI `user:reset-2fa`), header keamanan HTTP aktif, `ActivityLog` bersifat *append-only*, serta perlindungan model terhadap penghapusan dokumen non-draft, ledger stok, penyesuaian stok, dan pembayaran.
- **Backup & Restore:**
  - Backup otomatis harian pukul **17:30** (`backup:run --if-due` tiap menit via cron, `withoutOverlapping(60)`) hanya format **SQL terkompresi (`.sql.gz`)** memakai `mysqldump` via `proc_open` dengan `--defaults-extra-file` (`chmod 0600`, password tidak pernah ditaruh di argumen proses), streaming gzip, verifikasi integritas & penanda `Dump completed`, serta proteksi `.htaccess` + `index.html`.
  - Retensi otomatis berdasarkan jumlah (`backup_keep_count`, default 30) dan batas total ukuran (`backup_max_total_mb`, default 300 MB), dengan jaminan minimal **3 backup terbaru** tidak pernah terhapus.
  - Tombol unduh (Owner saja, di-stream) mencatat `last_downloaded_at`; dashboard memperingatkan bila backup terbaru belum diunduh dalam 7 hari.
  - Arsip **CSV (`.zip`)** dan **Excel (`.xlsx`, maks 200.000 baris)** mencakup seluruh detail baris item (`*_items` termasuk `cost_price_snapshot` dan diskon) — *arsip untuk dibaca, bukan backup pemulihan*.
  - Restore mendukung `.sql` dan `.sql.gz` secara streaming dari CLI (`php artisan backup:restore {file}`) maupun halaman Backup Data (upload dibatasi `upload_max_filesize` + konfirmasi `RESTORE`). Backup pengaman pra-restore selalu dibuat otomatis dan membatalkan restore bila gagal.
- **Diagnostik Server:** Halaman **Sistem → Diagnostik Server** (hanya berjalan saat tombol **Jalankan Cek** ditekan) dan perintah `php artisan app:diagnose` memeriksa PHP & ekstensi, batas `php.ini`, `proc_open` & versi `mysqldump`/`mysql`, izin tulis & jumlah file `storage/`, heartbeat cron, konfigurasi keamanan, paparan publik (`/.env`, log, `composer.json`, `vendor/autoload.php`, folder backup), dan migration tertunda.
- **Import Stok Awal:** Mendukung **CSV (streaming)** dan **Excel (`.xlsx/.xls`, maks 5.000 baris)** dengan pratinjau dibatasi 100 baris pertama (staging server, bukan array Livewire) serta pilihan format angka deterministik (**Indonesia `1.000,50`** / **Internasional `1,000.50`**).
- **Laporan & Ekspor:** Laporan Stok, Penjualan, Laba (Per Faktur & Per Item dengan alokasi diskon *largest-remainder* aman tanpa `bcmath`), Piutang, dan Pembelian. Ekspor Excel laporan dibatasi maksimal **50.000 baris**.

## Deployment Shared Hosting (cPanel)

Lihat panduan lengkap di [docs/hosting.md](docs/hosting.md) untuk struktur folder di luar `public_html`, Document Root, cron cPanel PHP 8.3, rekomendasi `php.ini`, prosedur update/rollback lewat SSH (termasuk skrip opsional `scripts/deploy.sh`), daftar file yang tidak boleh di-upload, mitigasi `composer audit`, dan reset 2FA.

## Deployment Docker (Referensi Lama)

File contoh `.env.production.example` sudah disesuaikan untuk shared hosting cPanel. Jika menjalankan di container/reverse proxy, pastikan `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `LOG_STACK=daily`, dan isi `TRUSTED_PROXIES` hanya dengan IP/CIDR proxy tepercaya (bukan `*`).

## Perintah Penting

```bash
# Menjalankan test suite (SQLite in-memory; group mysql dilewati jika koneksi bukan MySQL)
php artisan test

# Menjalankan test MySQL (konkurensi + round-trip backup/restore; wajib DB uji terpisah!)
DB_CONNECTION=mysql DB_DATABASE=ce_yuli_review ./vendor/bin/phpunit --group mysql

# Diagnostik server
php artisan app:diagnose

# Backup otomatis (jika jatuh tempo) / manual SQL (.sql.gz), CSV, Excel
php artisan backup:run --if-due
php artisan backup:run --manual
php artisan backup:run --manual --csv
php artisan backup:run --manual --excel

# Restore .sql atau .sql.gz secara streaming (membuat backup pengaman terlebih dahulu)
php artisan backup:restore path/ke/file.sql.gz

# Rekonsiliasi cache stok terhadap ledger (jalankan --fix di luar jam ramai)
php artisan stock:reconcile
php artisan stock:reconcile --fix

# Reset 2FA Owner lewat SSH (jika terkunci)
php artisan user:reset-2fa email-owner@contoh.com
```
