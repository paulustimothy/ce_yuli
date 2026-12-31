<?php

namespace App\Filament\Resources\DeliveryNoteResource\Pages;

use App\Filament\Resources\DeliveryNoteResource;
use App\Filament\Resources\InvoiceResource;
use App\Services\DocumentTransitionService;
use Filament\Actions;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;
use Illuminate\Support\HtmlString;

class ViewDeliveryNote extends ViewRecord
{
    protected static string $resource = DeliveryNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()->visible(fn () => $this->record->status === 'draft'),
            Actions\Action::make('pdf')
                ->label('Cetak PDF')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->size(Size::Large)
                ->url(fn () => route('print.delivery-note', $this->record), shouldOpenInNewTab: true),
            Actions\Action::make('issue')
                ->label('Terbitkan')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Konfirmasi Terbitkan Surat Jalan')
                ->modalDescription(fn (): HtmlString => DeliveryNoteResource::saveAndPrintSummary([
                    'customer_name' => $this->record->customer_name,
                    'items' => $this->record->items->toArray(),
                ]))
                ->visible(fn () => $this->record->status === 'draft')
                ->action(function (): void {
                    try {
                        app(DocumentTransitionService::class)->issueDeliveryNote($this->record);
                        Notification::make()->title('Surat Jalan diterbitkan')->success()->send();
                        $this->refreshFormData(['number', 'status']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('convert_inv')
                ->label('Convert ke Faktur')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record->status === 'terbit' && ! $this->record->hasActiveInvoice())
                ->action(function () {
                    try {
                        $inv = app(DocumentTransitionService::class)->convertDeliveryNoteToInvoice($this->record);

                        return redirect(InvoiceResource::getUrl('edit', ['record' => $inv]));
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
                        app(DocumentTransitionService::class)->voidDeliveryNote($this->record, $data['reason']);
                        Notification::make()->title('Surat Jalan dibatalkan')->success()->send();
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
                        $draft = app(DocumentTransitionService::class)->copyDeliveryNoteAsDraft($this->record);
                        Notification::make()->title('Draft Surat Jalan disalin')->success()->send();

                        return redirect(DeliveryNoteResource::getUrl('edit', ['record' => $draft]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
