**Lingkungan terverifikasi (FAKTA):** PHP `8.3.6`, Laravel `13.48.0`, Filament `5.12.6`, Livewire `v4.4.13`, DomPDF `3.1.2`, Maatwebsite Excel `4.0.7`, MySQL `8.0.46`, timezone `Asia/Jakarta`, locale `id` (composer.json, config/app.php, output `php artisan about`).

---

## **A. Ringkasan Eksekutif**

**Verdict: NO-GO** untuk produksi pada skala data besar (dan **Go dengan syarat ketat** hanya jika skala awal masih kecil < 5.000 faktur & wajib tutup celah keamanan/integritas lebih dulu).

**5 Alasan Utama:**

1.  **Backup Excel/CSV dan Ekspor Laporan OOM Crash pada Data Besar (Kritis):** `BackupService::datasets()` (BackupService.php) dan `ReportService::exportExcel()` (ReportService.php) memuat seluruh tabel ke memori PHP sekaligus. Diuji pada 100k item / 100k faktur / 600k mutasi stok dengan limit 512 MB, ketiganya **crash Fatal Error OOM (`EXIT:255`)**. Pada skala target 3 juta `stock_movements`, limit baris `.xlsx` (1.048.576 baris) juga pasti terlampaui. Fatal OOM memotong proses sebelum `catch (\Throwable)` di `BackupService::run()` berjalan sehingga status gagal tidak tercatat di dashboard.
2.  **Deadlock Penomoran Tahun Baru & Ketiadaan Constraint Unik Nomor di DB (Kritis):** Simulasi 6 proses bersamaan saat dokumen pertama tahun baru (`DocumentNumberService::generate()`, DocumentNumberService.php) memicu **5 dari 6 worker gagal karena `SQLSTATE[40001]: 1213 Deadlock found`** (gap lock MySQL InnoDB pada baris counter yang belum ada). Di sisi skema, kolom `number` pada `invoices`, `delivery_notes`, `quotations`, dan `stock_ins` hanya memakai `index()`, tanpa constraint `unique` per tahun (2026_12_16_000004_create_sales_tables.php).
3.  **Lubang Otorisasi & Tidak Ada Guard Imutabilitas Level Model (Tinggi):** `StockMovementResource` tidak punya `Policy`, `BaseOwnerPolicy` tidak mendefinisikan `deleteAny`/`forceDelete*`/`restore*`, `strictAuthorization()` Filament tidak diaktifkan, dan `User::canAccessPanel()` mengizinkan `['owner', 'admin', 'gudang', 'sales']` (User.php). Hasil uji HTTP nyata: user `sales` mendapat **HTTP 200** pada `/admin` (seluruh KPI laba/piutang Owner) dan `/admin/stock-movements` (bisa lihat modal), serta `canDelete(StockMovement)` dan `canDeleteAny(Invoice)` bernilai **`true`**. Selain itu, dokumen terbit bisa diubah/dihapus langsung di level Eloquent karena tidak ada `updating`/`deleting` event guard dan semua model memakai `$guarded = ['id']`.
4.  **Query Full-Table Scan, N+1/Window Cost & Bottleneck Dashboard/Laporan (Tinggi):** Tidak ada index pada `invoices.date`, `invoices.due_date`, `stock_ins.date`, `payments.payment_date`, dan hampir seluruh filter tanggal memakai `whereDate(...)` yang membunuh index. Pada skala 20% transaksi (100k faktur / 600k mutasi): pencarian `ListStockMovements` memakan **9.815 ms** (~9,8 detik), laporan laba per faktur 1 tahun **3.961 ms**, grafik dashboard **1.456 ms (+50 MB RAM)**, dan `Cetak PDF 200 baris` **4.636 ms** (melebihi target < 3 detik).
5.  **Konfigurasi Produksi, Test Suite & Konsistensi Aturan Bisnis Belum Bersih (Tinggi):** `php artisan test` **gagal** (38 passed, 1 failed pada ItemPhotoSeederTest.php), Pint **gagal** di 2 file, `composer audit` menemukan 2 kerentanan (`guzzlehttp/guzzle` High, `nette/php-generator` Medium), `.env` berstatus `APP_DEBUG=true`, tidak ada security headers, dan aturan bisnis **Faktur Cash di kode bertolak belakang dengan PRD** (PRD: Cash otomatis Lunas saat terbit; Kode: Cash dimulai `belum_lunas` karena perubahan di `note.txt`).

---

## **B. Scorecard (0–10)**

| Aspek                       | Skor         | Alasan Singkat (Fakta Terverifikasi)                                                                                                                                                                                                                                                                                                                                                                             |
| --------------------------- | ------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Keamanan**                | **4,5 / 10** | Login throttled (5/menit) & DomPDF `enable_remote=false` + path traversal backup terproteksi (`realpath`). Namun `.env` `APP_DEBUG=true`, `SESSION_ENCRYPT=false`, tanpa 2FA, tanpa security headers, `StockMovement` tanpa Policy, `sales` tembus `/admin` & `/admin/stock-movements` (HTTP 200), `$guarded=['id']` di semua model, dan 2 advisory `composer audit`.                                            |
| **Integritas Data**         | **6,0 / 10** | `lockForUpdate()` berhasil mencegah race kondisi stok minus (1 dari 4 lolos) dan double-convert SJ/Penawaran. Namun `DocumentNumberService` deadlock saat pergantian tahun baru, tanpa DB unique constraint nomor per tahun, tanpa model-level immutability guard, bug prorata diskon `allocateLineDiscounts()` selisih Rp1, serta konversi SJ→Faktur tidak memvalidasi kesamaan qty/item di server saat terbit. |
| **Performa & Skalabilitas** | **3,5 / 10** | Select item sudah async `limit(50)`, tetapi pencarian memakai `LIKE '%...%'` (scan indeks penuh), index tanggal/jatuh tempo hilang + `whereDate()`, chart dashboard memuat ratusan ribu model Eloquent ke RAM, `BackupService` & `ReportService` ekspor Excel/CSV OOM crash di 512 MB pada 100k data, `ListStockMovements` search 9,8 detik di 600k baris, PDF 200 baris 4,6 detik.                              |
| **Kesiapan Operasional**    | **4,5 / 10** | Tersedia `stock:reconcile`, `backup:run`, `restoreSql` (terbukti restore round-trip MySQL cocok 100% di dataset kecil), dan `WINDOWS_SETUP.md`. Namun jadwal `23:00` terlewat jika PC kantor mati malam, `mysqldump` buffer seluruh output di RAM (228 MB peak pada dump 188 MB), upload restore dibatasi 100 MB, tidak ada log rotation (`single` log), dan belum ada health/backup-missed recovery.            |
| **Kualitas Kode**           | **7,0 / 10** | Pemisahan `App\Services\*` dari Filament Resource rapi dan mudah dibaca. Namun masih memakai `float` untuk stok & tarif PPN, tanpa Enum PHP 8.1+ (string status tersebar), Pint gagal di 2 file, `ItemPhotoSeeder` kosong meski ada gambar di `database/seeders/images/`, dan duplikasi logika minor di Resource pages.                                                                                          |
| **Kelengkapan Fitur**       | **7,0 / 10** | Alur inti Penawaran → SJ → Faktur → Pembayaran parsial, snapshot modal/harga, void berantai, terbilang, meterai, impor stok awal, dan 5 laporan sudah tersedia. Celah lapangan besar: belum ada retur jual/beli, hutang supplier, stok opname terstruktur, filter/pencarian merk kendaraan di form, diskon per item, dan status Penawaran/SJ tanpa audit log untuk Approve/Reject.                               |
| **Kualitas Test**           | **5,5 / 10** | 38 test (315 assertions) mencakup Lampiran A, alur stok/void, dan Livewire dasar dengan baik. Namun `php artisan test` **gagal** karena `ItemPhotoSeederTest` dibiarkan default (`GET /` expect 200), seluruh test jalan di SQLite `:memory:` sehingga tidak menangkap deadlock MySQL, OOM skala besar, maupun bug akses `sales` user.                                                                           |

---

## **C. Tabel Temuan (Diurutkan dari Severity Tertinggi)**

### **1\. \[REV-01\] Kritis · Performa & Operasional · `BackupService` & `ReportService` OOM Crash + Lampaui Batas Baris Excel**

- **Bukti (FAKTA):**
    - BackupService.php:341-405 memanggil `->get()` tanpa chunk pada seluruh tabel (`Item`, `Invoice`, `Payment`, `StockMovement`).
    - BackupService.php:137-162 memanggil `File::put($targetPath, $process->getOutput())` yang menahan seluruh stdout `mysqldump` dalam string PHP.
    - ReportService.php:21-214,641-705 memuat seluruh record ke array PHP lalu memanggil `$sheet->fromArray()`.
    - Hasil eksekusi nyata pada `ce_yuli_review` (100k item, 100k faktur, 600k mutasi) dengan `-d memory_limit=512M`:
        - `BackupService::exportExcel()` → **Fatal Error OOM** di `HasAttributes.php:839` (`EXIT:255`).
        - `BackupService::exportCsvZip()` → **Fatal Error OOM** di `HasAttributes.php:823` (`EXIT:255`).
        - `ReportService::exportExcel('stock')` → **Fatal Error OOM** di `Cells.php:415` (`EXIT:255`).
        - `ReportService::exportExcel('sales'/'profit')` → **Fatal Error OOM** di `zipstream-php/src/File.php:334` (`EXIT:255`).
        - `BackupService::exportSql()` → dump 188,14 MB membutuhkan **228,65 MB peak RAM** (pada skala penuh ~900 MB–1 GB akan OOM di `memory_limit=512M`).
    - Selain itu, BackupService.php:79-89 hanya menangkap `\Throwable`, tidak menangkap PHP Fatal Error OOM, sehingga status `last_backup_status` tidak berubah menjadi `failed`.
    - BackupPage.php:60 membatasi upload restore maksimal `102400` KB (100 MB), padahal dump 20% skala sudah 188,14 MB.
- **Dampak Nyata bagi Bisnis:** Backup harian otomatis & ekspor laporan lumpuh total saat transaksi membesar; Owner menyangka backup aman padahal gagal diam-diam; restore via UI mustahil saat ukuran DB > 100 MB; file `.xlsx` tidak mampu menampung 3 juta mutasi stok (batas format `.xlsx` = 1.048.576 baris).
- **Perbaikan yang Disarankan (REKOMENDASI):**

    ```
    diff--- a/app/Services/BackupService.php+++ b/app/Services/BackupService.php@@ -150,15 +150,14 @@         $args[] = (string) $dbConfig['database'];-        $process = new Process($args, null, $env);-        $process->setTimeout(120);-        $process->run();--        if (! $process->isSuccessful()) {-            throw new \RuntimeException('mysqldump gagal: '.$process->getErrorOutput());-        }--        File::put($targetPath, $process->getOutput());+        $fh = fopen($targetPath, 'wb');+        $process = new Process($args, null, $env);+        $process->setTimeout(900);+        $process->run(function (string $type, string $buffer) use ($fh): void {+            if ($type === Process::OUT) {+                fwrite($fh, $buffer);+            }+        });+        fclose($fh);+        if (! $process->isSuccessful()) {+            @unlink($targetPath);+            throw new \RuntimeException('mysqldump gagal: '.$process->getErrorOutput());+        }
    ```

    1.  Stream output `mysqldump` langsung ke file (`proc_open` stdout ke file handle atau `> file`) dan kompres `.sql.gz` agar RAM PHP O(1).
    2.  Untuk backup CSV: stream per 2.000 baris memakai `cursor()` / `chunkById()` langsung ke `fopen` CSV lalu masukkan ke `ZipArchive`. Untuk backup Excel pada data besar: jadikan opsional/dibatasi master+tahun berjalan atau split sheet per 500k baris, dan tangkap shutdown error (`register_shutdown_function`) untuk menandai `last_backup_status = 'failed'`.
    3.  Untuk `ReportService::exportExcel`: gunakan `FromQuery` + `WithChunkReading` / streaming `OpenSpout` atau `CSV` dengan `chunkById()`, serta wajibkan filter rentang tanggal maksimal (misal 3 bulan) untuk ekspor per item.

- **Estimasi Usaha:** **L**

---

### **2\. \[REV-02\] Kritis · Integritas Data · Deadlock Penomoran Awal Tahun & Tanpa Constraint Unik DB**

- **Bukti (FAKTA):**
    - DocumentNumberService.php:25-40 menjalankan `DocumentCounter::where('type', $type)->where('year', $year)->lockForUpdate()->first()`, lalu jika kosong memanggil `DocumentCounter::create(...)`.
    - Uji multi-proses pada `ce_yuli_review` (`review-tmp/verify_extra.php` tahun `2031`): 1 worker berhasil (`00001`), **5 worker lain crash dengan `SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock`**.
    - DocumentNumberService.php:31: `$hasPreviousYear = DocumentCounter::where('type', $type)->exists()` tidak mengecek `year < $year`. Jika ada faktur 2026 lalu user input faktur backdated 2025, sistem memakai `1` (terverifikasi: `Backdated 2025 ... => 00001` meski `start_number=914`).
    - 2026_12_16_000004_create_sales_tables.php:13,56,89 dan 2026_12_16_000003_create_stock_tables.php:13: kolom `number` tidak memiliki unique constraint `(doc_year, number)` di database.
- **Dampak Nyata bagi Bisnis:** Saat pergantian tahun baru (atau jenis dokumen pertama di tahun baru) dengan lebih dari 1 tab/permintaan bersamaan, penerbitan dokumen gagal dengan SQL error 500. Tanpa constraint unik di DB, celah aplikasi/tinker dapat membuat dua faktur bernomor sama di tahun yang sama.
- **Perbaikan yang Disarankan (REKOMENDASI):**

    ```
    diff--- a/app/Services/DocumentNumberService.php+++ b/app/Services/DocumentNumberService.php@@ -22,19 +22,15 @@         };         $next = DB::transaction(function () use ($type, $year, $startNumber): int {+            $hasPreviousYear = DocumentCounter::where('type', $type)->where('year', '<', $year)->exists();+            $initialLast = ($hasPreviousYear ? 1 : max(1, $startNumber)) - 1;+            DB::table('document_counters')->insertOrIgnore([+                'type' => $type, 'year' => $year, 'last_number' => $initialLast,+                'created_at' => now(), 'updated_at' => now(),+            ]);+             $counter = DocumentCounter::where('type', $type)                 ->where('year', $year)                 ->lockForUpdate()-                ->first();--            if (! $counter) {-                $hasPreviousYear = DocumentCounter::where('type', $type)->exists();-                $nextNumber = $hasPreviousYear ? 1 : max(1, $startNumber);-                DocumentCounter::create([-                    'type' => $type,-                    'year' => $year,-                    'last_number' => $nextNumber,-                ]);--                return $nextNumber;-            }+                ->firstOrFail();             $counter->last_number++;             $counter->save();
    ```

    1.  Gunakan `INSERT IGNORE INTO document_counters (type, year, last_number, ...) VALUES (?, ?, ?, ...)` terlebih dahulu sebelum `SELECT ... FOR UPDATE`, agar baris pasti ada dan InnoDB hanya mengunci baris tersebut (tanpa gap-lock deadlock).
    2.  Tambahkan kolom generated/stored `doc_year SMALLINT GENERATED ALWAYS AS (YEAR(date)) STORED` dan `UNIQUE INDEX (doc_year, number)` pada `invoices`, `delivery_notes`, `quotations`, `stock_ins`.

- **Estimasi Usaha:** **M**

---

### **3\. \[REV-03\] Tinggi · Keamanan & Otorisasi · Akses Non-Owner Tembus Dashboard, Kartu Stok & Bulk Delete Policy**

- **Bukti (FAKTA):**
    - `app/Policies/StockMovementPolicy.php` **tidak ditemukan**.
    - User.php:37-40: `canAccessPanel()` mengizinkan `['owner', 'admin', 'gudang', 'sales']`.
    - AdminPanelProvider.php:26-79: tidak mengaktifkan `->strictAuthorization()`. Sesuai helpers.php:60-93, jika policy atau method policy tidak ada dan strict mode mati, Filament mengembalikan `Response::allow()`.
    - BaseOwnerPolicy.php:8-34: tidak mendefinisikan `deleteAny`, `forceDelete`, `forceDeleteAny`, `restore`, `restoreAny`, `replicate`.
    - 5 widget dashboard (`OwnerStatsWidget`, `SalesAndPaymentsChartWidget`, `InvoicePaymentBreakdownChartWidget`, `RecentInvoicesWidget`, `OverdueInvoicesWidget`) tidak mengimplementasikan `canView()`.
    - Uji langsung di `ce_yuli_review` sebagai user `role = 'sales'`:
        - `GET /admin` → **HTTP 200** (melihat seluruh omzet, pembayaran, piutang, stok menipis).
        - `GET /admin/stock-movements` → **HTTP 200** (melihat harga modal dan mutasi stok).
        - `StockMovementResource::canDelete(...)` → **`true`**; `InvoiceResource::canDeleteAny()` → **`true`**.
- **Dampak Nyata bagi Bisnis:** Saat ini Owner tunggal masih aman, tetapi begitu akun `sales`/`gudang`/`admin` ditambahkan (padahal `User::canAccessPanel()` sudah membolehkannya), staf bisa langsung melihat omzet, piutang, harga modal di Kartu Stok, dan celah bulk action terbuka jika ditambahkan.
- **Perbaikan yang Disarankan (REKOMENDASI):**

    ```
    diff--- a/app/Policies/BaseOwnerPolicy.php+++ b/app/Policies/BaseOwnerPolicy.php@@ -31,4 +31,11 @@     public function delete(User $user, Model $model): bool     {         return $user->isOwner();     }++    public function deleteAny(User $user): bool { return false; }+    public function forceDelete(User $user, Model $model): bool { return false; }+    public function forceDeleteAny(User $user): bool { return false; }+    public function restore(User $user, Model $model): bool { return false; }+    public function restoreAny(User $user): bool { return false; }+    public function replicate(User $user, Model $model): bool { return false; } }
    ```

    1.  Buat `StockMovementPolicy` (extend `BaseOwnerPolicy` dengan `create/update/delete` = `false`).
    2.  Tambahkan `deleteAny`, `forceDelete`, `forceDeleteAny`, `restore`, `restoreAny`, `replicate` pada `BaseOwnerPolicy`.
    3.  Aktifkan `->strictAuthorization()` di `AdminPanelProvider` atau batasi `User::canAccessPanel()` hanya `isOwner()` sampai fase multi-role siap, serta tambahkan `canView(): bool` pada seluruh widget dashboard.

- **Estimasi Usaha:** **S**

---

### **4\. \[REV-04\] Tinggi · Performa · Indeks Hilang, `whereDate()` Anti-Pattern & Pencarian `LIKE '%...%'` pada Jutaan Baris**

- **Bukti (FAKTA):**
    - Hasil `information_schema.STATISTICS` di `ce_yuli_review`: tidak ada index pada `invoices.date`, `invoices.due_date`, `invoices.customer_name`, `stock_ins.date`, `payments.payment_date`, `payments.is_void`, `stock_movements(movement_date, id)`, maupun `items(is_active, min_stock, current_stock)`.
    - Penggunaan `->whereDate(...)` pada kolom bertipe `DATE` di OwnerStatsWidget.php:27-74, SalesAndPaymentsChartWidget.php:83-96, OverdueInvoicesWidget.php:29, InvoiceResource.php:71,278, dan ReportService.php:52-53,232-275,344-565.
    - Hasil `EXPLAIN` nyata di `ce_yuli_review`:
        - `Items lowStock count`: `type=ALL`, `key=NULL`, `rows=99.340` (dipanggil di **setiap halaman admin** via ItemResource.php:40-45).
        - `Invoices overdue whereDate(due_date)`: `type=ALL`, `key=NULL`, `rows=98.854` (dipanggil di **setiap halaman admin** via InvoiceResource.php:66-75).
        - `Payments monthly sum whereDate()`: `type=ALL`, `key=NULL`, `rows=79.920`.
        - `Report paginate: profit_invoice (1 tahun)`: `fromSub` + dependent subquery (ReportService.php:377-389) memakan **3.961,6 ms** (3,96 detik) pada 100k faktur.
        - `ListStockMovements search('Faktur S-50000')`: correlated `EXISTS` + `LIKE '%...%'` + `COUNT(*)` (StockMovementResource.php:54-84) memakan **9.815,3 ms** (9,8 detik) pada 600k baris (ekstrapolasi 3 juta baris: ~49 detik).
        - `SalesAndPaymentsChartWidget (6_months)`: menarik seluruh model `Invoice` & `Payment` 6 bulan ke PHP (SalesAndPaymentsChartWidget.php:82-104) → **1.456,4 ms** dan **+50,00 MB RAM** pada 100k faktur (pada 500k faktur akan menghabiskan ratusan MB RAM per buka dashboard).
- **Dampak Nyata bagi Bisnis:** Halaman admin terasa melambat di setiap klik (karena navigation badge scan tabel besar), dashboard dan laporan laba 1 tahun lambat atau timeout saat data mendekati ratusan ribu baris, dan pencarian di Kartu Stok membeku ~10–50 detik.
- **Perbaikan yang Disarankan (REKOMENDASI):**
    1.  Ganti semua `whereDate('col', op, $date)` menjadi `where('col', op, $date)` karena kolom sudah bertipe `DATE`.
    2.  Tambah composite index: `invoices(status, date)`, `invoices(status, payment_status, payment_type, due_date)`, `payments(is_void, payment_date)`, `stock_ins(status, date)`, `stock_movements(movement_date, id)`, `stock_movements(type, id)`, `items(is_active, min_stock, current_stock)`, serta `FULLTEXT(code, alt_code, name)` untuk `items`.
    3.  Ubah `SalesAndPaymentsChartWidget` dan `OwnerStatsWidget` agar agregasi harian/bulanan memakai `GROUP BY` di SQL + `Cache::remember(..., 60)` (termasuk cache untuk `getNavigationBadge()` dan `Setting::current()` per-request).
    4.  Untuk `paginateProfitInvoices()` di `ReportService`: paginate/ambil 25 `invoices` dulu sesuai sort non-HPP, atau pakai `LEFT JOIN` teragregasi berbatas tanggal, bukan `fromSub` tanpa limit.
    5.  Untuk `ListStockMovements`: aktifkan `->deferLoading()` / `->paginated(...)` dengan `simplePaginate` (hindari `COUNT(*)` pada 3M baris), hapus `->searchable(['notes'])` / `item.name` wildcard `LIKE '%...%'` di tabel 3M baris dan arahkan pencarian per item lewat filter `SelectFilter('item_id')` + filter rentang tanggal default bulan berjalan.
- **Estimasi Usaha:** **M–L**

---

### **5\. \[REV-05\] Tinggi · Keamanan & Integritas Data · Mass Assignment `$guarded = ['id']` & Tanpa Model Immutability Guard**

- **Bukti (FAKTA):**
    - Seluruh model transaksi & master (Invoice.php:11, InvoiceItem.php:10, Item.php:13, DeliveryNote.php:11, Quotation.php:11, StockIn.php:11, Payment.php:10, StockMovement.php:11) memakai `protected $guarded = ['id']`.
    - Tidak ditemukan model event `updating` maupun `deleting` pada `Invoice`, `InvoiceItem`, `DeliveryNote`, `DeliveryNoteItem`, `Quotation`, `QuotationItem`, `StockIn`, `StockInItem`, `StockMovement`, `StockAdjustment`, dan `Payment`.
    - Uji langsung di `ce_yuli_review`: `$issuedInv->update(['total' => 12345])` berhasil mengubah total faktur yang sudah berstatus `terbit`!
    - Pada InvoiceResource.php:113,127-151, `Hidden::make('delivery_note_id')` dan field item `disabled()->dehydrated()` tidak divalidasi ulang terhadap `DeliveryNoteItem` di dalam `DocumentTransitionService::issueInvoice()`.
    - Pada ViewQuotation.php:41-50, aksi `approve`/`reject` melakukan `$this->record->update(['status' => ...])` langsung tanpa `lockForUpdate()`, tanpa cek kondisi balapan, dan tanpa `ActivityLog`.
- **Dampak Nyata bagi Bisnis:** Perubahan via tinker/skrip/bug masa depan dapat mengubah angka faktur terbit, saldo stok `items.current_stock`, atau menghapus ledger `stock_movements` secara diam-diam tanpa jejak audit.
- **Perbaikan yang Disarankan (REKOMENDASI):**
    1.  Ganti `$guarded = ['id']` dengan `$fillable` eksplisit (keluarkan `current_stock`, `status`, `number`, `paid_amount`, `payment_status`, `cost_price_snapshot` dari mass assignment form).
    2.  Tambahkan `booted()` immutability guard pada dokumen terbit/void (mengizinkan update hanya saat transisi resmi `draft -> terbit` / `terbit -> void` / update `paid_amount` oleh `PaymentService` via flag internal atau method eksplisit), dan blokir `delete` untuk dokumen non-draft, `StockMovement`, `StockAdjustment`, serta `Payment`.
    3.  Kunci `delivery_note_id` (hapus `Hidden` yang mutable atau buat non-dehydrated saat edit) dan validasi kecocokan baris faktur vs `DeliveryNoteItem` di `issueInvoice()`.
- **Estimasi Usaha:** **M**

---

### **6\. \[REV-06\] Tinggi · Keamanan · Konfigurasi Produksi `.env`, Kerentanan Paket, & Ketiadaan Security Headers**

- **Bukti (FAKTA):**
    - .env:2-4,41: `APP_ENV=local`, `APP_DEBUG=true`, `SESSION_ENCRYPT=false`, `DB_PASSWORD=root`.
    - routes/web.php & `php artisan route:list`: paket dev `laravel/boost` mendaftarkan endpoint `POST _boost/browser-logs` tanpa middleware auth (selama `require-dev` terpasang di lokal).
    - `composer audit`: ditemukan **2 advisory**: `guzzlehttp/guzzle` (Severity: High, `GHSA-jxpx-53gf-mvvw`) dan `nette/php-generator` (Severity: Medium, `GHSA-mp5c-9gfw-hcpj`).
    - Uji HTTP `/admin/login`: header `X-Frame-Options`, `X-Content-Type-Options`, `Content-Security-Policy`, `Referrer-Policy`, `Strict-Transport-Security` semuanya **kosong**.
    - `resources/views/errors` tidak ditemukan (menggunakan error page bawaan Laravel).
    - AdminPanelProvider.php: tidak ada dukungan 2FA opsional (`multiFactorAuthentication`), berbeda dari kebutuhan non-fungsional PRD bagian 10 ("2FA opsional").
- **Dampak Nyata bagi Bisnis:** Jika aplikasi dijalankan di jaringan kantor atau dihosting dengan `APP_DEBUG=true` atau tanpa `--no-dev`, pesan error mengekspos kredensial database & APP_KEY; ketiadaan `X-Frame-Options`/`CSP` membuka risiko clickjacking bila nanti online.
- **Perbaikan yang Disarankan (REKOMENDASI):**
    1.  Saat deploy produksi: wajib `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `composer install --no-dev --optimize-autoloader`, dan jalankan `composer update guzzlehttp/guzzle nette/php-generator` saat update dependensi diizinkan.
    2.  Tambahkan middleware security headers (`X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`).
- **Estimasi Usaha:** **S**

---

### **7\. \[REV-07\] Sedang · Performa PDF · Cetak PDF 200 Baris Melebihi Target 3 Detik & Ukuran PDF ~1 MB per File**

- **Bukti (FAKTA):**
    - Hasil benchmark pada `ce_yuli_review`:
        - Faktur 1 baris: **485,3 ms**, ukuran **985.656 byte (~986 KB)**.
        - Faktur 200 baris: **4.636,4 ms (~4,64 detik)** — **gagal target PRD < 3 detik** — dengan puncak memori **148,50 MB**.
    - Penyebab di invoice.blade.php:8,165-180: (a) `font-family: "Times New Roman", DejaVu Serif, serif` memicu DomPDF menanamkan subset/font `DejaVu Serif` (~980 KB per PDF); (b) setiap baris barang membuat 2 nested `<table>` untuk `Rp` dan angka (400 `<table>` tambahan pada 200 baris!).
    - invoice.blade.php:56 menulis watermark `DIBATALKAN`, sedangkan PRD 7.6 L178 meminta watermark **`VOID`**.
    - delivery_note.blade.php dan quotation.blade.php tidak menampilkan logo perusahaan meskipun `show_logo_on_print = true`.
- **Dampak Nyata bagi Bisnis:** Faktur panjang (> 150–200 item) memakan waktu cetak > 4,6 detik dan menghabiskan RAM PHP; arsip PDF memakan disk 1 MB per dokumen (500.000 faktur jika disimpan = ~500 GB).
- **Perbaikan yang Disarankan (REKOMENDASI):** Ganti nested `<table>` di kolom `H/Satuan` dan `Sub Total` dengan `float: left`/`text-align: right` atau 2 kolom `<td>` terpisah di tabel utama, gunakan font bawaan PDF `Times-Roman` jika tidak butuh karakter non-ASCII berat (atau aktifkan font subsetting DomPDF), serta samakan watermark ke `VOID` sesuai PRD.
- **Estimasi Usaha:** **S**

---

### **8\. \[REV-08\] Sedang · Integritas Data & Akuntansi · Bug Prorata Diskon `allocateLineDiscounts()` & Risiko Float**

- **Bukti (FAKTA):**
    - ReportService.php:607-639: saat beberapa baris kecil membulatkan diskon ke atas bersamaan, sisa negatif (`$diff`) hanya dibebankan ke 1 `$largestIdx` dan di-clamp `max(0, ...)`. Uji nyata: `allocateLineDiscounts([1, 1, 1, 1], 4, 2)` mengembalikan `[0, 1, 1, 1]` dengan **total diskon = 3 (seharusnya 2)**, sehingga total laba per item berselisih Rp1 dengan total laba per faktur.
    - Item.php:20-21, InvoiceItem.php:22, StockService.php:27, InvoiceCalculatorService.php:9-40: seluruh kuantitas desimal (`decimal(12,3)`) dan `ppn_rate` (`decimal(5,2)`) di-cast ke `float` PHP. Terverifikasi pada `1.005 * 100` menghasilkan float mentah `100.49999999999998579` dan `19.99 * 100 = 1998.99999999999977263` (PHP 8.3 `round()` kebetulan mengoreksi hingga 1e-14 untuk kasus sederhana, tetapi aritmetika berantai atau penjumlahan berulang di `StockService::reconcile()` rawan float drift).
- **Dampak Nyata bagi Bisnis:** Laporan laba per item bisa tidak cocok persis dengan laporan laba per faktur untuk faktur berdiskon banyak baris kecil; kalkulasi kuantitas pecahan berulang berisiko error pembulatan mikro.
- **Perbaikan yang Disarankan (REKOMENDASI):** Distribusikan sisa `$diff` pada `allocateLineDiscounts()` secara iteratif ke baris dengan kapasitas (`0 <= val <= sub_total`), dan konversi kuantitas desimal 3 angka ke integer millesimal (`qty * 1000`) atau gunakan `bcmath` untuk perkalian/pembulatan deterministik.
- **Estimasi Usaha:** **S–M**

---

### **9\. \[REV-09\] Sedang · Kualitas Test, Linter & Sisa File Dev · Test Gagal, Pint Gagal & Seeder Foto Kosong**

- **Bukti (FAKTA):**
    - `php artisan test` gagal: `Tests\Feature\ItemPhotoSeederTest::test_example` (ItemPhotoSeederTest.php:14-19) mengharapkan HTTP 200 pada `GET /`, padahal `routes/web.php` me-redirect ke `/admin` (HTTP 302).
    - `./vendor/bin/pint --test` gagal pada ItemPhotoSeeder.php dan ItemPhotoSeederTest.php (`no_unused_imports`).
    - ItemPhotoSeeder.php:13-16 kosong (`//`), sementara 6 gambar ada di `database/seeders/images/*.jpg` tanpa dipakai.
    - database/database.sqlite (237 KB), storage/logs/laravel.log (391 KB), dan file `a.jpeg`, `notabro.pdf`, `note.txt`, `plan.md`, `REVIEW_PROJECT.md` masih tersimpan di root proyek.
- **Dampak Nyata bagi Bisnis:** CI/deployment gate gagal karena test default tidak diperbaiki; file sisa di root proyek mengaburkan artefak produksi yang sebenarnya.
- **Perbaikan yang Disarankan (REKOMENDASI):** Implementasikan atau hapus `ItemPhotoSeeder` & `ItemPhotoSeederTest`, jalankan Pint, dan bersihkan file contoh/draft dari server produksi.
- **Estimasi Usaha:** **S**

---

### **10\. \[REV-10\] Sedang · Operasional Lokal · Jadwal Backup `23:00` Terlewat Jika PC Mati & `routes/console.php` Query DB Saat Boot**

- **Bukti (FAKTA):**
    - routes/console.php:6-16: mengeksekusi `Setting::current()` setiap command artisan berjalan dan menjadwalkan `backup:run` satu kali sehari pukul `23:00` tanpa `withoutOverlapping()` dan tanpa mekanisme catch-up bila komputer kantor dimatikan pukul 17:00–18:00.
    - CompanySettingsPage.php:107-133: `backup_time` tidak divalidasi format `HH:MM` (input `'23.00'` akan merusak parser cron); `invoice_prefix` dkk tidak punya `maxLength(20)` sesuai kolom DB; `ppn_rate` tidak punya `minValue(0)->maxValue(100)`.
    - ImportInitialStockPage.php:49,190-208: menyimpan seluruh `$previewRows` di properti publik Livewire (payload besar bila ribuan baris) dan tidak menghapus file upload di `storage/app/private/imports` setelah import selesai.
    - config/logging.php:55-66 & `.env:19`: memakai channel `single` (tanpa rotasi harian `daily`).
    - `BackupService` juga menulis formula Excel/CSV tanpa sanitasi awalan `=`, `+`, `-`, `@` (CSV/Excel Formula Injection jika nama item/pelanggan diawali karakter formula).
- **Dampak Nyata bagi Bisnis:** Backup otomatis tidak pernah berjalan pada komputer toko yang dimatikan setiap sore; file log tumbuh tak terbatas; file import menumpuk di disk.
- **Perbaikan yang Disarankan (REKOMENDASI):** Ubah default jam backup ke jam kerja/pulang (misal `17:30`) atau tambah cek backup harian otomatis saat Owner pertama kali login/command startup jika hari ini belum ada backup sukses; tambah `withoutOverlapping()`, validasi `regex:/^\d{2}:\d{2}$/` pada `backup_time`, ubah `LOG_STACK=daily`, dan hapus file import sementara setelah `runImport()`.
- **Estimasi Usaha:** **S–M**

---

### **11\. \[REV-11\] Rendah · Integritas Bisnis & UX · Inkonsistensi Faktur Cash, Backdated Year & Duplikat Baris Item**

- **Bukti (FAKTA):**
    - DocumentTransitionService.php:345-347 & ReviewFixesTest.php:202-239: Faktur `Cash` **tidak otomatis Lunas** saat terbit (mengikuti note.txt:4), bertentangan dengan spesifikasi PRD bagian 3 & 7.6 serta konteks awal. Di DatabaseSeeder.php:154-155, seeder tetap mencatat pembayaran manual terpisah.
    - StockAdjustmentResource.php:44: `notIn([0])` masih meloloskan `0.0001` yang terbulatkan menjadi mutasi `0.000`.
    - InitialStockImportService.php:49-50,146-221: `preview()` memuat seluruh 100k kode item (`Item::pluck('id', 'code')`) ke PHP array dan pada `import()` menjalankan query satu per satu di dalam transaksi panjang.
    - StockService.php:58-87: `reconcile(false)` memakan **4.817 ms** (+62 MB RAM) untuk 100k item / 600k mutasi.
- **Dampak Nyata bagi Bisnis:** Kebingungan staf kasir/owner soal apakah faktur Cash harus dicatat pembayarannya lagi agar tidak masuk daftar piutang belum lunas; import stok massal di atas ribuan baris menjadi berat.
- **Perbaikan yang Disarankan (REKOMENDASI):** Konfirmasikan dengan Owner apakah Cash default "Bayar Langsung (Auto Lunas)" dengan toggle "Cash Tempo/COD" saat terbit. Batasi `StockAdjustment` dengan `rules(['not_in:0'])` dan cek `abs(round($delta, 3)) >= 0.001` di `StockService::adjust()`.
- **Estimasi Usaha:** **S**

---

## **D. Hasil Uji Performa (Skala Terukur pada `ce_yuli_review`)**

> **Keterbatasan Disk Host (FAKTA):** Partisi `/` mesin uji hanya memiliki sisa ruang kosong **1,4 GB** dengan `log_bin=ON`. Oleh karena itu:
>
> - **Master Data diuji pada 100% skala target:** `100.000 items`, `20.000 customers`, `2.000 suppliers`.
> - **Data Transaksi diuji pada 20% skala target:** `100.000 invoices`, `399.965 invoice_items`, `600.000 stock_movements`, `80.000 payments` (memakai ~330 MB disk, menyisakan 1.071 MB).
> - Angka untuk **skala penuh 500k faktur / 2M baris / 3M mutasi / 400k pembayaran tidak terverifikasi secara penuh** karena tidak cukup ruang disk; angka di bawah adalah pengukuran nyata pada `100k item / 100k faktur / 600k mutasi` (atau subprocess dengan `memory_limit=512M`).

| Operasi                                                       | Skala Data Diuji                      | Waktu / Query / Memori Terukur                                                 | Target Wajar          | Status                  |
| ------------------------------------------------------------- | ------------------------------------- | ------------------------------------------------------------------------------ | --------------------- | ----------------------- |
| `Item::searchSelectOptions('PART 50000')`                     | 100.000 item                          | **212,6 ms** · 1 query · `type=index` scan                                     | < 500 ms              | **Lulus (waspada)**     |
| `Item::searchSelectOptions('ZZZ-TIDAK-ADA')` (0 hasil)        | 100.000 item                          | **247,8 ms** · 1 query · scan penuh 100k baris                                 | < 500 ms              | **Lulus (di batas)**    |
| `ListItems` pencarian (`tableSearch='PART 50000'`)            | 100.000 item                          | **498,1 ms** · 16 query · slow SQL 225 ms + count 96 ms                        | < 1.000 ms            | **Lulus (waspada)**     |
| `HTTP GET /admin/items`                                       | 100.000 item                          | **203,7 ms** · 20 query · 239 KB HTML                                          | < 1.000 ms            | **Lulus**               |
| `HTTP GET /admin/invoices`                                    | 100.000 faktur                        | **283,4 ms** · 10 query · 255 KB HTML                                          | < 1.000 ms            | **Lulus**               |
| `HTTP GET /admin/invoices/create`                             | 20k customer, 100k item               | **152,5 ms** · 9 query · 180 KB HTML (limit 50 di Select)                      | < 1.000 ms            | **Lulus**               |
| `HTTP GET /admin/stock-movements`                             | 600.000 mutasi                        | **360,5 ms** · 11 query · `COUNT(*)` 141,8 ms                                  | < 1.000 ms            | **Lulus (waspada 3M)**  |
| `ListStockMovements` pencarian `'Faktur S-50000'`             | 600.000 mutasi                        | **9.815,3 ms (9,82 detik)** · 8 query (`COUNT` 4,81s + `SELECT` 4,89s)         | < 1.000 ms            | **GAGAL (Jebol)**       |
| `ListStockMovements` sort `movement_date desc`                | 600.000 mutasi                        | **584,7 ms** · 9 query (filesort 376,6 ms tanpa index)                         | < 1.000 ms            | **Waspada di 3M**       |
| `OwnerStatsWidget` (Dashboard KPI)                            | 100k item / 100k faktur / 80k bayar   | **1.071,3 ms** · 12 query · `ALL` scan di `items` & `payments`                 | < 1.000 ms            | **GAGAL**               |
| `SalesAndPaymentsChartWidget` (6 bulan)                       | ~25k faktur / ~20k bayar (dari 100k)  | **1.456,4 ms** · 2 query · **+50,00 MB RAM** (load Eloquent ke PHP)            | < 1.000 ms            | **GAGAL**               |
| `ReportsPage` (`profit_invoice` 1 tahun)                      | ~50k faktur (dari 100k)               | **3.961,6 ms (3,96 detik)** · `fromSub` + dependent subquery                   | < 1.000 ms            | **GAGAL**               |
| `ReportsPage` (`profit_item` 1 tahun)                         | ~200k baris (dari 400k)               | **2.140,6 ms (2,14 detik)** · 4 query                                          | < 1.000 ms            | **GAGAL**               |
| `StockService::reconcile(false)`                              | 100k item / 600k mutasi               | **4.817,1 ms (4,82 detik)** · 2 query · **+62,00 MB RAM**                      | < 10.000 ms           | **Lulus (berat)**       |
| `InitialStockImportService::preview` (2.000 baris)            | vs 100.000 item                       | **2.086,7 ms** · **+62,50 MB RAM** (peak **153,01 MB**)                        | < 5.000 ms            | **Lulus (berat)**       |
| `ReportService::exportExcel('stock')`                         | 100.000 item                          | **CRASH OOM Fatal Error** (`memory_limit=512M`)                                | Berhasil              | **GAGAL TOTAL**         |
| `ReportService::exportExcel('sales'/'profit')`                | ~50k faktur / ~200k baris             | **CRASH OOM Fatal Error** (`memory_limit=512M`)                                | Berhasil              | **GAGAL TOTAL**         |
| `BackupService::exportExcel()` & `exportCsvZip()`             | 100k item / 100k faktur / 600k mutasi | **CRASH OOM Fatal Error** (`memory_limit=512M`)                                | Berhasil              | **GAGAL TOTAL**         |
| `BackupService::exportSql()` (`mysqldump`)                    | 100k item / 100k faktur / 600k mutasi | **5.530,6 ms** · dump **188,14 MB** · peak **228,65 MB RAM**                   | Berhasil & RAM rendah | **Waspada OOM di 500k** |
| Cetak PDF Faktur (1 baris vs 200 baris)                       | 1 baris / 200 baris                   | 1 baris: **485,3 ms** (986 KB) · 200 baris: **4.636,4 ms** (peak **148,5 MB**) | < 3.000 ms            | **GAGAL di 200 baris**  |
| Skala Penuh `500k faktur / 2M baris / 3M mutasi / 400k bayar` | Target penuh                          | **Tidak terverifikasi secara penuh** (terbatas disk host 1,4 GB)               | \-                    | **Tidak Terverifikasi** |

**Estimasi Titik Jebol (DUGAAN berbasis ekstrapolasi hasil ukur):**

1.  **Yang pertama jebol (~10.000–30.000 faktur / > 100.000 mutasi stok):** `BackupService::exportExcel` & `exportCsvZip` dan `ReportService::exportExcel` akan habis memori (`OOM`) di konfigurasi default PHP XAMPP/Laragon (128–512 MB).
2.  **Yang kedua jebol (~50.000–150.000 faktur):** `ListStockMovements` saat mencari teks (`> 10 detik`), `ReportsPage` laba rentang 1 tahun (`> 4–10 detik`), dan `SalesAndPaymentsChartWidget` (`> 2–5 detik`, +100–250 MB RAM per dashboard load).
3.  **Yang ketiga jebol (~250.000–500.000 faktur):** `BackupService::exportSql()` (buffer `getOutput()` ~1 GB di PHP RAM) dan file `.xlsx` `Kartu_Stok` menabrak batas 1.048.576 baris Excel.

---

## **E. Hasil Uji Skenario Bisnis**

| Skenario Uji                                                                                       | Hasil                 | Bukti Terverifikasi (`ce_yuli_review` / Unit & Feature Test)                                                                                                                                                                                                               |
| -------------------------------------------------------------------------------------------------- | --------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Race kondisi stok** (stok 1, 4 proses terbit bersamaan qty 1)                                    | **Lulus**             | `verify_scenarios.php`: tepat **1 berhasil** (`00006`), **3 ditolak** (`DomainException: Stok ... tidak mencukupi`). Stok akhir `0`, sum `stock_movements = 0.000`.                                                                                                        |
| **Double-submit faktur yang sama** (4 proses bersamaan)                                            | **Lulus**             | `verify_scenarios.php`: tepat **1 berhasil** (`00013`), **3 ditolak** (`Hanya Faktur berstatus Draft`).                                                                                                                                                                    |
| **Race convert SJ → Faktur & Penawaran → SJ** (4 proses bersamaan)                                 | **Lulus**             | `verify_scenarios.php`: masing-masing tepat **1 berhasil**, **3 ditolak** dengan `DomainException`.                                                                                                                                                                        |
| **Race nomor dokumen (tahun berjalan 2026, 6 proses)**                                             | **Lulus**             | `verify_scenarios.php`: menghasilkan nomor unik berurutan `00007` s/d `00012` tanpa duplikat.                                                                                                                                                                              |
| **Race nomor dokumen (awal tahun baru 2031, 6 proses)**                                            | **GAGAL**             | `verify_extra.php`: hanya 1 sukses (`00001`), **5 proses crash `SQLSTATE[40001]: 1213 Deadlock found`** di `DocumentNumberService.php:33`.                                                                                                                                 |
| **Penomoran backdated (2025 saat 2026 ada, `start_number=914`)**                                   | **Catatan/Bug Minor** | `verify_extra.php`: menghasilkan `00001` bukan `start_number`, karena `where('type', $type)->exists()` tidak memfilter `year < $year`.                                                                                                                                     |
| **Void berantai (SJ punya Faktur aktif, Faktur punya Bayar, Void Stok Masuk bikin minus)**         | **Lulus**             | Terverifikasi di `DocumentAndStockFlowTest` & `ReviewFixesTest`: void SJ ditolak saat faktur aktif; void faktur ditolak saat ada pembayaran aktif; void Stok Masuk ditolak saat stok tersisa kurang bahkan jika `allow_negative_stock=true`, serta rollback modal bekerja. |
| **Pembulatan & Lampiran A** (`6,7jt + PPN`, `2,5 x 45rb + PPN`, `1,5 x 9.999`)                     | **Lulus**             | `6.700.000 + PPN11% = 7.437.000`; `2,5 x 45.000 + PPN11% = 124.875`; `1,5 x 9.999 = 14.999` (half-up). _(Aturan tarif PPN & batas meterai: **perlu diverifikasi akuntan**)._                                                                                               |
| **Prorata diskon laporan laba per item** (`[1,1,1,1]`, diskon 2)                                   | **GAGAL**             | `extra_bench.php`: `allocateLineDiscounts` mengembalikan `[0, 1, 1, 1]` total **3** (selisih Rp1 dari diskon **2**).                                                                                                                                                       |
| **Terbilang** (`0`, `1.000`, `11.000`, `100.000`, `1.100.000`, `7.437.000`, negatif, `1T`, `1e18`) | **Lulus**             | `verify_scenarios.php` & `verify_extra.php`: semua output tepat (`Seribu rupiah`, `Sebelas ribu rupiah`, `Seratus ribu rupiah`, `Satu juta seratus ribu rupiah`, `Tujuh juta empat ratus tiga puluh tujuh ribu rupiah`, `Satu triliun rupiah`).                            |
| **Snapshot harga modal di faktur**                                                                 | **Lulus**             | `verify_scenarios.php`: mengubah `items.cost_price` menjadi `999.999` setelah faktur terbit tidak mengubah HPP (`6.000`) dan laba pada `profitReport()`.                                                                                                                   |
| **Dokumen terbit tidak bisa diubah/dihapus lewat jalur mana pun**                                  | **GAGAL**             | UI & Policy memblokir, tetapi level model/Eloquent mengizinkan: `$issuedInvoice->update(['total' => 12345])` berhasil; `sales` user lolos `StockMovementResource` & `canDeleteAny(Invoice)`.                                                                               |
| **Restore backup MySQL (round-trip dataset kecil)**                                                | **Lulus**             | `verify_scenarios.php`: setelah mutasi data, `restoreSql` mengembalikan jumlah item, customer, invoice, payment, total stok, total piutang, dan counter **100% cocok** (`MATCH`). _(Skala > 100 MB gagal upload UI & berisiko OOM pada pre-backup `run()`)._               |
| **Faktur Cash otomatis Lunas saat terbit (klaim PRD)**                                             | **GAGAL / Berubah**   | `DocumentTransitionService::issueInvoice()` sengaja tidak melunasi Faktur Cash otomatis (`payment_status = belum_lunas` sesuai `note.txt`). Perlu konfirmasi final Owner.                                                                                                  |
| **Test suite otomatis (`php artisan test`)**                                                       | **GAGAL**             | **38 passed, 1 failed** (`ItemPhotoSeederTest::test_example`: expected 200 on `/`, got 302).                                                                                                                                                                               |

---

## **F. Analisis Fitur & Kesenjangan Operasional Distributor Sparepart**

### **1\. Wajib Ditambah Sebelum Go-Live**

- **Perbaikan Mekanisme Backup Streaming + Hapus/Streaming Backup Excel** (`Effort: L`): Tanpa ini, backup harian otomatis akan mati begitu transaksi membesar dan gagal memberi peringatan jika OOM.
- **Konfirmasi & Finalisasi Alur Faktur Cash ("Bayar Langsung Tunai" vs "Cash Tempo/COD")** (`Effort: S`): Tambahkan opsi centang _"Langsung Lunas Tunai saat Terbit"_ di modal Terbitkan Faktur Cash agar Owner tidak salah sangka faktur cash masih dianggap piutang, sekaligus tetap mengizinkan COD hutang.
- **Tutup Celah Keamanan & Otorisasi (`StockMovementPolicy`, `strictAuthorization`, Model Immutability, `.env` Produksi)** (`Effort: M`): Mencegah kebocoran data/modifikasi tidak sengaja oleh model/role masa depan.
- **Tambahkan Index Database + Perbaiki `whereDate()` & `ChartWidget`** (`Effort: M`): Mencegah sistem melambat drastis saat item/faktur bertambah.
- **Jadwal Backup Aman untuk Server Kantor yang Dimatikan Malam Hari** (`Effort: S`): Tambah trigger pengecekan saat jam kerja / backup manual sekali klik + fallback saat app dibuka jika backup hari sebelumnya terlewat.

### **2\. Sebaiknya Ditambah Kemudian (Pasca Go-Live / Fase 2)**

- **Retur Penjualan & Retur Pembelian (Nota Kredit / Potong Piutang)** (`Effort: L`): Sangat sering terjadi di distributor sparepart (salah tipe/part tidak cocok dari bengkel) agar tidak perlu mem-void faktur lama yang sudah dibayar/tutup buku.
- **Modul Hutang Supplier & Jatuh Tempo Pembelian** (`Effort: M`): Distributor umumnya membeli kredit 30–60 hari dari principal/importir; saat ini `StockIn` baru mencatat nota masuk tanpa pelacakan status lunas ke supplier.
- **Diskon per Baris Item & Harga Khusus per Pelanggan/Grup** (`Effort: M`): Bengkel langganan dan toko retail biasanya punya diskon part berbeda per item/merek, bukan hanya diskon global faktur.
- **Katalog Pencarian Berdasarkan Merk/Model Kendaraan & Barcode** (`Effort: S–M`): Saat ini `vehicle_model` ada di tabel `items` (2026_12_16_000002_create_master_tables.php:36), tetapi **tidak dicari di `Item::searchSelectOptions()`** (Item.php:100-104) dan tidak searchable di `ItemResource`! Menambahkannya ke pencarian async sangat membantu kasir/owner saat mencari `"kampas rem hino"`.
- **Stok Opname Terstruktur (Batch Opname)** (`Effort: M`): Saat ini penyesuaian stok hanya 1 item per input (`StockAdjustmentResource`), cukup melelahkan untuk opname ratusan item.
- **Laporan Barang Terlaris & Slow/Dead Moving + Kirim PDF WhatsApp** (`Effort: S–M`): Membantu pengendalian modal kerja agar tidak menumpuk di sparepart mati, dan mempercepat penagihan piutang ke bengkel.
- **Multi-User & Pemisahan Role (Admin/Gudang/Sales)** (`Effort: M`): Policy sudah terstruktur baik dengan `BaseOwnerPolicy`; tinggal mengganti check `isOwner()` ke permission/role per aksi dan menambahkan pembatasan harga modal bagi role `sales`/`gudang`.

### **3\. Layak Disederhanakan atau Dihapus**

- **Backup Excel (`.xlsx`) Penuh Seluruh Mutasi di Setiap Backup Harian** (`Effort: S`): Untuk 100k item + 3M mutasi stok, mengekspor `.xlsx` setiap hari tidak masuk akal (batas 1 juta baris, boros RAM, dan lama). Ganti backup harian dengan **SQL (streamed + gzip)** + **CSV per tabel (streamed)**; sediakan Excel hanya untuk ekspor laporan terfilter.
- **`ItemPhotoSeeder` kosong & `database/seeders/images/*.jpg` yang tidak terpakai** (`Effort: S`): Hapus atau selesaikan agar tidak meninggalkan test gagal (`ItemPhotoSeederTest`).
- **Query Navigation Badge Real-Time di `ItemResource` & `InvoiceResource`** (`Effort: S`): Meng-query `COUNT(*)` full table scan pada setiap klik menu hanya demi angka badge merah; sebaiknya di-cache 1–5 menit atau dihitung ulang saat transaksi stok/faktur berubah.

---

## **G. Checklist Go-Live (Urut Prioritas)**

1.  Perbaiki `DocumentNumberService::generate()` (`insertOrIgnore` + constraint unik `(doc_year, number)` di DB).
2.  Perbaiki `BackupService`: stream `mysqldump` ke file tanpa menampung string di PHP, stream `exportCsvZip` pakai `chunkById`/`cursor`, hapus/batasi `exportExcel` dari rutinitas backup otomatis, tambah shutdown error handler, dan naikkan/hapus batas 100 MB di `BackupPage` atau pakai CLI runbook restore.
3.  Perbaiki `ReportService`: streaming export CSV/Excel pakai `chunkById`, hapus `whereDate()`, optimasi `paginateProfitInvoices()`, perbaiki `allocateLineDiscounts()`.
4.  Tambah migration index performa (`invoices.status+date`, `invoices.due_date`, `payments.is_void+payment_date`, `stock_ins.status+date`, `stock_movements.movement_date+id`, `stock_movements.type+id`, `items.is_active+min_stock+current_stock`, `FULLTEXT` item).
5.  Perbaiki `SalesAndPaymentsChartWidget` & `OwnerStatsWidget` ke agregasi SQL `GROUP BY` + cache badge & `Setting::current()`.
6.  Tambahkan `StockMovementPolicy`, lengkapi `BaseOwnerPolicy` (`*Any`, `forceDelete*`, `restore*`), aktifkan `strictAuthorization()`, tambahkan `canView()` di semua widget, ganti `$guarded` ke `$fillable`, dan tambahkan model immutability guard pada dokumen terbit/void & `StockMovement`/`Payment`.
7.  Perbaiki `ItemPhotoSeederTest` & `Pint`, bersihkan file sampah/contoh (`database.sqlite`, log dev, `a.jpeg`, `notabro.pdf`, `note.txt`, `plan.md`, `REVIEW_PROJECT.md`) dari lingkungan produksi.
8.  Terapkan `.env` produksi (`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `LOG_STACK=daily`, `BACKUP_MYSQLDUMP_PATH`, `BACKUP_EXTRA_PATH` ke drive eksternal/USB), jalankan `composer install --no-dev --optimize-autoloader`, `php artisan storage:link`, `php artisan optimize`, serta tambahkan security headers.
9.  Konfigurasikan Task Scheduler Windows (atau cron) untuk `schedule:run` pada jam operasional + uji restore nyata dari backup pertama di komputer target, serta **uji cetak PDF langsung di printer klien** (A4/Letter/A5) dan konfirmasi alur Faktur Cash dengan Owner.

---

## **H. Roadmap Perbaikan**

- **Sebelum Go-Live (Wajib):**
    - Tutup deadlock penomoran tahun baru & tambah constraint unik DB.
    - Rombak `BackupService` & `ReportService` ke streaming (anti-OOM), perbaiki `allocateLineDiscounts()`.
    - Tambah indeks DB, buang `whereDate()`, ubah widget chart/stats ke SQL `GROUP BY`, tambah `deferLoading()` & filter tanggal default di `ListStockMovements`.
    - Tutup celah otorisasi (`StockMovementPolicy`, `strictAuthorization`, `$fillable`, model immutability guard).
    - Perbaiki optimasi blade PDF 200 baris (< 3 detik) & watermark `VOID`, bereskan test & `.env` produksi + jadwal backup siang/sore hari kerja.
- **30 Hari Pertama Pasca Go-Live:**
    - Tambah pencarian `vehicle_model` pada dropdown item & `ItemResource`, bersihkan file import temporary otomatis, dan pantau `laravel.log` serta `storage/app/backups` (verifikasi salinan eksternal berjalan tiap hari).
    - Tambah opsi "Langsung Lunas saat Terbit" untuk Faktur Cash dan audit log pada aksi Approve/Reject Penawaran.
    - Tambah custom halaman error 403/404/500 berbahasa Indonesia yang ramah bagi pengguna toko.
- **3–6 Bulan (Fase Pengembangan):**
    - Implementasi Retur Penjualan/Pembelian dan Hutang Supplier.
    - Implementasi multi-role (Admin, Gudang, Sales) berbasis Policy yang sudah disiapkan (sembunyikan kolom `cost_price` & laporan laba bagi Sales/Gudang).
    - Fitur stok opname massal, laporan fast/slow-moving sparepart, dan pertimbangan partisi/arsip `stock_movements` bila sudah melampaui jutaan baris.

---

## **I. Batas Review Ini & Pemeriksaan Manusia yang Tetap Wajib**

1.  **Skala Transaksi Penuh 500k Faktur / 2M Baris / 3M Mutasi / 400k Pembayaran:** Tidak dapat dijalankan penuh karena ruang disk partisi `/` mesin uji hanya tersisa 1,4 GB (`log_bin=ON`). Pengujian berjalan nyata di `100%` skala master (`100.000` item, `20.000` pelanggan, `2.000` supplier) dan `20%` skala transaksi (`100.000` faktur, `399.965` baris, `600.000` mutasi, `80.000` pembayaran); hasil 100% transaksi masih bersifat ekstrapolasi.
2.  **Lingkungan Target Windows (Laragon/XAMPP + Task Scheduler):** Review ini dijalankan di Linux dengan MySQL 8.0.46. Eksekusi `mysqldump.exe`, `mysql.exe`, path Windows dengan spasi, symlink `public/storage`, dan izin folder Windows belum diuji langsung.
3.  **Alat Analisis Statis Larastan/PHPStan:** Tidak tersedia di project (tidak ditambahkan agar mematuhi aturan tidak mengubah file project), sehingga pengecekan tipe statis dilakukan via `pint --test` dan pembacaan manual.
4.  **Pemeriksaan Wajib oleh Manusia:**
    - **Akuntan / Konsultan Pajak:** Verifikasi aturan PPN (PPN 11% vs penyesuaian DPP nilai lain/tarif berlaku jika relevan untuk PKP/non-PKP), pencatatan PPN nonaktif, pembulatan PPN per faktur, serta aturan **Bea Meterai Rp10.000** (batas transaksi Rp5.000.000 sesuai UU No. 10 Tahun 2020 — _perlu diverifikasi akuntan_).
    - **Owner & Admin Lapangan:** Uji cetak langsung (`Cetak Uji`, faktur 1 baris, dan faktur multi-halaman) di **printer nyata klien** (inkjet/laser/dot-matrix) untuk memastikan margin, posisi kotak meterai, dan keselarasan kolom; serta konfirmasi final perilaku Faktur Cash (langsung lunas vs hutang COD).
