<?php

namespace App\Filament\Resources\StockInResource\Pages;

use App\Filament\Resources\StockInResource;
use App\Services\DocumentTransitionService;
use Filament\Actions;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewStockIn extends ViewRecord
{
    protected static string $resource = StockInResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()->visible(fn () => $this->record->status === 'draft'),
            Actions\Action::make('issue')
                ->label('Terbitkan')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->requiresConfirmation()
                ->visible(fn () => $this->record->status === 'draft')
                ->action(function (): void {
                    try {
                        app(DocumentTransitionService::class)->issueStockIn($this->record);
                        Notification::make()->title('Stok Masuk diterbitkan')->success()->send();
                        $this->refreshFormData(['number', 'status', 'issued_at']);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('void')
                ->label('Batalkan')
                ->color('danger')
                ->icon('heroicon-o-x-circle')
                ->visible(fn () => $this->record->status === 'terbit')
                ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                ->action(function (array $data): void {
                    try {
                        app(DocumentTransitionService::class)->voidStockIn($this->record, $data['reason']);
                        Notification::make()->title('Stok Masuk dibatalkan')->success()->send();
                        $this->refreshFormData(['status', 'void_reason', 'voided_at']);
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
                        $draft = app(DocumentTransitionService::class)->copyStockInAsDraft($this->record);
                        Notification::make()->title('Draft Stok Masuk disalin')->success()->send();

                        return redirect(StockInResource::getUrl('edit', ['record' => $draft]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
