<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Quotation;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PdfPrintController extends Controller
{
    public function invoice(Invoice $invoice): Response
    {
        Gate::authorize('view', $invoice);
        $invoice->load(['items', 'customer']);
        $setting = Setting::current();

        return $this->renderPdf('pdf.invoice', [
            'invoice' => $invoice,
            'setting' => $setting,
            'isTest' => false,
        ], 'Faktur-'.($invoice->number ?: 'Draft-'.$invoice->id).'.pdf', $setting->paper_size);
    }

    public function testInvoice(): Response
    {
        Gate::authorize('viewAny', Setting::class);
        $setting = Setting::current();
        $items = collect([
            new InvoiceItem(['item_code' => '17201-EW042', 'item_name' => 'TURBOCHARGER ASSY 500 NEW', 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 12000000, 'sub_total' => 12000000]),
            new InvoiceItem(['item_code' => '17201-JAA21', 'item_name' => 'TURBOCHARGER ASSY', 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 15000000, 'sub_total' => 15000000]),
            new InvoiceItem(['item_code' => '24301C', 'item_name' => 'RING TEMBAGA COMPRESSOR', 'unit' => 'PCS', 'quantity' => 6, 'unit_price' => 35000, 'sub_total' => 210000]),
            new InvoiceItem(['item_code' => 'SZ365-JFA17', 'item_name' => 'BEARING UJUNG PINION (07NU1026-GVH)', 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 900000, 'sub_total' => 900000]),
            new InvoiceItem(['item_code' => '41201-B0671', 'item_name' => 'CROWHEEL PINION 7x45 #37T', 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 6700000, 'sub_total' => 6700000]),
            new InvoiceItem(['item_code' => '15607-2190', 'item_name' => 'FILTER OLI MESIN HINO 500', 'unit' => 'PCS', 'quantity' => 2, 'unit_price' => 185000, 'sub_total' => 370000]),
            new InvoiceItem(['item_code' => '23304-JAA50', 'item_name' => 'FILTER SOLAR ATAS', 'unit' => 'PCS', 'quantity' => 2, 'unit_price' => 125000, 'sub_total' => 250000]),
            new InvoiceItem(['item_code' => '90311-62001', 'item_name' => 'OIL SEAL RODA BELAKANG DALAM', 'unit' => 'PCS', 'quantity' => 4, 'unit_price' => 95000, 'sub_total' => 380000]),
            new InvoiceItem(['item_code' => '48815-EW010', 'item_name' => 'BUSHING STABILIZER DEPAN', 'unit' => 'SET', 'quantity' => 1, 'unit_price' => 240000, 'sub_total' => 240000]),
            new InvoiceItem(['item_code' => '16400-JAA11', 'item_name' => 'RADIATOR ASSY ALUMINIUM', 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 3450000, 'sub_total' => 3450000]),
        ]);
        $subTotal = (int) $items->sum('sub_total');
        $ppnRate = $setting->ppn_rate ?: 11;
        $ppnAmount = (int) round($subTotal * ($ppnRate / 100), 0, PHP_ROUND_HALF_UP);
        $invoice = new Invoice([
            'number' => '00914',
            'date' => '2026-12-14',
            'customer_name' => 'PT. KARYA TEHNIK LESTARI',
            'customer_address' => "DUSUN 3 RT.001/RW.001\nMALEO POPAYATO TIMUR\nKAB. POHUWATO GORONTALO",
            'payment_type' => 'cash',
            'sub_total' => $subTotal,
            'discount_type' => 'nominal',
            'discount_value' => 0,
            'discount_amount' => 0,
            'dpp' => $subTotal,
            'ppn_active' => true,
            'ppn_rate' => $ppnRate,
            'ppn_amount' => $ppnAmount,
            'total' => $subTotal + $ppnAmount,
            'show_stamp_duty' => true,
            'signer_name' => $setting->signer_name ?: 'Nama Penandatangan',
            'status' => 'terbit',
        ]);
        $invoice->setRelation('items', $items);

        return $this->renderPdf('pdf.invoice', [
            'invoice' => $invoice,
            'setting' => $setting,
            'isTest' => true,
        ], 'Cetak-Uji-Faktur.pdf', $setting->paper_size);
    }

    public function quotation(Quotation $quotation): Response
    {
        Gate::authorize('view', $quotation);
        $quotation->load(['items', 'customer']);
        $setting = Setting::current();

        return $this->renderPdf('pdf.quotation', [
            'quotation' => $quotation,
            'setting' => $setting,
        ], 'Penawaran-'.($quotation->number ?: 'Draft-'.$quotation->id).'.pdf', $setting->paper_size);
    }

    public function deliveryNote(DeliveryNote $deliveryNote): Response
    {
        Gate::authorize('view', $deliveryNote);
        $deliveryNote->load(['items', 'customer', 'quotation']);
        $setting = Setting::current();

        return $this->renderPdf('pdf.delivery_note', [
            'deliveryNote' => $deliveryNote,
            'setting' => $setting,
        ], 'Surat-Jalan-'.($deliveryNote->number ?: 'Draft-'.$deliveryNote->id).'.pdf', $setting->paper_size);
    }

    public function receipt(Request $request): Response
    {
        Gate::authorize('viewAny', Invoice::class);

        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'receipt_date' => ['required', 'date'],
            'number' => ['required', 'string', 'max:50'],
            'invoice_ids' => ['required', 'string'],
        ]);

        $invoiceIds = collect(explode(',', $validated['invoice_ids']))
            ->filter(fn (string $id): bool => ctype_digit($id) && (int) $id > 0)
            ->map(fn (string $id): int => (int) $id)
            ->unique()
            ->values();

        abort_if($invoiceIds->isEmpty(), 422, 'Tidak ada faktur yang dipilih.');

        $customer = Customer::findOrFail($validated['customer_id']);
        $invoices = Invoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('id', $invoiceIds)
            ->where('status', 'terbit')
            ->where('payment_status', '!=', 'lunas')
            ->orderBy('date')
            ->orderBy('number')
            ->orderBy('id')
            ->get(['id', 'number', 'date', 'total']);

        abort_if($invoices->isEmpty(), 404, 'Tidak ada faktur belum lunas yang ditemukan.');

        $setting = Setting::current();
        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9\-_]+/', '-', $validated['number']), '-') ?: 'Tanda-Terima';

        return $this->renderPdf('pdf.receipt', [
            'customer' => $customer,
            'invoices' => $invoices,
            'totalAmount' => (int) $invoices->sum('total'),
            'receiptDate' => Carbon::parse($validated['receipt_date']),
            'number' => $validated['number'],
            'setting' => $setting,
        ], "Tanda-Terima-{$safeNumber}.pdf", $setting->paper_size);
    }

    private function renderPdf(string $view, array $data, string $filename, string $paperSize): Response
    {
        [$size, $orientation] = match ($paperSize) {
            'A4' => ['a4', 'portrait'],
            'Letter' => ['letter', 'portrait'],
            'A5' => ['a5', 'landscape'],
            default => [[0, 0, 612, 396], 'portrait'],
        };

        return Pdf::loadView($view, $data)
            ->setPaper($size, $orientation)
            ->stream($filename);
    }
}
