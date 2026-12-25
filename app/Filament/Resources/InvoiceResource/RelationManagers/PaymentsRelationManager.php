<?php

namespace App\Filament\Resources\InvoiceResource\RelationManagers;

use App\Helpers\FormatHelper;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\PaymentService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\RawJs;
use Filament\Tables;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Riwayat Pembayaran';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('payment_date')->label('Tanggal')->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state)),
                Tables\Columns\TextColumn::make('amount')->label('Jumlah')->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))->alignEnd(),
                Tables\Columns\TextColumn::make('method')->label('Metode')->formatStateUsing(fn (string $state) => ucfirst($state)),
                Tables\Columns\TextColumn::make('notes')->label('Catatan')->wrap(),
                Tables\Columns\TextColumn::make('is_void')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Dibatalkan' : 'Aktif')
                    ->color(fn (bool $state) => $state ? 'danger' : 'success'),
            ])
            ->headerActions([
                Action::make('add_payment')
                    ->label('Catat Pembayaran')
                    ->icon('heroicon-o-plus')
                    ->visible(function (): bool {
                        /** @var Invoice $owner */
                        $owner = $this->getOwnerRecord();

                        return $owner->status === 'terbit' && $owner->payment_status !== 'lunas';
                    })
                    ->form([
                        DatePicker::make('payment_date')->label('Tanggal')->default(today())->required(),
                        TextInput::make('amount')
                            ->label('Jumlah (Rp)')
                            ->integer()
                            ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                            ->stripCharacters('.')
                            ->minValue(1)
                            ->default(fn () => $this->getOwnerRecord()->remainingAmount())
                            ->required(),
                        Select::make('method')
                            ->label('Metode')
                            ->options(['tunai' => 'Tunai', 'transfer' => 'Transfer'])
                            ->default('transfer')
                            ->required(),
                        Textarea::make('notes')->label('Catatan')->rows(2),
                    ])
                    ->action(function (array $data): void {
                        try {
                            app(PaymentService::class)->recordPayment(
                                $this->getOwnerRecord(),
                                (int) $data['amount'],
                                $data['payment_date'],
                                $data['method'],
                                $data['notes'] ?? null,
                            );
                            Notification::make()->title('Pembayaran dicatat')->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('void_payment')
                        ->label('Batalkan')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (Payment $record) => ! $record->is_void)
                        ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                        ->action(function (Payment $record, array $data): void {
                            try {
                                app(PaymentService::class)->voidPayment($record, $data['reason']);
                                Notification::make()->title('Pembayaran dibatalkan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                ])->tooltip('Aksi'),
            ])
            ->defaultSort('id', 'desc');
    }
}
