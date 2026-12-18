# Sistem Stok & Faktur Sparepart

Aplikasi manajemen stok, penawaran, surat jalan, faktur penjualan, pembayaran piutang, laporan usaha, dan backup/restore berbasis **Laravel 13**, **Filament 5**, **MySQL**, dan **DomPDF**.

## Ringkasan Fitur & Aturan Bisnis Utama

- **Master Data:** Item Sparepart (kode, kode alternatif, merk/model kendaraan, foto produk, stok minimum), Pelanggan, Supplier.
- **Alur Penjualan:** Surat Penawaran -> Surat Jalan -> Faktur -> Pencatatan Pembayaran.
- **Faktur Cash & Piutang:** Faktur **Cash** tidak otomatis lunas saat diterbitkan; status awal tetap **Belum Lunas** (`belum_lunas`), masuk ke laporan piutang, dan pelunasannya dicatat manual melalui tombol **Catat Pembayaran / Bayar**.
- **Penomoran Dokumen:** Reset otomatis per tahun kalender dengan `doc_year` + `UNIQUE(doc_year, number)` dan penguncian counter bebas deadlock.
- **Akses Panel & Keamanan:** Panel `/admin` saat ini dibatasi **hanya untuk role Owner** (dengan dukungan opsional 2FA Authenticator App pada menu Profile), header keamanan HTTP aktif, serta perlindungan model terhadap penghapusan dokumen non-draft, ledger stok, penyesuaian stok, dan pembayaran.
- **Backup & Restore:** Backup otomatis harian pukul **17:30** hanya format **SQL** (streaming), sedangkan backup **CSV (.zip)** dan **Excel (.xlsx, maks 200.000 baris)** tersedia manual. Restore file besar didukung via `php artisan backup:restore {file}`.
- **Laporan & Ekspor:** Laporan Stok, Penjualan, Laba (Per Faktur & Per Item dengan alokasi diskon *largest-remainder*), Piutang, dan Pembelian. Ekspor Excel laporan dibatasi maksimal **50.000 baris**.

## Dokumentasi & Runbook Operasional

Panduan lengkap instalasi lokal Windows (Laragon/XAMPP), konfigurasi **Windows Task Scheduler**, prosedur backup, prosedur restore (`UI` & `artisan backup:restore`), cara update aplikasi, dan checklist go-live tersedia di:

- [WINDOWS_SETUP.md](WINDOWS_SETUP.md)
- Contoh konfigurasi produksi: [.env.production.example](.env.production.example)

Untuk deployment Docker, container menjalankan migrasi tetapi tidak menjalankan seeder. Buat akun Owner pertama secara eksplisit dengan `php artisan make:filament-user`; jangan jalankan `db:seed` pada database produksi karena seeder berisi data contoh. Backup terjadwal juga memerlukan scheduler terpisah yang menjalankan `php artisan schedule:run` setiap menit.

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
