<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ItemResource\Pages;
use App\Filament\Resources\ItemResource\RelationManagers\StockMovementsRelationManager;
use App\Helpers\FormatHelper;
use App\Models\Item;
use App\Support\DashboardCache;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\RawJs;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ItemResource extends Resource
{
    protected static ?string $model = Item::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $modelLabel = 'Item Sparepart';

    protected static ?string $pluralModelLabel = 'Item Sparepart';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $count = DashboardCache::remember('nav.items_low_stock', fn (): int => Item::lowStock()->count());

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Informasi Item')
                ->columns(2)
                ->schema([
                    TextInput::make('code')->label('Kode Item')->required()->unique(ignoreRecord: true)->maxLength(100),
                    TextInput::make('name')->label('Nama Item')->required()->maxLength(255),
                    TextInput::make('alt_code')->label('Kode Alternatif (OEM / Toko)')->maxLength(100),
                    TextInput::make('vehicle_model')->label('Merk / Model Kendaraan')->maxLength(100),
                    TextInput::make('category')->label('Kategori')->maxLength(100),
                    TextInput::make('unit')->label('Satuan')->required()->default('PCS')->maxLength(30),
                    FileUpload::make('image_path')
                        ->label('Foto Produk (PNG/JPG maks 2 MB)')
                        ->image()
                        ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                        ->maxSize(2048)
                        ->automaticallyResizeImagesMode('contain')
                        ->automaticallyResizeImagesToWidth('1024')
                        ->automaticallyResizeImagesToHeight('1024')
                        ->automaticallyUpscaleImagesWhenResizing(false)
                        ->directory('items')
                        ->disk('public')
                        ->columnSpanFull(),
                ]),
            Section::make('Harga & Stok')
                ->columns(3)
                ->schema([
                    TextInput::make('cost_price')
                        ->label('Harga Modal (Rp)')
                        ->integer()
                        ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                        ->stripCharacters('.')
                        ->required()
                        ->default(0)
                        ->minValue(0),
                    TextInput::make('sell_price')
                        ->label('Harga Jual (Rp)')
                        ->integer()
                        ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                        ->stripCharacters('.')
                        ->required()
                        ->default(0)
                        ->minValue(0),
                    TextInput::make('min_stock')
                        ->label('Stok Minimum')
                        ->numeric()
                        ->step(1)
                        ->inputMode('numeric')
                        ->rule('integer')
                        ->default(0)
                        ->minValue(0)
                        ->validationMessages([
                            'integer' => 'Stok minimum harus berupa bilangan bulat.',
                        ]),
                    TextInput::make('initial_stock')
                        ->label('Stok Awal')
                        ->helperText('Opsional. Hanya diisi saat tambah item pertama kali.')
                        ->numeric()
                        ->step(1)
                        ->inputMode('numeric')
                        ->rule('integer')
                        ->default(0)
                        ->minValue(0)
                        ->validationMessages([
                            'integer' => 'Stok awal harus berupa bilangan bulat.',
                        ])
                        ->visibleOn('create'),
                    TextInput::make('current_stock')
                        ->label('Stok Saat Ini (Read-Only)')
                        ->formatStateUsing(fn ($state) => FormatHelper::qty($state ?? 0))
                        ->disabled()
                        ->dehydrated(false)
                        ->visibleOn('edit'),
                    Toggle::make('is_active')->label('Aktif')->default(true)->inline(false),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image_path')
                    ->label('Foto')
                    ->disk('public')
                    ->circular(),
                Tables\Columns\TextColumn::make('code')->label('Kode')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->label('Nama Item')->searchable()->sortable()->wrap(),
                Tables\Columns\TextColumn::make('alt_code')->label('Kode Alt.')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('vehicle_model')->label('Merk/Model')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('cost_price')
                    ->label('Modal')
                    ->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('sell_price')
                    ->label('Harga Jual')
                    ->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('current_stock')
                    ->label('Stok')
                    ->formatStateUsing(fn (Item $record) => FormatHelper::qty($record->current_stock).' '.$record->unit)
                    ->badge()
                    ->color(fn (Item $record) => $record->isLowStock() ? 'danger' : 'success')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                Filter::make('low_stock')
                    ->label('Stok Menipis')
                    ->query(fn (Builder $query) => $query->lowStock()),
                TernaryFilter::make('is_active')->label('Status Aktif'),
            ])
            ->defaultSort('code')
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make(),
                ])->tooltip('Aksi'),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            StockMovementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListItems::route('/'),
            'create' => Pages\CreateItem::route('/create'),
            'edit' => Pages\EditItem::route('/{record}/edit'),
        ];
    }
}
