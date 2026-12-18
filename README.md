# Sistem Stok & Faktur Sparepart

Aplikasi manajemen stok, penawaran, surat jalan, faktur penjualan, pembayaran piutang, laporan usaha, dan backup/restore berbasis **Laravel 13**, **Filament 5**, **MySQL**, dan **DomPDF**.

## Ringkasan Fitur & Aturan Bisnis Utama

- **Master Data:** Item Sparepart (kode, kode alternatif, merk/model kendaraan, foto produk, stok minimum), Pelanggan, Supplier.
- **Alur Penjualan:** Surat Penawaran -> Surat Jalan -> Faktur -> Pencatatan Pembayaran.
- **Faktur Cash & Piutang:** Faktur **Cash** tidak otomatis lunas saat diterbitkan; status awal tetap **Belum Lunas** (`belum_lunas`), masuk ke laporan piutang, dan pelunasannya dicatat manual melalui tombol **Catat Pembayaran / Bayar**.
- **Penomoran Dokumen:** Reset otomatis per tahun kalender dengan `doc_year` + `UNIQUE(doc_year, number)` dan penguncian counter bebas deadlock.
- **Akses Panel & Keamanan:** Panel `/admin` dibatasi **hanya untuk role Owner**, header keamanan HTTP aktif, serta perlindungan model terhadap penghapusan dokumen non-draft, ledger stok, penyesuaian stok, dan pembayaran.
- **Backup & Restore:** Backup otomatis harian pukul **17:30** hanya format **SQL** (streaming), sedangkan backup **CSV (.zip)** dan **Excel (.xlsx, maks 200.000 baris)** tersedia manual. Restore file besar didukung via `php artisan backup:restore {file}`.
- **Laporan & Ekspor:** Laporan Stok, Penjualan, Laba (Per Faktur & Per Item dengan alokasi diskon *largest-remainder*), Piutang, dan Pembelian. Ekspor Excel laporan dibatasi maksimal **50.000 baris**.

## Deployment Docker

Contoh produksi memakai Docker Compose, MySQL eksternal, penyimpanan volume persisten, dan reverse proxy TLS pada host:

1. Salin `.env.production.example` menjadi `.env.production`, lalu isi `APP_KEY`, URL/domain HTTPS, kredensial MySQL, mailer, dan `TRUSTED_PROXIES` dengan alamat IP/CIDR proxy yang benar. Jangan gunakan `*` untuk proxy tepercaya.
2. Jalankan `docker compose build`.
3. Jalankan migrasi sebagai langkah rilis tunggal sebelum aplikasi diperbarui: `docker compose run --rm app php artisan migrate --force`.
4. Buat akun Owner pertama dengan `docker compose run --rm app php artisan make:filament-user`.
5. Jalankan `docker compose up -d`. Service `scheduler` menjalankan `schedule:work`; jangan menjalankan `db:seed` di database produksi karena seeder berisi data contoh.

Reverse proxy harus meneruskan `X-Forwarded-Proto` dan mengarah ke `127.0.0.1:3000`. Volume `app-storage` menyimpan upload, log, dan backup saat container diganti. Volume lokal bukan backup off-site: pasang tujuan eksternal terpisah melalui `BACKUP_EXTRA_PATH` pada kedua service (`app` dan `scheduler`), pantau status backup, dan uji prosedur restore. Sebelum memakai volume pada instalasi lama, salin file upload/backup yang perlu dipertahankan ke volume persisten.

Untuk update, build image baru, jalankan migrasi satu kali dengan perintah di atas, lalu jalankan `docker compose up -d`. Jangan mengandalkan startup aplikasi untuk menjalankan migrasi pada setiap replika.

## Perintah Penting

```bash
# Menjalankan test suite (SQLite in-memory; group mysql dilewati jika koneksi bukan MySQL)
php artisan test

# Menjalankan test konkurensi MySQL (wajib koneksi MySQL terpisah, JANGAN database produksi)
DB_CONNECTION=mysql DB_DATABASE=ce_yuli_review ./vendor/bin/phpunit --group mysql

# Backup manual SQL / CSV / Excel
php artisan backup:run --manual
php artisan backup:run --manual --csv
php artisan backup:run --manual --excel

# Restore SQL secara streaming (membuat backup pengaman otomatis terlebih dahulu)
php artisan backup:restore path/ke/file.sql

# Rekonsiliasi cache stok terhadap ledger
php artisan stock:reconcile
```
