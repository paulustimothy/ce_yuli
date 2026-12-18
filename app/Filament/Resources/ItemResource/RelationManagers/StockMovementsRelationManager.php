<?php

namespace App\Filament\Resources\ItemResource\RelationManagers;

use App\Helpers\FormatHelper;
use App\Models\StockIn;
use App\Models\StockMovement;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'stockMovements';

    protected static ?string $title = 'Kartu Stok';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with([
                    'source' => function (MorphTo $morphTo): void {
                        $morphTo->morphWith([
                            StockIn::class => ['supplier:id,name'],
                        ]);
                    },
                ])
                ->selectRaw(
                    'stock_movements.*, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as running_balance'
                ))
            ->columns([
                Tables\Columns\TextColumn::make('movement_date')
                    ->label('Tanggal')
                    ->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'saldo_awal' => 'Saldo Awal',
                        'masuk' => 'Stok Masuk',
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
                Tables\Columns\TextColumn::make('notes')
                    ->label('Pelanggan / Supplier / Referensi')
                    ->getStateUsing(fn (StockMovement $record): string => $record->referenceLabel())
                    ->wrap(),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Jumlah')
                    ->formatStateUsing(fn ($state) => ($state > 0 ? '+' : '').FormatHelper::qty($state))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('running_balance')
                    ->label('Saldo Berjalan')
                    ->formatStateUsing(fn ($state): string => FormatHelper::qty((float) $state))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('unit_cost')
                    ->label('Modal')
                    ->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))
                    ->alignEnd(),
            ])
            ->defaultSort('id', 'desc');
    }
}
