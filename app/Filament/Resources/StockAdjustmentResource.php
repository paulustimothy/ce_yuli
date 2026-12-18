<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StockAdjustmentResource\Pages;
use App\Helpers\FormatHelper;
use App\Models\Item;
use App\Models\StockAdjustment;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use UnitEnum;

class StockAdjustmentResource extends Resource
{
    protected static ?string $model = StockAdjustment::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static string|UnitEnum|null $navigationGroup = 'Stok';

    protected static ?string $modelLabel = 'Penyesuaian Stok';

    protected static ?string $pluralModelLabel = 'Penyesuaian Stok';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            DatePicker::make('date')->label('Tanggal')->default(today())->required(),
            Item::selectField(true),
            TextInput::make('quantity')
                ->label('Selisih Jumlah (+ / -)')
                ->helperText('Masukkan angka positif untuk menambah, atau negatif (misal -2) untuk mengurangi.')
                ->numeric()
                ->step('0.001')
                ->notIn([0])
                ->rules([
                    fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (abs(round((float) $value, 3)) < 0.001) {
                            $fail('Selisih jumlah tidak boleh 0 setelah pembulatan 3 desimal.');
                        }
                    },
                ])
                ->required(),
            Select::make('reason')
                ->label('Alasan Wajib')
                ->options([
                    'rusak' => 'Barang Rusak',
                    'hilang' => 'Barang Hilang',
                    'hasil_opname' => 'Hasil Opname',
                    'koreksi' => 'Koreksi Pencatatan',
                ])
                ->required(),
            Textarea::make('notes')->label('Catatan Tambahan')->rows(2)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('date')
                    ->label('Tanggal')
                    ->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('item.code')->label('Kode')->searchable(),
                Tables\Columns\TextColumn::make('item.name')->label('Nama Item')->searchable(),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Selisih')
                    ->formatStateUsing(fn ($state) => ($state > 0 ? '+' : '').FormatHelper::qty($state))
                    ->badge()
                    ->color(fn ($state) => $state > 0 ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('reason')->label('Alasan')->badge(),
                Tables\Columns\TextColumn::make('notes')->label('Catatan')->limit(40),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockAdjustments::route('/'),
            'create' => Pages\CreateStockAdjustment::route('/create'),
        ];
    }
}
