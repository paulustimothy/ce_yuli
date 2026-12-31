<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InvoiceResource;
use App\Helpers\FormatHelper;
use App\Models\Invoice;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class OverdueInvoicesWidget extends BaseWidget
{
    protected static ?int $sort = 5;

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected static ?string $heading = 'Faktur Kredit Lewat Jatuh Tempo';

    protected int|string|array $columnSpan = 'full';

    protected ?string $placeholderHeight = '16rem';

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Invoice::query()
                    ->where('status', 'terbit')
                    ->where('payment_type', 'credit')
                    ->where('payment_status', '!=', 'lunas')
                    ->where('due_date', '<', today()->toDateString())
                    ->orderBy('due_date')
            )
            ->paginated([5, 10])
            ->emptyStateHeading('Tidak ada faktur lewat jatuh tempo')
            ->emptyStateDescription('Semua piutang kredit masih dalam batas waktu.')
            ->emptyStateIcon('heroicon-o-check-circle')
            ->columns([
                Tables\Columns\TextColumn::make('number')
                    ->label('No. Faktur')
                    ->weight(FontWeight::SemiBold),
                Tables\Columns\TextColumn::make('customer_name')
                    ->label('Pelanggan')
                    ->wrap(),
                Tables\Columns\TextColumn::make('due_date')
                    ->label('Jatuh Tempo')
                    ->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))
                    ->color('danger'),
                Tables\Columns\TextColumn::make('days_late')
                    ->label('Terlambat')
                    ->getStateUsing(fn (Invoice $record) => $record->due_date ? $record->due_date->diffInDays(today()).' hari' : '-')
                    ->badge()
                    ->color('danger'),
                Tables\Columns\TextColumn::make('remaining')
                    ->label('Sisa Tagihan')
                    ->getStateUsing(fn (Invoice $record) => FormatHelper::rupiah($record->remainingAmount()))
                    ->weight(FontWeight::SemiBold)
                    ->color('danger')
                    ->alignEnd(),
            ])
            ->recordUrl(fn (Invoice $record) => InvoiceResource::getUrl('view', ['record' => $record]));
    }
}
