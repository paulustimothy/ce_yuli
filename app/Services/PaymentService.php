<?php

namespace App\Services;

use App\Helpers\FormatHelper;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\Payment;
use DomainException;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function recordPayment(
        Invoice $invoice,
        int $amount,
        string $paymentDate,
        string $method = 'tunai',
        ?string $notes = null,
    ): Payment {
        return DB::transaction(function () use ($invoice, $amount, $paymentDate, $method, $notes): Payment {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'terbit') {
                throw new DomainException('Pembayaran hanya dapat dicatat untuk faktur berstatus Terbit.');
            }

            if ($amount <= 0) {
                throw new DomainException('Jumlah pembayaran harus lebih dari Rp 0.');
            }

            $remaining = $locked->remainingAmount();
            if ($amount > $remaining) {
                throw new DomainException(
                    'Jumlah pembayaran ('.FormatHelper::rupiah($amount)
                    .') melebihi sisa tagihan ('.FormatHelper::rupiah($remaining).').'
                );
            }

            $payment = Payment::create([
                'invoice_id' => $locked->id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'method' => $method,
                'notes' => $notes,
                'is_void' => false,
                'created_by' => auth()->id(),
            ]);

            $this->recalculateInvoice($locked);

            ActivityLog::record(
                'pembayaran',
                "Pembayaran {$method} sebesar ".FormatHelper::rupiah($amount)." untuk Faktur {$locked->number}",
                $payment,
                ['invoice_id' => $locked->id, 'amount' => $amount, 'method' => $method],
            );

            return $payment;
        });
    }

    public function voidPayment(Payment $payment, string $reason): Payment
    {
        if (trim($reason) === '') {
            throw new DomainException('Alasan pembatalan pembayaran wajib diisi.');
        }

        return DB::transaction(function () use ($payment, $reason): Payment {
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->is_void) {
                throw new DomainException('Pembayaran ini sudah dibatalkan.');
            }

            $lockedInvoice = Invoice::whereKey($lockedPayment->invoice_id)->lockForUpdate()->firstOrFail();

            $lockedPayment->update([
                'is_void' => true,
                'void_reason' => trim($reason),
                'voided_at' => now(),
            ]);

            $this->recalculateInvoice($lockedInvoice);

            ActivityLog::record(
                'batal_pembayaran',
                'Membatalkan pembayaran '.FormatHelper::rupiah($lockedPayment->amount)
                ." untuk Faktur {$lockedInvoice->number}. Alasan: {$reason}",
                $lockedPayment,
                ['invoice_id' => $lockedInvoice->id, 'reason' => $reason],
            );

            return $lockedPayment;
        });
    }

    private function recalculateInvoice(Invoice $invoice): void
    {
        $paid = (int) $invoice->payments()->where('is_void', false)->sum('amount');
        $status = match (true) {
            $paid <= 0 => 'belum_lunas',
            $paid < $invoice->total => 'sebagian',
            default => 'lunas',
        };

        $invoice->update([
            'paid_amount' => $paid,
            'payment_status' => $status,
        ]);
    }
}
