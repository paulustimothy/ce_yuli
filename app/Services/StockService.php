<?php

namespace App\Services;

use App\Helpers\FormatHelper;
use App\Models\Item;
use App\Models\Setting;
use App\Models\StockMovement;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class StockService
{
    public function adjust(
        Item $item,
        float $delta,
        string $type,
        string $movementDate,
        ?Model $source = null,
        ?string $notes = null,
        ?int $unitCost = null,
        ?bool $allowNegativeOverride = null,
    ): StockMovement {
        $roundedDelta = round($delta, 3);
        if (abs($roundedDelta) < 0.001) {
            throw new DomainException('Jumlah perubahan stok tidak boleh 0 setelah pembulatan 3 desimal.');
        }

        return DB::transaction(function () use ($item, $roundedDelta, $type, $movementDate, $source, $notes, $unitCost, $allowNegativeOverride) {
            $lockedItem = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $newStock = round($lockedItem->current_stock + $roundedDelta, 3);
            $allowNegative = $allowNegativeOverride ?? Setting::current()->allow_negative_stock;

            if ($roundedDelta < 0 && $newStock < 0 && ! $allowNegative) {
                throw new DomainException(
                    "Stok item {$lockedItem->code} ({$lockedItem->name}) tidak mencukupi. "
                    .'Tersedia: '.FormatHelper::qty($lockedItem->current_stock)." {$lockedItem->unit}, "
                    .'dibutuhkan: '.FormatHelper::qty(abs($roundedDelta))." {$lockedItem->unit}."
                );
            }

            $lockedItem->current_stock = $newStock;
            $lockedItem->save();

            return StockMovement::create([
                'item_id' => $lockedItem->id,
                'type' => $type,
                'quantity' => $roundedDelta,
                'unit_cost' => $unitCost ?? $lockedItem->cost_price,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'movement_date' => $movementDate,
                'notes' => $notes,
                'user_id' => auth()->id(),
            ]);
        });
    }

    /**
     * @return array<int, array{item_id: int, code: string, name: string, cached: float, ledger: float, diff: float}>
     */
    public function reconcile(bool $fix = false): array
    {
        $discrepancies = [];

        if ($fix) {
            foreach (Item::orderBy('id')->pluck('id') as $itemId) {
                $diff = DB::transaction(function () use ($itemId): ?array {
                    $lockedItem = Item::whereKey($itemId)->lockForUpdate()->first();
                    if (! $lockedItem) {
                        return null;
                    }

                    $ledger = round((float) StockMovement::where('item_id', $lockedItem->id)->sum('quantity'), 3);
                    $cached = round((float) $lockedItem->current_stock, 3);

                    if (abs($ledger - $cached) <= 0.0001) {
                        return null;
                    }

                    $lockedItem->update(['current_stock' => $ledger]);

                    return [
                        'item_id' => $lockedItem->id,
                        'code' => $lockedItem->code,
                        'name' => $lockedItem->name,
                        'cached' => $cached,
                        'ledger' => $ledger,
                        'diff' => round($ledger - $cached, 3),
                    ];
                });

                if ($diff !== null) {
                    $discrepancies[] = $diff;
                }
            }

            return $discrepancies;
        }

        $ledgerSums = StockMovement::query()
            ->selectRaw('item_id, COALESCE(SUM(quantity), 0) as total_qty')
            ->groupBy('item_id')
            ->pluck('total_qty', 'item_id');

        foreach (Item::orderBy('id')->cursor() as $item) {
            $ledger = round((float) ($ledgerSums[$item->id] ?? 0), 3);
            $cached = round((float) $item->current_stock, 3);

            if (abs($ledger - $cached) > 0.0001) {
                $discrepancies[] = [
                    'item_id' => $item->id,
                    'code' => $item->code,
                    'name' => $item->name,
                    'cached' => $cached,
                    'ledger' => $ledger,
                    'diff' => round($ledger - $cached, 3),
                ];
            }
        }

        return $discrepancies;
    }
}
