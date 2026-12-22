<?php

namespace App\Services;

use App\Models\DocumentCounter;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class DocumentNumberService
{
    public function generate(string $type, ?int $year = null): string
    {
        $year ??= (int) now()->format('Y');
        $setting = Setting::current();

        [$prefix, $digits, $startNumber] = match ($type) {
            'invoice' => [$setting->invoice_prefix ?? '', $setting->invoice_digits ?: 5, $setting->invoice_start_number ?: 1],
            'delivery_note' => [$setting->delivery_note_prefix ?? 'SJ-', $setting->delivery_note_digits ?: 5, $setting->delivery_note_start_number ?: 1],
            'quotation' => [$setting->quotation_prefix ?? 'PN-', $setting->quotation_digits ?: 5, $setting->quotation_start_number ?: 1],
            'stock_in' => [$setting->stock_in_prefix ?? 'SM-', $setting->stock_in_digits ?: 5, $setting->stock_in_start_number ?: 1],
            'receipt' => ['TT-', 5, 1],
            default => throw new \InvalidArgumentException("Jenis dokumen tidak dikenal: {$type}"),
        };

        $next = DB::transaction(function () use ($type, $year, $startNumber): int {
            $hasPreviousYear = DocumentCounter::where('type', $type)
                ->where('year', '<', $year)
                ->exists();
            $initialLast = ($hasPreviousYear ? 1 : max(1, $startNumber)) - 1;

            DB::table('document_counters')->upsert(
                [
                    'type' => $type,
                    'year' => $year,
                    'last_number' => $initialLast,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                ['type', 'year'],
                ['updated_at'],
            );

            $counter = DocumentCounter::where('type', $type)
                ->where('year', $year)
                ->lockForUpdate()
                ->firstOrFail();

            $counter->last_number++;
            $counter->save();

            return $counter->last_number;
        });

        return $prefix.str_pad((string) $next, $digits, '0', STR_PAD_LEFT);
    }
}
