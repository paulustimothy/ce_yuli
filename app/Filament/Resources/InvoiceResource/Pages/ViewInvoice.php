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
use Filament\Support\Enums\Size;
use Filament\Support\RawJs;
use Illuminate\Support\HtmlString;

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
                ->color('primary')
                ->size(Size::Large)
                ->url(fn () => route('print.invoice', $this->record), shouldOpenInNewTab: true),
            Actions\Action::make('issue')
                ->label('Terbitkan')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->requiresConfirmation()
                ->modalHeading('Konfirmasi Terbitkan Faktur')
                ->modalDescription(fn (): HtmlString => InvoiceResource::saveAndPrintSummary([
                    'customer_name' => $this->record->customer_name,
                    'items' => $this->record->items->toArray(),
                    'discount_type' => $this->record->discount_type,
                    'discount_value' => $this->record->discount_value,
                    'ppn_active' => $this->record->ppn_active,
                    'ppn_rate' => $this->record->ppn_rate,
                ]))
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
                ->color('success')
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
            Actions\Action::make('copy_draft')
                ->label('Salin sebagai Draft')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status === 'void')
                ->action(function () {
                    try {
                        $draft = app(DocumentTransitionService::class)->copyInvoiceAsDraft($this->record);
                        $notification = Notification::make()->title('Draft Faktur disalin')->success();
                        if ($draft->delivery_note_id) {
                            $notification->body("Terhubung ke Surat Jalan {$draft->delivery_note_no} (item/qty terkunci, stok tidak dipotong ulang).");
                        } elseif ($this->record->delivery_note_id) {
                            $notification->body('Relasi Surat Jalan lama dilepas karena sudah tidak aktif/terpakai — faktur ini berdiri sendiri.');
                        }
                        $notification->send();

                        return redirect(InvoiceResource::getUrl('edit', ['record' => $draft]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
