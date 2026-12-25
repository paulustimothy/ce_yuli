Ran record DB size and clean up scale DB
Ran verify exact line numbers for report citations

# Laporan Review Kesiapan Produksi — Sistem Stok & Faktur Sparepart (`ce_yuli`)

**Konteks & versi lingkungan (FAKTA):**
- Aplikasi: Laravel `13.48.0`, Filament `5.12.6`, `barryvdh/laravel-dompdf` `3.1.2`, `openspout/openspout` `4.33.0`, `maatwebsite/excel` `4.0.7` (tidak dipakai langsung), PHP `8.3.6` (CLI lokal **tanpa `ext-bcmath`**), PHPUnit `12.5.50`, Pint `1.33.0`.
- Database lokal: MySQL `8.0.46-0ubuntu0.24.04.6`, `innodb_buffer_pool_size = 128 MB`, `time_zone = SYSTEM (WIB)`, `sql_mode` strict aktif.
- Resource host review: RAM 11 GiB, 4 core, **disk `/` terpakai 95% (sisa 13 GB dari 233 GB)**.
- Batas perubahan: tidak ada file project yang diubah; hanya script audit sementara di `review-tmp/audit/` (database uji `ce_yuli_scale_review` dan `ce_yuli_restore_review` sudah dihapus setelah pengukuran agar disk tidak penuh).
- Catatan khusus: ditemukan `review-tmp/` dan `review.md` dari review sebelumnya; semua temuan di bawah diverifikasi ulang langsung terhadap kode dan uji nyata hari ini.

---

## A. Ringkasan Eksekutif

**Verdict: NO-GO untuk produksi saat ini (berubah menjadi Go dengan syarat setelah seluruh item Kritis dan Tinggi beres).**

Secara inti transaksi stok/penomoran, aplikasi ini sudah lebih matang dibanding proyek Laravel/Filament standar: penguncian baris (`lockForUpdate`), `UNIQUE(doc_year, number)`, void berantai, dan snapshot `cost_price_snapshot` terbukti **lulus** uji konkurensi nyata di MySQL. Namun ada **5 alasan utama** kenapa belum layak langsung go-live:

1. **Bug operasional & crash produksi terverifikasi (FAKTA):** Semua route `/admin/print/*` mengembalikan **HTTP 500** saat diakses tanpa login dari browser (`Route [login] not defined`); `BackupService` memanggil `env()` di luar `config/` sehingga `config:cache` mematikan konfigurasi backup; `ReportService::allocateLineDiscounts()` **crash `TypeError`** untuk transaksi > Rp 3 miliar saat `ext-bcmath` tidak terpasang (terbukti di PHP CLI lokal ini); dan DomPDF 200 baris memakai **140,5 MB RAM** (melewati default `memory_limit = 128M` di `php:8.3-apache`).
2. **Skala data besar & backup belum aman di disk produksi (FAKTA):** Di skala target (500 ribu faktur / 2 juta baris / 3 juta mutasi stok / 400 ribu pembayaran), DB memakan **1.479,3 MB** (`stock_movements` sendiri **795,0 MB**, indeks > data) dan 1 file SQL mentah berukuran **859,3 MB**. Dengan retensi default `backup_keep_count = 30`, total backup mencapai **~25,8 GB** tanpa kompresi. Selain itu backup & restore dijalankan sinkron di HTTP request Livewire.
3. **Dashboard, pencarian, dan laporan jebol dari target < 1 detik di skala target (FAKTA):** Cold load dashboard menghabiskan gabungan query **~14,8 detik**, bahkan warm cache masih **~5,6 detik** setiap buka karena 2 widget tidak di-cache; pencarian `LIKE '%...%'` mencapai **3,0–4,4 detik**; `receivablesReport()` menyedot **+412 MB RAM (peak 532,5 MB, 11,8 detik)**.
4. **Ketidaksesuaian aturan bisnis & drift skema database asli (FAKTA):** Klaim **"Faktur Cash otomatis Lunas" tidak benar** — di kode (`issueInvoice`) dan di `README.md`, Faktur Cash tetap `belum_lunas`. Selain itu database lokal `ce_yuli` mengandung migrasi yatim `2026_12_22_163140_create_invoice_receipts_table` dan tabel `invoice_receipts` yang **tidak ada file migrasinya di repo**, sementara modul Tanda Terima saat ini tidak menyimpan histori ke DB dan meng-hardcode kota `"Jakarta Pusat"`.
5. **Celah keamanan & integritas tingkat model/dependency (FAKTA):** `composer audit` menemukan **2 advisory** (1 **High** di `openspout/openspout`, 1 Medium di `league/commonmark`); `User::isOwner()` bersifat *fail-open* (`$this->role ?? 'owner'`); dokumen terbit (`Invoice`, `InvoiceItem`) masih bisa diubah via Eloquent tanpa `updating` guard dan `ActivityLog` bisa dihapus; tidak ada 2FA (kolom 2FA justru dihapus oleh migrasi terakhir).

---

## B. Scorecard (0–10)

| Aspek | Skor | Alasan singkat |
|---|---:|---|
| Keamanan | **5,5 / 10** | Login throttling, `strictAuthorization()`, security headers dasar, dan escaping Blade baik. Turun karena HTTP 500 unauth `/admin/print/*`, 2 advisory `composer audit` (1 High), `User::isOwner()` fail-open, tanpa 2FA, tanpa CSP, `backup_extra_path` tanpa validasi path, izin file SQL `0664`. |
| Integritas data | **7,5 / 10** | Transaksi + `lockForUpdate`, urutan kunci `item_id` anti-deadlock, `UNIQUE(doc_year, number)`, void berantai, dan snapshot laba terbukti lulus di MySQL. Turun karena tidak ada `updating` guard pada dokumen terbit/`*_items`, `ActivityLog` bisa dihapus, `reconcile(--fix)` tanpa lock per item, dan `InvoiceCalculatorService` menerima qty negatif. |
| Performa & skalabilitas | **4,0 / 10** | Bagus di skala kecil-menengah (< 50k faktur), namun di 500k faktur / 3M mutasi banyak query 2,5–4,4 detik, `preload()` 20k pelanggan, `stockReport()`/+`receivablesReport()` memuat semua ke RAM, import Excel 10k baris menyedot +134 MB RAM & 2,59 MB JSON Livewire, backup sinkron di HTTP request. |
| Kesiapan operasional | **4,5 / 10** | Ada Docker Compose, backup otomatis SQL, alert widget stale/gagal, dan perintah `backup:restore` + `stock:reconcile`. Turun karena `env()` di luar `config/` (rusak jika `config:cache`), tidak ada `php.ini` produksi di Dockerfile, permission mismatch `scheduler` (root) vs `www-data`, backup tidak terkompresi, drift migrasi di `ce_yuli`, font CDN eksternal, dan tidak ada `config/route/view:cache` di deploy image. |
| Kualitas kode | **7,0 / 10** | Service layer bersih (`DocumentTransitionService`, `PaymentService`, `InvoiceCalculatorService`, `BackupService`), Pint 100% lulus pada kode app. Turun karena `$guarded = ['id']` di hampir semua model, status masih string mentah (belum PHP Enum), `maatwebsite/excel` tidak terpakai, `ext-bcmath` tidak dideklarasikan di `composer.json`, dan duplikasi template/query laporan. |
| Kelengkapan fitur | **6,5 / 10** | Alur Penawaran -> SJ -> Faktur -> Pembayaran, PDF (terbilang, meterai, watermark), import stok awal, dan laporan inti sudah lengkap. Celah lapangan utama: retur jual/beli, hutang supplier, histori Tanda Terima (tabel tidak ada di repo), backup tanpa detail baris item (`*_items`) pada CSV/Excel, dan kota hardcode `"Jakarta Pusat"`. |
| Kualitas test | **6,5 / 10** | 74 test (72 lulus, 2 grup `mysql` lulus saat dijalankan terpisah = 11.163 + 9 assertions) mencakup alur bisnis, largest-remainder, dan backup SQLite. Celah kritis: test konkurensi MySQL bergantung pada file untracked `review-tmp/concurrent_worker.php`, test unauth PDF memakai `getJson()` (melewatkan HTTP 500), dan tidak ada test round-trip backup/restore MySQL atau test `config:cache`. |

---

## C. Tabel Temuan (Diurutkan dari Severity Tertinggi)

> Legenda usaha: **S** (< 0,5 hari), **M** (0,5–2 hari), **L** (2–5+ hari).

| ID | Severity | Area | Bukti (`file:baris` / keluaran) | Dampak nyata bagi bisnis | Perbaikan yang disarankan | Usaha |
|---|---|---|---|---|---|---|
| **T-01** | **Kritis** | Keamanan / UX / Routing | **FAKTA:** [routes/web.php:8](file:///home/paulustimothy/projects/Coba/ce_yuli/routes/web.php#L8) memakai `middleware('auth')`; [bootstrap/app.php:14](file:///home/paulustimothy/projects/Coba/ce_yuli/bootstrap/app.php#L14) tidak mengatur `redirectGuestsTo`. Hasil HTTP Kernel: `GET /admin/print/invoice/1`, `/admin/print/test-invoice`, dan `/admin/print/receipt?...` semua mengembalikan **HTTP 500** saat guest. [ReceiptPrintTest.php:138](file:///home/paulustimothy/projects/Coba/ce_yuli/tests/Feature/ReceiptPrintTest.php#L138) hanya memakai `getJson()` sehingga bug lolos. | Saat sesi Owner habis lalu klik "Cetak PDF" di tab baru, user disambut halaman Error 500 bukan halaman login (membingungkan & memicu log error palsu). | Tambahkan `redirectGuestsTo('/admin/login')` di `bootstrap/app.php` (atau pakai `Filament\Http\Middleware\Authenticate::class` pada group print) + tambahkan test `get()` biasa mengharapkan redirect 302 ke `/admin/login`. *(Patch di bawah)* | S |
| **T-02** | **Kritis** | Operasional / Backup | **FAKTA:** `env()` dipanggil langsung di luar `config/`: [BackupService.php:80](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/BackupService.php#L80) (`BACKUP_EXTRA_PATH`), `:149` (`BACKUP_MYSQLDUMP_PATH`), `:639` (`BACKUP_MYSQL_PATH`), `:644` (`BACKUP_MYSQLDUMP_PATH`). | Jika `php artisan config:cache` dijalankan di produksi, `env()` mengembalikan `null` sehingga `mysqldump` gagal dijalankan (bila path kustom dipakai) dan `BACKUP_EXTRA_PATH` diam-diam tidak disalin — backup off-site berhenti tanpa disadari. | Pindahkan ke `config/backup.php` dan ganti semua `env(...)` di `BackupService` menjadi `config('backup.*')`. *(Patch di bawah)* | S |
| **T-03** | **Kritis** | Integritas / Perhitungan | **FAKTA:** [ReportService.php:665-675](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/ReportService.php#L665-L675) fallback ke perkalian integer saat `bcdiv` tidak ada; `composer.json` tidak mencantumkan `ext-bcmath`. Di PHP lokal (`extension_loaded('bcmath') = NO`), `allocateLineDiscounts` dengan subtotal Rp 10 miliar & diskon Rp 4 miliar **CRASH**: `TypeError: intdiv(): Argument #1 ($num1) must be of type int, float given`. | Di server lokal non-Docker tanpa `php8.3-bcmath`, laporan laba / ekspor Excel untuk faktur bernilai besar (> Rp 3 miliar dengan diskon besar) langsung Error 500. | Tambahkan `"ext-bcmath": "*"` di `composer.json` dan/atau pastikan `php8.3-bcmath` terpasang di panduan instalasi lokal. (Sangat jarang untuk sparepart eceran, tapi tetap crash fatal pada instalasi tanpa `bcmath`.) | S |
| **T-04** | **Kritis** | Performa / Operasional (Docker) | **FAKTA:** Benchmark DomPDF faktur **200 baris**: **2.271,4 ms, 14 halaman, peak memory 140,5 MB** (1 baris: 962,3 KB, 56,5 MB). [Dockerfile](file:///home/paulustimothy/projects/Coba/ce_yuli/Dockerfile) memakai `php:8.3-apache` tanpa file `php.ini` kustom (default PHP: `memory_limit = 128M`, `max_execution_time = 30`, `upload_max_filesize = 2M`, `post_max_size = 8M`, `expose_php = On`). | Cetak faktur panjang (200 baris) langsung **OOM / HTTP 500** di container produksi, upload file restore `.sql` > 2 MB dari UI gagal, dan backup/import sinkron terkena timeout 30 detik. | Tambahkan `docker/php.ini` (`memory_limit = 256M`/`512M`, `upload_max_filesize = 64M`, `post_max_size = 64M`, `expose_php = Off`, OPcache tuning produksi) + sederhanakan nested `<table>` di [invoice.blade.php](file:///home/paulustimothy/projects/Coba/ce_yuli/resources/views/pdf/invoice.blade.php) untuk menekan RAM DomPDF. | S |
| **T-05** | **Tinggi** | Keamanan / Dependency | **FAKTA:** Output `composer audit`: (1) **`openspout/openspout` 4.33.0 — HIGH** (`GHSA-84qc-g7hh-cwgg`, affected `>=3.4.0,<=5.16.0`: *ODS/XLSX readers unbounded attributes cause DoS*); (2) **`league/commonmark` — MEDIUM** (`GHSA-3jp3-hwvj-8g9p`, affected `<2.11.1`: *~32 KB Markdown exhausts 128M memory_limit*). Catatan mitigasi: aplikasi saat ini hanya memakai OpenSpout sebagai *Writer*, bukan *Reader*. | Risiko DoS jika dependency reader dipakai atau jika ada input Markdown diproses oleh paket internal (Filament/Laravel mail/notifications). | Upgrade `league/commonmark` ke `>=2.11.1` dan `openspout/openspout` ke versi patch (`>5.16.0` bila tersedia dan kompatibel, atau pantau rilis v4/v5) lalu jalankan ulang test suite + `composer audit`. | S |
| **T-06** | **Tinggi** | Integritas / Operasional (DB Drift) | **FAKTA:** Tabel `ce_yuli.migrations` berisi `2026_12_22_163140_create_invoice_receipts_table` dan tabel `ce_yuli.invoice_receipts` ada (`AUTO_INCREMENT=2`), tetapi file migrasinya **tidak ditemukan** di `database/migrations/`. Sementara `ce_yuli_review` belum menjalankan migrasi `2026_12_18_221339_remove_two_factor_columns_from_users_table` dan tidak memiliki 2 indeks dari versi terbaru `add_performance_indexes`. | Skema DB lokal tidak sama dengan kode di repo; sulit direproduksi/di-rollback, dan uji performa sebelumnya berisiko menyesatkan karena indeks berbeda. | Audit isi `ce_yuli.invoice_receipts`: putuskan apakah fitur Tanda Terima persisten dipertahankan (commit migrasinya) atau dihapus bersih (`DROP` setelah backup). Jangan jalankan `migrate:fresh` pada DB berisi data asli. | S |
| **T-07** | **Tinggi** | Aturan Bisnis (Discrepancy) | **FAKTA:** Klaim user *"Faktur Cash otomatis Lunas"*. Kode di [DocumentTransitionService.php:341-421](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/DocumentTransitionService.php#L341-L421) **tidak** otomatis melunasi Faktur Cash (uji nyata: `invC_payment_status = belum_lunas` dengan `payment_type = cash`). [README.md:9](file:///home/paulustimothy/projects/Coba/ce_yuli/README.md#L9) secara eksplisit menyatakan Faktur Cash tetap `belum_lunas` dan dilunasi manual. | Jika Owner/kasir berasumsi Cash = otomatis Lunas, laporan piutang membengkak oleh transaksi tunai yang lupa diinput pembayarannya. | Konfirmasi tegas ke Owner sebelum go-live. Jika memang harus manual (praktik bagus untuk kontrol kas), revisi SOP kasir; jika harus otomatis lunas, ubah `issueInvoice()` agar mencatat `Payment` tunai otomatis dalam transaksi yang sama. | S |
| **T-08** | **Tinggi** | Performa / Skalabilitas | **FAKTA (500k faktur / 2M item / 3M mutasi):** Dashboard cold load **~14,8 detik**, warm cache masih **~5,6 detik** karena [InvoicePaymentBreakdownChartWidget.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Widgets/InvoicePaymentBreakdownChartWidget.php) (**2.485,4 ms**, uncached) dan [OverdueInvoicesWidget.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Widgets/OverdueInvoicesWidget.php) (**3.137,3 ms**, `rows=246.870`, `Using filesort`). [SalesAndPaymentsChartWidget.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Widgets/SalesAndPaymentsChartWidget.php) cold **2.963,0 ms** (EXPLAIN memilih `invoices_status_payment_status_index`, bukan `invoices_status_date_index`). Nav badge unpaid cold **3.265,0 ms**. | Di atas ~100k–200k faktur, halaman dashboard dan navigasi mulai terasa lambat/freeze tiap kali cache expire (setiap 60 detik atau tiap ada transaksi baru yang memanggil `DashboardCache::forget()`!). | (1) Cache `InvoicePaymentBreakdownChartWidget` + pakai `simplePaginate`/batasi `OverdueInvoicesWidget` dengan indeks tepat `(status, payment_type, payment_status, due_date)`; (2) Perbaiki indeks `invoices` agar grafik 6 bulan covering `(status, date, total)` tanpa scan 247k baris; (3) Ubah `DashboardCache::forget()` agar tidak menghapus semua agregat berat tiap simpan item/faktur — gunakan TTL 5 menit + tombol refresh manual atau summary table harian. | M |
| **T-09** | **Tinggi** | Performa / Pencarian | **FAKTA (100k item / 500k faktur):** `Items LIKE '%FILTER%'` + COUNT = **3.044,4 ms** (vs prefix `SP-0500%` = **2,2 ms**, 1.384x lebih cepat). `Invoices LIKE '%PELANGGAN 12345%'` + COUNT = **4.394,8 ms**. `Item::searchSelectOptions('005000')` (no-match) = **222,5 ms**. Selain itu [CustomerResource.php:66](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Resources/CustomerResource.php#L66), [ReceiptPrintPage.php:96](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Pages/ReceiptPrintPage.php#L96), dan [StockInResource.php:61](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Resources/StockInResource.php#L61) memakai **`->preload()`** (20k pelanggan = **673 KB JSON / +10 MB RAM per buka form!**). | Saat kasir/owner mengetik di form faktur atau mencari item/pelanggan di skala besar, UI terasa macet 3–4 detik dan tiap buka halaman form mengirim 673 KB HTML/JSON pelanggan. | (1) Hapus `->preload()` pada `CustomerResource::selectField()`, `ReceiptPrintPage`, dan `StockInResource`, ganti async search (`getSearchResultsUsing`, `limit(50)`); (2) Tambahkan `FULLTEXT INDEX` pada `(code, name, alt_code, vehicle_model)` di `items` (atau prefix search default untuk kode) dan `(number, customer_name)` di `invoices`; (3) Aktifkan `->paginationPageOptions([10, 25, 50])` + `simplePaginate()` atau `deferLoading()` pada tabel besar. | M |
| **T-10** | **Tinggi** | Performa / Memori | **FAKTA:** (1) [ReportService.php:149](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/ReportService.php#L149) `receivablesReport()` memuat **150.000 faktur ke RAM**: **11.823,8 ms, +412 MB RAM (peak 532,5 MB)**. (2) [ReportService.php:24](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/ReportService.php#L24) `stockReport(false)` memuat 98k item: **4.526,8 ms, +56 MB RAM**. (3) `exportExcel('profit', 1 bulan ~16k baris)` = **+48 MB RAM**. (4) [InitialStockImportService.php:40](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/InitialStockImportService.php#L40) + [ImportInitialStockPage.php:49](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Pages/ImportInitialStockPage.php#L49) memuat file Excel penuh via `PhpSpreadsheet` dan menyimpan semua baris di `public array $previewRows` (**10k baris = +134 MB RAM & 2,59 MB JSON Livewire**; 100k baris berisiko OOM > 1,3 GB). | Ekspor laporan piutang/laba besar atau import Excel stok awal puluhan ribu baris langsung meledakkan `memory_limit` PHP dan membuat tab browser beku. | (1) Stream `ReportService::exportExcel()` langsung dengan `cursor()`/`chunkById()` (jangan panggil `*Report()` array penuh!); (2) Ganti parser import Excel ke streaming **OpenSpout** (setelah di-patch!) atau CSV streaming, batasi pratinjau UI ke maks 100 baris pertama (simpan file/staging di disk atau tabel temp, bukan `public $previewRows`), proses import via Queue/CLI batch insert. | L |
| **T-11** | **Tinggi** | Operasional / Backup | **FAKTA:** 1 file SQL di skala target berukuran **859,3 MB** (10,4 detik). Dengan default `backup_keep_count = 30`, butuh **~25,8 GB disk** (host review hanya sisa **13 GB**!). Selain itu: (a) backup dijalankan **sinkron di Livewire HTTP request** ([BackupPage.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Pages/BackupPage.php), [BackupAlertWidget.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Widgets/BackupAlertWidget.php)); (b) file `.sql` tidak dikompresi (`gzip`); (c) izin file lokal `-rw-rw-r--` (`0664`, world-readable); (d) di [compose.yaml](file:///home/paulustimothy/projects/Coba/ce_yuli/compose.yaml), `scheduler` jalan sebagai `root` sementara Apache worker `www-data` sehingga file backup/log yang dibuat scheduler berpotensi tak bisa dihapus/dirotasi oleh container `app`; (e) tidak ada off-site backup terkonfigurasi (`BACKUP_EXTRA_PATH` kosong). | Disk cepat penuh (mematikan MySQL), timeout HTTP saat backup manual dari UI, file backup sensitif bisa dibaca user OS lain, dan kegagalan permission saat rotasi. | Kompres output `mysqldump` dengan `gzip` (biasanya menyusut ~80–85% -> ~150 MB), set `chmod 0600`, jalankan backup manual lewat Queue job / background command, jalankan container `scheduler` sebagai user `www-data` (atau samakan `UID/GID`), dan wajibkan salinan ke drive eksternal/cloud terenkripsi. | M |
| **T-12** | **Tinggi** | Keamanan | **FAKTA:** [User.php:42-45](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Models/User.php#L42-L45): `return ($this->role ?? 'owner') === 'owner';` (fail-open). Juga 2FA dihapus pada migrasi `2026_12_18_221339_remove_two_factor_columns_from_users_table.php` (terkonfirmasi di `ProductionHardeningTest.php:50`). | Bila kolom `role` pernah bernilai `null` saat fitur multi-user ditambah atau impor user bermasalah, akun tersebut otomatis dianggap **Owner** penuh (akses backup, restore, pengaturan, keuangan). Tanpa 2FA, kebocoran password tunggal = kontrol penuh termasuk restore SQL arbitrer. | Ubah menjadi fail-closed `return $this->role === 'owner';` *(Patch di bawah)*. Pertimbangkan mengaktifkan kembali 2FA terutama jika aplikasi di-host online. | S |
| **T-13** | **Tinggi** | Integritas / Audit | **FAKTA (uji nyata):** `Invoice::delete()` pada status `terbit` **ditolak**, tetapi `Invoice::update(['total' => 1])` dan `InvoiceItem::update(['quantity' => 99])` **berhasil mengubah data terbit**. `ActivityLog::delete()` juga **berhasil menghapus jejak audit**. Tidak ada guard `updating` pada model dokumen non-draft/line item, dan tidak ada `deleting`/`updating` guard pada `ActivityLog`. Selain itu `EditItem` tidak mencatat perubahan `cost_price`/`sell_price` ke `ActivityLog`, dan `CompanySettingsPage::save()` tidak mencatat diff nilai lama/baru. | Celah jika suatu saat ada bug baru, script tinker, atau endpoint API baru: angka faktur terbit dan riwayat audit bisa termodifikasi diam-diam. Harga jual/modal diubah manual oleh Owner/admin juga tidak meninggalkan histori siapa-kapan-berapa. | Tambahkan `static::updating` guard pada `HasDocumentLifecycle` (izinkan hanya transisi yang sah seperti `payment_status`/`paid_amount`/`void_*`), guard `updating`/`deleting` pada `*Item` saat induk bukan `draft`, guard append-only pada `ActivityLog`, dan log perubahan `cost_price`/`sell_price` di `EditItem` + diff di `CompanySettingsPage`. | M |
| **T-14** | **Sedang** | Keamanan | **FAKTA:** [CompanySettingsPage.php:139](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Pages/CompanySettingsPage.php#L139) menerima teks bebas untuk `backup_extra_path` tanpa validasi apakah path berada di dalam `public_path()` (mis. `/var/www/html/public/backups`) atau path sistem sensitif. | Salah ketik atau penyalahgunaan akun Owner bisa mengarahkan salinan backup `.sql` ke folder publik web server sehingga seluruh database (pelanggan, harga modal, hash password) bisa diunduh tanpa login! | Tolak `backup_extra_path` yang berada di dalam `public_path()`/`base_path('public')`, tolak `..`, atau pindahkan konfigurasi lokasi backup hanya ke `.env` / `config/backup.php` (bukan input UI). | S |
| **T-15** | **Sedang** | Bisnis / UX / PDF | **FAKTA:** (1) [receipt.blade.php:48-50](file:///home/paulustimothy/projects/Coba/ce_yuli/resources/views/pdf/receipt.blade.php#L48-L50) meng-hardcode kota **`"Jakarta Pusat"`** dua kali; (2) [PdfPrintController.php:98-140](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Http/Controllers/PdfPrintController.php#L98-L140) mengambil nomor `TT-...` langsung dari query string GET (bisa di-spoof) dan tidak ada tabel `receipts` aktif di kode sehingga Tanda Terima tak bisa dicetak ulang dari riwayat; (3) Tanda Terima memakai `total` penuh walau faktur `sebagian` (berisiko salah tagih bila tidak dimaksudkan sebagai Tukar Faktur awal); (4) `invoice.blade.php` tidak menampilkan NPWP, tidak menampilkan baris DPP saat diskon aktif, tetap mencetak `"PPN 11% Rp 0"` saat PPN mati, dan tidak ada nomor halaman `Hal X dari Y`. | Cetakan terlihat salah kota jika kantor di luar Jakarta, nomor tanda terima bisa diketik bebas lewat URL, dan klien bingung melihat `PPN 11% Rp 0` pada faktur non-PPN atau total penuh pada faktur yang sudah dibayar sebagian. | Tambah kolom `company_city` di `settings`, simpan `invoice_receipts` resmi di DB (sinkronkan dengan temuan T-06) sehingga PDF hanya mengambil berdasarkan ID/token, konfirmasi aturan Tukar Faktur vs sisa tagihan ke akuntan, dan rapikan label `Non-PPN`/DPP/NPWP/nomor halaman PDF. | M |
| **T-16** | **Sedang** | Performa / Indeks DB | **FAKTA:** Indeks duplikat (strict left-prefix) ditemukan di `ce_yuli`: (a) `payments_is_void_payment_date_index` `(is_void, payment_date)` duplikat dari `payments_void_date_amount_idx` `(is_void, payment_date, amount)`; (b) `invoices_status_payment_status_index` `(status, payment_status)` duplikat dari `invoices_status_pay_type_due_idx` `(status, payment_status, payment_type, due_date)`. Indeks `stock_movements` **429 MB** (lebih besar dari data **366 MB**). | Memperlambat setiap `INSERT`/`UPDATE` dan memperbesar ukuran DB serta durasi backup/restore tanpa manfaat query. | Buat migrasi drop indeks duplikat, tambah `(status, date, dpp, ppn_amount, total)` (atau evaluasi per query EXPLAIN), dan siapkan strategi arsip/partisi tahunan untuk `stock_movements` bila melewati > 5 juta baris. | S |
| **T-17** | **Sedang** | Kualitas Test | **FAKTA:** [MySqlDocumentNumberConcurrencyTest.php:28](file:///home/paulustimothy/projects/Coba/ce_yuli/tests/Feature/MySqlDocumentNumberConcurrencyTest.php#L28) memanggil `base_path('review-tmp/concurrent_worker.php')` yang merupakan file skrip review di luar `tests/`. [BackupHardeningTest.php](file:///home/paulustimothy/projects/Coba/ce_yuli/tests/Feature/BackupHardeningTest.php) hanya menguji restore round-trip SQLite, bukan MySQL, dan menulis file temp ke `review-tmp/`. | Di CI atau clone repo bersih tanpa folder `review-tmp/`, test konkurensi MySQL langsung gagal. Regresi spesifik `mysqldump`/`mysql` juga tidak terlindungi test otomatis. | Pindahkan helper worker ke `tests/Support/` dan tambahkan test round-trip MySQL serta test unauth `get()` redirect `/admin/login`. | S |
| **T-18** | **Sedang** | Operasional / Offline LAN | **FAKTA:** [AdminPanelProvider.php:49](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Providers/Filament/AdminPanelProvider.php#L49) memakai `->font('Plus Jakarta Sans')` yang default-nya memakai `BunnyFontProvider` (`https://fonts.bunny.net/...`). | Pada server lokal kantor tanpa internet / firewall ketat, browser mengalami loading lambat/timeout menunggu font eksternal di setiap halaman. | Self-host font lokal (`LocalFontProvider`) atau gunakan font sistem (`->font('system-ui')` / Vite asset). | S |
| **T-19** | **Sedang** | Integritas / Validasi | **FAKTA:** [StockService.php:63](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/StockService.php#L63) `reconcile(true)` menghitung agregat semua item tanpa lock lalu `$item->update(['current_stock' => $ledger])` satu per satu (berisiko menimpa mutasi stok yang terjadi bersamaan). [InvoiceCalculatorService.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/InvoiceCalculatorService.php) tidak menolak qty negatif (diuji: `-2 x 10.000 => sub=-20.000`). Form [InvoiceResource.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Resources/InvoiceResource.php) & [QuotationResource.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Resources/QuotationResource.php) belum memvalidasi `due_date >= date`, `valid_until >= date`, `ppn_rate` 0–100, `discount_value <= 100` (saat persen). [InitialStockImportService.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/InitialStockImportService.php) `parseDecimal('1.000')` menghasilkan `1.0`, bukan `1000`, dan `parseInt('1,000.50')` gagal. | Risiko data korup saat `stock:reconcile --fix` dijalankan di jam operasional, atau salah input tanggal jatuh tempo / format angka impor yang tidak terdeteksi. | Kunci baris item + hitung ulang saldo per item di dalam transaksi saat `--fix` (atau jalankan saat maintenance mode), validasi tanggal & persen di form & service, dan perketat parser angka impor + tampilkan peringatan format ribuan/desimal. | M |
| **T-20** | **Sedang** | Operasional / Hosting & Deploy | **FAKTA:** [Dockerfile](file:///home/paulustimothy/projects/Coba/ce_yuli/Dockerfile) tidak menjalankan `config:cache`, `route:cache`, `view:cache`, tidak memiliki `HEALTHCHECK`, tidak mengatur `opcache` produksi, dan tidak mengatur `USER`. [SecurityHeadersMiddleware.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Http/Middleware/SecurityHeadersMiddleware.php) tidak menyetel `Content-Security-Policy` atau `Permissions-Policy`. `.env` lokal memakai `LOG_STACK=single` (tanpa rotasi), `APP_DEBUG=true`, `SESSION_ENCRYPT=false`. [composer.json](file:///home/paulustimothy/projects/Coba/ce_yuli/composer.json) memuat `maatwebsite/excel` yang tidak terpakai (hanya transitive `PhpOffice\PhpSpreadsheet`). | Performa PHP lebih lambat tanpa OPcache/cache route/view; disk bisa terisi oleh `laravel.log` tunggal jika hosting lokal lupa mengganti ke `daily`; attack surface lebih besar dari paket tak terpakai. | Tambah `config/route/view:cache` (setelah T-02 beres!), `HEALTHCHECK` `/up`, konfigurasi `opcache` & `php.ini`, rotasi log `daily`, dan ganti `maatwebsite/excel` langsung dengan `phpoffice/phpspreadsheet` (atau hapus keduanya jika pindah ke OpenSpout). | M |
| **T-21** | **Sedang** | Kelengkapan Backup | **FAKTA:** [BackupService.php:677](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/BackupService.php#L677) `datasetDefinitions()` untuk CSV/Excel hanya mengekspor 9 header/tabel ringkas; **tidak mengekspor** `invoice_items`, `delivery_note_items`, `quotation_items`, `stock_in_items`, `stock_adjustments`, `document_counters`, `settings`, `users`, `activity_logs`, serta kolom `cost_price_snapshot` & diskon. | Bila Owner mengira file CSV/Excel cukup sebagai backup pemulihan bencana (bukan hanya SQL), detail barang tiap faktur dan histori HPP akan hilang permanen. | Beri label jelas di UI bahwa CSV/Excel adalah **"Arsip/Ringkasan Baca-Manusia (bukan backup restore penuh)"** dan pastikan hanya SQL yang diandalkan untuk disaster recovery. | S |
| **T-22** | **Rendah** | Integritas / Kode | **FAKTA:** Hampir semua model (`Invoice`, `Item`, `Payment`, `Setting`, dll.) memakai `$guarded = ['id']`; `DocumentNumberService` memakai `start_number` hanya pada tahun paling awal (`$hasPreviousYear ? 1 : ...`), sementara teks di [CompanySettingsPage.php:103](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Pages/CompanySettingsPage.php#L103) menulis *"dipakai saat counter tahun baru belum berjalan"*; [Terbilang.php:15](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Helpers/Terbilang.php#L15) error `TypeError` pada `PHP_INT_MIN`; [ActivityLogResource.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Resources/ActivityLogResource.php) filter aksi belum memuat `approve`, `reject`, `convert`, `cetak`; [BackupService.php:208](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/BackupService.php#L208) `restoreSql()` tidak menghapus `DEFINER=` bila pindah user/host MySQL; [DocumentTransitionService.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Services/DocumentTransitionService.php) `convertDeliveryNoteToInvoice()` memakai `keyBy('item_id')` sehingga item duplikat dari penawaran hanya memakai harga baris terakhir; `resources/views/vendor/filament-widgets/chart-widget.blade.php` meng-override view vendor (beban upgrade Filament 5); status dokumen masih string mentah (belum PHP Enum); `CSV/Excel` tidak memitigasi *formula injection* (`=`, `+`, `-`, `@`). | Beban pemeliharaan jangka panjang, risiko salah paham teks pengaturan nomor, potensi masalah minor saat migrasi hosting online atau upgrade Filament. | Rapikan `$fillable`, tambah PHP Enum `DocumentStatus`/`PaymentStatus`/`PaymentType`, perbaiki copywriting `CompanySettingsPage`, tambah guard `PHP_INT_MIN`, lengkapi filter `ActivityLogResource`, sanitasi sel diawali `=+-@` pada ekspor CSV/Excel. | M |
| **T-23** | **Rendah** | UX / Efisiensi Form | **FAKTA:** [InvoiceResource.php](file:///home/paulustimothy/projects/Coba/ce_yuli/app/Filament/Resources/InvoiceResource.php) memasang `->live()` pada `Repeater::make('items')`, lalu `invoice_summary` memanggil `calculateFormTotals($get)` dua kali (`state` + `helperText`) dan `belowCostWarnings($get('items'))` query ke DB pada tiap blur/perubahan baris. | Pada faktur puluhan–ratusan baris, tiap edit angka memicu roundtrip Livewire lambat & query ekstra ke tabel `items`. | Memoize hasil perhitungan/warning per request Livewire atau kurangi `live()` pada repeater besar (pakai kalkulasi saat tambah/blur harga saja atau Alpine di sisi klien untuk subtotal preview). | S |

### Contoh Patch / Diff yang Disarankan (TIDAK Diterapkan ke Project)

**Patch 1 — Perbaikan T-01 (HTTP 500 `/admin/print/*` saat guest):**
```diff
--- a/bootstrap/app.php
+++ b/bootstrap/app.php
@@ -15,6 +15,7 @@
         $middleware->trustProxies(
             at: env('TRUSTED_PROXIES') ?: null,
             headers: Request::HEADER_X_FORWARDED_PROTO,
         );
+        $middleware->redirectGuestsTo('/admin/login');
         $middleware->append(SecurityHeadersMiddleware::class);
     })
```

**Patch 2 — Perbaikan T-02 (`env()` di luar `config/`):**
```diff
--- /dev/null
+++ b/config/backup.php
@@ -0,0 +1,8 @@
+<?php
+
+return [
+    'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH', 'mysqldump'),
+    'mysql_path' => env('BACKUP_MYSQL_PATH', ''),
+    'extra_path' => env('BACKUP_EXTRA_PATH', ''),
+];
```
```diff
--- a/app/Services/BackupService.php
+++ b/app/Services/BackupService.php
@@ -77,7 +77,7 @@
             $extraCopied = false;
-            $extraDir = trim((string) ($setting->backup_extra_path ?: env('BACKUP_EXTRA_PATH', '')));
+            $extraDir = trim((string) ($setting->backup_extra_path ?: config('backup.extra_path', '')));
@@ -146,7 +146,7 @@
-        $mysqldump = env('BACKUP_MYSQLDUMP_PATH', 'mysqldump');
+        $mysqldump = (string) config('backup.mysqldump_path', 'mysqldump');
@@ -636,12 +636,12 @@
     private function resolveMysqlClientBinary(): string
     {
-        $configured = trim((string) env('BACKUP_MYSQL_PATH', ''));
+        $configured = trim((string) config('backup.mysql_path', ''));
         if ($configured !== '') {
             return $configured;
         }
 
-        $mysqldump = trim((string) env('BACKUP_MYSQLDUMP_PATH', 'mysqldump'));
+        $mysqldump = trim((string) config('backup.mysqldump_path', 'mysqldump'));
```

**Patch 3 — Perbaikan T-12 (`User::isOwner()` fail-closed):**
```diff
--- a/app/Models/User.php
+++ b/app/Models/User.php
@@ -41,6 +41,6 @@
     public function isOwner(): bool
     {
-        return ($this->role ?? 'owner') === 'owner';
+        return $this->role === 'owner';
     }
```

**Patch 4 — Perbaikan T-03 (deklarasi `ext-bcmath`):**
```diff
--- a/composer.json
+++ b/composer.json
@@ -10,6 +10,7 @@
     "require": {
         "php": "^8.3",
+        "ext-bcmath": "*",
         "barryvdh/laravel-dompdf": "^3.1",
```

**Patch 5 — Perbaikan T-14 (cegah `backup_extra_path` di folder publik):**
```diff
--- a/app/Filament/Pages/CompanySettingsPage.php
+++ b/app/Filament/Pages/CompanySettingsPage.php
@@ -136,7 +136,17 @@
-                        TextInput::make('backup_extra_path')->label('Folder Salinan Tambahan (mis. D:\Backup)')->maxLength(255),
+                        TextInput::make('backup_extra_path')
+                            ->label('Folder Salinan Tambahan (mis. D:\Backup)')
+                            ->maxLength(255)
+                            ->rules([
+                                fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
+                                    $path = trim((string) $value);
+                                    if ($path === '') {
+                                        return;
+                                    }
+                                    $realPublic = realpath(public_path());
+                                    $realTarget = realpath($path);
+                                    if ($realPublic && $realTarget && str_starts_with($realTarget, $realPublic)) {
+                                        $fail('Folder backup tidak boleh berada di dalam folder publik web server.');
+                                    }
+                                },
+                            ]),
```

---

## D. Hasil Uji Performa (Nyata, Skala Target Penuh)

Database uji sementara **`ce_yuli_scale_review`** (sudah dihapus setelah selesai) dengan migrasi repo terbaru (13 migrasi):
- `items`: **100.000** (36,6 MB) | `customers`: **20.000** (4,0 MB) | `suppliers`: **2.000** (0,3 MB)
- `invoices`: **500.000** (216,6 MB) | `invoice_items`: **2.000.000** (349,1 MB)
- `payments`: **400.000** (77,7 MB) | `stock_movements`: **3.000.000** (data 366,0 MB + indeks 429,0 MB = **795,0 MB**)
- **Total ukuran DB: 1.479,3 MB (1,48 GB)** pada MySQL 8.0.46 (`innodb_buffer_pool_size = 128 MB`).

| Operasi | Ukuran data | Waktu | Query | Delta/Peak Memori | EXPLAIN / Catatan | Target | Status |
|---|---:|---:|---:|---:|---|---:|---|
| List Item hal. 1 (`ORDER BY code` + COUNT) | 100k item | **38,2 ms** | 2 q | +0,0 MB | `items_code_unique` | < 1.000 ms | Lulus |
| Cari Item `LIKE '%FILTER%'` (4 kolom) + COUNT | 100k item | **3.044,4 ms** | 2 q | +0,0 MB | `type=index`, scan `Using where` | < 500 ms | **Gagal** |
| Cari Item prefix `code LIKE 'SP-0500%'` + COUNT | 100k item | **2,2 ms** | 2 q | +0,0 MB | `range` `items_code_unique` (Using index) | < 500 ms | Lulus |
| Async Select `Item::searchSelectOptions('005000')` (no match) | 100k item | **222,5 ms** | 1 q | +0,0 MB | Memindai seluruh 100k baris | < 500 ms | Lulus (tipis) |
| Async Select `Item::searchSelectOptions('FILTER')` (hit 50) | 100k item | **3,9 ms** | 1 q | +0,0 MB | Early exit LIMIT 50 | < 500 ms | Lulus |
| `Customer::orderBy('name')->pluck('name','id')` (`preload`) | 20k pelanggan | **24,7 ms** | 1 q | **+10,0 MB** | **673 KB JSON** dikirim tiap buka form | N/A (hapus preload) | **Buruk** |
| `Supplier::orderBy('name')->pluck('name','id')` (`preload`) | 2k supplier | **6,6 ms** | 1 q | +0,0 MB | **70 KB JSON** tiap buka form | N/A | Sedang |
| List Faktur hal. 1 (`ORDER BY id DESC` + COUNT) | 500k faktur | **529,8 ms** | 2 q | +0,0 MB | `COUNT(*)` 500k baris | < 1.000 ms | Lulus |
| Cari Faktur `LIKE '%PELANGGAN 12345%'` + COUNT | 500k faktur | **4.394,8 ms** | 2 q | +0,0 MB | Leading wildcard scan | < 1.000 ms | **Gagal** |
| Nav badge `invoices_unpaid` COUNT (cold) | 500k faktur | **3.265,0 ms** | 1 q | +0,0 MB | `n = 150.000` | < 1.000 ms | **Gagal** |
| Nav badge `invoices_overdue` EXISTS (cold) | 500k faktur | **5,1 ms** | 1 q | +0,0 MB | Early exit | < 1.000 ms | Lulus |
| `OwnerStatsWidget` (cold) | 500k / 400k / 100k | **2.888,6 ms** | 6 q | +0,0 MB | 6 query agregat SQL | < 1.000 ms | **Gagal** |
| `SalesAndPaymentsChart` 6 bulan (cold) | 500k / 400k | **2.963,0 ms** | 2 q | +0,0 MB | Invoice salah pilih `status_payment_status_idx` (`rows=246.870`, temp) | < 1.000 ms | **Gagal** |
| `InvoicePaymentBreakdownChart` (all, **uncached**) | 500k faktur | **2.485,4 ms** | 1 q | +0,0 MB | Tiap buka dashboard (`rows=246.870`) | < 1.000 ms | **Gagal** |
| `OverdueInvoicesWidget` hal. 1 (5 + COUNT) | 500k faktur | **3.137,3 ms** | 2 q | +0,0 MB | `n=48.621`, `rows=246.870`, `Using filesort` | < 1.000 ms | **Gagal** |
| `RecentInvoicesWidget` (latest 5) | 500k faktur | **0,8 ms** | 1 q | +0,0 MB | PK backward scan | < 1.000 ms | Lulus |
| `StockMovementResource` (bulan ini, 10 + COUNT) | 3M mutasi | **31,0 ms** | 3 q | +0,0 MB | `deferLoading()` + filter bulan | < 1.000 ms | Lulus |
| `StockMovementsRelationManager` item normal (~30 baris) | 3M mutasi | **6,5 ms** | 2 q | +0,0 MB | Index `item_id, movement_date` | < 1.000 ms | Lulus |
| `StockMovementsRelationManager` hot item (5.030 baris) | 3M mutasi | **47,0 ms** | 2 q | +0,0 MB | Window fn + `Using filesort` | < 1.000 ms | Lulus |
| `ReportService::summary('sales', 1 bulan)` | 500k faktur | **33,5 ms** | 1 q | +0,0 MB | Range `invoices_status_date_index` | < 1.000 ms | Lulus |
| `ReportService::summary('sales', 1 tahun)` | 500k faktur | **2.483,0 ms** | 1 q | +0,0 MB | Range 1 tahun (~167k faktur) | < 1.000 ms | **Gagal** |
| `ReportService::summary('profit', 1 bulan)` | 2M baris | **177,4 ms** | 2 q | +0,0 MB | Join `invoice_items` via FK (`rows=18.742 x 3`) | < 1.000 ms | Lulus |
| `ReportService::summary('receivables')` | 500k faktur | **1.425,5 ms** | 1 q | +0,0 MB | 150k belum lunas | < 1.000 ms | **Gagal** |
| `ReportService::paginate('profit_invoice', 1 bln)` | 2M baris | **341,6 ms** | 2 q | +0,0 MB | Correlated subquery per baris | < 1.000 ms | Lulus |
| `ReportService::paginate('profit_item', 1 bln)` | 2M baris | **193,8 ms** | 4 q | +0,0 MB | Alokasi largest-remainder | < 1.000 ms | Lulus |
| `ReportService::paginate('receivables_invoice')` | 150k unpaid | **2.843,3 ms** | 2 q | +0,0 MB | `rows=246.870`, `Using filesort` | < 1.000 ms | **Gagal** |
| `ReportService::paginate('receivables_customer')` | 150k unpaid | **3.124,8 ms** | 2 q | +0,0 MB | Group by `customer_name` (6.000 grup) | < 1.000 ms | **Gagal** |
| `ReportService::stockReport(false)` (array penuh) | 98k aktif | **4.526,8 ms** | - | **+56,0 MB** | Semua baris dimuat ke PHP RAM | < 3.000 ms | **Gagal** |
| `ReportService::receivablesReport()` (array penuh) | 150k unpaid | **11.823,8 ms** | - | **+412,0 MB** | Peak **532,5 MB** — OOM di PHP 128M/256M | < 3.000 ms | **Gagal** |
| `StockService::reconcile(false)` | 3M / 100k | **12.419,7 ms** | - | +2,0 MB | Peak 118,5 MB | Batch/CLI | Catatan |
| `BackupService::exportSql()` | 1,48 GB DB | **10.413,0 ms** | - | +0,0 MB | File **859,3 MB** (uncompressed) | Streaming | Perlu gzip |
| `BackupService::exportExcel()` | 4,02M baris | **516,7 ms** | - | +0,0 MB | Ditolak bersih (> 200.000 baris) | Ditolak | Lulus |
| `BackupService::exportCsvZip()` (`ce_yuli_review`) | 100k/400k/600k/80k | **7.990,0 ms** | - | +10,0 MB | Zip **4,66 MB** (header saja, tanpa `*_items`) | Streaming | Lulus* |
| `ReportService::exportExcel('profit', 1 bln)` (`ce_yuli_review`) | ~4k inv / 16k baris | **2.960,0 ms** | - | **+48,0 MB** | Xlsx **0,70 MB** | < 10 s | Waspada OOM 50k |
| `InitialStockImportService::preview()` | **10.000 baris** xlsx | **3.474,8 ms** | - | **+134,0 MB** | Peak 262,5 MB, JSON Livewire **2,59 MB** | Streaming | **Gagal** |
| `DomPDF` faktur **1 baris** | 1 baris | **259,0 ms** | - | Peak 56,5 MB | PDF **962,3 KB** (font embedded) | < 3.000 ms | Lulus |
| `DomPDF` faktur **200 baris** | 200 baris | **2.271,4 ms** | - | **Peak 140,5 MB** | 14 hal, **melewati PHP default 128M!** | < 3.000 ms | **Gagal (RAM)** |
| `BackupService::exportSql` + `mysql` restore (`ce_yuli_review`) | 188,62 MB dump | **2,79 s / 51,99 s** | - | Peak 40,5 MB | Semua 11 metrik paritas MATCH | Konsisten | Lulus |
| `exportCsvZip` di skala 500k/3M | 500k/2M/3M/400k | *tidak terverifikasi* | - | - | Tidak dijalankan untuk menghemat waktu & disk | Streaming | - |
| `mysql` restore di skala 500k/3M (~859 MB) | 859,3 MB dump | *tidak terverifikasi* | - | - | Estimasi **DUGAAN**: ~4–5 menit (ekstrapolasi linear dari 52 s / 189 MB) | - | - |
| `InitialStockImportService::preview` 100.000 baris | 100k baris | *tidak terverifikasi* | - | - | Estimasi **DUGAAN**: ~1,3+ GB RAM & ~26 MB JSON (OOM) | - | - |

**Estimasi titik jebol (FAKTA + DUGAAN):**
- **~10k–20k baris Excel import**: bagian pertama yang jebol (memori PHP & payload Livewire).
- **Faktur 200 baris PDF**: jebol langsung di default Docker `memory_limit = 128M` (sejak baris pertama sekalipun data DB masih kosong!).
- **~50k–100k faktur / 150k pelanggan+piutang**: dashboard mulai terasa lambat > 2 detik; pencarian `LIKE '%...%'` dan `preload()` pelanggan mulai mengganggu produktivitas.
- **500k faktur / 3M mutasi stok**: dashboard cold **~14,8 s**, warm **~5,6 s**, `receivablesReport()` OOM, dan retensi 30 backup SQL tak terkompresi (~25,8 GB) akan menghabiskan disk server kantor kecil.

---

## E. Hasil Uji Skenario Bisnis

| Skenario | Hasil | Bukti nyata |
|---|---|---|
| Race condition stok (2 worker paralel, stok = 1, qty = 1 masing-masing) | **Lulus** | Worker 0 ditolak (`DomainException: tidak mencukupi. Tersedia: 0 PCS`), Worker 1 terbit `00001`, stok akhir = **0** (tidak minus). |
| Double-click / double-issue faktur draft yang sama (2 worker paralel) | **Lulus** | Tepat 1 sukses (`00002`), 1 ditolak (`Hanya Faktur berstatus Draft`), stok terpotong **1 kali**. |
| Race condition nomor dokumen (6 proses paralel tahun 2099, MySQL) | **Lulus** | `phpunit --group mysql`: **2/2 lulus (9 assertions, 1,2 s)** menghasilkan `00001..00006` tanpa deadlock; duplikat `(doc_year, number)` ditolak `QueryException`. |
| Aturan stok SJ -> Faktur (potong sekali) | **Lulus** | `afterDN = 5`, `afterInv = 5` (tidak terpotong dua kali). |
| Void berantai: Void Faktur dengan pembayaran aktif | **Lulus** | Ditolak: *"Faktur yang sudah ada pembayaran tidak bisa dibatalkan sebelum pembayarannya dibatalkan."* |
| Void berantai: Void SJ dengan Faktur aktif | **Lulus** | Ditolak: *"Surat Jalan yang sudah memiliki Faktur aktif tidak dapat dibatalkan sebelum Fakturnya dibatalkan."* |
| Void Stok Masuk yang membuat stok minus | **Lulus** | Ditolak: *"Stok ... tidak mencukupi. Tersedia: 0 PCS, dibutuhkan: 3 PCS."* (`allowNegativeOverride: false`). |
| **Faktur Cash otomatis Lunas** | **Gagal / Berbeda dari klaim** | `invC_payment_status = belum_lunas` (`payment_type = cash`). Sesuai `README.md`, bertentangan dengan klaim aturan di brief. |
| Snapshot modal pada laporan laba setelah master item diubah | **Lulus** | Master diubah `cost_price=999999, sell_price=1999999`; `profitReport()` tetap menghasilkan `hpp=100000, revenue=150000`. |
| Pembulatan & perhitungan: `6.700.000 + PPN 11%` | **Lulus** | `sub=6700000, dpp=6700000, ppn=737000, total=7437000`. |
| Pembulatan & perhitungan: `2,5 x 45.000 + PPN 11%` | **Lulus** | `sub=112500, ppn=12375, total=124875`. |
| Pembulatan setengah naik per baris: `1,5 x 9.999` (1 & 2 baris + PPN 11%) | **Lulus** | 1 baris = `14999`; 2 baris = `29998`, `ppn=3300`, `total=33298`. |
| Scan IEEE float trap (`qty x.xx5` & `PPN 11%` step 50) | **Lulus** | 0 mismatch pada sampel uji (`1.005 x 100 = 101`, `10.050 x 11% = 1.106`, dll.). |
| `allocateLineDiscounts` > Rp 3 miliar **tanpa `ext-bcmath`** | **Gagal (Crash)** | `TypeError: intdiv(): Argument #1 ($num1) must be of type int, float given`. |
| `Terbilang`: `0`, `1.000`, `11.000`, `100.000`, `1.100.000`, `7.437.000`, `-5.000`, `1e9`, `1e12`, `1e15` | **Lulus** | Semua teks baku benar (`Seribu rupiah`, `Sebelas ribu rupiah`, `Tujuh juta empat ratus tiga puluh tujuh ribu rupiah`, dll.). |
| `Terbilang(PHP_INT_MIN)` | **Gagal** | `TypeError` karena `abs(PHP_INT_MIN)` menjadi `float`. |
| Immutability Eloquent: `Invoice::delete()` pada status `terbit` | **Lulus** | Ditolak `DomainException`. |
| Immutability Eloquent: `Invoice::update()` & `InvoiceItem::update()` pada `terbit` | **Gagal** | `total` berubah dari `166500` ke `1`, `quantity` berubah dari `1` ke `99` (tanpa `updating` guard). |
| Immutability Eloquent: `ActivityLog::delete()` | **Gagal** | Baris log berhasil dihapus (tanpa `deleting` guard). |
| Akses guest browser ke `/admin/print/*` | **Gagal** | HTTP **500** (`Route [login] not defined`), seharusnya redirect 302 `/admin/login`. |
| Backup SQL + Restore MySQL ke DB kosong (`ce_yuli_review`) | **Lulus** | 11/11 metrik paritas **MATCH** (jumlah baris semua tabel, total `current_stock = 2264924.500`, total ledger `1600422.500`, total piutang `9457742900`, `document_counters` identik). *(Catatan: selisih `current_stock` vs `ledger` di `ce_yuli_review` memang berasal dari script seed lama yang mengisi tabel langsung tanpa sinkronisasi penuh, bukan error restore).* |
| Zona waktu `Asia/Jakarta` & `doc_year` reset tahun | **Lulus** | `config('app.timezone') = Asia/Jakarta`, `now()->timezoneName = Asia/Jakarta`, `doc_year = 2097` untuk transaksi uji 2097. |
| Test suite otomatis (`php artisan test`) | **Lulus (sebagian skipped)** | 74 test: **72 passed, 2 skipped** (11.163 assertions, 11,19 s); 2 test skipped adalah grup `mysql` (lulus terpisah). |

---

## F. Analisis Fitur (Realita Distributor Sparepart Indonesia)

### 1. Wajib ditambah / dibereskan sebelum go-live
- **Keputusan tegas Faktur Cash** (auto-lunas vs manual) & SOP kasir (usaha: **S**).
- **Kota dinamis pada Tanda Terima** (`company_city` di Settings, hapus `"Jakarta Pusat"`) + putuskan nasib tabel `invoice_receipts` (usaha: **S–M**).
- **Histori perubahan harga modal & harga jual manual** pada `EditItem` serta diff di `CompanySettingsPage` ke `ActivityLog` (usaha: **S**).
- **Validasi tanggal & persentase** (`due_date >= date`, `valid_until >= date`, `ppn_rate` 0–100, `discount_value <= 100` saat persen) (usaha: **S**).
- **Kompresi backup SQL (`gzip`) + jadwal uji restore berkala** + off-site copy yang benar-benar terpasang (usaha: **S–M**).

### 2. Sebaiknya ditambah kemudian (30 hari – 6 bulan)
- **Retur penjualan & retur pembelian / nota kredit** (sangat sering di sparepart: barang salah seri/cocok-cocokan bengkel!). Effort: **L**.
- **Hutang supplier (AP) & jatuh tempo pembelian** (saat ini `StockIn` belum melacak lunas/belum lunas ke supplier!). Effort: **M–L**.
- **Multi-harga / diskon per pelanggan atau kelompok pelanggan** (bengkel langganan vs toko vs eceran). Effort: **M**.
- **Barang terlaris & *slow-moving* / *dead stock*** (penting agar modal tidak macet di sparepart jarang laku). Effort: **M**.
- **Kirim PDF / pengingat piutang lewat WhatsApp** (tautan `wa.me` template pesan saja sudah sangat membantu tanpa API berbayar). Effort: **S**.
- **Multi-user & Role (Admin / Gudang / Sales)** — struktur Policy (`BaseOwnerPolicy`, `DraftOnlyPolicy`) sudah cukup rapi untuk diperluas dengan Spatie Permission / enum role, ditambah **2FA**. Effort: **M**.
- **Dukungan barcode / SKU scan** jika gudang mulai pakai scanner USB (cukup prefix search cepat pada `code`). Effort: **S–M**.
- **Pencatatan Nomor Seri Faktur Pajak / CoreTax & penyesuaian PPN/DPP Nilai Lain** bila perusahaan berstatus PKP (wajib konsultasi akuntan!). Effort: **M–L**.

### 3. Layak dihapus atau disederhanakan
- **`maatwebsite/excel`:** tidak dipakai langsung di kode mana pun (hanya memanfaatkan `PhpOffice\PhpSpreadsheet` secara transitif) — hapus atau ganti langsung ke `phpoffice/phpspreadsheet` / streaming OpenSpout.
- **Override `resources/views/vendor/filament-widgets/chart-widget.blade.php`:** hapus jika tidak ada perubahan esensial agar upgrade Filament 5 tidak rawan konflik.
- **Aksi `Backup Manual Excel` (limit 200k baris) di UI:** pada bisnis yang menuju 500k faktur / 3M mutasi, fitur ini akan terus gagal dan membingungkan Owner. Cukup SQL (`.sql.gz`) untuk backup penuh dan CSV/Excel per laporan terfilter.
- **`public $previewRows` di halaman Import Stok Awal:** sederhanakan menjadi pratinjau 50–100 baris pertama dari file/staging server agar tidak membebani browser.
- **Belum perlu dibuat (over-engineering untuk 1 gudang / 1 Owner):** multi-gudang, multi-perusahaan, akuntansi double-entry penuh/jurnal umum otomatis, aplikasi mobile native, atau partisi DB rumit sebelum melampaui ~5 juta baris `stock_movements`.

---

## G. Checklist Go-Live (Berurutan)

1. [ ] Perbaiki **T-01** (`redirectGuestsTo('/admin/login')`) dan ubah test `ReceiptPrintTest` ke `get()` -> 302.
2. [ ] Perbaiki **T-02** (`config/backup.php`, hilangkan seluruh `env()` di `BackupService.php`).
3. [ ] Perbaiki **T-03** (`ext-bcmath` di `composer.json` dan pastikan aktif di PHP server produksi).
4. [ ] Perbaiki **T-04** (`php.ini` produksi: `memory_limit >= 256M/512M`, `upload_max_filesize >= 64M`, `post_max_size >= 64M`, `expose_php = Off`, OPcache on) & uji cetak PDF 200 baris.
5. [ ] Perbaiki **T-05** (`composer audit` bersih atau dokumentasikan risiko/mitigasi tertulis) & hapus `maatwebsite/excel` jika tidak dipakai.
6. [ ] Perbaiki **T-06** (bersihkan atau commit migrasi `invoice_receipts` di DB lokal — jangan `migrate:fresh` di data asli).
7. [ ] Konfirmasi tertulis ke Owner mengenai **T-07** (Faktur Cash manual vs auto-lunas), **T-15** (kota pada Tanda Terima & Tukar Faktur vs sisa tagihan), serta verifikasi akuntan (PPN & meterai).
8. [ ] Perbaiki **T-12** (`User::isOwner()` fail-closed) dan **T-14** (validasi `backup_extra_path` di luar `public_path()`).
9. [ ] Terapkan perbaikan performa dasar (**T-09** hapus `preload()` 20k pelanggan, **T-08** cache `InvoicePaymentBreakdownChart` & indeks `OverdueInvoicesWidget`, **T-16** hapus indeks duplikat, **T-18** self-host font lokal).
10. [ ] Terapkan **T-11** (kompresi backup `.sql.gz`, `chmod 0600`, samakan user `scheduler` & `app`, pasang folder backup **off-site / HDD eksternal**), dan **uji restore ke DB kosong** minimal 1 kali di komputer produksi.
11. [ ] Pastikan `.env.production`: `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true` (jika HTTPS), `LOG_STACK=daily`, `TRUSTED_PROXIES` spesifik (bukan `*`). Jalankan `config:cache`, `route:cache`, `view:cache`.
12. [ ] Siapkan scheduler (`schedule:work` Linux/Docker atau Task Scheduler Windows), uji 1 kali backup otomatis jam `17:30`, dan pastikan disk bebas minimal **3–5x** ukuran backup terkompresi.

---

## H. Roadmap Perbaikan

- **Sebelum go-live (Prioritas P0, ~3–5 hari kerja):**
  T-01, T-02, T-03, T-04, T-05, T-06, T-07, T-12, T-14, T-15 (kota + label PPN/DPP PDF), T-11 (`gzip` + `chmod 0600` + off-site + permission container), hapus `->preload()` pelanggan/supplier (T-09 bagian awal), self-host font (T-18), dan jalankan `config/route/view:cache` (T-20).
- **30 hari pertama (Prioritas P1, ~1–2 minggu kerja):**
  Perbaikan dashboard caching & query `OverdueInvoicesWidget`/`SalesAndPaymentsChart` (T-08), `FULLTEXT` / prefix search (T-09), streaming `exportExcel()` laporan (T-10), guard `updating` pada model terbit + append-only `ActivityLog` + audit perubahan harga manual (T-13), perbaikan `stock:reconcile --fix` & validasi tanggal/persen (T-19), rapikan test konkurensi dari `review-tmp/` + tambah test MySQL restore (T-17), hapus indeks duplikat (T-16), dan tambah `wa.me` template pengingat piutang.
- **3–6 bulan (Prioritas P2):**
  Refactor Import Stok Awal ke streaming OpenSpout/CSV + queue job (T-10 penuh), background backup job untuk aksi UI manual (T-11 penuh), retur penjualan/pembelian & hutang supplier, multi-harga per pelanggan, laporan *slow-moving*, dukungan multi-user/role + 2FA, PHP Enum status & `$fillable` eksplisit (T-22), dan strategi arsip tahunan `stock_movements`.

---

## I. Batas Review Ini & Hal yang Perlu Diperiksa Manusia

**Yang tidak sempat / tidak bisa diverifikasi dalam review ini:**
- **Eksekusi runtime `docker compose build` & `up`:** Dockerfile/Compose direview secara statis (tidak dibuild/dijalankan di sini), termasuk perilaku Apache worker vs `scheduler` pada volume bersama.
- **Uji UI end-to-end di browser nyata** (layout visual responsif, perilaku Livewire 3/Filament 5 saat jaringan lambat, popup blocker `window.open` pada Tanda Terima, TTFB HTTP Apache produksi).
- **Skala penuh pada 3 operasi berat:** `exportCsvZip()` pada 500k/2M/3M/400k, `mysql` restore dump **859,3 MB** (baru diuji penuh pada dump 188,62 MB `ce_yuli_review`), dan `InitialStockImportService::preview()` pada 100.000 baris xlsx (baru diuji pada 10.000 baris).
- **Kesesuaian di lingkungan Windows / Task Scheduler** jika server kantor memakai Windows native (bukan Linux/Docker).
- **Simulasi listrik mati / disk penuh sungguhan** di tengah transaksi MySQL dan tengah `mysqldump` (hanya direview via kode shutdown handler & uji disk space mock yang sudah ada).

**Yang wajib diperiksa manusia:**
- **Akuntan / konsultan pajak:** (*perlu diverifikasi akuntan*) tarif & mekanisme PPN terbaru (termasuk aturan **PMK 131/2024** tentang DPP Nilai Lain 11/12 & PPN 12% bila relevan untuk jenis usaha/PKP), cara tampilan DPP/PPN pada faktur yang memakai diskon, apakah faktur non-PPN boleh menampilkan `"PPN 11% Rp 0"`, kewajiban Bea Meterai **UU No. 10/2020** (batas > Rp 5.000.000 untuk dokumen pernyataan jumlah uang/pelunasan), serta aturan Tanda Terima/Tukar Faktur untuk faktur yang sudah dibayar sebagian.
- **Uji cetak fisik di printer klien:** ukuran kertas A4/A5/Letter, font fallback Linux (`DejaVu Serif`) vs Windows (`Times New Roman`), ukuran kotak meterai fisik (~20×25 mm atau e-meterai), serta keterbacaan cetak multi-halaman (> 1 halaman).
- **Owner:** keputusan tertulis atas `Faktur Cash` (manual vs otomatis lunas) dan prosedur penyimpanan backup fisik di luar komputer server kantor (mencegah kehilangan data akibat pencurian, kebakaran, atau ransomware).