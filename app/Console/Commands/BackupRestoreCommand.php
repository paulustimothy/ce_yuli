<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class BackupRestoreCommand extends Command
{
    protected $signature = 'backup:restore
        {file : Path file backup .sql atau .sql.gz}
        {--force : Lewati konfirmasi interaktif}';

    protected $description = 'Restore database dari file backup .sql atau .sql.gz secara streaming';

    public function handle(BackupService $backupService): int
    {
        $inputPath = (string) $this->argument('file');
        $resolvedPath = $this->resolveFilePath($inputPath);

        if ($resolvedPath === null) {
            $this->error("File backup SQL tidak ditemukan: {$inputPath}");

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $confirmed = $this->confirm(
                "PERINGATAN: Seluruh data saat ini akan ditimpa dari '{$resolvedPath}' dan semua sesi login akan berakhir setelah restore. Backup pengaman akan dibuat otomatis sebelum restore. Lanjutkan?",
                false,
            );

            if (! $confirmed) {
                $this->info('Restore dibatalkan.');

                return self::SUCCESS;
            }
        }

        try {
            $this->info('Membuat backup pengaman dan menjalankan restore streaming...');
            $result = $backupService->restoreSql($resolvedPath);
            $this->info("Restore berhasil. Backup pengaman tersimpan di folder: {$result['pre_backup_folder']}. Semua sesi login akan berakhir.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Restore gagal: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveFilePath(string $path): ?string
    {
        if (is_file($path)) {
            return $path;
        }

        $fromBase = base_path($path);
        if (is_file($fromBase)) {
            return $fromBase;
        }

        return null;
    }
}
