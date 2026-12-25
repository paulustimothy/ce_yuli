<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Services\DocumentTransitionService;
use App\Services\PaymentService;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\RawJs;

class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()->visible(fn () => $this->record->status === 'draft'),
            Actions\Action::make('pdf')
                ->label('Cetak PDF')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn () => route('print.invoice', $this->record), shouldOpenInNewTab: true),
            Actions\Action::make('issue')
                ->label('Terbitkan')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->requiresConfirmation()
                ->visible(fn () => $this->record->status === 'draft')
                ->action(function (): void {
                    try {
                        app(DocumentTransitionService::class)->issueInvoice($this->record);
                        Notification::make()->title('Faktur diterbitkan')->success()->send();
                        $this->refreshFormData(['number', 'status', 'payment_status', 'paid_amount']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('pay')
                ->label('Catat Pembayaran')
                ->icon('heroicon-o-banknotes')
                ->color('primary')
                ->visible(fn () => $this->record->status === 'terbit' && $this->record->payment_status !== 'lunas')
                ->form([
                    DatePicker::make('payment_date')->label('Tanggal Bayar')->default(today())->required(),
                    TextInput::make('amount')
                        ->label('Jumlah (Rp)')
                        ->integer()
                        ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                        ->stripCharacters('.')
                        ->minValue(1)
                        ->default(fn () => $this->record->remainingAmount())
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
                            $this->record,
                            (int) $data['amount'],
                            $data['payment_date'],
                            $data['method'],
                            $data['notes'] ?? null,
                        );
                        Notification::make()->title('Pembayaran dicatat')->success()->send();
                        $this->refreshFormData(['paid_amount', 'payment_status']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('void')
                ->label('Batalkan')
                ->color('danger')
                ->visible(fn () => $this->record->status === 'terbit')
                ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                ->action(function (array $data): void {
                    try {
                        app(DocumentTransitionService::class)->voidInvoice($this->record, $data['reason']);
                        Notification::make()->title('Faktur dibatalkan')->success()->send();
                        $this->refreshFormData(['status', 'void_reason']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
