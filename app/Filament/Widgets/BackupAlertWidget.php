<?php

namespace App\Filament\Widgets;

use App\Helpers\FormatHelper;
use App\Services\BackupService;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

class BackupAlertWidget extends Widget
{
    protected static ?int $sort = 0;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.backup-alert-widget';

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    /**
     * @return array{show: bool, show_backup_button: bool, heading: string, description: string, notices: list<array{heading: string, description: string, color: string}>}
     */
    public function getAlertData(): array
    {
        $summary = app(BackupService::class)->statusSummary();
        $isFailed = $summary['status'] === 'failed';
        $notices = [];

        if ($summary['size_pruned_at'] !== null && $summary['size_pruned_at']->gte(now()->subDays(7))) {
            $notices[] = [
                'heading' => 'Batas Ukuran Folder Backup Tercapai',
                'description' => 'Backup lama telah dihapus otomatis karena batas ukuran folder backup terlampaui (terakhir: '
                    .FormatHelper::dateIndonesian($summary['size_pruned_at']).' '.$summary['size_pruned_at']->format('H:i')
                    .'). Pertimbangkan mengunduh arsip dan menyesuaikan batas ukuran di Pengaturan.',
                'color' => 'warning',
            ];
        }

        if ($summary['download_overdue']) {
            $notices[] = [
                'heading' => 'Backup Belum Diunduh ke Luar Server (> 7 Hari)',
                'description' => 'Backup terbaru belum pernah diunduh dalam 7 hari terakhir. Backup masih hanya ada di server hosting dan sebaiknya disimpan di komputer atau penyimpanan lain.',
                'color' => 'warning',
            ];
        }

        if (! $summary['needs_catch_up'] && ! $isFailed) {
            return [
                'show' => $notices !== [],
                'show_backup_button' => false,
                'heading' => '',
                'description' => '',
                'notices' => $notices,
            ];
        }

        $lastSuccess = $summary['last_success_at'];
        $lastText = $lastSuccess
            ? FormatHelper::dateIndonesian($lastSuccess).' '.$lastSuccess->format('H:i')
            : 'Belum pernah ada backup SQL sukses';

        if ($isFailed) {
            return [
                'show' => true,
                'show_backup_button' => true,
                'heading' => 'Peringatan Backup Terakhir Gagal',
                'description' => ($summary['message'] ?: 'Backup terakhir gagal.')." · Backup SQL sukses terakhir: {$lastText}.",
                'notices' => $notices,
            ];
        }

        return [
            'show' => true,
            'show_backup_button' => true,
            'heading' => 'Backup SQL Harian Belum Berjalan (> 24 Jam)',
            'description' => "Backup SQL sukses terakhir: {$lastText}. Jalankan backup sekarang agar data aman.",
            'notices' => $notices,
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
