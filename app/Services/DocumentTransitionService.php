<?php

namespace App\Services;

use App\Helpers\FormatHelper;
use App\Models\ActivityLog;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\StockInItem;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DocumentTransitionService
{
    public function __construct(
        private readonly DocumentNumberService $numberService,
        private readonly StockService $stockService,
        private readonly InvoiceCalculatorService $calculator,
    ) {}

    public function issueStockIn(StockIn $stockIn): StockIn
    {
        return DB::transaction(function () use ($stockIn): StockIn {
            $doc = StockIn::with(['items', 'supplier'])->whereKey($stockIn->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'draft') {
                throw new DomainException('Hanya Stok Masuk berstatus Draft yang dapat diterbitkan.');
            }
            if ($doc->items->isEmpty()) {
                throw new DomainException('Stok Masuk harus memiliki minimal 1 barang.');
            }
            $this->ensurePositiveQuantities($doc->items);

            $year = (int) $doc->date->format('Y');
            $doc->doc_year = $year;
            $doc->number = $this->numberService->generate('stock_in', $year);
            $doc->status = 'terbit';
            $doc->issued_at = now();
            $doc->save();

            $lockedItems = $this->lockItemsInOrder($doc->items);
            $supplierPrefix = $doc->supplier?->name ? "{$doc->supplier->name} — " : '';

            foreach ($doc->items->sortBy('item_id') as $line) {
                $item = $lockedItems->get($line->item_id);
                $oldCost = (int) $item->cost_price;
                $line->update(['previous_cost_price' => $oldCost]);

                $this->stockService->adjust(
                    $item,
                    (float) $line->quantity,
                    'masuk',
                    $doc->date->toDateString(),
                    $doc,
                    "{$supplierPrefix}Stok Masuk {$doc->number}",
                    (int) $line->cost_price,
                );

                if ($oldCost !== (int) $line->cost_price) {
                    $item->update(['cost_price' => (int) $line->cost_price]);
                    ActivityLog::record(
                        'ubah_modal',
                        "Modal {$item->code} ({$item->name}) berubah dari ".FormatHelper::rupiah($oldCost)
                        .' ke '.FormatHelper::rupiah($line->cost_price)." lewat Stok Masuk {$doc->number}",
                        $item,
                        ['old_cost' => $oldCost, 'new_cost' => (int) $line->cost_price],
                    );
                }
            }

            ActivityLog::record('terbit', "Menerbitkan Stok Masuk {$doc->number}", $doc);

            return $stockIn->refresh()->load('items.item');
        });
    }

    public function voidStockIn(StockIn $stockIn, string $reason): StockIn
    {
        if (trim($reason) === '') {
            throw new DomainException('Alasan pembatalan wajib diisi.');
        }

        return DB::transaction(function () use ($stockIn, $reason): StockIn {
            $doc = StockIn::with(['items', 'supplier'])->whereKey($stockIn->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'terbit') {
                throw new DomainException('Hanya Stok Masuk berstatus Terbit yang dapat dibatalkan.');
            }

            $lockedItems = $this->lockItemsInOrder($doc->items);
            $supplierPrefix = $doc->supplier?->name ? "{$doc->supplier->name} — " : '';

            foreach ($doc->items->sortBy('item_id') as $line) {
                $item = $lockedItems->get($line->item_id);

                $this->stockService->adjust(
                    $item,
                    -(float) $line->quantity,
                    'void',
                    now()->toDateString(),
                    $doc,
                    "{$supplierPrefix}Pembatalan Stok Masuk {$doc->number}: {$reason}",
                    (int) $line->cost_price,
                    false,
                );
            }

            foreach ($doc->items->groupBy('item_id') as $itemId => $lines) {
                $item = $lockedItems->get($itemId)->fresh();
                $firstLine = $lines->sortBy('id')->first();
                $lastLine = $lines->sortBy('id')->last();
                $previousCost = $firstLine->previous_cost_price;

                if ($previousCost === null || (int) $item->cost_price !== (int) $lastLine->cost_price || (int) $item->cost_price === (int) $previousCost) {
                    continue;
                }

                $hasNewerStockIn = StockInItem::query()
                    ->where('item_id', $itemId)
                    ->whereHas('stockIn', function ($query) use ($doc): void {
                        $query->where('status', 'terbit')
                            ->where('id', '!=', $doc->id)
                            ->where(function ($q) use ($doc): void {
                                $q->where('issued_at', '>', $doc->issued_at)
                                    ->orWhere(function ($tie) use ($doc): void {
                                        $tie->where('issued_at', $doc->issued_at)->where('id', '>', $doc->id);
                                    });
                            });
                    })
                    ->exists();

                if (! $hasNewerStockIn) {
                    $oldCost = (int) $item->cost_price;
                    $item->update(['cost_price' => (int) $previousCost]);
                    ActivityLog::record(
                        'ubah_modal',
                        "Modal {$item->code} ({$item->name}) dikembalikan dari ".FormatHelper::rupiah($oldCost)
                        .' ke '.FormatHelper::rupiah($previousCost)." karena pembatalan Stok Masuk {$doc->number}",
                        $item,
                        ['old_cost' => $oldCost, 'new_cost' => (int) $previousCost],
                    );
                }
            }

            $doc->update([
                'status' => 'void',
                'void_reason' => trim($reason),
                'voided_at' => now(),
            ]);

            ActivityLog::record('void', "Membatalkan Stok Masuk {$doc->number}. Alasan: {$reason}", $doc);

            return $stockIn->refresh();
        });
    }

    public function issueQuotation(Quotation $quotation): Quotation
    {
        return DB::transaction(function () use ($quotation): Quotation {
            $doc = Quotation::with('items')->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'draft') {
                throw new DomainException('Hanya Penawaran berstatus Draft yang dapat diterbitkan.');
            }
            if ($doc->items->isEmpty()) {
                throw new DomainException('Penawaran harus memiliki minimal 1 barang.');
            }
            $this->ensurePositiveQuantities($doc->items);

            $totals = $this->calculator->calculateTotals(
                $doc->items->map(fn ($i) => ['quantity' => $i->quantity, 'unit_price' => $i->unit_price])->all(),
                $doc->discount_type,
                $doc->discount_value,
                $doc->ppn_active,
                (float) $doc->ppn_rate,
            );

            foreach ($doc->items->values() as $idx => $line) {
                $line->update(['sub_total' => $totals['line_subtotals'][$idx]]);
            }

            $year = (int) $doc->date->format('Y');
            $doc->update([
                'doc_year' => $year,
                'number' => $this->numberService->generate('quotation', $year),
                'sub_total' => $totals['sub_total'],
                'discount_amount' => $totals['discount_amount'],
                'dpp' => $totals['dpp'],
                'ppn_amount' => $totals['ppn_amount'],
                'total' => $totals['total'],
                'status' => 'terbit',
                'issued_at' => now(),
            ]);

            ActivityLog::record('terbit', "Menerbitkan Surat Penawaran {$doc->number}", $doc);

            return $quotation->refresh()->load('items');
        });
    }

    public function voidQuotation(Quotation $quotation, string $reason): Quotation
    {
        if (trim($reason) === '') {
            throw new DomainException('Alasan pembatalan wajib diisi.');
        }

        return DB::transaction(function () use ($quotation, $reason): Quotation {
            $doc = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            if (in_array($doc->status, ['draft', 'void'], true)) {
                throw new DomainException('Penawaran berstatus Draft atau sudah Dibatalkan tidak dapat dibatalkan.');
            }

            if ($doc->hasActiveConversion()) {
                throw new DomainException('Penawaran masih terhubung ke Surat Jalan atau Faktur aktif.');
            }

            $doc->update([
                'status' => 'void',
                'void_reason' => trim($reason),
                'voided_at' => now(),
            ]);

            ActivityLog::record('void', "Membatalkan Surat Penawaran {$doc->number}. Alasan: {$reason}", $doc);

            return $quotation->refresh();
        });
    }

    public function approveQuotation(Quotation $quotation): Quotation
    {
        return $this->updateQuotationDecision($quotation, 'disetujui', 'approve', 'Menandai Penawaran disetujui');
    }

    public function rejectQuotation(Quotation $quotation): Quotation
    {
        return $this->updateQuotationDecision($quotation, 'ditolak', 'reject', 'Menandai Penawaran ditolak');
    }

    private function updateQuotationDecision(Quotation $quotation, string $targetStatus, string $logAction, string $descriptionPrefix): Quotation
    {
        return DB::transaction(function () use ($quotation, $targetStatus, $logAction, $descriptionPrefix): Quotation {
            $doc = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();

            if ($doc->effective_status !== 'terbit') {
                throw new DomainException('Hanya Penawaran berstatus Terbit dan belum kedaluwarsa yang dapat diubah keputusannya.');
            }

            if ($targetStatus === 'ditolak' && $doc->hasActiveConversion()) {
                throw new DomainException("Penawaran {$doc->number} sudah terhubung ke Surat Jalan atau Faktur aktif.");
            }

            $doc->update(['status' => $targetStatus]);

            ActivityLog::record($logAction, "{$descriptionPrefix}: {$doc->number}", $doc, [
                'from_status' => 'terbit',
                'to_status' => $targetStatus,
            ]);

            return $quotation->refresh();
        });
    }

    public function issueDeliveryNote(DeliveryNote $deliveryNote): DeliveryNote
    {
        return DB::transaction(function () use ($deliveryNote): DeliveryNote {
            $doc = DeliveryNote::with('items')->whereKey($deliveryNote->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'draft') {
                throw new DomainException('Hanya Surat Jalan berstatus Draft yang dapat diterbitkan.');
            }
            if ($doc->items->isEmpty()) {
                throw new DomainException('Surat Jalan harus memiliki minimal 1 barang.');
            }
            $this->ensurePositiveQuantities($doc->items);

            $year = (int) $doc->date->format('Y');
            $doc->doc_year = $year;
            $doc->number = $this->numberService->generate('delivery_note', $year);
            $doc->status = 'terbit';
            $doc->issued_at = now();
            $doc->save();

            $lockedItems = $this->lockItemsInOrder($doc->items);

            foreach ($doc->items->sortBy('item_id') as $line) {
                $this->stockService->adjust(
                    $lockedItems->get($line->item_id),
                    -(float) $line->quantity,
                    'keluar',
                    $doc->date->toDateString(),
                    $doc,
                    "{$doc->customer_name} — Surat Jalan {$doc->number}",
                );
            }

            ActivityLog::record('terbit', "Menerbitkan Surat Jalan {$doc->number}", $doc);

            return $deliveryNote->refresh()->load('items.item');
        });
    }

    public function voidDeliveryNote(DeliveryNote $deliveryNote, string $reason): DeliveryNote
    {
        if (trim($reason) === '') {
            throw new DomainException('Alasan pembatalan wajib diisi.');
        }

        return DB::transaction(function () use ($deliveryNote, $reason): DeliveryNote {
            $doc = DeliveryNote::with('items')->whereKey($deliveryNote->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'terbit') {
                throw new DomainException('Hanya Surat Jalan berstatus Terbit yang dapat dibatalkan.');
            }

            if ($doc->activeInvoice() !== null) {
                throw new DomainException('Surat Jalan yang sudah memiliki Faktur aktif tidak dapat dibatalkan sebelum Fakturnya dibatalkan.');
            }

            $lockedItems = $this->lockItemsInOrder($doc->items);

            foreach ($doc->items->sortBy('item_id') as $line) {
                $this->stockService->adjust(
                    $lockedItems->get($line->item_id),
                    (float) $line->quantity,
                    'void',
                    now()->toDateString(),
                    $doc,
                    "{$doc->customer_name} — Pembatalan Surat Jalan {$doc->number}: {$reason}",
                );
            }

            $doc->update([
                'status' => 'void',
                'void_reason' => trim($reason),
                'voided_at' => now(),
            ]);

            ActivityLog::record('void', "Membatalkan Surat Jalan {$doc->number}. Alasan: {$reason}", $doc);

            return $deliveryNote->refresh();
        });
    }

    public function issueInvoice(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $doc = Invoice::with('items')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'draft') {
                throw new DomainException('Hanya Faktur berstatus Draft yang dapat diterbitkan.');
            }
            if ($doc->items->isEmpty()) {
                throw new DomainException('Faktur harus memiliki minimal 1 barang.');
            }
            $this->ensurePositiveQuantities($doc->items);

            if ($doc->delivery_note_id) {
                $dn = DeliveryNote::with('items')->whereKey($doc->delivery_note_id)->lockForUpdate()->firstOrFail();
                if ($dn->status !== 'terbit') {
                    throw new DomainException('Surat Jalan sumber harus berstatus Terbit.');
                }
                $existingActive = Invoice::where('delivery_note_id', $dn->id)
                    ->where('id', '!=', $doc->id)
                    ->where('status', '!=', 'void')
                    ->exists();
                if ($existingActive) {
                    throw new DomainException("Surat Jalan {$dn->number} sudah memiliki Faktur aktif.");
                }

                $dnLines = $this->normalizedLineSignature($dn->items);
                $invLines = $this->normalizedLineSignature($doc->items);
                if ($dnLines !== $invLines) {
                    throw new DomainException("Item dan jumlah baris pada Faktur harus sama persis dengan Surat Jalan {$dn->number}.");
                }
            }

            $totals = $this->calculator->calculateTotals(
                $doc->items->map(fn ($i) => ['quantity' => $i->quantity, 'unit_price' => $i->unit_price])->all(),
                $doc->discount_type,
                $doc->discount_value,
                $doc->ppn_active,
                (float) $doc->ppn_rate,
            );

            $lockedItems = $this->lockItemsInOrder($doc->items);

            $year = (int) $doc->date->format('Y');
            $doc->doc_year = $year;
            $doc->number = $this->numberService->generate('invoice', $year);
            $doc->sub_total = $totals['sub_total'];
            $doc->discount_amount = $totals['discount_amount'];
            $doc->dpp = $totals['dpp'];
            $doc->ppn_amount = $totals['ppn_amount'];
            $doc->total = $totals['total'];
            $doc->show_stamp_duty = $doc->effectiveShowStampDuty();
            $doc->status = 'terbit';
            $doc->issued_at = now();
            if ($doc->total === 0) {
                $doc->payment_status = 'lunas';
            }
            $doc->save();

            foreach ($doc->items->values() as $idx => $line) {
                $item = $lockedItems->get($line->item_id);
                $line->update([
                    'sub_total' => $totals['line_subtotals'][$idx],
                    'cost_price_snapshot' => (int) $item->cost_price,
                ]);
            }

            // Aturan 6.2: stok keluar tepat satu kali (jika tidak berasal dari Surat Jalan)
            if (! $doc->delivery_note_id) {
                foreach ($doc->items->sortBy('item_id') as $line) {
                    $this->stockService->adjust(
                        $lockedItems->get($line->item_id),
                        -(float) $line->quantity,
                        'keluar',
                        $doc->date->toDateString(),
                        $doc,
                        "{$doc->customer_name} — Faktur {$doc->number}",
                    );
                }
            }

            ActivityLog::record('terbit', "Menerbitkan Faktur {$doc->number}", $doc);

            return $invoice->refresh()->load(['items.item', 'payments']);
        });
    }

    public function voidInvoice(Invoice $invoice, string $reason): Invoice
    {
        if (trim($reason) === '') {
            throw new DomainException('Alasan pembatalan wajib diisi.');
        }

        return DB::transaction(function () use ($invoice, $reason): Invoice {
            $doc = Invoice::with('items')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'terbit') {
                throw new DomainException('Hanya Faktur berstatus Terbit yang dapat dibatalkan.');
            }

            if ($doc->payments()->where('is_void', false)->exists()) {
                throw new DomainException('Faktur yang sudah ada pembayaran tidak bisa dibatalkan sebelum pembayarannya dibatalkan.');
            }

            if (! $doc->delivery_note_id) {
                $lockedItems = $this->lockItemsInOrder($doc->items);

                foreach ($doc->items->sortBy('item_id') as $line) {
                    $this->stockService->adjust(
                        $lockedItems->get($line->item_id),
                        (float) $line->quantity,
                        'void',
                        now()->toDateString(),
                        $doc,
                        "{$doc->customer_name} — Pembatalan Faktur {$doc->number}: {$reason}",
                    );
                }
            }

            $doc->update([
                'status' => 'void',
                'void_reason' => trim($reason),
                'voided_at' => now(),
            ]);

            ActivityLog::record('void', "Membatalkan Faktur {$doc->number}. Alasan: {$reason}", $doc);

            return $invoice->refresh();
        });
    }

    public function convertQuotationToDeliveryNote(Quotation $quotation): DeliveryNote
    {
        return DB::transaction(function () use ($quotation): DeliveryNote {
            $doc = Quotation::with('items')->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            $this->ensureQuotationConvertible($doc, 'Surat Jalan');

            $dn = DeliveryNote::create([
                'date' => today(),
                'customer_id' => $doc->customer_id,
                'customer_name' => $doc->customer_name,
                'shipping_address' => $doc->customer_address,
                'quotation_id' => $doc->id,
                'reference_no' => $doc->number,
                'signer_name' => $doc->signer_name ?? Setting::current()->signer_name,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($doc->items as $line) {
                $dn->items()->create([
                    'item_id' => $line->item_id,
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'item_alt_code' => $line->item_alt_code,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                ]);
            }

            ActivityLog::record('convert', "Convert Penawaran {$doc->number} ke Surat Jalan Draft #{$dn->id}", $dn);

            return $dn;
        });
    }

    public function convertQuotationToInvoice(Quotation $quotation): Invoice
    {
        return DB::transaction(function () use ($quotation): Invoice {
            $doc = Quotation::with('items')->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            $this->ensureQuotationConvertible($doc, 'Faktur');

            $setting = Setting::current();

            $invoice = Invoice::create([
                'date' => today(),
                'customer_id' => $doc->customer_id,
                'customer_name' => $doc->customer_name,
                'customer_address' => $doc->customer_address,
                'quotation_id' => $doc->id,
                'po_no' => $doc->number,
                'payment_type' => $doc->payment_type,
                'due_date' => $doc->payment_type === 'credit'
                    ? today()->addDays($setting->default_credit_days)
                    : null,
                'sub_total' => $doc->sub_total,
                'discount_type' => $doc->discount_type,
                'discount_value' => $doc->discount_value,
                'discount_amount' => $doc->discount_amount,
                'dpp' => $doc->dpp,
                'ppn_active' => $doc->ppn_active,
                'ppn_rate' => $doc->ppn_rate,
                'ppn_amount' => $doc->ppn_amount,
                'total' => $doc->total,
                'signer_name' => $doc->signer_name ?? $setting->signer_name,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($doc->items as $line) {
                $invoice->items()->create([
                    'item_id' => $line->item_id,
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'item_alt_code' => $line->item_alt_code,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unit_price,
                    'cost_price_snapshot' => 0,
                    'sub_total' => $line->sub_total,
                ]);
            }

            ActivityLog::record('convert', "Convert Penawaran {$doc->number} ke Faktur Draft #{$invoice->id}", $invoice);

            return $invoice;
        });
    }

    public function convertDeliveryNoteToInvoice(DeliveryNote $deliveryNote): Invoice
    {
        return DB::transaction(function () use ($deliveryNote): Invoice {
            $doc = DeliveryNote::with(['items.item', 'quotation.items'])
                ->whereKey($deliveryNote->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($doc->status !== 'terbit') {
                throw new DomainException('Hanya Surat Jalan berstatus Terbit yang dapat di-convert ke Faktur.');
            }
            if ($doc->activeInvoice() !== null) {
                throw new DomainException("Surat Jalan {$doc->number} sudah memiliki Faktur aktif.");
            }

            $setting = Setting::current();
            $quotation = $doc->quotation;
            $quotationItemsByItemId = $quotation ? $quotation->items->keyBy('item_id') : collect();

            $paymentType = $quotation?->payment_type ?? 'cash';
            $ppnActive = $quotation ? (bool) $quotation->ppn_active : true;
            $ppnRate = $quotation ? (float) $quotation->ppn_rate : (float) $setting->ppn_rate;
            $discountType = $quotation?->discount_type ?? 'nominal';
            $discountValue = $quotation?->discount_value ?? 0;

            $linePayloads = [];
            foreach ($doc->items as $dnItem) {
                $qItem = $quotationItemsByItemId->get($dnItem->item_id);
                $unitPrice = $qItem ? (int) $qItem->unit_price : (int) $dnItem->item->sell_price;
                $linePayloads[] = [
                    'dn_item' => $dnItem,
                    'quantity' => (float) $dnItem->quantity,
                    'unit_price' => $unitPrice,
                ];
            }

            $totals = $this->calculator->calculateTotals(
                $linePayloads,
                $discountType,
                $discountValue,
                $ppnActive,
                $ppnRate,
            );

            $invoice = Invoice::create([
                'date' => today(),
                'customer_id' => $doc->customer_id,
                'customer_name' => $doc->customer_name,
                'customer_address' => $doc->shipping_address,
                'delivery_note_id' => $doc->id,
                'quotation_id' => $quotation?->id,
                'delivery_note_no' => $doc->number,
                'po_no' => $doc->reference_no,
                'payment_type' => $paymentType,
                'due_date' => $paymentType === 'credit'
                    ? today()->addDays($setting->default_credit_days)
                    : null,
                'sub_total' => $totals['sub_total'],
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $totals['discount_amount'],
                'dpp' => $totals['dpp'],
                'ppn_active' => $ppnActive,
                'ppn_rate' => $ppnRate,
                'ppn_amount' => $totals['ppn_amount'],
                'total' => $totals['total'],
                'signer_name' => $doc->signer_name ?? $setting->signer_name,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($linePayloads as $idx => $row) {
                $dnItem = $row['dn_item'];
                $invoice->items()->create([
                    'item_id' => $dnItem->item_id,
                    'item_code' => $dnItem->item_code,
                    'item_name' => $dnItem->item_name,
                    'item_alt_code' => $dnItem->item_alt_code,
                    'unit' => $dnItem->unit,
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['unit_price'],
                    'cost_price_snapshot' => 0,
                    'sub_total' => $totals['line_subtotals'][$idx],
                ]);
            }

            ActivityLog::record('convert', "Convert Surat Jalan {$doc->number} ke Faktur Draft #{$invoice->id}", $invoice);

            return $invoice;
        });
    }

    public function copyQuotationAsDraft(Quotation $quotation): Quotation
    {
        return DB::transaction(function () use ($quotation): Quotation {
            $doc = Quotation::with('items')->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'void') {
                throw new DomainException('Hanya Penawaran berstatus Dibatalkan yang dapat disalin sebagai Draft.');
            }

            $validDays = ($doc->date && $doc->valid_until)
                ? max(0, (int) $doc->date->diffInDays($doc->valid_until, false))
                : 14;

            $totals = $this->calculator->calculateTotals(
                $doc->items->map(fn ($i) => ['quantity' => $i->quantity, 'unit_price' => $i->unit_price])->all(),
                $doc->discount_type,
                $doc->discount_value,
                $doc->ppn_active,
                (float) $doc->ppn_rate,
            );

            $draft = Quotation::create([
                'doc_year' => (int) today()->format('Y'),
                'date' => today(),
                'valid_until' => today()->addDays($validDays),
                'customer_id' => $doc->customer_id,
                'customer_name' => $doc->customer_name,
                'customer_address' => $doc->customer_address,
                'subject' => $doc->subject,
                'payment_type' => $doc->payment_type,
                'sub_total' => $totals['sub_total'],
                'discount_type' => $doc->discount_type,
                'discount_value' => $doc->discount_value,
                'discount_amount' => $totals['discount_amount'],
                'dpp' => $totals['dpp'],
                'ppn_active' => $doc->ppn_active,
                'ppn_rate' => $doc->ppn_rate,
                'ppn_amount' => $totals['ppn_amount'],
                'total' => $totals['total'],
                'terms' => $doc->terms,
                'signer_name' => $doc->signer_name,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($doc->items->values() as $idx => $line) {
                $draft->items()->create([
                    'item_id' => $line->item_id,
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'item_alt_code' => $line->item_alt_code,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unit_price,
                    'sub_total' => $totals['line_subtotals'][$idx],
                ]);
            }

            ActivityLog::record('salin_draft', "Menyalin Penawaran {$doc->number} sebagai Draft #{$draft->id}", $draft, [
                'source_id' => $doc->id,
                'source_number' => $doc->number,
            ]);

            return $draft->load('items');
        });
    }

    public function copyDeliveryNoteAsDraft(DeliveryNote $deliveryNote): DeliveryNote
    {
        return DB::transaction(function () use ($deliveryNote): DeliveryNote {
            $doc = DeliveryNote::with('items')->whereKey($deliveryNote->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'void') {
                throw new DomainException('Hanya Surat Jalan berstatus Dibatalkan yang dapat disalin sebagai Draft.');
            }

            $quotationId = $this->reusableQuotationId($doc->quotation_id);

            $draft = DeliveryNote::create([
                'doc_year' => (int) today()->format('Y'),
                'date' => today(),
                'customer_id' => $doc->customer_id,
                'customer_name' => $doc->customer_name,
                'shipping_address' => $doc->shipping_address,
                'quotation_id' => $quotationId,
                'reference_no' => $doc->reference_no,
                'driver_name' => $doc->driver_name,
                'vehicle_number' => $doc->vehicle_number,
                'signer_name' => $doc->signer_name,
                'notes' => $doc->notes,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($doc->items as $line) {
                $draft->items()->create([
                    'item_id' => $line->item_id,
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'item_alt_code' => $line->item_alt_code,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                ]);
            }

            ActivityLog::record('salin_draft', "Menyalin Surat Jalan {$doc->number} sebagai Draft #{$draft->id}", $draft, [
                'source_id' => $doc->id,
                'source_number' => $doc->number,
            ]);

            return $draft->load('items');
        });
    }

    public function copyInvoiceAsDraft(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $doc = Invoice::with('items')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'void') {
                throw new DomainException('Hanya Faktur berstatus Dibatalkan yang dapat disalin sebagai Draft.');
            }

            $deliveryNote = null;
            if ($doc->delivery_note_id) {
                $candidateDn = DeliveryNote::whereKey($doc->delivery_note_id)->lockForUpdate()->first();
                if ($candidateDn && $candidateDn->status === 'terbit' && $candidateDn->activeInvoice() === null) {
                    $deliveryNote = $candidateDn;
                }
            }

            $quotationId = $deliveryNote
                ? $doc->quotation_id
                : $this->reusableQuotationId($doc->quotation_id);

            $totals = $this->calculator->calculateTotals(
                $doc->items->map(fn ($i) => ['quantity' => $i->quantity, 'unit_price' => $i->unit_price])->all(),
                $doc->discount_type,
                $doc->discount_value,
                $doc->ppn_active,
                (float) $doc->ppn_rate,
            );

            $draft = Invoice::create([
                'doc_year' => (int) today()->format('Y'),
                'date' => today(),
                'customer_id' => $doc->customer_id,
                'customer_name' => $doc->customer_name,
                'customer_address' => $doc->customer_address,
                'delivery_note_id' => $deliveryNote?->id,
                'quotation_id' => $quotationId,
                'delivery_note_no' => $deliveryNote?->number,
                'po_no' => $doc->po_no,
                'payment_type' => $doc->payment_type,
                'due_date' => $doc->payment_type === 'credit'
                    ? today()->addDays(Setting::current()->default_credit_days)
                    : null,
                'sub_total' => $totals['sub_total'],
                'discount_type' => $doc->discount_type,
                'discount_value' => $doc->discount_value,
                'discount_amount' => $totals['discount_amount'],
                'dpp' => $totals['dpp'],
                'ppn_active' => $doc->ppn_active,
                'ppn_rate' => $doc->ppn_rate,
                'ppn_amount' => $totals['ppn_amount'],
                'total' => $totals['total'],
                'paid_amount' => 0,
                'payment_status' => 'belum_lunas',
                'show_stamp_duty' => false,
                'stamp_duty_override' => $doc->stamp_duty_override,
                'signer_name' => $doc->signer_name,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($doc->items->values() as $idx => $line) {
                $draft->items()->create([
                    'item_id' => $line->item_id,
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'item_alt_code' => $line->item_alt_code,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unit_price,
                    'cost_price_snapshot' => 0,
                    'sub_total' => $totals['line_subtotals'][$idx],
                ]);
            }

            ActivityLog::record('salin_draft', "Menyalin Faktur {$doc->number} sebagai Draft #{$draft->id}", $draft, [
                'source_id' => $doc->id,
                'source_number' => $doc->number,
                'kept_delivery_note_id' => $deliveryNote?->id,
            ]);

            return $draft->load('items');
        });
    }

    public function copyStockInAsDraft(StockIn $stockIn): StockIn
    {
        return DB::transaction(function () use ($stockIn): StockIn {
            $doc = StockIn::with('items')->whereKey($stockIn->id)->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'void') {
                throw new DomainException('Hanya Stok Masuk berstatus Dibatalkan yang dapat disalin sebagai Draft.');
            }

            $draft = StockIn::create([
                'doc_year' => (int) today()->format('Y'),
                'date' => today(),
                'supplier_id' => $doc->supplier_id,
                'supplier_invoice_no' => $doc->supplier_invoice_no,
                'notes' => $doc->notes,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($doc->items as $line) {
                $draft->items()->create([
                    'item_id' => $line->item_id,
                    'quantity' => $line->quantity,
                    'cost_price' => $line->cost_price,
                    'previous_cost_price' => null,
                ]);
            }

            ActivityLog::record('salin_draft', "Menyalin Stok Masuk {$doc->number} sebagai Draft #{$draft->id}", $draft, [
                'source_id' => $doc->id,
                'source_number' => $doc->number,
            ]);

            return $draft->load('items');
        });
    }

    private function reusableQuotationId(?int $quotationId): ?int
    {
        if (! $quotationId) {
            return null;
        }

        $quotation = Quotation::whereKey($quotationId)->lockForUpdate()->first();

        return ($quotation && in_array($quotation->effective_status, ['terbit', 'disetujui'], true) && ! $quotation->hasActiveConversion())
            ? $quotation->id
            : null;
    }

    private function ensureQuotationConvertible(Quotation $doc, string $targetLabel): void
    {
        if (! in_array($doc->status, ['terbit', 'disetujui'], true)) {
            throw new DomainException("Hanya Penawaran berstatus Terbit atau Disetujui yang dapat di-convert ke {$targetLabel}.");
        }
        if ($doc->effective_status === 'kedaluwarsa') {
            throw new DomainException('Penawaran sudah kedaluwarsa.');
        }
        if ($doc->hasActiveConversion()) {
            throw new DomainException("Penawaran {$doc->number} sudah pernah di-convert ke Surat Jalan atau Faktur aktif.");
        }
    }

    /**
     * @param  Collection<int, mixed>  $lines
     * @return array<int, array{0: int, 1: string}>
     */
    private function normalizedLineSignature(Collection $lines): array
    {
        return $lines
            ->map(fn ($line): array => [(int) $line->item_id, sprintf('%.3f', round((float) $line->quantity, 3))])
            ->sort(fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: strcmp($a[1], $b[1]))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, mixed>  $lines
     */
    private function ensurePositiveQuantities(Collection $lines): void
    {
        foreach ($lines as $line) {
            if ((float) $line->quantity <= 0) {
                throw new DomainException('Jumlah barang harus lebih dari 0.');
            }
        }
    }

    /**
     * @param  Collection<int, mixed>  $lines
     * @return Collection<int, Item>
     */
    private function lockItemsInOrder(Collection $lines): Collection
    {
        $itemIds = $lines->pluck('item_id')->filter()->unique()->sort()->values();

        return Item::whereIn('id', $itemIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }
}
