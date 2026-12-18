<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use HasDocumentLifecycle;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'doc_year' => 'integer',
            'date' => 'date',
            'due_date' => 'date',
            'sub_total' => 'integer',
            'discount_value' => 'integer',
            'discount_amount' => 'integer',
            'dpp' => 'integer',
            'ppn_active' => 'boolean',
            'ppn_rate' => 'float',
            'ppn_amount' => 'integer',
            'total' => 'integer',
            'paid_amount' => 'integer',
            'show_stamp_duty' => 'boolean',
            'stamp_duty_override' => 'boolean',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deliveryNote(): BelongsTo
    {
        return $this->belongsTo(DeliveryNote::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function remainingAmount(): int
    {
        return max(0, $this->total - $this->paid_amount);
    }

    public function isOverdue(): bool
    {
        return $this->status === 'terbit'
            && $this->payment_type === 'credit'
            && $this->payment_status !== 'lunas'
            && $this->due_date !== null
            && $this->due_date->lt(today());
    }

    public function effectiveShowStampDuty(?int $threshold = null): bool
    {
        if ($this->stamp_duty_override !== null) {
            return (bool) $this->stamp_duty_override;
        }

        $threshold ??= Setting::current()->stamp_duty_threshold;

        return $this->total > $threshold;
    }
}
