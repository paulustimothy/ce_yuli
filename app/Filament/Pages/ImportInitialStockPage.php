<?php

namespace App\Filament\Pages;

use App\Helpers\FormatHelper;
use App\Services\InitialStockImportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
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

    protected static ?string $navigationLabel = 'Import Excel Stok Awal';

    protected static ?string $title = 'Import Excel Stok Awal';

    protected static string|UnitEnum|null $navigationGroup = 'Stok';

    protected static ?int $navigationSort = 4;

    public ?array $data = [
        'duplicate_mode' => 'skip',
        'file_path' => null,
    ];

    /** @var array<int, array<string, mixed>> */
    public array $previewRows = [];

    /** @var array<int, string> */
    public array $previewErrors = [];

    public int $validCount = 0;

    public ?string $uploadedTempPath = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Section::make('Upload File Excel Stok Awal')
                    ->columns(2)
                    ->schema([
                        FileUpload::make('file_path')
                            ->label('File Excel (.xlsx / .xls)')
                            ->disk('local')
                            ->directory('imports')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                            ])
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
                                ->visible(fn (): bool => $this->validCount > 0 && count($this->previewErrors) === 0)
                                ->action('runImport'),
                            Action::make('cancelImport')
                                ->label('Batal / Hapus File')
                                ->color('gray')
                                ->icon('heroicon-o-x-mark')
                                ->visible(fn (): bool => $this->previewRows !== [] || filled($this->uploadedTempPath))
                                ->action('cancelImport'),
                        ]),
                    ]),
                Callout::make('Error Validasi (Perbaiki file sebelum import)')
                    ->danger()
                    ->visible(fn (): bool => count($this->previewErrors) > 0)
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
            ->heading(fn (): string => 'Pratinjau Baris ('.count($this->previewRows).' baris)')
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
                    ->label('Modal')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 0, ',', '.'))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('sell_price')
                    ->label('Harga Jual')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 0, ',', '.'))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('initial_stock')
                    ->label('Stok Awal')
                    ->formatStateUsing(fn ($state): string => FormatHelper::qty((float) $state))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color(fn (string $state): string => $state === 'error' ? 'danger' : 'success'),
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

        if ($this->uploadedTempPath && $this->uploadedTempPath !== $relativePath) {
            $this->deleteTemporaryUpload($this->uploadedTempPath);
        }

        $this->uploadedTempPath = $relativePath !== '' ? $relativePath : null;
        $fullPath = Storage::disk('local')->path($relativePath);
        $result = app(InitialStockImportService::class)->preview($fullPath, $state['duplicate_mode']);

        $this->previewRows = $result['rows'];
        $this->previewErrors = $result['errors'];
        $this->validCount = $result['valid_count'];
    }

    public function runImport(): void
    {
        $state = $this->form->getState();
        $relativePath = (string) ($state['file_path'] ?? $this->uploadedTempPath ?? '');
        $fullPath = Storage::disk('local')->path($relativePath);

        try {
            $res = app(InitialStockImportService::class)->import($fullPath, $state['duplicate_mode']);
            $this->resetImportState();

            Notification::make()
                ->title("Import selesai: {$res['created']} baru, {$res['updated']} diperbarui, {$res['skipped']} dilewati.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        } finally {
            $this->deleteTemporaryUpload($relativePath);
            $this->uploadedTempPath = null;
            $this->data['file_path'] = null;
        }
    }

    public function cancelImport(): void
    {
        $relativePath = (string) ($this->uploadedTempPath ?: (is_string($this->data['file_path'] ?? null) ? $this->data['file_path'] : ''));
        $this->deleteTemporaryUpload($relativePath);
        $this->resetImportState();

        Notification::make()->title('Pratinjau import dibatalkan dan file sementara dihapus.')->info()->send();
    }

    private function resetImportState(): void
    {
        $this->previewRows = [];
        $this->previewErrors = [];
        $this->validCount = 0;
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
