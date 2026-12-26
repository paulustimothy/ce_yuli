<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quotation extends Model
{
    use HasDocumentLifecycle;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'doc_year' => 'integer',
            'date' => 'date',
            'valid_until' => 'date',
            'sub_total' => 'integer',
            'discount_value' => 'integer',
            'discount_amount' => 'integer',
            'dpp' => 'integer',
            'ppn_active' => 'boolean',
            'ppn_rate' => 'float',
            'ppn_amount' => 'integer',
            'total' => 'integer',
            'issued_at' => 'datetime',
            'revised_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function deliveryNotes(): HasMany
    {
        return $this->hasMany(DeliveryNote::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function hasActiveConversion(): bool
    {
        $hasDn = $this->getAttribute('has_active_delivery_note');
        $hasInv = $this->getAttribute('has_active_invoice');

        if ($hasDn !== null && $hasInv !== null) {
            return (bool) $hasDn || (bool) $hasInv;
        }

        return $this->deliveryNotes()->where('status', '!=', 'void')->exists()
            || $this->invoices()->where('status', '!=', 'void')->exists();
    }

    public function getEffectiveStatusAttribute(): string
    {
        if (in_array($this->status, ['terbit', 'disetujui'], true) && $this->valid_until && $this->valid_until->lt(today())) {
            return 'kedaluwarsa';
        }

        return $this->status;
    }
}
