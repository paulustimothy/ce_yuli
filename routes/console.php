<?php

use App\Models\BackupLog;
use App\Models\Setting;
use App\Services\ServerDiagnosticsService;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Schedule::call(static function (): void {
    ServerDiagnosticsService::writeCronHeartbeat();
})
    ->name('cron-heartbeat')
    ->everyMinute();

Schedule::command('backup:run')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(function (): bool {
        try {
            if (! Schema::hasTable('settings')) {
                return false;
            }

            $configured = trim((string) (Setting::current()->backup_time ?: '17:30'));
            if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $configured)) {
                $configured = '17:30';
            }

            if (now()->format('H:i') !== $configured) {
                return false;
            }

            if (Schema::hasTable('backup_logs')) {
                return ! BackupLog::where('type', 'automatic')
                    ->where('started_at', '>=', now()->startOfMinute())
                    ->exists();
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    });
