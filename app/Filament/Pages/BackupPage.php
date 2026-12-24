<?php

namespace App\Filament\Pages;

use App\Helpers\FormatHelper;
use App\Models\BackupLog;
use App\Services\BackupService;
use App\Services\ServerDiagnosticsService;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

class BackupPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $navigationLabel = 'Backup Data';

    protected static ?string $title = 'Backup Data (SQL, CSV, Excel)';

    protected static string|UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 11;

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected function getHeaderActions(): array
    {
        $maxUploadIni = (string) ini_get('upload_max_filesize');
        $maxUploadBytes = ServerDiagnosticsService::parseIniBytes($maxUploadIni);
        $maxUploadKb = $maxUploadBytes > 0 ? (int) floor($maxUploadBytes / 1024) : null;

        return [
            Action::make('restoreUpload')
                ->label('Restore dari Upload (.sql / .sql.gz)')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('warning')
                ->modalHeading('Restore Database dari File Backup')
                ->modalDescription("PERINGATAN: Seluruh data saat ini akan ditimpa dan semua sesi login akan berakhir setelah restore. Backup pengaman dibuat otomatis sebelum restore. Batas upload server: {$maxUploadIni}. Untuk file lebih besar, jalankan: php artisan backup:restore \"path/ke/file.sql.gz\".")
                ->form([
                    FileUpload::make('sql_file')
                        ->label('File Backup (.sql / .sql.gz)')
                        ->disk('local')
                        ->directory('tmp-restore')
                        ->when($maxUploadKb !== null, fn (FileUpload $component): FileUpload => $component->maxSize($maxUploadKb))
                        ->helperText("Maksimum ukuran upload sesuai server (upload_max_filesize = {$maxUploadIni}). Untuk file besar, gunakan perintah SSH: php artisan backup:restore \"path/ke/file.sql.gz\".")
                        ->rules([
                            fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                $name = strtolower(is_object($value) && method_exists($value, 'getClientOriginalName')
                                    ? $value->getClientOriginalName()
                                    : (string) $value);
                                if (! str_ends_with($name, '.sql') && ! str_ends_with($name, '.sql.gz')) {
                                    $fail('File harus berekstensi .sql atau .sql.gz.');
                                }
                            },
                        ])
                        ->required(),
                    TextInput::make('confirmation')
                        ->label('Ketik RESTORE untuk konfirmasi')
                        ->in(['RESTORE'])
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $relativePath = (string) ($data['sql_file'] ?? '');
                    $disk = Storage::disk('local');
                    $fullPath = $disk->path($relativePath);

                    try {
                        $lower = strtolower($relativePath);
                        if (! str_ends_with($lower, '.sql') && ! str_ends_with($lower, '.sql.gz')) {
                            throw new \RuntimeException('File harus berekstensi .sql atau .sql.gz.');
                        }
                        $res = app(BackupService::class)->restoreSql($fullPath);
                        Notification::make()
                            ->title("Restore berhasil (backup pengaman: {$res['pre_backup_folder']}). Semua sesi login akan berakhir.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Restore gagal: '.$e->getMessage())->danger()->send();
                    } finally {
                        if ($relativePath !== '' && $disk->exists($relativePath)) {
                            $disk->delete($relativePath);
                        }
                    }
                }),
            Action::make('runCsvBackup')
                ->label('Backup Manual CSV')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->action(fn () => $this->runBackupWithFormats(['csv'], 'Backup CSV (arsip baca) berhasil dibuat')),
            Action::make('runExcelBackup')
                ->label('Backup Manual Excel')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->action(fn () => $this->runBackupWithFormats(['excel'], 'Backup Excel (arsip baca) berhasil dibuat')),
            Action::make('runBackup')
                ->label('Jalankan Backup Sekarang')
                ->icon('heroicon-o-arrow-down-tray')
                ->action('runBackup'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Tentang Format Backup')
                    ->description('CSV/Excel: Arsip untuk dibaca. Bukan backup pemulihan. Backup pemulihan adalah SQL. Format file pemulihan adalah .sql.gz — unduh backup secara berkala ke perangkat atau penyimpanan di luar server hosting.'),
                Section::make('Status Terakhir')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('last_backup_status')
                            ->label('Status')
                            ->badge()
                            ->state(fn (): string => match ($this->statusSummary()['status']) {
                                'success' => 'Berhasil',
                                'failed' => 'Gagal',
                                'running' => 'Berjalan',
                                default => 'Belum pernah dijalankan',
                            })
                            ->color(fn (): string => match ($this->statusSummary()['status']) {
                                'success' => 'success',
                                'failed' => 'danger',
                                'running' => 'warning',
                                default => 'gray',
                            }),
                        TextEntry::make('last_backup_at')
                            ->label('Waktu')
                            ->state(function (): string {
                                $at = $this->statusSummary()['at'];

                                return $at ? FormatHelper::dateIndonesian($at).' '.$at->format('H:i:s') : '-';
                            }),
                        TextEntry::make('last_backup_message')
                            ->label('Keterangan')
                            ->state(fn (): string => $this->statusSummary()['message'] ?: '-'),
                    ]),
                EmbeddedTable::make(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Daftar File Backup')
            ->records(fn (): array => $this->backupTableRows())
            ->columns([
                Tables\Columns\TextColumn::make('folder')
                    ->label('Folder Backup')
                    ->weight(FontWeight::SemiBold),
                Tables\Columns\TextColumn::make('name')
                    ->label('Nama File'),
                Tables\Columns\TextColumn::make('size')
                    ->label('Ukuran')
                    ->alignEnd(),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('Unduh')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(fn (array $record) => $this->downloadFile($record['path'])),
                Action::make('restore')
                    ->label('Restore')
                    ->icon('heroicon-o-arrow-path')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $this->isRestorableSqlFile($record['name']))
                    ->modalHeading(fn (array $record): string => "Restore {$record['name']}?")
                    ->modalDescription('PERINGATAN: Seluruh data saat ini akan ditimpa dan semua sesi login akan berakhir setelah restore. Backup pengaman akan dibuat otomatis terlebih dahulu.')
                    ->form([
                        TextInput::make('confirmation')
                            ->label('Ketik RESTORE untuk konfirmasi')
                            ->in(['RESTORE'])
                            ->required(),
                    ])
                    ->action(fn (array $record) => $this->restoreFromBackup($record['path'])),
            ])
            ->emptyStateHeading('Belum ada file backup tersimpan.')
            ->emptyStateIcon('heroicon-o-circle-stack')
            ->paginated([10, 25]);
    }

    public function runBackup(): void
    {
        $this->runBackupWithFormats(['sql'], 'Backup SQL (.sql.gz) berhasil dibuat');
    }

    /**
     * @param  array<int, string>  $formats
     */
    private function runBackupWithFormats(array $formats, string $successTitle): void
    {
        try {
            $res = app(BackupService::class)->run(false, formats: $formats);
            Notification::make()
                ->title($successTitle.($res['extra_copied'] ? ' & disalin ke folder tambahan' : ''))
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Backup gagal: '.$e->getMessage())->danger()->send();
        }
    }

    /**
     * @return array{status: ?string, at: ?CarbonInterface, last_success_at: ?CarbonInterface, message: ?string, is_stale_running: bool, needs_catch_up: bool, download_overdue: bool, size_pruned_at: ?CarbonInterface}
     */
    private function statusSummary(): array
    {
        return app(BackupService::class)->statusSummary();
    }

    public function downloadFile(string $path)
    {
        $realFile = $this->resolveBackupFilePath($path);

        if ($realFile === null) {
            Notification::make()->title('File backup tidak ditemukan')->danger()->send();

            return null;
        }

        if (SchemaFacade::hasTable('backup_logs') && SchemaFacade::hasColumn('backup_logs', 'last_downloaded_at')) {
            $folder = basename(dirname($realFile));
            BackupLog::where('folder', $folder)->update(['last_downloaded_at' => now()]);
        }

        $filename = basename($realFile);

        return response()->streamDownload(function () use ($realFile): void {
            $handle = fopen($realFile, 'rb');
            if ($handle === false) {
                return;
            }

            try {
                while (! feof($handle)) {
                    $buffer = fread($handle, 65536);
                    if ($buffer === false) {
                        break;
                    }
                    echo $buffer;
                    flush();
                }
            } finally {
                fclose($handle);
            }
        }, $filename);
    }

    public function restoreFromBackup(string $path): void
    {
        $realFile = $this->resolveBackupFilePath($path);

        if ($realFile === null || ! $this->isRestorableSqlFile($realFile)) {
            Notification::make()->title('File backup .sql/.sql.gz tidak ditemukan')->danger()->send();

            return;
        }

        try {
            $res = app(BackupService::class)->restoreSql($realFile);
            Notification::make()
                ->title("Restore berhasil (backup pengaman: {$res['pre_backup_folder']}). Semua sesi login akan berakhir.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Restore gagal: '.$e->getMessage())->danger()->send();
        }
    }

    private function isRestorableSqlFile(string $name): bool
    {
        $lower = strtolower($name);

        return str_ends_with($lower, '.sql') || str_ends_with($lower, '.sql.gz');
    }

    private function resolveBackupFilePath(string $path): ?string
    {
        $realRoot = realpath(app(BackupService::class)->backupRoot());
        $realFile = realpath($path);

        if (! $realRoot || ! $realFile || ! str_starts_with($realFile, $realRoot.DIRECTORY_SEPARATOR) || ! is_file($realFile)) {
            return null;
        }

        return $realFile;
    }

    /**
     * @return array<string, array{folder: string, name: string, path: string, size: string}>
     */
    private function backupTableRows(): array
    {
        $root = app(BackupService::class)->backupRoot();
        if (! File::isDirectory($root)) {
            return [];
        }

        $rows = [];
        foreach (collect(File::directories($root))->sortDesc() as $dir) {
            $folder = basename($dir);
            foreach (File::files($dir) as $file) {
                $path = $file->getPathname();
                $rows[md5($path)] = [
                    'folder' => $folder,
                    'name' => $file->getFilename(),
                    'path' => $path,
                    'size' => ServerDiagnosticsService::formatBytes($file->getSize()),
                ];
            }
        }

        return $rows;
    }
}
