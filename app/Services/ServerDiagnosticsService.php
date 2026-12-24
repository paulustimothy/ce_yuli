<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

class ServerDiagnosticsService
{
    /** @var list<string> */
    private const REQUIRED_EXTENSIONS = [
        'bcmath',
        'mbstring',
        'zip',
        'gd',
        'pdo_mysql',
        'fileinfo',
        'openssl',
        'dom',
        'xml',
    ];

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function runAll(): array
    {
        return array_merge(
            $this->checkPhpAndExtensions(),
            $this->checkPhpLimits(),
            $this->checkBinaries(),
            $this->checkStorageAndBackups(),
            $this->checkCronHeartbeat(),
            $this->checkConfiguration(),
            $this->checkPublicExposure(),
            $this->checkPendingMigrations(),
        );
    }

    public static function writeCronHeartbeat(): void
    {
        $path = (string) config('diagnostics.heartbeat_path', storage_path('app/cron-heartbeat.json'));
        File::ensureDirectoryExists(dirname($path));

        $payload = json_encode([
            'timestamp' => now()->toIso8601String(),
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
        ], JSON_UNESCAPED_SLASHES);

        $tmp = $path.'.tmp.'.getmypid();
        file_put_contents($tmp, (string) $payload, LOCK_EX);
        @rename($tmp, $path);
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkPhpAndExtensions(): array
    {
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $checks = [
            [
                'group' => 'PHP & Ekstensi',
                'label' => 'Versi PHP Web/CLI',
                'status' => $phpOk ? 'ok' : 'warning',
                'value' => PHP_VERSION.' ('.PHP_SAPI.')',
                'detail' => $phpOk ? 'Memenuhi syarat PHP >= 8.3.' : 'Disarankan PHP 8.3 atau lebih baru.',
            ],
        ];

        $missing = [];
        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            if (! extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }

        $checks[] = [
            'group' => 'PHP & Ekstensi',
            'label' => 'Ekstensi Wajib',
            'status' => $missing === [] ? 'ok' : 'warning',
            'value' => $missing === []
                ? 'Semua aktif ('.implode(', ', self::REQUIRED_EXTENSIONS).')'
                : 'Kurang: '.implode(', ', $missing),
            'detail' => $missing === []
                ? 'Seluruh ekstensi yang dibutuhkan tersedia.'
                : 'Aktifkan ekstensi yang hilang melalui MultiPHP Manager / Select PHP Version di cPanel.',
        ];

        return $checks;
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkPhpLimits(): array
    {
        $memoryLimit = (string) ini_get('memory_limit');
        $memoryBytes = self::parseIniBytes($memoryLimit);
        $minBytes = 256 * 1024 * 1024;
        $memoryOk = $memoryBytes === -1 || $memoryBytes >= $minBytes;

        return [
            [
                'group' => 'Batas PHP',
                'label' => 'memory_limit',
                'status' => $memoryOk ? 'ok' : 'warning',
                'value' => $memoryLimit ?: '-',
                'detail' => $memoryOk
                    ? 'Memenuhi rekomendasi minimal 256M.'
                    : 'Di bawah 256M. Ubah melalui cPanel MultiPHP INI Editor atau file .user.ini (memory_limit = 256M).',
            ],
            [
                'group' => 'Batas PHP',
                'label' => 'max_execution_time',
                'status' => 'info',
                'value' => ((string) ini_get('max_execution_time')).' detik',
                'detail' => 'Batas waktu eksekusi script PHP.',
            ],
            [
                'group' => 'Batas PHP',
                'label' => 'upload_max_filesize',
                'status' => 'info',
                'value' => (string) ini_get('upload_max_filesize'),
                'detail' => 'Batas ukuran file upload tunggal (penting untuk upload restore/import).',
            ],
            [
                'group' => 'Batas PHP',
                'label' => 'post_max_size',
                'status' => 'info',
                'value' => (string) ini_get('post_max_size'),
                'detail' => 'Batas total ukuran payload POST.',
            ],
        ];
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkBinaries(): array
    {
        $procOpenAvailable = $this->isProcOpenAvailable();
        $checks = [
            [
                'group' => 'Binary Backup',
                'label' => 'proc_open',
                'status' => $procOpenAvailable ? 'ok' : 'fail',
                'value' => $procOpenAvailable ? 'Tersedia' : 'Tidak tersedia / dinonaktifkan',
                'detail' => $procOpenAvailable
                    ? 'Diperlukan untuk menjalankan mysqldump dan mysql.'
                    : 'proc_open diblokir sehingga backup/restore SQL tidak dapat dijalankan.',
            ],
        ];

        $mysqldumpPath = BackupService::resolveBinary((string) config('backup.mysqldump_path', 'mysqldump'), 'mysqldump');
        $checks[] = $this->buildBinaryCheck('mysqldump', $mysqldumpPath, $procOpenAvailable, required: true);

        $mysqlConfigured = trim((string) config('backup.mysql_path', ''));
        if ($mysqlConfigured === '' && $mysqldumpPath !== null) {
            $sibling = dirname($mysqldumpPath).DIRECTORY_SEPARATOR.'mysql';
            if (is_file($sibling) && is_executable($sibling)) {
                $mysqlConfigured = $sibling;
            }
        }
        $mysqlPath = BackupService::resolveBinary($mysqlConfigured !== '' ? $mysqlConfigured : 'mysql', 'mysql');
        $checks[] = $this->buildBinaryCheck('mysql', $mysqlPath, $procOpenAvailable, required: false);

        return $checks;
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkStorageAndBackups(): array
    {
        $storagePath = storage_path();
        $backupRoot = app(BackupService::class)->backupRoot();
        $storageWritable = is_dir($storagePath) && is_writable($storagePath);
        $backupWritable = is_dir($backupRoot) ? is_writable($backupRoot) : is_writable(dirname($backupRoot));

        $backupStats = $this->directoryStats($backupRoot);
        $logsStats = $this->directoryStats(storage_path('logs'));
        $cacheStats = $this->directoryStats(storage_path('framework/cache'));
        $sessionsStats = $this->directoryStats(storage_path('framework/sessions'));
        $totalStorageFiles = $this->directoryStats($storagePath)['files'];
        $threshold = (int) config('diagnostics.storage_file_warning_threshold', 20000);
        $freeBytes = @disk_free_space($storagePath);

        return [
            [
                'group' => 'Storage & Disk',
                'label' => 'Izin Tulis storage/',
                'status' => $storageWritable ? 'ok' : 'fail',
                'value' => $storageWritable ? 'Dapat ditulis' : 'Tidak dapat ditulis',
                'detail' => $storagePath,
            ],
            [
                'group' => 'Storage & Disk',
                'label' => 'Izin Tulis folder backup',
                'status' => $backupWritable ? 'ok' : 'fail',
                'value' => $backupWritable ? 'Dapat ditulis' : 'Tidak dapat ditulis',
                'detail' => $backupRoot,
            ],
            [
                'group' => 'Storage & Disk',
                'label' => 'Sisa Ruang Disk',
                'status' => 'info',
                'value' => $freeBytes !== false ? self::formatBytes((int) $freeBytes) : 'Tidak terbaca',
                'detail' => 'Hanya informasi; pada shared hosting nilai ini mungkin mencerminkan disk server, bukan kuota akun cPanel (2 GB).',
            ],
            [
                'group' => 'Storage & Disk',
                'label' => 'Total Backup',
                'status' => 'info',
                'value' => self::formatBytes($backupStats['bytes'])." ({$backupStats['files']} file)",
                'detail' => 'Ukuran dan jumlah file di folder backup aplikasi.',
            ],
            [
                'group' => 'Storage & Disk',
                'label' => 'storage/logs',
                'status' => 'info',
                'value' => self::formatBytes($logsStats['bytes'])." ({$logsStats['files']} file)",
                'detail' => 'Pastikan LOG_STACK=daily agar file log tidak membesar.',
            ],
            [
                'group' => 'Storage & Disk',
                'label' => 'storage/framework (cache & sessions)',
                'status' => 'info',
                'value' => 'Cache: '.self::formatBytes($cacheStats['bytes'])." ({$cacheStats['files']} file) · Sessions: ".self::formatBytes($sessionsStats['bytes'])." ({$sessionsStats['files']} file)",
                'detail' => 'Jumlah file framework sementara.',
            ],
            [
                'group' => 'Storage & Disk',
                'label' => 'Total File di storage/',
                'status' => $totalStorageFiles > $threshold ? 'warning' : 'ok',
                'value' => number_format($totalStorageFiles, 0, ',', '.').' file',
                'detail' => $totalStorageFiles > $threshold
                    ? 'Melebihi batas '.number_format($threshold, 0, ',', '.').' file. Bersihkan log/cache/backup lama untuk menjaga batas inode.'
                    : 'Masih di bawah batas peringatan '.number_format($threshold, 0, ',', '.').' file.',
            ],
        ];
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkCronHeartbeat(): array
    {
        $path = (string) config('diagnostics.heartbeat_path', storage_path('app/cron-heartbeat.json'));
        $maxAge = (int) config('diagnostics.heartbeat_max_age_minutes', 30);
        $hint = 'Cron cPanel harus memakai path PHP 8.3 lengkap (contoh: /opt/cpanel/ea-php83/root/usr/bin/php atau /usr/local/bin/ea-php83) menjalankan schedule:run setiap menit.';

        if (! is_file($path)) {
            return [[
                'group' => 'Cron Heartbeat',
                'label' => 'Status Heartbeat Cron',
                'status' => 'warning',
                'value' => 'Belum ada heartbeat',
                'detail' => 'schedule:run belum pernah menulis heartbeat. '.$hint,
            ]];
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || empty($data['timestamp'])) {
            return [[
                'group' => 'Cron Heartbeat',
                'label' => 'Status Heartbeat Cron',
                'status' => 'warning',
                'value' => 'Data heartbeat tidak valid',
                'detail' => $hint,
            ]];
        }

        $timestamp = Carbon::parse((string) $data['timestamp']);
        $ageMinutes = (int) $timestamp->diffInMinutes(now());
        $cronPhp = (string) ($data['php_version'] ?? '');
        $cronSapi = (string) ($data['php_sapi'] ?? '');

        $issues = [];
        if ($ageMinutes > $maxAge) {
            $issues[] = "Heartbeat terakhir {$ageMinutes} menit lalu (> {$maxAge} menit).";
        }
        if ($cronPhp === '' || version_compare($cronPhp, '8.3.0', '<')) {
            $issues[] = "Versi PHP cron ({$cronPhp}) di bawah 8.3.";
        }
        if ($cronPhp !== '' && $cronPhp !== PHP_VERSION) {
            $issues[] = "Versi PHP cron ({$cronPhp}) berbeda dari versi PHP saat ini (".PHP_VERSION.').';
        }

        return [[
            'group' => 'Cron Heartbeat',
            'label' => 'Status Heartbeat Cron',
            'status' => $issues === [] ? 'ok' : 'warning',
            'value' => $timestamp->format('Y-m-d H:i:s')." ({$ageMinutes} mnt lalu) · PHP {$cronPhp} ({$cronSapi})",
            'detail' => $issues === [] ? 'Cron aktif dan versi PHP cocok. '.$hint : implode(' ', $issues).' '.$hint,
        ]];
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkConfiguration(): array
    {
        $env = (string) config('app.env');
        $debug = (bool) config('app.debug');
        $isHttps = request()->isSecure();
        $secureCookie = (bool) config('session.secure');
        $configCached = app()->configurationIsCached();

        return [
            [
                'group' => 'Konfigurasi',
                'label' => 'APP_ENV',
                'status' => $env === 'production' ? 'ok' : 'warning',
                'value' => $env,
                'detail' => $env === 'production' ? 'Mode produksi aktif.' : 'Di server produksi harus bernilai production.',
            ],
            [
                'group' => 'Konfigurasi',
                'label' => 'APP_DEBUG',
                'status' => ! $debug ? 'ok' : 'warning',
                'value' => $debug ? 'true' : 'false',
                'detail' => ! $debug ? 'Debug dinonaktifkan.' : 'Di server produksi APP_DEBUG harus false agar stack trace tidak bocor.',
            ],
            [
                'group' => 'Konfigurasi',
                'label' => 'HTTPS Request',
                'status' => $isHttps ? 'ok' : 'warning',
                'value' => $isHttps ? 'Ya (HTTPS)' : 'Tidak (HTTP)',
                'detail' => $isHttps ? 'Request saat ini aman melalui HTTPS.' : 'Pastikan SSL aktif dan domain dibuka lewat https://.',
            ],
            [
                'group' => 'Konfigurasi',
                'label' => 'Session Secure Cookie',
                'status' => $secureCookie ? 'ok' : 'warning',
                'value' => $secureCookie ? 'Aktif' : 'Nonaktif',
                'detail' => $secureCookie ? 'Cookie sesi hanya dikirim lewat HTTPS.' : 'Set SESSION_SECURE_COOKIE=true pada hosting HTTPS.',
            ],
            [
                'group' => 'Konfigurasi',
                'label' => 'Config Cache',
                'status' => 'info',
                'value' => $configCached ? 'Aktif' : 'Tidak aktif',
                'detail' => 'Informasi saja. Jalankan php artisan optimize di produksi setelah perubahan .env.',
            ],
        ];
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkPublicExposure(): array
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $timeout = max(1, (int) config('diagnostics.exposure_timeout_seconds', 3));

        $paths = [
            '/.env',
            '/storage/logs/laravel.log',
            '/composer.json',
            '/vendor/autoload.php',
            $this->backupExposureRelativePath(),
        ];

        $checks = [];
        foreach (array_unique($paths) as $path) {
            if ($baseUrl === '' || ! str_starts_with($baseUrl, 'http')) {
                $checks[] = [
                    'group' => 'Paparan Publik',
                    'label' => $path,
                    'status' => 'unknown',
                    'value' => 'Tidak dapat dicek',
                    'detail' => 'APP_URL belum berupa URL HTTP/HTTPS yang valid.',
                ];

                continue;
            }

            try {
                $response = Http::timeout($timeout)->withoutRedirecting()->head($baseUrl.$path);
                $code = $response->status();

                if ($code === 200) {
                    $checks[] = [
                        'group' => 'Paparan Publik',
                        'label' => $path,
                        'status' => 'fail',
                        'value' => 'BAHAYA (HTTP 200)',
                        'detail' => 'File/folder sensitif dapat diakses publik! Pastikan Document Root cPanel mengarah ke folder public/ dan tambahkan aturan Deny di .htaccess.',
                    ];
                } else {
                    $checks[] = [
                        'group' => 'Paparan Publik',
                        'label' => $path,
                        'status' => 'ok',
                        'value' => "Aman (HTTP {$code})",
                        'detail' => 'Tidak mengembalikan HTTP 200 ke publik.',
                    ];
                }
            } catch (Throwable) {
                $checks[] = [
                    'group' => 'Paparan Publik',
                    'label' => $path,
                    'status' => 'unknown',
                    'value' => 'Tidak dapat dicek',
                    'detail' => 'Server tidak dapat mengirim request HEAD ke URL aplikasi sendiri (timeout atau loopback diblokir).',
                ];
            }
        }

        return $checks;
    }

    /**
     * @return list<array{group: string, label: string, status: string, value: string, detail: string}>
     */
    public function checkPendingMigrations(): array
    {
        try {
            /** @var Migrator $migrator */
            $migrator = app('migrator');
            $repository = $migrator->getRepository();
            $files = $migrator->getMigrationFiles([database_path('migrations')]);

            if (! $repository->repositoryExists()) {
                return [[
                    'group' => 'Database',
                    'label' => 'Migration Tertunda',
                    'status' => 'warning',
                    'value' => count($files).' tertunda',
                    'detail' => 'Tabel migrations belum ditemukan.',
                ]];
            }

            $ran = $repository->getRan();
            $pending = array_values(array_diff(array_keys($files), $ran));
            $count = count($pending);

            return [[
                'group' => 'Database',
                'label' => 'Migration Tertunda',
                'status' => $count === 0 ? 'ok' : 'warning',
                'value' => $count === 0 ? '0 (semua sudah jalan)' : "{$count} tertunda",
                'detail' => $count === 0
                    ? 'Skema database sinkron dengan kode.'
                    : 'Jalankan php artisan migrate --force setelah membuat backup.',
            ]];
        } catch (Throwable $e) {
            return [[
                'group' => 'Database',
                'label' => 'Migration Tertunda',
                'status' => 'unknown',
                'value' => 'Tidak dapat dicek',
                'detail' => $e->getMessage(),
            ]];
        }
    }

    public function isProcOpenAvailable(): bool
    {
        $simulated = config('diagnostics.simulate_proc_open');
        if (is_bool($simulated)) {
            return $simulated;
        }

        if (! function_exists('proc_open')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }

    /**
     * @return array{group: string, label: string, status: string, value: string, detail: string}
     */
    private function buildBinaryCheck(string $name, ?string $path, bool $procOpenAvailable, bool $required): array
    {
        if ($path === null) {
            return [
                'group' => 'Binary Backup',
                'label' => $name,
                'status' => $required ? 'fail' : 'warning',
                'value' => 'Tidak ditemukan',
                'detail' => $required
                    ? 'mysqldump tidak ditemukan sehingga backup SQL tidak akan berjalan. Atur BACKUP_MYSQLDUMP_PATH di .env atau hubungi admin hosting.'
                    : 'Klien mysql tidak ditemukan; restore dari aplikasi memerlukan binary ini.',
            ];
        }

        $versionText = $path;
        if ($procOpenAvailable) {
            $version = $this->runVersionCommand($path);
            if ($version !== null) {
                $versionText .= ' — '.$version;
            }
        } else {
            $versionText .= ' (versi tidak dicek karena proc_open nonaktif)';
        }

        return [
            'group' => 'Binary Backup',
            'label' => $name,
            'status' => 'ok',
            'value' => $versionText,
            'detail' => "Binary {$name} tersedia dan dapat dieksekusi.",
        ];
    }

    private function runVersionCommand(string $binaryPath): ?string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open([$binaryPath, '--version'], $descriptors, $pipes);
        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $line = trim(strtok(trim($stdout !== '' ? $stdout : $stderr), "\n") ?: '');

        return $line !== '' ? $line : null;
    }

    /**
     * @return array{files: int, bytes: int}
     */
    private function directoryStats(string $dir): array
    {
        if (! is_dir($dir)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $files++;
                    $bytes += (int) $file->getSize();
                }
            }
        } catch (Throwable) {
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    private function backupExposureRelativePath(): string
    {
        $backupRoot = str_replace('\\', '/', app(BackupService::class)->backupRoot());
        $basePath = rtrim(str_replace('\\', '/', base_path()), '/');

        if (str_starts_with($backupRoot, $basePath.'/')) {
            return '/'.ltrim(substr($backupRoot, strlen($basePath)), '/').'/';
        }

        return '/storage/app/backups/';
    }

    public static function parseIniBytes(string $value): int
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '-1') {
            return -1;
        }

        $unit = strtolower(substr($trimmed, -1));
        $number = (float) $trimmed;

        return match ($unit) {
            'g' => (int) ($number * 1024 * 1024 * 1024),
            'm' => (int) ($number * 1024 * 1024),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2, ',', '.').' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, ',', '.').' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1, ',', '.').' KB';
        }

        return $bytes.' B';
    }
}
