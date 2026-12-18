<?php

namespace App\Filament\Resources\StockAdjustmentResource\Pages;

use App\Filament\Resources\StockAdjustmentResource;
use App\Models\ActivityLog;
use App\Models\Item;
use App\Services\StockService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateStockAdjustment extends CreateRecord
{
    protected static string $resource = StockAdjustmentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return DB::transaction(function () use ($data): Model {
                $data['created_by'] = auth()->id();
                $adjustment = static::getModel()::create($data);
                $item = Item::findOrFail($data['item_id']);

                app(StockService::class)->adjust(
                    $item,
                    (float) $data['quantity'],
                    'penyesuaian',
                    $data['date'],
                    $adjustment,
                    "Penyesuaian ({$data['reason']}): ".($data['notes'] ?? ''),
                );

                ActivityLog::record(
                    'penyesuaian_stok',
                    "Penyesuaian stok {$item->code} ({$item->name}) sebesar {$data['quantity']} ({$data['reason']})",
                    $adjustment,
                );

                return $adjustment;
            });
        } catch (\Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
            $this->halt();
            throw $e;
        }
    }
}
