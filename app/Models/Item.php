<?php

namespace App\Models;

use App\Helpers\FormatHelper;
use App\Support\DashboardCache;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saved(fn () => DashboardCache::forget());
        static::deleted(fn () => DashboardCache::forget());
    }

    protected function casts(): array
    {
        return [
            'cost_price' => 'integer',
            'sell_price' => 'integer',
            'min_stock' => 'float',
            'current_stock' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function stockInItems(): HasMany
    {
        return $this->hasMany(StockInItem::class);
    }

    public function stockAdjustments(): HasMany
    {
        return $this->hasMany(StockAdjustment::class);
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function deliveryNoteItems(): HasMany
    {
        return $this->hasMany(DeliveryNoteItem::class);
    }

    public function quotationItems(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('min_stock', '>', 0)
            ->whereColumn('current_stock', '<=', 'min_stock');
    }

    public function isLowStock(): bool
    {
        return $this->min_stock > 0 && $this->current_stock <= $this->min_stock;
    }

    public function hasTransactions(): bool
    {
        return $this->stockMovements()->exists()
            || $this->stockInItems()->exists()
            || $this->stockAdjustments()->exists()
            || $this->quotationItems()->exists()
            || $this->deliveryNoteItems()->exists()
            || $this->invoiceItems()->exists();
    }

    public static function selectField(bool $withStock = false, bool $withPrice = false): Select
    {
        return Select::make('item_id')
            ->label('Item')
            ->searchable()
            ->searchDebounce(300)
            ->getSearchResultsUsing(fn (string $search): array => self::searchSelectOptions($search, $withStock, withPrice: $withPrice))
            ->getOptionLabelUsing(fn ($value): ?string => self::selectOptionLabel($value, $withStock, $withPrice))
            ->required();
    }

    /**
     * @return array<int, string>
     */
    public static function searchSelectOptions(string $search, bool $withStock = false, bool $onlyActive = true, bool $withPrice = false): array
    {
        $term = trim($search);

        return static::query()
            ->when($onlyActive, fn (Builder $query): Builder => $query->where('is_active', true))
            ->when($term !== '', function (Builder $query) use ($term): void {
                $like = '%'.$term.'%';
                $query->where(function (Builder $q) use ($like): void {
                    $q->where('code', 'like', $like)
                        ->orWhere('alt_code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('vehicle_model', 'like', $like);
                });
            })
            ->orderBy('code')
            ->limit(50)
            ->get(['id', 'code', 'name', 'unit', 'current_stock', 'sell_price'])
            ->mapWithKeys(fn (self $item): array => [$item->id => $item->formatSelectLabel($withStock, $withPrice)])
            ->all();
    }

    public static function selectOptionLabel(int|string|null $value, bool $withStock = false, bool $withPrice = false): ?string
    {
        if (! $value) {
            return null;
        }

        $item = static::query()->find($value, ['id', 'code', 'name', 'unit', 'current_stock', 'sell_price']);

        return $item?->formatSelectLabel($withStock, $withPrice);
    }

    public function formatSelectLabel(bool $withStock = false, bool $withPrice = false): string
    {
        $parts = [$withStock
            ? 'Stok: '.FormatHelper::qty($this->current_stock).' '.$this->unit
            : $this->unit];

        if ($withPrice) {
            $parts[] = FormatHelper::rupiah((int) $this->sell_price);
        }

        return "{$this->code} — {$this->name} (".implode(' · ', $parts).')';
    }
}
