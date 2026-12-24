<?php

namespace App\Services;

use App\Models\Item;
use DomainException;

class InvoiceCalculatorService
{
    public function calculateLine(float $quantity, int $unitPrice): int
    {
        if ($quantity < 0) {
            throw new DomainException('Jumlah barang tidak boleh negatif.');
        }

        return (int) round($quantity * $unitPrice, 0, PHP_ROUND_HALF_UP);
    }

    /**
     * @param  array<int, array{quantity: float|int, unit_price: int, item_id?: int|null}>  $items
     * @return array{sub_total: int, discount_amount: int, dpp: int, ppn_amount: int, total: int, line_subtotals: array<int, int>}
     */
    public function calculateTotals(
        array $items,
        string $discountType = 'nominal',
        int $discountValue = 0,
        bool $ppnActive = true,
        float $ppnRate = 11.0,
    ): array {
        $lineSubTotals = [];
        $subTotal = 0;

        foreach ($items as $key => $row) {
            $line = $this->calculateLine((float) ($row['quantity'] ?? 0), (int) ($row['unit_price'] ?? 0));
            $lineSubTotals[$key] = $line;
            $subTotal += $line;
        }

        $discountAmount = $discountType === 'percent'
            ? (int) round($subTotal * max(0, min(100, $discountValue)) / 100, 0, PHP_ROUND_HALF_UP)
            : max(0, min($subTotal, $discountValue));

        $dpp = max(0, $subTotal - $discountAmount);
        $ppnAmount = $ppnActive
            ? (int) round($dpp * $ppnRate / 100, 0, PHP_ROUND_HALF_UP)
            : 0;

        return [
            'sub_total' => $subTotal,
            'discount_amount' => $discountAmount,
            'dpp' => $dpp,
            'ppn_amount' => $ppnAmount,
            'total' => $dpp + $ppnAmount,
            'line_subtotals' => $lineSubTotals,
        ];
    }

    /**
     * @param  array<int, array{item_id?: int|null, unit_price?: int|float|null}>  $items
     * @return array<int, string>
     */
    public function belowCostWarnings(array $items): array
    {
        $itemIds = collect($items)->pluck('item_id')->filter()->unique()->values();
        if ($itemIds->isEmpty()) {
            return [];
        }

        $models = Item::whereIn('id', $itemIds)->get()->keyBy('id');
        $warnings = [];

        foreach ($items as $row) {
            $item = $models->get($row['item_id'] ?? null);
            $price = (int) ($row['unit_price'] ?? 0);
            if ($item && $item->cost_price > 0 && $price < $item->cost_price) {
                $warnings[] = "{$item->code} ({$item->name}): harga jual Rp ".number_format($price, 0, ',', '.')
                    .' di bawah modal Rp '.number_format($item->cost_price, 0, ',', '.');
            }
        }

        return $warnings;
    }
}
