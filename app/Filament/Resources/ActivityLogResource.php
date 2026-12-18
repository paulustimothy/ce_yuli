<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ActivityLogResource\Pages;
use App\Helpers\FormatHelper;
use App\Models\ActivityLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class ActivityLogResource extends Resource
{
    protected static ?string $model = ActivityLog::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document';

    protected static string|UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?string $modelLabel = 'Log Aktivitas';

    protected static ?string $pluralModelLabel = 'Log Aktivitas';

    protected static ?int $navigationSort = 12;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Waktu')
                    ->formatStateUsing(fn ($state) => $state ? FormatHelper::dateIndonesian($state).' '.$state->format('H:i') : '-')
                    ->sortable(),
                Tables\Columns\TextColumn::make('user.name')->label('Pengguna')->default('Sistem'),
                Tables\Columns\TextColumn::make('action')
                    ->label('Aksi')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'void' ? 'Pembatalan' : ucfirst(str_replace('_', ' ', $state))),
                Tables\Columns\TextColumn::make('description')->label('Keterangan')->searchable()->wrap(),
            ])
            ->filters([
                SelectFilter::make('action')->label('Aksi')->options([
                    'terbit' => 'Terbit',
                    'void' => 'Pembatalan',
                    'pembayaran' => 'Pembayaran',
                    'batal_pembayaran' => 'Batal Pembayaran',
                    'ubah_modal' => 'Ubah Modal',
                    'penyesuaian_stok' => 'Penyesuaian Stok',
                    'import_stok' => 'Import Stok',
                    'backup' => 'Backup',
                    'backup_gagal' => 'Backup Gagal',
                    'pengaturan' => 'Pengaturan',
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListActivityLogs::route('/'),
        ];
    }
}
