<?php

namespace App\Filament\Resources\StockInResource\Pages;

use App\Filament\Resources\StockInResource;
use App\Services\DocumentTransitionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Events\RecordCreated;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

class CreateStockIn extends CreateRecord
{
    protected static string $resource = StockInResource::class;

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
        if ($name === 'saveAndIssue') {
            $this->form->validate();
        }

        return parent::mountAction($name, $arguments, $context);
    }

    protected function getFormActions(): array
    {
        return [
            $this->saveAndIssueAction(),
            $this->getCreateFormAction()
                ->label('Simpan Draft')
                ->color('gray')
                ->extraAttributes(['wire:loading.attr' => 'disabled']),
            $this->getCancelFormAction(),
        ];
    }

    public function saveAndIssueAction(): Action
    {
        return Action::make('saveAndIssue')
            ->label('Simpan & Terbitkan')
            ->icon('heroicon-o-check-circle')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Konfirmasi Terbitkan Stok Masuk')
            ->modalDescription('Stok barang akan langsung bertambah dan harga modal diperbarui sesuai input.')
            ->modalSubmitActionLabel('Ya, Terbitkan')
            ->extraAttributes(['wire:loading.attr' => 'disabled'])
            ->action(fn () => $this->executeSaveAndIssue());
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

    protected function executeSaveAndIssue(): void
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

        try {
            $issued = app(DocumentTransitionService::class)->issueStockIn($draft);
            Notification::make()->title("Stok Masuk {$issued->number} diterbitkan")->success()->send();
            $this->redirect(StockInResource::getUrl('view', ['record' => $issued]));
        } catch (Throwable $e) {
            Notification::make()
                ->title('Draft tersimpan, gagal terbit')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            $this->redirect(StockInResource::getUrl('edit', ['record' => $draft]));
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
