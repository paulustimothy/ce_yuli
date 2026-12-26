<?php

namespace App\Filament\Resources\ItemResource\Pages;

use App\Filament\Resources\ItemResource;
use App\Models\Item;
use App\Services\StockService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateItem extends CreateRecord
{
    protected static string $resource = ItemResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $initialStock = round((float) ($data['initial_stock'] ?? 0), 3);
        unset($data['initial_stock']);
        $data['current_stock'] = 0;

        return DB::transaction(function () use ($data, $initialStock): Model {
            $item = Item::create($data);

            if ($initialStock >= 0.001) {
                app(StockService::class)->adjust(
                    $item,
                    $initialStock,
                    'saldo_awal',
                    today()->toDateString(),
                    null,
                    'Stok Awal',
                    (int) $item->cost_price,
                );
            }

            return $item;
        });
    }
}
