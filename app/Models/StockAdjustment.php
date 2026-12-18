<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockAdjustment extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new DomainException('Riwayat penyesuaian stok tidak boleh dihapus.');
        });
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'quantity' => 'float',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
