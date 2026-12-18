<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\QuotationResource;
use App\Services\DocumentTransitionService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditQuotation extends EditRecord
{
    protected static string $resource = QuotationResource::class;

    protected function afterSave(): void
    {
        QuotationResource::syncRecordTotals($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('issue')
                ->label('Terbitkan')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->requiresConfirmation()
                ->visible(fn () => $this->record->status === 'draft')
                ->action(function (): void {
                    $this->save(shouldRedirect: false);
                    try {
                        app(DocumentTransitionService::class)->issueQuotation($this->record);
                        Notification::make()->title('Penawaran diterbitkan')->success()->send();
                        $this->redirect(QuotationResource::getUrl('view', ['record' => $this->record]));
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
