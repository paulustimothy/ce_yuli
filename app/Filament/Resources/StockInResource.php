<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StockInResource\Pages;
use App\Helpers\FormatHelper;
use App\Models\Item;
use App\Models\StockIn;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\RawJs;
use Filament\Tables;
use Filament\Tables\Table;
use UnitEnum;

class StockInResource extends Resource
{
    protected static ?string $model = StockIn::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static string|UnitEnum|null $navigationGroup = 'Stok';

    protected static ?string $modelLabel = 'Stok Masuk';

    protected static ?string $pluralModelLabel = 'Stok Masuk';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Header Stok Masuk')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextInput::make('number')
                        ->label('Nomor Dokumen')
                        ->disabled()
                        ->placeholder('Otomatis saat Terbit'),
                    DatePicker::make('date')
                        ->label('Tanggal')
                        ->default(today())
                        ->required(),
                    Select::make('supplier_id')
                        ->label('Supplier')
                        ->relationship('supplier', 'name')
                        ->searchable()
                        ->searchDebounce(300)
                        ->optionsLimit(50)
                        ->required(),
                    TextInput::make('supplier_invoice_no')
                        ->label('No. Nota Supplier (Opsional)')
                        ->maxLength(100),
                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(2)
                        ->columnSpanFull(),
                ]),
            Section::make('Daftar Barang Masuk')
                ->columnSpanFull()
                ->schema([
                    Repeater::make('items')
                        ->relationship()
                        ->label('')
                        ->table([
                            TableColumn::make('Barang')->markAsRequired(),
                            TableColumn::make('Jumlah')->markAsRequired()->width('110px')->alignEnd(),
                            TableColumn::make('Harga Modal Satuan (Rp)')->markAsRequired()->width('200px')->alignEnd(),
                            TableColumn::make('Subtotal')->width('160px')->alignEnd(),
                        ])
                        ->addActionLabel('Tambah Barang')
                        ->minItems(1)
                        ->live()
                        ->schema([
                            Item::selectField(false)
                                ->reactive()
                                ->afterStateUpdated(function ($state, Set $set): void {
                                    if ($state && ($item = Item::find($state))) {
                                        $set('cost_price', $item->cost_price);
                                    }
                                }),
                            TextInput::make('quantity')
                                ->label('Jumlah')
                                ->numeric()
                                ->step(1)
                                ->inputMode('numeric')
                                ->rule('integer')
                                ->minValue(1)
                                ->required()
                                ->validationMessages([
                                    'integer' => 'Jumlah harus berupa bilangan bulat.',
                                ])
                                ->live(onBlur: true),
                            TextInput::make('cost_price')
                                ->label('Harga Modal Satuan (Rp)')
                                ->integer()
                                ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                                ->stripCharacters('.')
                                ->minValue(0)
                                ->required()
                                ->live(onBlur: true),
                            TextEntry::make('line_subtotal')
                                ->hiddenLabel()
                                ->alignEnd()
                                ->weight(FontWeight::Medium)
                                ->state(fn (Get $get): string => FormatHelper::rupiah(
                                    app(InvoiceCalculatorService::class)->calculateLine(
                                        (float) ($get('quantity') ?? 0),
                                        InvoiceResource::parseRupiah($get('cost_price') ?? 0),
                                    ),
                                )),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('number')
                    ->label('Nomor')
                    ->placeholder('(Draft)')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('date')
                    ->label('Tanggal')
                    ->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('supplier.name')->label('Supplier')->searchable(),
                Tables\Columns\TextColumn::make('supplier_invoice_no')->label('No. Nota'),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'void' ? 'Dibatalkan' : ucfirst($state))
                    ->color(fn (string $state) => match ($state) {
                        'terbit' => 'success',
                        'void' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    Action::make('issue')
                        ->label('Terbitkan')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn (StockIn $record) => $record->status === 'draft')
                        ->action(function (StockIn $record): void {
                            try {
                                app(DocumentTransitionService::class)->issueStockIn($record);
                                Notification::make()->title('Stok Masuk berhasil diterbitkan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('void')
                        ->label('Batalkan')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (StockIn $record) => $record->status === 'terbit')
                        ->form([
                            Textarea::make('reason')->label('Alasan Pembatalan')->required()->rows(3),
                        ])
                        ->action(function (StockIn $record, array $data): void {
                            try {
                                app(DocumentTransitionService::class)->voidStockIn($record, $data['reason']);
                                Notification::make()->title('Stok Masuk berhasil dibatalkan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('copy_draft')
                        ->label('Salin sebagai Draft')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible(fn (StockIn $record): bool => $record->status === 'void')
                        ->action(function (StockIn $record) {
                            try {
                                $draft = app(DocumentTransitionService::class)->copyStockInAsDraft($record);
                                Notification::make()->title('Draft Stok Masuk disalin')->success()->send();

                                return redirect(static::getUrl('edit', ['record' => $draft]));
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    DeleteAction::make(),
                ])->tooltip('Aksi'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockIns::route('/'),
            'create' => Pages\CreateStockIn::route('/create'),
            'view' => Pages\ViewStockIn::route('/{record}'),
            'edit' => Pages\EditStockIn::route('/{record}/edit'),
        ];
    }
}
