<?php

use App\Services\ServerDiagnosticsService;
use Illuminate\Support\Facades\Schedule;

Schedule::call(static function (): void {
    ServerDiagnosticsService::writeCronHeartbeat();
})
    ->name('cron-heartbeat')
    ->everyMinute();

Schedule::command('backup:run --if-due')
    ->everyMinute()
    ->withoutOverlapping(60);
