<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\BackupLog;
use App\Models\Setting;
use App\Support\DashboardCache;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

class BackupService
{
    public const EXCEL_MAX_TOTAL_ROWS = 200000;

    public const MIN_KEEP_BACKUPS = 3;

    public const DEFAULT_MAX_TOTAL_MB = 300;

    public const AUTO_RETRY_COOLDOWN_MINUTES = 30;

    public const AUTO_MAX_ATTEMPTS_PER_DAY = 3;

    private const CHUNK_SIZE = 2000;

    private const STREAM_CHUNK_BYTES = 65536;

    public function backupRoot(): string
    {
        $configured = trim((string) config('backup.path', ''));

        return $configured !== '' ? rtrim($configured, '/\\') : storage_path('app/backups');
    }

    public function ensureProtectedBackupRoot(): string
    {
        $root = $this->backupRoot();
        File::ensureDirectoryExists($root);

        $htaccess = $root.DIRECTORY_SEPARATOR.'.htaccess';
        if (! File::exists($htaccess)) {
            $rules = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
            File::put($htaccess, $rules);
        }

        $indexHtml = $root.DIRECTORY_SEPARATOR.'index.html';
        if (! File::exists($indexHtml)) {
            File::put($indexHtml, '');
        }

        return $root;
    }

    /**
     * @param  array<int, string>|null  $formats
     * @return array{folder: string, sql: ?string, excel: ?string, csv_zip: ?string, extra_copied: bool, log_id: ?int, size_bytes: int, size_pruned: bool}
     */
    public function run(bool $automatic = false, bool $rotate = true, ?array $formats = null, string $logType = ''): array
    {
        // Backup otomatis harian hanya SQL; ekspor CSV/Excel hanya manual.
        $selectedFormats = $formats ?? ['sql'];
        if ($automatic) {
            $selectedFormats = ['sql'];
        }

        $setting = Setting::current();
        $root = $this->ensureProtectedBackupRoot();
        $timestamp = now()->format('Y-m-d_His');
        $folderName = $timestamp;
        $suffix = 1;
        while (File::exists($root.DIRECTORY_SEPARATOR.$folderName)) {
            $folderName = $timestamp.'_'.$suffix++;
        }

        $dir = $root.DIRECTORY_SEPARATOR.$folderName;
        File::ensureDirectoryExists($dir);

        $resolvedLogType = $logType !== '' ? $logType : ($automatic ? 'automatic' : 'manual');
        $log = $this->startBackupLog($resolvedLogType, $selectedFormats, $folderName, $setting);

        $shutdownState = (object) [
            'completed' => false,
            // Cadangan memori kecil agar handler tetap jalan saat PHP kehabisan memori (OOM).
            'reserve' => str_repeat('0', 262144),
        ];

        $this->registerFailureShutdownHandler($shutdownState, $log?->id, $setting->id);

        try {
            $sqlPath = null;
            $excelPath = null;
            $csvZipPath = null;

            if (in_array('sql', $selectedFormats, true)) {
                $sqlPath = $this->exportSql($dir.DIRECTORY_SEPARATOR."database_{$folderName}.sql.gz");
            }
            if (in_array('excel', $selectedFormats, true)) {
                $excelPath = $this->exportExcel($dir.DIRECTORY_SEPARATOR."data_{$folderName}.xlsx");
            }
            if (in_array('csv', $selectedFormats, true)) {
                $csvZipPath = $this->exportCsvZip($dir.DIRECTORY_SEPARATOR."csv_{$folderName}.zip");
            }

            $sizeBytes = $this->directorySizeBytes($dir);

            $extraCopied = false;
            $extraDir = trim((string) ($setting->backup_extra_path ?: config('backup.extra_path', '')));
            if ($extraDir !== '') {
                $extraError = self::validateExtraPath($extraDir);
                if ($extraError !== null) {
                    throw new \RuntimeException('Folder salinan tambahan tidak valid: '.$extraError);
                }

                File::ensureDirectoryExists($extraDir.DIRECTORY_SEPARATOR.$folderName);
                File::copyDirectory($dir, $extraDir.DIRECTORY_SEPARATOR.$folderName);
                $extraCopied = true;
            }

            $sizePruned = false;
            if ($rotate) {
                $maxMb = (int) ($setting->backup_max_total_mb ?: self::DEFAULT_MAX_TOTAL_MB);
                $sizePruned = $this->rotateOldBackups((int) ($setting->backup_keep_count ?: 30), $maxMb);
            }

            $message = $automatic ? 'Backup otomatis SQL berhasil.' : 'Backup manual berhasil ('.strtoupper(implode('+', $selectedFormats)).').';
            if ($sizePruned) {
                $message .= ' Sebagian backup lama dihapus karena batas ukuran folder backup terlampaui.';
            }
            $finishedAt = now();

            $shutdownState->completed = true;
            $shutdownState->reserve = '';

            if ($log !== null) {
                $updatePayload = [
                    'status' => 'success',
                    'message' => $message,
                    'finished_at' => $finishedAt,
                ];
                if (Schema::hasColumn('backup_logs', 'size_bytes')) {
                    $updatePayload['size_bytes'] = $sizeBytes;
                }
                $log->update($updatePayload);
            }

            $settingPayload = [
                'last_backup_at' => $finishedAt,
                'last_backup_status' => 'success',
                'last_backup_message' => $message,
            ];
            if ($sizePruned && Schema::hasColumn('settings', 'backup_last_size_pruned_at')) {
                $settingPayload['backup_last_size_pruned_at'] = $finishedAt;
            }
            $setting->update($settingPayload);

            ActivityLog::record('backup', $message." Folder: {$folderName}");

            return [
                'folder' => $dir,
                'sql' => $sqlPath,
                'excel' => $excelPath,
                'csv_zip' => $csvZipPath,
                'extra_copied' => $extraCopied,
                'log_id' => $log?->id,
                'size_bytes' => $sizeBytes,
                'size_pruned' => $sizePruned,
            ];
        } catch (\Throwable $e) {
            $shutdownState->completed = true;
            $shutdownState->reserve = '';

            if (File::isDirectory($dir) && count(File::files($dir)) === 0) {
                File::deleteDirectory($dir);
            }

            $this->markBackupFailed($log?->id, $setting->id, $e->getMessage());

            try {
                ActivityLog::record('backup_gagal', 'Backup gagal: '.$e->getMessage());
            } catch (\Throwable) {
            }

            throw $e;
        }
    }

    public function exportSql(string $targetPath): string
    {
        $targetDir = dirname($targetPath);
        File::ensureDirectoryExists($targetDir);
        $this->ensureEnoughDiskSpace($targetDir, $this->estimateSqlBackupBytes());

        $connection = config('database.default');
        $dbConfig = config("database.connections.{$connection}");
        $useGzip = str_ends_with(strtolower($targetPath), '.gz');

        if (($dbConfig['driver'] ?? '') === 'sqlite') {
            return $this->exportSqliteStreaming($connection, $dbConfig, $targetPath, $useGzip);
        }

        if (! $this->isProcOpenAvailable()) {
            throw new \RuntimeException('proc_open tidak tersedia sehingga backup SQL gagal. Sementara lakukan backup lewat cPanel atau phpMyAdmin.');
        }

        $mysqldump = self::resolveBinary((string) config('backup.mysqldump_path', 'mysqldump'), 'mysqldump');
        if ($mysqldump === null) {
            throw new \RuntimeException('Binary mysqldump tidak ditemukan sehingga backup SQL gagal. Sementara lakukan backup lewat cPanel atau phpMyAdmin.');
        }

        $defaultsFile = $this->createMysqlDefaultsFile($dbConfig);
        $args = [
            $mysqldump,
            "--defaults-extra-file={$defaultsFile}",
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            (string) $dbConfig['database'],
        ];

        $outHandle = $useGzip ? @gzopen($targetPath, 'wb6') : @fopen($targetPath, 'wb');
        if ($outHandle === false) {
            @unlink($defaultsFile);
            throw new \RuntimeException("Gagal membuat file backup SQL: {$targetPath}");
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($args, $descriptors, $pipes);
        if (! is_resource($process)) {
            $useGzip ? gzclose($outHandle) : fclose($outHandle);
            @unlink($targetPath);
            @unlink($defaultsFile);

            throw new \RuntimeException('Gagal menjalankan proses mysqldump. Sementara lakukan backup lewat cPanel atau phpMyAdmin.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $errorOutput = '';
        $exitCode = -1;

        try {
            $openPipes = [1 => $pipes[1], 2 => $pipes[2]];
            while ($openPipes !== []) {
                $read = array_values($openPipes);
                $write = null;
                $except = null;
                $changed = @stream_select($read, $write, $except, 1);

                if ($changed === false) {
                    continue;
                }

                foreach ($read as $pipe) {
                    $chunk = fread($pipe, self::STREAM_CHUNK_BYTES);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($pipe)) {
                            $pipeKey = array_search($pipe, $openPipes, true);
                            if ($pipeKey !== false) {
                                unset($openPipes[$pipeKey]);
                            }
                        }

                        continue;
                    }

                    if ($pipe === $pipes[1]) {
                        $written = $useGzip ? gzwrite($outHandle, $chunk) : fwrite($outHandle, $chunk);
                        if ($written === false || $written === 0) {
                            throw new \RuntimeException('Gagal menulis data backup SQL ke disk.');
                        }
                    } elseif (strlen($errorOutput) < 8192) {
                        $errorOutput .= substr($chunk, 0, 8192 - strlen($errorOutput));
                    }
                }
            }

            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $process = null;
            $useGzip ? gzclose($outHandle) : fclose($outHandle);
            $outHandle = null;

            if ($exitCode !== 0) {
                throw new \RuntimeException('mysqldump gagal: '.trim($errorOutput).' Sementara lakukan backup lewat cPanel atau phpMyAdmin.');
            }

            @chmod($targetPath, 0600);
            $this->verifySqlBackupFile($targetPath, $useGzip);

            return $targetPath;
        } catch (\Throwable $e) {
            if (is_resource($outHandle)) {
                $useGzip ? gzclose($outHandle) : fclose($outHandle);
            }
            if (is_resource($pipes[1] ?? null)) {
                fclose($pipes[1]);
            }
            if (is_resource($pipes[2] ?? null)) {
                fclose($pipes[2]);
            }
            if (is_resource($process)) {
                proc_close($process);
            }
            @unlink($targetPath);

            throw $e;
        } finally {
            @unlink($defaultsFile);
        }
    }

    /**
     * @return array{pre_backup_folder: string}
     */
    public function restoreSql(string $sqlPath): array
    {
        if (! is_file($sqlPath) || ! is_readable($sqlPath)) {
            throw new \RuntimeException('File SQL restore tidak ditemukan atau tidak dapat dibaca.');
        }

        $size = filesize($sqlPath);
        if ($size === false || $size === 0) {
            throw new \RuntimeException('File SQL restore kosong.');
        }

        $isGzip = str_ends_with(strtolower($sqlPath), '.gz');
        $head = (string) file_get_contents($sqlPath, false, null, 0, 512);
        if ($isGzip) {
            if (! str_starts_with($head, "\x1f\x8b")) {
                throw new \RuntimeException('Format file bukan arsip gzip (.sql.gz) yang valid.');
            }
        } elseif (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, '%PDF') || str_starts_with($head, "\x1f\x8b") || str_contains($head, "\0")) {
            throw new \RuntimeException('Format file bukan SQL teks yang valid.');
        }

        $connection = config('database.default');
        $dbConfig = config("database.connections.{$connection}");
        $driver = (string) ($dbConfig['driver'] ?? '');

        // Buat backup pengaman jika database berisi tabel; batalkan restore jika gagal.
        $preBackupFolder = '';
        if ($this->databaseHasTables($connection, $dbConfig)) {
            $preBackup = $this->run(false, rotate: false, formats: ['sql'], logType: 'pre_restore');
            $preBackupFolder = basename($preBackup['folder']);
        }

        if ($driver === 'sqlite') {
            $pdo = DB::connection($connection)->getPdo();
            $pdo->exec('PRAGMA foreign_keys = OFF;');

            try {
                foreach (['view', 'trigger', 'table'] as $type) {
                    $names = $pdo->query("SELECT name FROM sqlite_master WHERE type = '{$type}' AND name NOT LIKE 'sqlite_%'")
                        ->fetchAll(\PDO::FETCH_COLUMN);
                    foreach ($names as $name) {
                        $quoted = '"'.str_replace('"', '""', (string) $name).'"';
                        $keyword = strtoupper($type);
                        $pdo->exec("DROP {$keyword} IF EXISTS {$quoted};");
                    }
                }

                $this->streamSqlIntoPdo($pdo, $sqlPath, $isGzip);
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw new \RuntimeException('Restore SQLite gagal: '.$e->getMessage(), 0, $e);
            } finally {
                $pdo->exec('PRAGMA foreign_keys = ON;');
            }
        } else {
            if (! $this->isProcOpenAvailable()) {
                throw new \RuntimeException('proc_open tidak tersedia sehingga restore MySQL tidak dapat dijalankan.');
            }

            $mysql = $this->resolveMysqlClientBinary();
            if ($mysql === null) {
                throw new \RuntimeException('Klien mysql tidak ditemukan untuk menjalankan restore.');
            }

            $defaultsFile = $this->createMysqlDefaultsFile($dbConfig);
            $args = [
                $mysql,
                "--defaults-extra-file={$defaultsFile}",
                $this->mysqlRestoreSafetyFlag($mysql),
                '--default-character-set=utf8mb4',
                (string) $dbConfig['database'],
            ];

            $inHandle = $isGzip ? @gzopen($sqlPath, 'rb') : @fopen($sqlPath, 'rb');
            if ($inHandle === false) {
                @unlink($defaultsFile);
                throw new \RuntimeException('Gagal membuka file SQL untuk restore.');
            }

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = @proc_open($args, $descriptors, $pipes);
            if (! is_resource($process)) {
                $isGzip ? gzclose($inHandle) : fclose($inHandle);
                @unlink($defaultsFile);

                throw new \RuntimeException('Gagal menjalankan proses klien mysql.');
            }

            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $stdout = '';
            $stderr = '';

            try {
                while (true) {
                    $eof = $isGzip ? gzeof($inHandle) : feof($inHandle);
                    if ($eof) {
                        break;
                    }

                    $chunk = $isGzip ? gzread($inHandle, self::STREAM_CHUNK_BYTES) : fread($inHandle, self::STREAM_CHUNK_BYTES);
                    if ($chunk === '' || $chunk === false) {
                        break;
                    }

                    $offset = 0;
                    $length = strlen($chunk);
                    while ($offset < $length) {
                        $written = @fwrite($pipes[0], substr($chunk, $offset));
                        if ($written === false || $written === 0) {
                            break 2;
                        }
                        $offset += $written;
                    }

                    $errChunk = fread($pipes[2], 8192);
                    if ($errChunk !== false && $errChunk !== '' && strlen($stderr) < 8192) {
                        $stderr .= substr($errChunk, 0, 8192 - strlen($stderr));
                    }
                    fread($pipes[1], 8192);
                }

                fclose($pipes[0]);
                $pipes[0] = null;

                stream_set_blocking($pipes[1], true);
                stream_set_blocking($pipes[2], true);
                $stdout .= (string) stream_get_contents($pipes[1]);
                if (strlen($stderr) < 8192) {
                    $stderr .= substr((string) stream_get_contents($pipes[2]), 0, 8192 - strlen($stderr));
                }
                fclose($pipes[1]);
                fclose($pipes[2]);
                $pipes[1] = null;
                $pipes[2] = null;

                $exitCode = proc_close($process);
                $process = null;

                if ($exitCode !== 0) {
                    throw new \RuntimeException('Restore MySQL gagal: '.trim($stderr !== '' ? $stderr : $stdout));
                }
            } finally {
                if (is_resource($inHandle)) {
                    $isGzip ? gzclose($inHandle) : fclose($inHandle);
                }
                foreach ([0, 1, 2] as $i) {
                    if (is_resource($pipes[$i] ?? null)) {
                        fclose($pipes[$i]);
                    }
                }
                if (is_resource($process)) {
                    proc_close($process);
                }
                @unlink($defaultsFile);
            }
        }

        if (($dbConfig['database'] ?? '') !== ':memory:') {
            DB::purge($connection);
            DB::reconnect($connection);
        }

        Setting::clearCache();
        DashboardCache::forget();

        if (Schema::connection($connection)->hasTable('sessions')) {
            DB::connection($connection)->table('sessions')->delete();
        }

        try {
            if (Schema::hasTable('activity_logs')) {
                $backupNote = $preBackupFolder !== '' ? " (backup pengaman: {$preBackupFolder})" : ' (database tujuan kosong, tanpa backup pengaman)';
                ActivityLog::record('restore', 'Restore database dari '.basename($sqlPath).$backupNote);
            }
        } catch (\Throwable) {
            // Jangan gagalkan restore jika tabel log dari snapshot lama belum ada atau user berbeda
        }

        return ['pre_backup_folder' => $preBackupFolder];
    }

    public function exportExcel(string $targetPath): string
    {
        $datasets = $this->datasetDefinitions();
        $totalRows = 0;

        foreach ($datasets as $spec) {
            $totalRows += (int) DB::table($spec['table'])->count();
        }

        $maxRows = $this->maxExcelRows();
        if ($totalRows > $maxRows) {
            throw new \DomainException(
                'Ekspor Excel ditolak: total '.number_format($totalRows, 0, ',', '.').' baris melebihi batas '
                .number_format($maxRows, 0, ',', '.').' baris. '
                .'Gunakan backup format CSV (.zip) atau SQL (.sql.gz) untuk dataset besar.'
            );
        }

        File::ensureDirectoryExists(dirname($targetPath));

        $writer = new Writer;
        $writer->openToFile($targetPath);
        $first = true;

        try {
            foreach ($datasets as $sheetName => $spec) {
                $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $first = false;
                $sheet->setName(substr($sheetName, 0, 31));
                $writer->addRow(Row::fromValues($spec['headers']));

                $this->streamTableRows(
                    $spec['table'],
                    $spec['columns'],
                    $spec['map'],
                    function (array $rowValues) use ($writer): void {
                        $writer->addRow(Row::fromValues($rowValues));
                    },
                );
            }
        } finally {
            $writer->close();
        }

        @chmod($targetPath, 0600);

        return $targetPath;
    }

    public function exportCsvZip(string $targetPath): string
    {
        File::ensureDirectoryExists(dirname($targetPath));

        $zip = new ZipArchive;
        if ($zip->open($targetPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Gagal membuat arsip CSV: {$targetPath}");
        }

        $tempFiles = [];

        try {
            foreach ($this->datasetDefinitions() as $name => $spec) {
                $tmpPath = tempnam(sys_get_temp_dir(), 'ceyuli_csv_');
                if ($tmpPath === false) {
                    throw new \RuntimeException('Gagal membuat file sementara untuk ekspor CSV.');
                }

                $tempFiles[] = $tmpPath;
                $handle = fopen($tmpPath, 'wb');
                if ($handle === false) {
                    throw new \RuntimeException("Gagal membuka file sementara CSV: {$tmpPath}");
                }

                try {
                    fputcsv($handle, $spec['headers'], escape: '');
                    $this->streamTableRows(
                        $spec['table'],
                        $spec['columns'],
                        $spec['map'],
                        function (array $rowValues) use ($handle): void {
                            fputcsv($handle, $rowValues, escape: '');
                        },
                    );
                } finally {
                    fclose($handle);
                }

                if (! $zip->addFile($tmpPath, "{$name}.csv")) {
                    throw new \RuntimeException("Gagal menambahkan {$name}.csv ke arsip ZIP.");
                }
            }

            $zip->close();
            @chmod($targetPath, 0600);
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($targetPath);

            throw $e;
        } finally {
            foreach ($tempFiles as $tmpPath) {
                @unlink($tmpPath);
            }
        }

        return $targetPath;
    }

    /**
     * @return array{
     *     status: ?string,
     *     at: ?CarbonInterface,
     *     last_success_at: ?CarbonInterface,
     *     message: ?string,
     *     is_stale_running: bool,
     *     needs_catch_up: bool,
     *     download_overdue: bool,
     *     size_pruned_at: ?CarbonInterface,
     * }
     */
    public function statusSummary(): array
    {
        $setting = Setting::current();
        $status = $setting->last_backup_status;
        $at = $setting->last_backup_at;
        $message = $setting->last_backup_message;
        $isStaleRunning = false;
        $lastSuccessAt = $status === 'success' ? $at : null;
        $downloadOverdue = false;
        $sizePrunedAt = $setting->backup_last_size_pruned_at;

        $latestLog = BackupLog::latest('id')->first();
        if ($latestLog !== null) {
            $isStaleRunning = $latestLog->isStaleRunning();
            $status = $latestLog->effectiveStatus();
            $at = $latestLog->finished_at ?? $latestLog->started_at;
            $message = $isStaleRunning
                ? 'Proses backup berjalan lebih dari 30 menit dan dianggap gagal.'
                : $latestLog->message;
        }

        $latestSqlSuccess = BackupLog::query()
            ->where('status', 'success')
            ->where('formats', 'like', '%sql%')
            ->latest('id')
            ->first();

        if ($latestSqlSuccess !== null) {
            $lastSuccessAt = $latestSqlSuccess->finished_at ?? $latestSqlSuccess->started_at;

            $hasRecentDownload = BackupLog::query()
                ->where('status', 'success')
                ->where('formats', 'like', '%sql%')
                ->where('last_downloaded_at', '>=', now()->subDays(7))
                ->exists();
            $downloadOverdue = ! $hasRecentDownload;
        }

        if ($status === 'running' && ! $isStaleRunning && $at !== null && $at->lt(now()->subMinutes(BackupLog::STALE_MINUTES))) {
            $status = 'failed';
            $isStaleRunning = true;
            $message = 'Proses backup berjalan lebih dari 30 menit dan dianggap gagal.';
        }

        $needsCatchUp = $lastSuccessAt === null || $lastSuccessAt->lt(now()->subHours(24));

        return [
            'status' => $status,
            'at' => $at,
            'last_success_at' => $lastSuccessAt,
            'message' => $message,
            'is_stale_running' => $isStaleRunning,
            'needs_catch_up' => $needsCatchUp,
            'download_overdue' => $downloadOverdue,
            'size_pruned_at' => $sizePrunedAt,
        ];
    }

    public function isAutomaticBackupDue(?CarbonInterface $now = null): bool
    {
        if (! Schema::hasTable('settings')) {
            return false;
        }

        $current = $now ?? now();
        $configured = trim((string) (Setting::current()->backup_time ?: '17:30'));
        if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $configured)) {
            $configured = '17:30';
        }

        [$hour, $minute] = array_map('intval', explode(':', $configured));
        $scheduledAt = $current->copy()->setTime($hour, $minute, 0);

        if ($current->lt($scheduledAt)) {
            return false;
        }

        if (Schema::hasTable('backup_logs')) {
            $hasSuccess = BackupLog::query()
                ->where('type', 'automatic')
                ->where('status', 'success')
                ->where('started_at', '>=', $scheduledAt)
                ->exists();

            if ($hasSuccess) {
                return false;
            }

            $failedToday = BackupLog::query()
                ->where('type', 'automatic')
                ->where('status', 'failed')
                ->where('started_at', '>=', $current->copy()->startOfDay());

            if ((clone $failedToday)->count() >= self::AUTO_MAX_ATTEMPTS_PER_DAY) {
                return false;
            }

            $latestFailed = $failedToday->latest('id')->first(['started_at', 'finished_at']);
            if ($latestFailed !== null) {
                $lastFailedAt = $latestFailed->finished_at ?? $latestFailed->started_at;
                if ($lastFailedAt !== null && $lastFailedAt->copy()->addMinutes(self::AUTO_RETRY_COOLDOWN_MINUTES)->gt($current)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function ensureEnoughDiskSpace(string $directory, int $requiredBytes): void
    {
        $freeBytes = $this->freeDiskSpace($directory);
        if ($freeBytes !== false && $freeBytes < $requiredBytes) {
            $freeMb = number_format($freeBytes / 1048576, 1, ',', '.');
            $reqMb = number_format($requiredBytes / 1048576, 1, ',', '.');

            throw new \RuntimeException(
                "Ruang disk tidak mencukupi untuk backup SQL (tersedia {$freeMb} MB, dibutuhkan minimal {$reqMb} MB)."
            );
        }
    }

    protected function maxExcelRows(): int
    {
        return self::EXCEL_MAX_TOTAL_ROWS;
    }

    protected function freeDiskSpace(string $directory): float|false
    {
        return @disk_free_space($directory);
    }

    protected function isProcOpenAvailable(): bool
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
     * @param  array<string, mixed>  $dbConfig
     */
    private function createMysqlDefaultsFile(array $dbConfig): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'ceyuli_mycnf_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Gagal membuat file konfigurasi kredensial sementara.');
        }

        @chmod($tmpFile, 0600);

        $lines = ['[client]'];
        if (! empty($dbConfig['unix_socket'])) {
            $lines[] = 'socket='.$this->escapeMyCnfValue((string) $dbConfig['unix_socket']);
        } else {
            $lines[] = 'host='.$this->escapeMyCnfValue((string) ($dbConfig['host'] ?? '127.0.0.1'));
            $lines[] = 'port='.(int) ($dbConfig['port'] ?? 3306);
        }
        $lines[] = 'user='.$this->escapeMyCnfValue((string) ($dbConfig['username'] ?? 'root'));

        $password = (string) ($dbConfig['password'] ?? '');
        if ($password !== '') {
            $lines[] = 'password='.$this->escapeMyCnfValue($password);
        }

        if (file_put_contents($tmpFile, implode("\n", $lines)."\n") === false) {
            @unlink($tmpFile);
            throw new \RuntimeException('Gagal menulis file konfigurasi kredensial sementara.');
        }

        return $tmpFile;
    }

    private function escapeMyCnfValue(string $value): string
    {
        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new \RuntimeException('Kredensial database mengandung karakter baris baru yang tidak valid.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    private function verifySqlBackupFile(string $targetPath, bool $isGzip): void
    {
        if (! is_file($targetPath) || filesize($targetPath) === 0) {
            throw new \RuntimeException('File hasil backup kosong atau tidak ditemukan.');
        }

        $handle = $isGzip ? @gzopen($targetPath, 'rb') : @fopen($targetPath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('File backup tidak dapat dibuka untuk verifikasi.');
        }

        $tail = '';
        $totalBytes = 0;

        try {
            while (true) {
                $chunk = $isGzip ? gzread($handle, self::STREAM_CHUNK_BYTES) : fread($handle, self::STREAM_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new \RuntimeException('File backup terpotong atau rusak saat diverifikasi.');
                }
                if ($chunk === '') {
                    break;
                }
                $totalBytes += strlen($chunk);
                $tail = substr($tail.$chunk, -4096);
            }

            if ($isGzip && ! gzeof($handle)) {
                throw new \RuntimeException('Verifikasi gzip gagal: akhir arsip tidak valid.');
            }
        } finally {
            $isGzip ? gzclose($handle) : fclose($handle);
        }

        if ($totalBytes === 0 || ! str_contains($tail, 'Dump completed')) {
            throw new \RuntimeException('Verifikasi backup SQL gagal: penanda selesai "Dump completed" tidak ditemukan.');
        }
    }

    /**
     * @param  array<string, mixed>  $dbConfig
     */
    private function databaseHasTables(string $connection, array $dbConfig): bool
    {
        if (($dbConfig['driver'] ?? '') === 'sqlite') {
            $rows = DB::connection($connection)->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' LIMIT 1");

            return $rows !== [];
        }

        return DB::connection($connection)->select('SHOW TABLES') !== [];
    }

    private function estimateSqlBackupBytes(): int
    {
        $connection = config('database.default');
        $dbConfig = config("database.connections.{$connection}");
        $driver = (string) ($dbConfig['driver'] ?? '');
        $minimum = 10 * 1024 * 1024;

        if ($driver === 'sqlite') {
            $dbPath = (string) ($dbConfig['database'] ?? '');
            $size = ($dbPath !== ':memory:' && is_file($dbPath)) ? (int) filesize($dbPath) : 0;

            return max($minimum, $size * 2);
        }

        try {
            $bytes = (int) DB::table('information_schema.tables')
                ->where('table_schema', (string) ($dbConfig['database'] ?? ''))
                ->selectRaw('COALESCE(SUM(data_length + index_length), 0) as total_bytes')
                ->value('total_bytes');

            return max($minimum, (int) ceil($bytes * 0.5));
        } catch (\Throwable) {
            return $minimum;
        }
    }

    /**
     * @param  array<string, mixed>  $dbConfig
     */
    private function exportSqliteStreaming(string $connection, array $dbConfig, string $targetPath, bool $useGzip): string
    {
        $dbPath = (string) ($dbConfig['database'] ?? '');
        $pdo = $dbPath === ':memory:'
            ? DB::connection($connection)->getPdo()
            : new \PDO('sqlite:'.$dbPath);

        $handle = $useGzip ? @gzopen($targetPath, 'wb6') : @fopen($targetPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("Gagal membuat file backup SQLite: {$targetPath}");
        }

        $write = static function (string $text) use ($handle, $useGzip): void {
            $res = $useGzip ? gzwrite($handle, $text) : fwrite($handle, $text);
            if ($res === false) {
                throw new \RuntimeException('Gagal menulis file backup SQLite.');
            }
        };

        try {
            $write('-- SQLite Backup '.now()->toDateTimeString()."\n");
            $write("PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n");

            if ($dbPath === ':memory:' || File::exists($dbPath)) {
                $tables = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY name")
                    ->fetchAll(\PDO::FETCH_ASSOC);

                foreach ($tables as $tableInfo) {
                    $table = (string) $tableInfo['name'];
                    $quotedTable = '"'.str_replace('"', '""', $table).'"';
                    $write("DROP TABLE IF EXISTS {$quotedTable};\n");
                    $write($tableInfo['sql'].";\n");

                    $stmt = $pdo->query("SELECT * FROM {$quotedTable}");
                    while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                        $cols = implode(', ', array_map(fn (string $c): string => '"'.str_replace('"', '""', $c).'"', array_keys($row)));
                        $vals = implode(', ', array_map(fn (mixed $v): string => $this->formatSqliteValue($pdo, $v), array_values($row)));
                        $write("INSERT INTO {$quotedTable} ({$cols}) VALUES ({$vals});\n");
                    }
                }

                $extras = $pdo->query("SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger', 'view') AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY type, name")
                    ->fetchAll(\PDO::FETCH_COLUMN);
                foreach ($extras as $extraSql) {
                    $write($extraSql.";\n");
                }
            }

            $write("COMMIT;\nPRAGMA foreign_keys=ON;\n-- Dump completed on ".now()->toDateTimeString()."\n");
        } catch (\Throwable $e) {
            $useGzip ? gzclose($handle) : fclose($handle);
            @unlink($targetPath);

            throw $e;
        }

        $useGzip ? gzclose($handle) : fclose($handle);
        @chmod($targetPath, 0600);
        $this->verifySqlBackupFile($targetPath, $useGzip);

        return $targetPath;
    }

    private function streamSqlIntoPdo(\PDO $pdo, string $sqlPath, bool $isGzip): void
    {
        $handle = $isGzip ? @gzopen($sqlPath, 'rb') : @fopen($sqlPath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Gagal membuka file SQL untuk restore.');
        }

        $buffer = '';
        $inSingleQuote = false;

        try {
            while (true) {
                $line = $isGzip ? gzgets($handle) : fgets($handle);
                if ($line === false) {
                    break;
                }

                $trimmed = trim($line);
                if (! $inSingleQuote && ($trimmed === '' || str_starts_with($trimmed, '--'))) {
                    continue;
                }

                $buffer .= $line;
                $len = strlen($line);
                for ($i = 0; $i < $len; $i++) {
                    if ($line[$i] === "'") {
                        if ($inSingleQuote && $i + 1 < $len && $line[$i + 1] === "'") {
                            $i++;

                            continue;
                        }
                        $inSingleQuote = ! $inSingleQuote;
                    }
                }

                if (! $inSingleQuote && str_ends_with(rtrim($buffer), ';')) {
                    $pdo->exec($buffer);
                    $buffer = '';
                }
            }

            if (trim($buffer) !== '') {
                $pdo->exec($buffer);
            }
        } finally {
            $isGzip ? gzclose($handle) : fclose($handle);
        }
    }

    private function formatSqliteValue(\PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $str = (string) $value;
        if (str_contains($str, "\0")) {
            return "X'".bin2hex($str)."'";
        }

        return $pdo->quote($str);
    }

    public static function validateExtraPath(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $trimmed) === 1) {
            return 'Path tidak boleh mengandung "..".';
        }

        $normalizedTarget = self::normalizePath($trimmed);
        $realTarget = realpath($trimmed);
        $candidatesToBlock = array_filter([
            public_path(),
            base_path('public'),
            isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '',
        ]);

        foreach ($candidatesToBlock as $blocked) {
            $normalizedBlocked = self::normalizePath($blocked);
            if ($normalizedBlocked !== '' && self::isPathInside($normalizedTarget, $normalizedBlocked)) {
                return 'Folder backup tidak boleh berada di dalam folder publik web server (public/document root).';
            }

            $realBlocked = realpath($blocked);
            if ($realBlocked !== false && $realTarget !== false && self::isPathInside(self::normalizePath($realTarget), self::normalizePath($realBlocked))) {
                return 'Folder backup tidak boleh berada di dalam folder publik web server (public/document root).';
            }
        }

        if (! is_dir($trimmed) || ! is_writable($trimmed)) {
            return 'Folder harus sudah ada dan dapat ditulis oleh aplikasi.';
        }

        return null;
    }

    private static function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    private static function isPathInside(string $target, string $directory): bool
    {
        return $target === $directory || str_starts_with($target, $directory.'/');
    }

    public static function resolveBinary(string $configured, string $defaultName): ?string
    {
        $configured = trim($configured);

        if ($configured !== '' && $configured !== $defaultName) {
            if (is_file($configured) && is_executable($configured)) {
                return $configured;
            }

            if (! str_contains($configured, DIRECTORY_SEPARATOR) && ! str_contains($configured, '/')) {
                return self::findExecutableInSystem($configured);
            }

            return null;
        }

        return self::findExecutableInSystem($defaultName);
    }

    private static function findExecutableInSystem(string $name): ?string
    {
        $pathEnv = (string) getenv('PATH');
        $directories = array_merge(
            array_filter(explode(PATH_SEPARATOR, $pathEnv)),
            ['/usr/bin', '/usr/local/bin', '/usr/local/mysql/bin'],
        );

        $seen = [];
        foreach ($directories as $dir) {
            $cleanDir = rtrim($dir, DIRECTORY_SEPARATOR);
            if ($cleanDir === '' || isset($seen[$cleanDir])) {
                continue;
            }
            $seen[$cleanDir] = true;

            $candidate = $cleanDir.DIRECTORY_SEPARATOR.$name;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function resolveMysqlClientBinary(): ?string
    {
        $configured = trim((string) config('backup.mysql_path', ''));
        if ($configured !== '') {
            return self::resolveBinary($configured, 'mysql');
        }

        $mysqldump = self::resolveBinary((string) config('backup.mysqldump_path', 'mysqldump'), 'mysqldump');
        if ($mysqldump !== null) {
            $dir = dirname($mysqldump);
            $ext = str_ends_with(strtolower($mysqldump), '.exe') ? '.exe' : '';
            $sibling = $dir.DIRECTORY_SEPARATOR.'mysql'.$ext;
            if (is_file($sibling) && is_executable($sibling)) {
                return $sibling;
            }
        }

        return self::resolveBinary('mysql', 'mysql');
    }

    private function mysqlRestoreSafetyFlag(string $binaryPath): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $version = '';
        $process = @proc_open([$binaryPath, '--version'], $descriptors, $pipes);
        if (is_resource($process)) {
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $version = trim($stdout.' '.$stderr);
        }

        // Disable client-side shell escapes (\!) during streamed SQL restore.
        return str_contains(strtolower($version.' '.basename($binaryPath)), 'mariadb')
            ? '--sandbox'
            : '--binary-mode';
    }

    /**
     * @param  array<int, string>  $columns
     * @param  callable(object): array<int, mixed>  $mapper
     * @param  callable(array<int, mixed>): void  $sink
     */
    private function streamTableRows(string $table, array $columns, callable $mapper, callable $sink): void
    {
        $selectColumns = in_array('id', $columns, true) ? $columns : array_merge(['id'], $columns);

        DB::table($table)
            ->select($selectColumns)
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ($rows) use ($mapper, $sink): void {
                foreach ($rows as $row) {
                    $sink($mapper($row));
                }
            }, 'id');
    }

    /**
     * @return array<string, array{table: string, headers: list<string>, columns: list<string>, map: callable(object): list<mixed>}>
     */
    private function datasetDefinitions(): array
    {
        $today = today()->toDateString();

        return [
            'Items' => [
                'table' => 'items',
                'headers' => ['Kode', 'Nama', 'Kode Alternatif', 'Merk/Model', 'Kategori', 'Satuan', 'Harga Modal', 'Harga Jual', 'Stok Min', 'Stok Saat Ini', 'Aktif'],
                'columns' => ['id', 'code', 'name', 'alt_code', 'vehicle_model', 'category', 'unit', 'cost_price', 'sell_price', 'min_stock', 'current_stock', 'is_active'],
                'map' => fn (object $i): array => [
                    $i->code, $i->name, $i->alt_code, $i->vehicle_model, $i->category,
                    $i->unit, (int) $i->cost_price, (int) $i->sell_price, (float) $i->min_stock, (float) $i->current_stock, $i->is_active ? 'Ya' : 'Tidak',
                ],
            ],
            'Pelanggan' => [
                'table' => 'customers',
                'headers' => ['ID', 'Nama', 'Alamat', 'Telepon', 'NPWP', 'Catatan'],
                'columns' => ['id', 'name', 'address', 'phone', 'npwp', 'notes'],
                'map' => fn (object $c): array => [
                    (int) $c->id, $c->name, $c->address, $c->phone, $c->npwp, $c->notes,
                ],
            ],
            'Supplier' => [
                'table' => 'suppliers',
                'headers' => ['ID', 'Nama', 'Kontak', 'Telepon', 'Alamat', 'Catatan'],
                'columns' => ['id', 'name', 'contact_person', 'phone', 'address', 'notes'],
                'map' => fn (object $s): array => [
                    (int) $s->id, $s->name, $s->contact_person, $s->phone, $s->address, $s->notes,
                ],
            ],
            'Faktur' => [
                'table' => 'invoices',
                'headers' => ['ID', 'Nomor', 'Tanggal', 'Pelanggan', 'Cara Bayar', 'Jatuh Tempo', 'Subtotal', 'Tipe Diskon', 'Nilai Diskon', 'Nominal Diskon', 'DPP', 'PPN', 'Total', 'Terbayar', 'Status Bayar', 'Status'],
                'columns' => ['id', 'number', 'date', 'customer_name', 'payment_type', 'due_date', 'sub_total', 'discount_type', 'discount_value', 'discount_amount', 'dpp', 'ppn_amount', 'total', 'paid_amount', 'payment_status', 'status'],
                'map' => fn (object $inv): array => [
                    (int) $inv->id, $inv->number, $this->dateOnly($inv->date), $inv->customer_name, $inv->payment_type,
                    $this->dateOnly($inv->due_date), (int) $inv->sub_total, $inv->discount_type, (int) $inv->discount_value,
                    (int) $inv->discount_amount, (int) $inv->dpp, (int) $inv->ppn_amount, (int) $inv->total,
                    (int) $inv->paid_amount, $inv->payment_status, $inv->status,
                ],
            ],
            'Item_Faktur' => [
                'table' => 'invoice_items',
                'headers' => ['ID', 'Faktur ID', 'Item ID', 'Kode', 'Nama', 'Satuan', 'Qty', 'Harga Satuan', 'Harga Modal Snapshot', 'Subtotal'],
                'columns' => ['id', 'invoice_id', 'item_id', 'item_code', 'item_name', 'unit', 'quantity', 'unit_price', 'cost_price_snapshot', 'sub_total'],
                'map' => fn (object $line): array => [
                    (int) $line->id, (int) $line->invoice_id, (int) $line->item_id, $line->item_code, $line->item_name,
                    $line->unit, (float) $line->quantity, (int) $line->unit_price, (int) $line->cost_price_snapshot, (int) $line->sub_total,
                ],
            ],
            'Pembayaran' => [
                'table' => 'payments',
                'headers' => ['ID', 'Faktur ID', 'Tanggal', 'Jumlah', 'Metode', 'Dibatalkan', 'Catatan'],
                'columns' => ['id', 'invoice_id', 'payment_date', 'amount', 'method', 'is_void', 'notes'],
                'map' => fn (object $p): array => [
                    (int) $p->id, (int) $p->invoice_id, $this->dateOnly($p->payment_date), (int) $p->amount,
                    $p->method, $p->is_void ? 'Ya' : 'Tidak', $p->notes,
                ],
            ],
            'Surat_Jalan' => [
                'table' => 'delivery_notes',
                'headers' => ['ID', 'Nomor', 'Tanggal', 'Pelanggan', 'Referensi', 'Sopir', 'No Kendaraan', 'Status'],
                'columns' => ['id', 'number', 'date', 'customer_name', 'reference_no', 'driver_name', 'vehicle_number', 'status'],
                'map' => fn (object $dn): array => [
                    (int) $dn->id, $dn->number, $this->dateOnly($dn->date), $dn->customer_name, $dn->reference_no,
                    $dn->driver_name, $dn->vehicle_number, $dn->status,
                ],
            ],
            'Item_Surat_Jalan' => [
                'table' => 'delivery_note_items',
                'headers' => ['ID', 'Surat Jalan ID', 'Item ID', 'Kode', 'Nama', 'Satuan', 'Qty'],
                'columns' => ['id', 'delivery_note_id', 'item_id', 'item_code', 'item_name', 'unit', 'quantity'],
                'map' => fn (object $line): array => [
                    (int) $line->id, (int) $line->delivery_note_id, (int) $line->item_id, $line->item_code, $line->item_name,
                    $line->unit, (float) $line->quantity,
                ],
            ],
            'Penawaran' => [
                'table' => 'quotations',
                'headers' => ['ID', 'Nomor', 'Tanggal', 'Berlaku', 'Pelanggan', 'Subtotal', 'Tipe Diskon', 'Nilai Diskon', 'Nominal Diskon', 'DPP', 'PPN', 'Total', 'Status'],
                'columns' => ['id', 'number', 'date', 'valid_until', 'customer_name', 'sub_total', 'discount_type', 'discount_value', 'discount_amount', 'dpp', 'ppn_amount', 'total', 'status'],
                'map' => function (object $q) use ($today): array {
                    $validUntil = $this->dateOnly($q->valid_until);
                    $effectiveStatus = in_array($q->status, ['terbit', 'disetujui'], true) && $validUntil !== null && $validUntil < $today
                        ? 'kedaluwarsa'
                        : $q->status;

                    return [
                        (int) $q->id, $q->number, $this->dateOnly($q->date), $validUntil, $q->customer_name,
                        (int) $q->sub_total, $q->discount_type, (int) $q->discount_value, (int) $q->discount_amount,
                        (int) $q->dpp, (int) $q->ppn_amount, (int) $q->total, $effectiveStatus,
                    ];
                },
            ],
            'Item_Penawaran' => [
                'table' => 'quotation_items',
                'headers' => ['ID', 'Penawaran ID', 'Item ID', 'Kode', 'Nama', 'Satuan', 'Qty', 'Harga Satuan', 'Subtotal'],
                'columns' => ['id', 'quotation_id', 'item_id', 'item_code', 'item_name', 'unit', 'quantity', 'unit_price', 'sub_total'],
                'map' => fn (object $line): array => [
                    (int) $line->id, (int) $line->quotation_id, (int) $line->item_id, $line->item_code, $line->item_name,
                    $line->unit, (float) $line->quantity, (int) $line->unit_price, (int) $line->sub_total,
                ],
            ],
            'Stok_Masuk' => [
                'table' => 'stock_ins',
                'headers' => ['ID', 'Nomor', 'Tanggal', 'Supplier ID', 'No Nota', 'Status'],
                'columns' => ['id', 'number', 'date', 'supplier_id', 'supplier_invoice_no', 'status'],
                'map' => fn (object $si): array => [
                    (int) $si->id, $si->number, $this->dateOnly($si->date), (int) $si->supplier_id, $si->supplier_invoice_no, $si->status,
                ],
            ],
            'Item_Stok_Masuk' => [
                'table' => 'stock_in_items',
                'headers' => ['ID', 'Stok Masuk ID', 'Item ID', 'Qty', 'Harga Modal'],
                'columns' => ['id', 'stock_in_id', 'item_id', 'quantity', 'cost_price'],
                'map' => fn (object $line): array => [
                    (int) $line->id, (int) $line->stock_in_id, (int) $line->item_id, (float) $line->quantity, (int) $line->cost_price,
                ],
            ],
            'Penyesuaian_Stok' => [
                'table' => 'stock_adjustments',
                'headers' => ['ID', 'Tanggal', 'Item ID', 'Qty', 'Alasan', 'Catatan'],
                'columns' => ['id', 'date', 'item_id', 'quantity', 'reason', 'notes'],
                'map' => fn (object $adj): array => [
                    (int) $adj->id, $this->dateOnly($adj->date), (int) $adj->item_id, (float) $adj->quantity, $adj->reason, $adj->notes,
                ],
            ],
            'Kartu_Stok' => [
                'table' => 'stock_movements',
                'headers' => ['Tanggal', 'Item ID', 'Tipe', 'Jumlah', 'Modal Satuan', 'Catatan'],
                'columns' => ['id', 'movement_date', 'item_id', 'type', 'quantity', 'unit_cost', 'notes'],
                'map' => fn (object $m): array => [
                    $this->dateOnly($m->movement_date), (int) $m->item_id, $m->type, (float) $m->quantity, (int) $m->unit_cost, $m->notes,
                ],
            ],
        ];
    }

    private function dateOnly(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $str = (string) $value;

        return strlen($str) >= 10 ? substr($str, 0, 10) : Carbon::parse($str)->toDateString();
    }

    /**
     * @param  array<int, string>  $formats
     */
    private function startBackupLog(string $type, array $formats, string $folderName, Setting $setting): ?BackupLog
    {
        $now = now();
        $setting->update([
            'last_backup_status' => 'running',
            'last_backup_message' => 'Backup sedang berjalan...',
        ]);

        if (! Schema::hasTable('backup_logs')) {
            return null;
        }

        return BackupLog::create([
            'type' => $type,
            'formats' => implode(',', $formats),
            'status' => 'running',
            'folder' => $folderName,
            'message' => 'Backup sedang berjalan...',
            'started_at' => $now,
        ]);
    }

    private function registerFailureShutdownHandler(object $state, ?int $logId, int $settingId): void
    {
        register_shutdown_function(function () use ($state, $logId, $settingId): void {
            $state->reserve = '';
            if ($state->completed) {
                return;
            }

            $lastError = error_get_last();
            $message = $lastError !== null
                ? 'Proses backup terhenti: '.$lastError['message']
                : 'Proses backup terhenti sebelum selesai.';

            $this->markBackupFailed($logId, $settingId, $message);
        });
    }

    private function markBackupFailed(?int $logId, int $settingId, string $message): void
    {
        $truncated = mb_substr($message, 0, 1000);
        $now = now();

        try {
            if ($logId !== null && Schema::hasTable('backup_logs')) {
                DB::table('backup_logs')
                    ->where('id', $logId)
                    ->where('status', 'running')
                    ->update([
                        'status' => 'failed',
                        'message' => $truncated,
                        'finished_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            DB::table('settings')
                ->where('id', $settingId)
                ->update([
                    'last_backup_at' => $now,
                    'last_backup_status' => 'failed',
                    'last_backup_message' => $truncated,
                    'updated_at' => $now,
                ]);
        } catch (\Throwable) {
        }
    }

    public function rotateOldBackups(int $keepCount, int $maxTotalMb = self::DEFAULT_MAX_TOTAL_MB): bool
    {
        if (! File::isDirectory($this->backupRoot())) {
            return false;
        }

        $effectiveKeep = max(self::MIN_KEEP_BACKUPS, $keepCount);
        $dirs = collect(File::directories($this->backupRoot()))
            ->sortDesc()
            ->values();

        foreach ($dirs->slice($effectiveKeep) as $oldDir) {
            File::deleteDirectory($oldDir);
        }

        $remaining = $dirs->take($effectiveKeep)->values();
        $sizePruned = false;
        if ($maxTotalMb > 0) {
            $maxBytes = $maxTotalMb * 1024 * 1024;
            $sizes = [];
            $totalBytes = 0;

            foreach ($remaining as $dir) {
                $size = $this->directorySizeBytes($dir);
                $sizes[$dir] = $size;
                $totalBytes += $size;
            }

            while ($remaining->count() > self::MIN_KEEP_BACKUPS && $totalBytes > $maxBytes) {
                $oldest = $remaining->pop();
                if ($oldest === null) {
                    break;
                }
                File::deleteDirectory($oldest);
                $totalBytes -= $sizes[$oldest] ?? 0;
                $sizePruned = true;
            }
        }

        return $sizePruned;
    }

    private function directorySizeBytes(string $dir): int
    {
        if (! File::isDirectory($dir)) {
            return 0;
        }

        $bytes = 0;
        foreach (File::allFiles($dir) as $file) {
            $bytes += $file->getSize();
        }

        return $bytes;
    }
}
