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
use Symfony\Component\Process\Process;
use ZipArchive;

class BackupService
{
    public const EXCEL_MAX_TOTAL_ROWS = 200000;

    private const CHUNK_SIZE = 2000;

    public function backupRoot(): string
    {
        return storage_path('app/backups');
    }

    /**
     * @param  array<int, string>|null  $formats
     * @return array{folder: string, sql: ?string, excel: ?string, csv_zip: ?string, extra_copied: bool, log_id: ?int}
     */
    public function run(bool $automatic = false, bool $rotate = true, ?array $formats = null, string $logType = ''): array
    {
        // Backup otomatis harian hanya SQL; ekspor CSV/Excel hanya manual.
        $selectedFormats = $formats ?? ['sql'];
        if ($automatic) {
            $selectedFormats = ['sql'];
        }

        $setting = Setting::current();
        $timestamp = now()->format('Y-m-d_His');
        $folderName = $timestamp;
        $suffix = 1;
        while (File::exists($this->backupRoot().DIRECTORY_SEPARATOR.$folderName)) {
            $folderName = $timestamp.'_'.$suffix++;
        }

        $dir = $this->backupRoot().DIRECTORY_SEPARATOR.$folderName;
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
                $sqlPath = $this->exportSql($dir.DIRECTORY_SEPARATOR."database_{$folderName}.sql");
            }
            if (in_array('excel', $selectedFormats, true)) {
                $excelPath = $this->exportExcel($dir.DIRECTORY_SEPARATOR."data_{$folderName}.xlsx");
            }
            if (in_array('csv', $selectedFormats, true)) {
                $csvZipPath = $this->exportCsvZip($dir.DIRECTORY_SEPARATOR."csv_{$folderName}.zip");
            }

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

            if ($rotate) {
                $this->rotateOldBackups((int) ($setting->backup_keep_count ?: 30));
            }

            $message = $automatic ? 'Backup otomatis SQL berhasil.' : 'Backup manual berhasil ('.strtoupper(implode('+', $selectedFormats)).').';
            $finishedAt = now();

            $shutdownState->completed = true;
            $shutdownState->reserve = '';

            if ($log !== null) {
                $log->update([
                    'status' => 'success',
                    'message' => $message,
                    'finished_at' => $finishedAt,
                ]);
            }

            $setting->update([
                'last_backup_at' => $finishedAt,
                'last_backup_status' => 'success',
                'last_backup_message' => $message,
            ]);

            ActivityLog::record('backup', $message." Folder: {$folderName}");

            return [
                'folder' => $dir,
                'sql' => $sqlPath,
                'excel' => $excelPath,
                'csv_zip' => $csvZipPath,
                'extra_copied' => $extraCopied,
                'log_id' => $log?->id,
            ];
        } catch (\Throwable $e) {
            $shutdownState->completed = true;
            $shutdownState->reserve = '';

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

        if (($dbConfig['driver'] ?? '') === 'sqlite') {
            return $this->exportSqliteStreaming($connection, $dbConfig, $targetPath);
        }

        $mysqldump = (string) config('backup.mysqldump_path', 'mysqldump');
        $args = [
            $mysqldump,
            '--single-transaction',
            '--routines',
            '--triggers',
            '-h', (string) ($dbConfig['host'] ?? '127.0.0.1'),
            '-P', (string) ($dbConfig['port'] ?? 3306),
            '-u', (string) ($dbConfig['username'] ?? 'root'),
        ];

        $password = (string) ($dbConfig['password'] ?? '');
        $env = $password !== '' ? ['MYSQL_PWD' => $password] : [];
        $args[] = (string) $dbConfig['database'];

        $handle = fopen($targetPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("Gagal membuat file backup SQL: {$targetPath}");
        }

        $errorOutput = '';
        $process = new Process($args, null, $env);
        $process->setTimeout(900);

        try {
            $process->run(function (string $type, string $buffer) use ($handle, &$errorOutput, $process): void {
                if ($type === Process::OUT) {
                    if (fwrite($handle, $buffer) === false) {
                        throw new \RuntimeException('Gagal menulis data backup SQL ke disk.');
                    }
                    $process->clearOutput();
                } else {
                    if (strlen($errorOutput) < 8192) {
                        $errorOutput .= $buffer;
                    }
                    $process->clearErrorOutput();
                }
            });
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($targetPath);

            throw $e;
        }

        fclose($handle);

        if (! $process->isSuccessful()) {
            @unlink($targetPath);

            throw new \RuntimeException('mysqldump gagal: '.trim($errorOutput));
        }

        return $targetPath;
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

        $head = (string) file_get_contents($sqlPath, false, null, 0, 512);
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, '%PDF') || str_contains($head, "\0")) {
            throw new \RuntimeException('Format file bukan SQL teks yang valid.');
        }

        $preBackup = $this->run(false, rotate: false, formats: ['sql'], logType: 'pre_restore');

        $connection = config('database.default');
        $dbConfig = config("database.connections.{$connection}");
        $driver = (string) ($dbConfig['driver'] ?? '');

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

                $this->streamSqlIntoPdo($pdo, $sqlPath);
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw new \RuntimeException('Restore SQLite gagal: '.$e->getMessage(), 0, $e);
            } finally {
                $pdo->exec('PRAGMA foreign_keys = ON;');
            }
        } else {
            $mysql = $this->resolveMysqlClientBinary();
            $args = [
                $mysql,
                '-h', (string) ($dbConfig['host'] ?? '127.0.0.1'),
                '-P', (string) ($dbConfig['port'] ?? 3306),
                '-u', (string) ($dbConfig['username'] ?? 'root'),
                '--default-character-set=utf8mb4',
                (string) $dbConfig['database'],
            ];

            $password = (string) ($dbConfig['password'] ?? '');
            $env = $password !== '' ? ['MYSQL_PWD' => $password] : [];

            $handle = fopen($sqlPath, 'rb');
            if ($handle === false) {
                throw new \RuntimeException('Gagal membuka file SQL untuk restore.');
            }

            try {
                $process = new Process($args, null, $env);
                $process->setTimeout(1800);
                $process->setInput($handle);
                $process->run();

                if (! $process->isSuccessful()) {
                    throw new \RuntimeException('Restore MySQL gagal: '.trim($process->getErrorOutput() ?: $process->getOutput()));
                }
            } finally {
                fclose($handle);
            }
        }

        if (($dbConfig['database'] ?? '') !== ':memory:') {
            DB::purge($connection);
            DB::reconnect($connection);
        }

        Setting::clearCache();
        DashboardCache::forget();

        try {
            if (Schema::hasTable('activity_logs')) {
                ActivityLog::record('restore', 'Restore database dari '.basename($sqlPath).' (backup pengaman: '.basename($preBackup['folder']).')');
            }
        } catch (\Throwable) {
            // Jangan gagalkan restore jika tabel log dari snapshot lama belum ada atau user berbeda
        }

        return ['pre_backup_folder' => basename($preBackup['folder'])];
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
                .'Gunakan backup format CSV (.zip) atau SQL (.sql) untuk dataset besar.'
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
                    fputcsv($handle, $spec['headers']);
                    $this->streamTableRows(
                        $spec['table'],
                        $spec['columns'],
                        $spec['map'],
                        function (array $rowValues) use ($handle): void {
                            fputcsv($handle, $rowValues);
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

        if (Schema::hasTable('backup_logs')) {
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
            }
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
        ];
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

            return max($minimum, (int) ceil($bytes * 1.1));
        } catch (\Throwable) {
            return $minimum;
        }
    }

    /**
     * @param  array<string, mixed>  $dbConfig
     */
    private function exportSqliteStreaming(string $connection, array $dbConfig, string $targetPath): string
    {
        $dbPath = (string) ($dbConfig['database'] ?? '');
        $pdo = $dbPath === ':memory:'
            ? DB::connection($connection)->getPdo()
            : new \PDO('sqlite:'.$dbPath);

        $handle = fopen($targetPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("Gagal membuat file backup SQLite: {$targetPath}");
        }

        try {
            fwrite($handle, '-- SQLite Backup '.now()->toDateTimeString()."\n");
            fwrite($handle, "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n");

            if ($dbPath === ':memory:' || File::exists($dbPath)) {
                $tables = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY name")
                    ->fetchAll(\PDO::FETCH_ASSOC);

                foreach ($tables as $tableInfo) {
                    $table = (string) $tableInfo['name'];
                    $quotedTable = '"'.str_replace('"', '""', $table).'"';
                    fwrite($handle, "DROP TABLE IF EXISTS {$quotedTable};\n");
                    fwrite($handle, $tableInfo['sql'].";\n");

                    $stmt = $pdo->query("SELECT * FROM {$quotedTable}");
                    while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                        $cols = implode(', ', array_map(fn (string $c): string => '"'.str_replace('"', '""', $c).'"', array_keys($row)));
                        $vals = implode(', ', array_map(fn (mixed $v): string => $this->formatSqliteValue($pdo, $v), array_values($row)));
                        fwrite($handle, "INSERT INTO {$quotedTable} ({$cols}) VALUES ({$vals});\n");
                    }
                }

                $extras = $pdo->query("SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger', 'view') AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY type, name")
                    ->fetchAll(\PDO::FETCH_COLUMN);
                foreach ($extras as $extraSql) {
                    fwrite($handle, $extraSql.";\n");
                }
            }

            fwrite($handle, "COMMIT;\nPRAGMA foreign_keys=ON;\n");
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($targetPath);

            throw $e;
        }

        fclose($handle);

        return $targetPath;
    }

    private function streamSqlIntoPdo(\PDO $pdo, string $sqlPath): void
    {
        $handle = fopen($sqlPath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Gagal membuka file SQL untuk restore.');
        }

        $buffer = '';
        $inSingleQuote = false;

        try {
            while (($line = fgets($handle)) !== false) {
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
            fclose($handle);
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

    private function resolveMysqlClientBinary(): string
    {
        $configured = trim((string) config('backup.mysql_path', ''));
        if ($configured !== '') {
            return $configured;
        }

        $mysqldump = trim((string) config('backup.mysqldump_path', 'mysqldump'));
        if (str_contains($mysqldump, DIRECTORY_SEPARATOR) || str_contains($mysqldump, '/')) {
            $dir = dirname($mysqldump);
            $ext = str_ends_with(strtolower($mysqldump), '.exe') ? '.exe' : '';

            return $dir.DIRECTORY_SEPARATOR.'mysql'.$ext;
        }

        return 'mysql';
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
                'headers' => ['Nomor', 'Tanggal', 'Pelanggan', 'Cara Bayar', 'Jatuh Tempo', 'DPP', 'PPN', 'Total', 'Terbayar', 'Status Bayar', 'Status'],
                'columns' => ['id', 'number', 'date', 'customer_name', 'payment_type', 'due_date', 'dpp', 'ppn_amount', 'total', 'paid_amount', 'payment_status', 'status'],
                'map' => fn (object $inv): array => [
                    $inv->number, $this->dateOnly($inv->date), $inv->customer_name, $inv->payment_type,
                    $this->dateOnly($inv->due_date), (int) $inv->dpp, (int) $inv->ppn_amount, (int) $inv->total,
                    (int) $inv->paid_amount, $inv->payment_status, $inv->status,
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
                'headers' => ['Nomor', 'Tanggal', 'Pelanggan', 'Referensi', 'Sopir', 'No Kendaraan', 'Status'],
                'columns' => ['id', 'number', 'date', 'customer_name', 'reference_no', 'driver_name', 'vehicle_number', 'status'],
                'map' => fn (object $dn): array => [
                    $dn->number, $this->dateOnly($dn->date), $dn->customer_name, $dn->reference_no,
                    $dn->driver_name, $dn->vehicle_number, $dn->status,
                ],
            ],
            'Penawaran' => [
                'table' => 'quotations',
                'headers' => ['Nomor', 'Tanggal', 'Berlaku', 'Pelanggan', 'Total', 'Status'],
                'columns' => ['id', 'number', 'date', 'valid_until', 'customer_name', 'total', 'status'],
                'map' => function (object $q) use ($today): array {
                    $validUntil = $this->dateOnly($q->valid_until);
                    $effectiveStatus = in_array($q->status, ['terbit', 'disetujui'], true) && $validUntil !== null && $validUntil < $today
                        ? 'kedaluwarsa'
                        : $q->status;

                    return [
                        $q->number, $this->dateOnly($q->date), $validUntil,
                        $q->customer_name, (int) $q->total, $effectiveStatus,
                    ];
                },
            ],
            'Stok_Masuk' => [
                'table' => 'stock_ins',
                'headers' => ['Nomor', 'Tanggal', 'Supplier ID', 'No Nota', 'Status'],
                'columns' => ['id', 'number', 'date', 'supplier_id', 'supplier_invoice_no', 'status'],
                'map' => fn (object $si): array => [
                    $si->number, $this->dateOnly($si->date), (int) $si->supplier_id, $si->supplier_invoice_no, $si->status,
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

    private function rotateOldBackups(int $keepCount): void
    {
        if ($keepCount <= 0 || ! File::isDirectory($this->backupRoot())) {
            return;
        }

        $dirs = collect(File::directories($this->backupRoot()))
            ->sortDesc()
            ->values();

        foreach ($dirs->slice($keepCount) as $oldDir) {
            File::deleteDirectory($oldDir);
        }
    }
}
