<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StockMovementResource\Pages;
use App\Helpers\FormatHelper;
use App\Models\Item;
use App\Models\StockIn;
use App\Models\StockMovement;
use BackedEnum;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use UnitEnum;

class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static string|UnitEnum|null $navigationGroup = 'Stok';

    protected static ?string $modelLabel = 'Kartu Stok';

    protected static ?string $pluralModelLabel = 'Kartu Stok';

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'item:id,code,name,unit',
                'source' => function (MorphTo $morphTo): void {
                    $morphTo->morphWith([
                        StockIn::class => ['supplier:id,name'],
                    ]);
                },
            ]))
            ->columns([
                Tables\Columns\TextColumn::make('movement_date')
                    ->label('Tanggal')
                    ->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('item.code')->label('Kode')->sortable(),
                Tables\Columns\TextColumn::make('item.name')->label('Nama Item')->wrap(),
                Tables\Columns\TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'saldo_awal' => 'Saldo Awal',
                        'masuk' => 'Masuk',
                        'keluar' => 'Keluar',
                        'penyesuaian' => 'Penyesuaian',
                        'void' => 'Dibatalkan',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'masuk', 'saldo_awal' => 'success',
                        'keluar' => 'warning',
                        'void' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Jumlah')
                    ->formatStateUsing(fn ($state) => ($state > 0 ? '+' : '').FormatHelper::qty($state))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('unit_cost')
                    ->label('Modal')
                    ->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('notes')
                    ->label('Pelanggan / Supplier / Referensi')
                    ->getStateUsing(fn (StockMovement $record): string => $record->referenceLabel())
                    ->wrap(),
            ])
            ->filters([
                Filter::make('movement_date')
                    ->label('Periode Tanggal')
                    ->form([
                        DatePicker::make('from')
                            ->label('Dari Tanggal')
                            ->default(fn (): string => now()->startOfMonth()->toDateString()),
                        DatePicker::make('until')
                            ->label('Sampai Tanggal')
                            ->default(fn (): string => now()->endOfMonth()->toDateString()),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from'] ?? null,
                                fn (Builder $q, string $date): Builder => $q->where('movement_date', '>=', Carbon::parse($date)->toDateString()),
                            )
                            ->when(
                                $data['until'] ?? null,
                                fn (Builder $q, string $date): Builder => $q->where('movement_date', '<', Carbon::parse($date)->addDay()->toDateString()),
                            );
                    }),
                SelectFilter::make('item_id')
                    ->label('Item')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Item::searchSelectOptions($search, onlyActive: false))
                    ->getOptionLabelUsing(fn ($value): ?string => Item::selectOptionLabel($value)),
                SelectFilter::make('type')
                    ->label('Jenis')
                    ->options([
                        'saldo_awal' => 'Saldo Awal',
                        'masuk' => 'Masuk',
                        'keluar' => 'Keluar',
                        'penyesuaian' => 'Penyesuaian',
                        'void' => 'Dibatalkan',
                    ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockMovements::route('/'),
        ];
    }
}
