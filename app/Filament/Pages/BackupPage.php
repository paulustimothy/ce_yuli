<?php

namespace App\Filament\Pages;

use App\Helpers\FormatHelper;
use App\Services\BackupService;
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
        return [
            Action::make('restoreUpload')
                ->label('Restore dari Upload (.sql)')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('warning')
                ->modalHeading('Restore Database dari File .sql')
                ->modalDescription('PERINGATAN: Seluruh data saat ini akan ditimpa oleh isi file SQL. Backup pengaman dibuat otomatis sebelum restore. Untuk file berukuran besar, jalankan: php artisan backup:restore "path/ke/file.sql".')
                ->form([
                    FileUpload::make('sql_file')
                        ->label('File Backup (.sql)')
                        ->disk('local')
                        ->directory('tmp-restore')
                        ->helperText('Untuk file besar (> 100 MB), gunakan perintah terminal: php artisan backup:restore "path/ke/file.sql".')
                        ->rules([
                            fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                $name = is_object($value) && method_exists($value, 'getClientOriginalName')
                                    ? $value->getClientOriginalName()
                                    : (string) $value;
                                if (! str_ends_with(strtolower($name), '.sql')) {
                                    $fail('File harus berekstensi .sql.');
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
                        if (! str_ends_with(strtolower($relativePath), '.sql')) {
                            throw new \RuntimeException('File harus berekstensi .sql.');
                        }
                        $res = app(BackupService::class)->restoreSql($fullPath);
                        Notification::make()
                            ->title("Restore berhasil (backup pengaman: {$res['pre_backup_folder']})")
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
                ->action(fn () => $this->runBackupWithFormats(['csv'], 'Backup CSV berhasil dibuat')),
            Action::make('runExcelBackup')
                ->label('Backup Manual Excel')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->action(fn () => $this->runBackupWithFormats(['excel'], 'Backup Excel berhasil dibuat')),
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
                    ->visible(fn (array $record): bool => str_ends_with(strtolower($record['name']), '.sql'))
                    ->modalHeading(fn (array $record): string => "Restore {$record['name']}?")
                    ->modalDescription('PERINGATAN: Seluruh data saat ini akan ditimpa. Backup pengaman akan dibuat otomatis terlebih dahulu.')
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
        $this->runBackupWithFormats(['sql'], 'Backup SQL berhasil dibuat');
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
     * @return array{status: ?string, at: ?CarbonInterface, last_success_at: ?CarbonInterface, message: ?string, is_stale_running: bool, needs_catch_up: bool}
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

        return response()->download($realFile);
    }

    public function restoreFromBackup(string $path): void
    {
        $realFile = $this->resolveBackupFilePath($path);

        if ($realFile === null || ! str_ends_with(strtolower($realFile), '.sql')) {
            Notification::make()->title('File backup .sql tidak ditemukan')->danger()->send();

            return;
        }

        try {
            $res = app(BackupService::class)->restoreSql($realFile);
            Notification::make()
                ->title("Restore berhasil (backup pengaman: {$res['pre_backup_folder']})")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Restore gagal: '.$e->getMessage())->danger()->send();
        }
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
                    'size' => number_format($file->getSize() / 1024, 1).' KB',
                ];
            }
        }

        return $rows;
    }
}
