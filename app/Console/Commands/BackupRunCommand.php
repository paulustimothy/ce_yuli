<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class BackupRunCommand extends Command
{
    protected $signature = 'backup:run
        {--if-due : Jalankan backup otomatis hanya jika sudah melewati jam backup hari ini dan belum sukses}
        {--manual : Tandai sebagai backup manual}
        {--csv : Sertakan backup CSV (.zip) (hanya manual)}
        {--excel : Sertakan backup Excel (.xlsx) (hanya manual, maks 200.000 baris)}';

    protected $description = 'Jalankan backup database (otomatis harian hanya SQL terkompresi .sql.gz; CSV/Excel hanya manual)';

    public function handle(BackupService $backupService): int
    {
        $manual = (bool) $this->option('manual');
        $ifDue = (bool) $this->option('if-due');

        if ($ifDue && ! $manual && ! $backupService->isAutomaticBackupDue()) {
            $this->info('Backup otomatis belum jatuh tempo atau sudah berhasil hari ini.');

            return self::SUCCESS;
        }

        $formats = ['sql'];

        if ($manual) {
            if ($this->option('csv')) {
                $formats[] = 'csv';
            }
            if ($this->option('excel')) {
                $formats[] = 'excel';
            }
        } elseif ($this->option('csv') || $this->option('excel')) {
            $this->warn('Backup otomatis hanya mendukung SQL. Gunakan --manual untuk ekspor CSV/Excel.');
        }

        try {
            $result = $backupService->run(! $manual, formats: $formats);
            $this->info('Backup selesai: '.$result['folder']);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Backup gagal: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
