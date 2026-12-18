<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryNote extends Model
{
    use HasDocumentLifecycle;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'doc_year' => 'integer',
            'date' => 'date',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryNoteItem::class);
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

    public function activeInvoice(): ?Invoice
    {
        return $this->invoices()->where('status', '!=', 'void')->first();
    }

    public function hasActiveInvoice(): bool
    {
        $preloaded = $this->getAttribute('has_active_invoice');

        if ($preloaded !== null) {
            return (bool) $preloaded;
        }

        return $this->activeInvoice() !== null;
    }
}
