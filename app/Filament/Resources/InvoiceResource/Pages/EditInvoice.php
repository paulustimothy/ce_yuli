<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Services\DocumentTransitionService;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    public bool $isIssuing = false;

    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        if ($name === 'saveAndPrint') {
            $this->form->validate();
        }

        return parent::mountAction($name, $arguments, $context);
    }

    protected function getFormActions(): array
    {
        return [
            $this->saveAndPrintAction(),
            $this->getSaveFormAction()
                ->label('Simpan Draft')
                ->color('gray')
                ->extraAttributes(['wire:loading.attr' => 'disabled']),
            $this->getCancelFormAction(),
        ];
    }

    public function saveAndPrintAction(): Action
    {
        return Action::make('saveAndPrint')
            ->label('Simpan & Cetak')
            ->icon('heroicon-o-printer')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Konfirmasi Terbitkan & Cetak Faktur')
            ->modalDescription(fn (): HtmlString => InvoiceResource::saveAndPrintSummary($this->form->getRawState()))
            ->modalSubmitActionLabel('Ya, Terbitkan & Cetak')
            ->extraAttributes(['wire:loading.attr' => 'disabled'])
            ->visible(fn (): bool => $this->record->status === 'draft')
            ->action(fn () => $this->executeSaveAndPrint());
    }

    protected function executeSaveAndPrint(): void
    {
        if ($this->isIssuing) {
            return;
        }

        $this->isIssuing = true;

        try {
            $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        } catch (Throwable $e) {
            $this->isIssuing = false;

            if ($e instanceof ValidationException) {
                $this->unmountAction();
            }

            throw $e;
        }

        try {
            $issued = app(DocumentTransitionService::class)->issueInvoice($this->record);
            Notification::make()
                ->title("Faktur {$issued->number} diterbitkan")
                ->success()
                ->actions([
                    Action::make('printPdf')
                        ->label('Cetak PDF')
                        ->url(route('print.invoice', $issued), shouldOpenInNewTab: true),
                ])
                ->send();

            $this->redirect(InvoiceResource::getUrl('view', ['record' => $issued]));
        } catch (Throwable $e) {
            $this->isIssuing = false;
            Notification::make()
                ->title('Draft tersimpan, gagal terbit')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();
        }
    }

    protected function afterSave(): void
    {
        InvoiceResource::syncRecordTotals($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
