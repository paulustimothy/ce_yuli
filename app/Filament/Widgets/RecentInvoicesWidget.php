<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InvoiceResource;
use App\Helpers\FormatHelper;
use App\Models\Invoice;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class RecentInvoicesWidget extends BaseWidget
{
    protected static ?int $sort = 4;

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected static ?string $heading = '5 Faktur Terakhir';

    protected int|string|array $columnSpan = 'full';

    protected ?string $placeholderHeight = '24rem';

    public function table(Table $table): Table
    {
        return $table
            ->query(Invoice::query()->latest('id')->limit(5))
            ->paginated(false)
            ->emptyStateHeading('Belum ada faktur')
            ->emptyStateIcon('heroicon-o-document-text')
            ->columns([
                Tables\Columns\TextColumn::make('number')
                    ->label('No. Faktur')
                    ->placeholder('(Draft)')
                    ->weight(FontWeight::SemiBold),
                Tables\Columns\TextColumn::make('date')
                    ->label('Tanggal')
                    ->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state)),
                Tables\Columns\TextColumn::make('customer_name')
                    ->label('Pelanggan')
                    ->wrap(),
                Tables\Columns\TextColumn::make('total')
                    ->label('Total')
                    ->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))
                    ->weight(FontWeight::Medium)
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Pembayaran')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'lunas' => 'Lunas',
                        'sebagian' => 'Sebagian',
                        default => 'Belum Lunas',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'lunas' => 'success',
                        'sebagian' => 'warning',
                        default => 'danger',
                    }),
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
            ->recordUrl(fn (Invoice $record) => InvoiceResource::getUrl('view', ['record' => $record]));
    }
}
