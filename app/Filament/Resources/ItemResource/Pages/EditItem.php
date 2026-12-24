<?php

namespace App\Filament\Resources\ItemResource\Pages;

use App\Filament\Resources\ItemResource;
use App\Helpers\FormatHelper;
use App\Models\ActivityLog;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditItem extends EditRecord
{
    protected static string $resource = ItemResource::class;

    /** @var array{cost_price?: int, sell_price?: int} */
    private array $previousPrices = [];

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }

    protected function beforeSave(): void
    {
        $this->previousPrices = [
            'cost_price' => (int) $this->record->cost_price,
            'sell_price' => (int) $this->record->sell_price,
        ];
    }

    protected function afterSave(): void
    {
        $changes = [];
        $oldCost = $this->previousPrices['cost_price'] ?? (int) $this->record->cost_price;
        $newCost = (int) $this->record->cost_price;
        $oldSell = $this->previousPrices['sell_price'] ?? (int) $this->record->sell_price;
        $newSell = (int) $this->record->sell_price;

        if ($oldCost !== $newCost) {
            $changes['cost_price'] = ['old' => $oldCost, 'new' => $newCost];
        }
        if ($oldSell !== $newSell) {
            $changes['sell_price'] = ['old' => $oldSell, 'new' => $newSell];
        }

        if ($changes !== []) {
            $parts = [];
            if (isset($changes['cost_price'])) {
                $parts[] = 'modal '.FormatHelper::rupiah($oldCost).' -> '.FormatHelper::rupiah($newCost);
            }
            if (isset($changes['sell_price'])) {
                $parts[] = 'harga jual '.FormatHelper::rupiah($oldSell).' -> '.FormatHelper::rupiah($newSell);
            }

            ActivityLog::record(
                'ubah_harga',
                "Memperbarui harga item {$this->record->code} ({$this->record->name}): ".implode(', ', $parts),
                $this->record,
                ['changes' => $changes],
            );
        }
    }
}
