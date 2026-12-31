<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\DeliveryNoteResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\QuotationResource;
use App\Services\DocumentTransitionService;
use Filament\Actions;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;

class ViewQuotation extends ViewRecord
{
    protected static string $resource = QuotationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()->visible(fn () => QuotationResource::canEdit($this->record)),
            Actions\Action::make('pdf')
                ->label('Cetak PDF')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->size(Size::Large)
                ->url(fn () => route('print.quotation', $this->record), shouldOpenInNewTab: true),
            Actions\Action::make('approve')
                ->label('Tandai Disetujui')
                ->color('success')
                ->visible(fn () => $this->record->effective_status === 'terbit')
                ->action(function (): void {
                    try {
                        app(DocumentTransitionService::class)->approveQuotation($this->record);
                        Notification::make()->title('Penawaran ditandai disetujui')->success()->send();
                        $this->refreshFormData(['status']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('reject')
                ->label('Tandai Ditolak')
                ->color('warning')
                ->visible(fn () => $this->record->effective_status === 'terbit')
                ->action(function (): void {
                    try {
                        app(DocumentTransitionService::class)->rejectQuotation($this->record);
                        Notification::make()->title('Penawaran ditandai ditolak')->success()->send();
                        $this->refreshFormData(['status']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('convert_sj')
                ->label('Convert ke Surat Jalan')
                ->color('warning')
                ->requiresConfirmation()
                ->visible(fn (): bool => in_array($this->record->effective_status, ['terbit', 'disetujui'], true) && ! $this->record->hasActiveConversion())
                ->action(function () {
                    try {
                        $dn = app(DocumentTransitionService::class)->convertQuotationToDeliveryNote($this->record);

                        return redirect(DeliveryNoteResource::getUrl('edit', ['record' => $dn]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('convert_inv')
                ->label('Convert ke Faktur')
                ->color('primary')
                ->requiresConfirmation()
                ->visible(fn (): bool => in_array($this->record->effective_status, ['terbit', 'disetujui'], true) && ! $this->record->hasActiveConversion())
                ->action(function () {
                    try {
                        $inv = app(DocumentTransitionService::class)->convertQuotationToInvoice($this->record);

                        return redirect(InvoiceResource::getUrl('edit', ['record' => $inv]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('void')
                ->label('Batalkan')
                ->color('danger')
                ->visible(fn () => ! in_array($this->record->status, ['draft', 'void'], true))
                ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                ->action(function (array $data): void {
                    try {
                        app(DocumentTransitionService::class)->voidQuotation($this->record, $data['reason']);
                        Notification::make()->title('Penawaran dibatalkan')->success()->send();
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
                        $draft = app(DocumentTransitionService::class)->copyQuotationAsDraft($this->record);
                        Notification::make()->title('Draft Penawaran disalin (klik Simpan untuk menerbitkan)')->success()->send();

                        return redirect(QuotationResource::getUrl('edit', ['record' => $draft]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
