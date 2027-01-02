<?php

namespace App\Filament\Pages;

use App\Helpers\FormatHelper;
use App\Services\InitialStockImportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

class ImportInitialStockPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static ?string $navigationLabel = 'Import Stok Awal (CSV/Excel)';

    protected static ?string $title = 'Import Stok Awal (CSV / Excel)';

    protected static string|UnitEnum|null $navigationGroup = 'Stok';

    protected static ?int $navigationSort = 4;

    public ?array $data = [
        'duplicate_mode' => 'skip',
        'number_format' => 'id',
        'file_path' => null,
    ];

    /** @var array<int, array<string, mixed>> Dibatasi maksimal 100 baris pertama untuk tampilan UI. */
    public array $previewRows = [];

    /** @var array<int, string> */
    public array $previewErrors = [];

    public int $validCount = 0;

    public int $totalRows = 0;

    public int $newCount = 0;

    public int $updateCount = 0;

    public int $skipCount = 0;

    public int $errorCount = 0;

    public ?string $stagingToken = null;

    public ?string $uploadedTempPath = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    public function form(Schema $form): Schema
    {
        $maxXlsxRows = number_format((int) config('import.max_xlsx_rows', 5000), 0, ',', '.');

        return $form
            ->schema([
                Section::make('Upload File CSV / Excel Stok Awal')
                    ->columns(3)
                    ->schema([
                        FileUpload::make('file_path')
                            ->label('File CSV / Excel (.csv, .xlsx, .xls)')
                            ->helperText("Maks 10 MB. CSV tanpa batas praktis (streaming). Excel maksimal {$maxXlsxRows} baris; lebih dari itu simpan sebagai CSV.")
                            ->disk('local')
                            ->directory('imports')
                            ->maxSize(10240)
                            ->acceptedFileTypes([
                                'text/csv',
                                'text/plain',
                                'application/csv',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                            ])
                            ->required(),
                        Radio::make('number_format')
                            ->label('Format angka')
                            ->options([
                                'id' => 'Indonesia (1.000,50)',
                                'intl' => 'Internasional (1,000.50)',
                            ])
                            ->default('id')
                            ->required(),
                        Radio::make('duplicate_mode')
                            ->label('Jika Kode Item Sudah Ada')
                            ->options([
                                'skip' => 'Lewati kode yang sudah ada',
                                'update' => 'Perbarui data & sesuaikan stok ke stok awal',
                            ])
                            ->default('skip')
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('preview')
                    ->footer([
                        Actions::make([
                            Action::make('preview')
                                ->label('Pratinjau Data')
                                ->icon('heroicon-o-eye')
                                ->submit('preview'),
                            Action::make('runImport')
                                ->label(fn (): string => "Simpan Import ({$this->validCount} baris)")
                                ->color('success')
                                ->icon('heroicon-o-check')
                                ->visible(fn (): bool => $this->validCount > 0 && $this->errorCount === 0 && filled($this->stagingToken))
                                ->action('runImport'),
                            Action::make('cancelImport')
                                ->label('Batal / Hapus File')
                                ->color('gray')
                                ->icon('heroicon-o-x-mark')
                                ->visible(fn (): bool => $this->totalRows > 0 || $this->previewRows !== [] || filled($this->uploadedTempPath) || filled($this->stagingToken))
                                ->action('cancelImport'),
                        ]),
                    ]),
                Section::make('Ringkasan Pratinjau')
                    ->columns(6)
                    ->visible(fn (): bool => $this->totalRows > 0)
                    ->schema([
                        TextEntry::make('sum_total')->label('Total Baris')->state(fn (): string => number_format($this->totalRows, 0, ',', '.')),
                        TextEntry::make('sum_valid')->label('Valid')->state(fn (): string => number_format($this->validCount, 0, ',', '.')),
                        TextEntry::make('sum_new')->label('Item Baru')->state(fn (): string => number_format($this->newCount, 0, ',', '.')),
                        TextEntry::make('sum_update')->label('Pembaruan')->state(fn (): string => number_format($this->updateCount, 0, ',', '.')),
                        TextEntry::make('sum_skip')->label('Lewati')->state(fn (): string => number_format($this->skipCount, 0, ',', '.')),
                        TextEntry::make('sum_error')->label('Error')->state(fn (): string => number_format($this->errorCount, 0, ',', '.')),
                    ]),
                Callout::make(fn (): string => "Error Validasi ({$this->errorCount} baris error — perbaiki file sebelum import)")
                    ->danger()
                    ->visible(fn (): bool => $this->errorCount > 0)
                    ->footer([
                        UnorderedList::make(fn (): array => $this->previewErrors),
                    ]),
                EmbeddedTable::make()
                    ->visible(fn (): bool => count($this->previewRows) > 0),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(function (): string {
                $shown = count($this->previewRows);
                if ($this->totalRows > $shown) {
                    return "Pratinjau Baris (menampilkan {$shown} baris pertama dari ".number_format($this->totalRows, 0, ',', '.').' baris)';
                }

                return "Pratinjau Baris ({$shown} baris)";
            })
            ->records(fn (): array => collect($this->previewRows)->keyBy('line')->all())
            ->columns([
                Tables\Columns\TextColumn::make('line')
                    ->label('Baris'),
                Tables\Columns\TextColumn::make('code')
                    ->label('Kode')
                    ->weight(FontWeight::SemiBold),
                Tables\Columns\TextColumn::make('name')
                    ->label('Nama')
                    ->wrap(),
                Tables\Columns\TextColumn::make('unit')
                    ->label('Satuan'),
                Tables\Columns\TextColumn::make('cost_price')
                    ->label('Modal (Hasil Parse)')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 0, ',', '.'))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('sell_price')
                    ->label('Harga Jual (Hasil Parse)')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 0, ',', '.'))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('initial_stock')
                    ->label('Stok Awal (Hasil Parse)')
                    ->formatStateUsing(fn ($state): string => FormatHelper::qty((float) $state))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color(fn (string $state): string => match ($state) {
                        'error' => 'danger',
                        'skip' => 'gray',
                        'update' => 'warning',
                        default => 'success',
                    }),
                Tables\Columns\TextColumn::make('error')
                    ->label('Keterangan')
                    ->color('danger')
                    ->wrap(),
            ])
            ->paginated([25, 50, 100]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadTemplate')
                ->label('Download Template Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(function () {
                    $path = storage_path('app/template_stok_awal.xlsx');
                    app(InitialStockImportService::class)->createTemplate($path);

                    return response()->download($path, 'template_stok_awal.xlsx');
                }),
        ];
    }

    public function preview(): void
    {
        $state = $this->form->getState();
        $relativePath = (string) ($state['file_path'] ?? '');
        $importer = app(InitialStockImportService::class);

        if ($this->stagingToken) {
            $importer->deleteStaging($this->stagingToken);
            $this->stagingToken = null;
        }

        if ($this->uploadedTempPath && $this->uploadedTempPath !== $relativePath) {
            $this->deleteTemporaryUpload($this->uploadedTempPath);
        }

        $this->uploadedTempPath = $relativePath !== '' ? $relativePath : null;
        $fullPath = Storage::disk('local')->path($relativePath);

        try {
            $result = $importer->stagePreview(
                $fullPath,
                (string) ($state['duplicate_mode'] ?? 'skip'),
                (string) ($state['number_format'] ?? 'id'),
            );

            $this->stagingToken = $result['token'] !== '' ? $result['token'] : null;
            $this->previewRows = $result['rows'];
            $this->previewErrors = $result['errors'];
            $this->validCount = $result['valid_count'];
            $this->totalRows = $result['total_rows'];
            $this->newCount = $result['new_count'];
            $this->updateCount = $result['update_count'];
            $this->skipCount = $result['skip_count'];
            $this->errorCount = $result['error_count'];
        } catch (\Throwable $e) {
            $this->deleteTemporaryUpload($relativePath);
            $this->resetImportState();

            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    public function runImport(): void
    {
        $state = $this->form->getState();
        $relativePath = (string) ($state['file_path'] ?? $this->uploadedTempPath ?? '');
        $importer = app(InitialStockImportService::class);

        try {
            if (! $this->stagingToken) {
                throw new \DomainException('Silakan klik Pratinjau Data terlebih dahulu.');
            }

            $res = $importer->importFromStaging($this->stagingToken, (string) ($state['duplicate_mode'] ?? 'skip'));
            $this->resetImportState();

            Notification::make()
                ->title("Import selesai: {$res['created']} baru, {$res['updated']} diperbarui, {$res['skipped']} dilewati.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        } finally {
            $importer->deleteStaging($this->stagingToken);
            $this->deleteTemporaryUpload($relativePath);
            $this->stagingToken = null;
            $this->uploadedTempPath = null;
            $this->data['file_path'] = null;
        }
    }

    public function cancelImport(): void
    {
        $relativePath = (string) ($this->uploadedTempPath ?: (is_string($this->data['file_path'] ?? null) ? $this->data['file_path'] : ''));
        app(InitialStockImportService::class)->deleteStaging($this->stagingToken);
        $this->deleteTemporaryUpload($relativePath);
        $this->resetImportState();

        Notification::make()->title('Pratinjau import dibatalkan dan file sementara dihapus.')->info()->send();
    }

    private function resetImportState(): void
    {
        $this->previewRows = [];
        $this->previewErrors = [];
        $this->validCount = 0;
        $this->totalRows = 0;
        $this->newCount = 0;
        $this->updateCount = 0;
        $this->skipCount = 0;
        $this->errorCount = 0;
        $this->stagingToken = null;
        $this->uploadedTempPath = null;
        $this->data['file_path'] = null;
    }

    private function deleteTemporaryUpload(string $relativePath): void
    {
        if ($relativePath === '') {
            return;
        }

        $disk = Storage::disk('local');
        if ($disk->exists($relativePath)) {
            $disk->delete($relativePath);
        }
    }
}
