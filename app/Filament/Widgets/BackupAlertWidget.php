<?php

namespace App\Filament\Widgets;

use App\Helpers\FormatHelper;
use App\Services\BackupService;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

class BackupAlertWidget extends Widget
{
    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.backup-alert-widget';

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    /**
     * @return array{show: bool, heading: string, description: string}
     */
    public function getAlertData(): array
    {
        $summary = app(BackupService::class)->statusSummary();
        $isFailed = $summary['status'] === 'failed';

        if (! $summary['needs_catch_up'] && ! $isFailed) {
            return ['show' => false, 'heading' => '', 'description' => ''];
        }

        $lastSuccess = $summary['last_success_at'];
        $lastText = $lastSuccess
            ? FormatHelper::dateIndonesian($lastSuccess).' '.$lastSuccess->format('H:i')
            : 'Belum pernah ada backup SQL sukses';

        if ($isFailed) {
            return [
                'show' => true,
                'heading' => 'Peringatan Backup Terakhir Gagal',
                'description' => ($summary['message'] ?: 'Backup terakhir gagal.')." · Backup SQL sukses terakhir: {$lastText}.",
            ];
        }

        return [
            'show' => true,
            'heading' => 'Backup SQL Harian Belum Berjalan (> 24 Jam)',
            'description' => "Backup SQL sukses terakhir: {$lastText}. Jalankan backup sekarang agar data aman.",
        ];
    }

    public function runBackupNow(): void
    {
        try {
            $res = app(BackupService::class)->run(false, formats: ['sql']);
            Notification::make()
                ->title('Backup SQL berhasil dibuat'.($res['extra_copied'] ? ' & disalin ke folder tambahan' : ''))
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Backup gagal: '.$e->getMessage())->danger()->send();
        }
    }
}
