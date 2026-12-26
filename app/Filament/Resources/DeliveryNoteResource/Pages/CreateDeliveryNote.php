<?php

namespace App\Filament\Resources\DeliveryNoteResource\Pages;

use App\Filament\Resources\DeliveryNoteResource;
use App\Services\DocumentTransitionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Events\RecordCreated;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

class CreateDeliveryNote extends CreateRecord
{
    protected static string $resource = DeliveryNoteResource::class;

    protected static bool $canCreateAnother = false;

    #[Locked]
    public string $submissionKey = '';

    public function mount(): void
    {
        parent::mount();
        $this->submissionKey = (string) Str::uuid();
    }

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
            $this->getCreateFormAction()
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
            ->modalHeading('Konfirmasi Terbitkan & Cetak Surat Jalan')
            ->modalDescription(fn (): HtmlString => DeliveryNoteResource::saveAndPrintSummary($this->form->getRawState()))
            ->modalSubmitActionLabel('Ya, Terbitkan & Cetak')
            ->extraAttributes(['wire:loading.attr' => 'disabled'])
            ->action(fn () => $this->executeSaveAndPrint());
    }

    public function create(bool $another = false): void
    {
        if ($this->isCreating || Cache::has("doc-done:{$this->submissionKey}")) {
            return;
        }

        $lock = Cache::lock("doc-submit:{$this->submissionKey}", 15);
        if (! $lock->get()) {
            return;
        }

        try {
            parent::create($another);
            if ($this->record?->exists) {
                Cache::put("doc-done:{$this->submissionKey}", $this->record->id, 60);
            }
        } finally {
            $lock->release();
        }
    }

    protected function executeSaveAndPrint(): void
    {
        if ($this->isCreating || Cache::has("doc-done:{$this->submissionKey}")) {
            return;
        }

        $lock = Cache::lock("doc-submit:{$this->submissionKey}", 15);
        if (! $lock->get()) {
            return;
        }

        $this->isCreating = true;
        $this->authorizeAccess();

        try {
            $draft = DB::transaction(function () {
                $this->callHook('beforeValidate');
                $data = $this->form->getState();
                $this->callHook('afterValidate');
                $data = $this->mutateFormDataBeforeCreate($data);
                $this->callHook('beforeCreate');
                $this->record = $this->handleRecordCreation($data);
                $this->form->model($this->getRecord())->saveRelationships();
                $this->callHook('afterCreate');
                Event::dispatch(RecordCreated::class, ['record' => $this->record, 'data' => $data, 'page' => $this]);
                Event::dispatch(RecordSaved::class, ['record' => $this->record, 'data' => $data, 'page' => $this]);

                return $this->record;
            });

            Cache::put("doc-done:{$this->submissionKey}", $draft->id, 60);
            $this->rememberData();
        } catch (Throwable $e) {
            $this->form->model($this->getModel());
            $this->record = null;
            $this->isCreating = false;
            $lock->release();

            if ($e instanceof ValidationException) {
                $this->unmountAction();
            }

            throw $e;
        }

        // Draft already committed: any failure below keeps the draft saved and redirects to Edit.
        try {
            $issued = app(DocumentTransitionService::class)->issueDeliveryNote($draft);
            Notification::make()
                ->title("Surat Jalan {$issued->number} diterbitkan")
                ->success()
                ->actions([
                    Action::make('printPdf')
                        ->label('Cetak PDF')
                        ->url(route('print.delivery-note', $issued), shouldOpenInNewTab: true),
                ])
                ->send();

            $this->redirect(DeliveryNoteResource::getUrl('view', ['record' => $issued]));
        } catch (Throwable $e) {
            Notification::make()
                ->title('Draft tersimpan, gagal terbit')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            $this->redirect(DeliveryNoteResource::getUrl('edit', ['record' => $draft]));
        } finally {
            $lock->release();
        }
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['status'] = 'draft';
        $data['created_by'] = auth()->id();

        return $data;
    }
}
