<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\QuotationResource;
use App\Helpers\FormatHelper;
use App\Models\ActivityLog;
use App\Services\DocumentTransitionService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditQuotation extends EditRecord
{
    protected static string $resource = QuotationResource::class;

    private int $previousTotal = 0;

    private bool $wasDraft = false;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->previousTotal = (int) $this->record->total;
        $this->wasDraft = $this->record->status === 'draft';

        if (! $this->wasDraft) {
            unset($data['number'], $data['doc_year'], $data['status'], $data['issued_at'], $data['revised_at']);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->wasDraft) {
            app(DocumentTransitionService::class)->issueQuotation($this->record);

            return;
        }

        QuotationResource::syncRecordTotals($this->record);
        $this->record->update(['revised_at' => now()]);
        $newTotal = (int) $this->record->refresh()->total;

        if ($this->previousTotal !== $newTotal) {
            ActivityLog::record(
                'revisi',
                "Merevisi Penawaran {$this->record->number}: total berubah dari "
                .FormatHelper::rupiah($this->previousTotal).' ke '.FormatHelper::rupiah($newTotal),
                $this->record,
                [
                    'old_total' => $this->previousTotal,
                    'new_total' => $newTotal,
                ],
            );
        }
    }

    protected function getRedirectUrl(): string
    {
        return QuotationResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
