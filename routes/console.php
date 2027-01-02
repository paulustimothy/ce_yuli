<?php

use App\Services\ServerDiagnosticsService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Schedule::call(static function (): void {
    ServerDiagnosticsService::writeCronHeartbeat();
})
    ->name('cron-heartbeat')
    ->everyMinute();

Schedule::command('backup:run --if-due')
    ->everyMinute()
    ->withoutOverlapping(60);

Schedule::call(static function (): void {
    $cutoff = now()->subDay()->getTimestamp();
    $dirs = [
        (string) config('import.staging_dir', storage_path('app/import-staging')),
        Storage::disk('local')->path('imports'),
    ];

    foreach ($dirs as $dir) {
        if (! File::isDirectory($dir)) {
            continue;
        }

        foreach (File::files($dir) as $file) {
            if (str_starts_with($file->getFilename(), '.') || $file->getMTime() >= $cutoff) {
                continue;
            }

            File::delete($file->getPathname());
        }
    }
})
    ->name('cleanup-import-files')
    ->daily();
