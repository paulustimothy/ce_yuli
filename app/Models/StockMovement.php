<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovement extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new DomainException('Ledger pergerakan stok tidak boleh dihapus.');
        });
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_cost' => 'integer',
            'movement_date' => 'date',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourcePartyName(): ?string
    {
        $source = $this->source;

        if ($source instanceof Invoice || $source instanceof DeliveryNote) {
            return $source->customer_name ?: null;
        }

        if ($source instanceof StockIn) {
            return $source->supplier?->name ?: null;
        }

        return null;
    }

    public function referenceLabel(): string
    {
        $party = $this->sourcePartyName();
        $notes = trim((string) $this->notes);

        if ($party !== null && $notes !== '') {
            return str_starts_with($notes, $party) ? $notes : "{$party} — {$notes}";
        }

        if ($party !== null) {
            return $party;
        }

        return $notes !== '' ? $notes : '-';
    }
}
