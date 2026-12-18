<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
use App\Services\PaymentService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockInPaymentAndQuotationTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Supplier $supplier;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();

        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->actingAs($user);

        $this->customer = Customer::create([
            'name' => 'BENGKEL SUMBER REJEKI',
            'address' => 'Jl. Raya No. 1',
        ]);

        $this->supplier = Supplier::create([
            'name' => 'PT. MITRA DIESEL',
        ]);

        $this->item = Item::create([
            'code' => '15607-2190',
            'name' => 'FILTER OLI HINO LOHAN',
            'alt_code' => 'OF-2190',
            'unit' => 'PCS',
            'cost_price' => 100000,
            'sell_price' => 150000,
            'min_stock' => 5,
            'current_stock' => 0,
        ]);
    }

    public function test_stock_in_issue_updates_cost_and_void_rejects_when_stock_already_used(): void
    {
        $transitions = app(DocumentTransitionService::class);

        $stockIn = StockIn::create([
            'date' => '2026-12-10',
            'supplier_id' => $this->supplier->id,
            'supplier_invoice_no' => 'SUP-001',
            'status' => 'draft',
        ]);
        $stockIn->items()->create([
            'item_id' => $this->item->id,
            'quantity' => 5,
            'cost_price' => 115000,
        ]);

        $issued = $transitions->issueStockIn($stockIn);
        $this->assertSame('terbit', $issued->status);
        $this->assertStringStartsWith('SM-', (string) $issued->number);
        $this->assertEquals(5.0, $this->item->fresh()->current_stock);
        $this->assertSame(115000, $this->item->fresh()->cost_price);
        $this->assertTrue(ActivityLog::where('action', 'ubah_modal')->exists());

        // Use 2 pcs in a Delivery Note so only 3 pcs remain
        $dn = DeliveryNote::create([
            'date' => '2026-12-11',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $dn->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
        ]);
        $transitions->issueDeliveryNote($dn);
        $this->assertEquals(3.0, $this->item->fresh()->current_stock);

        // Voiding StockIn of 5 pcs when only 3 remain must fail
        try {
            $transitions->voidStockIn($issued, 'Salah nota');
            $this->fail('Seharusnya menolak void Stok Masuk yang membuat stok minus.');
        } catch (DomainException) {
            $this->assertSame('terbit', $issued->fresh()->status);
            $this->assertEquals(3.0, $this->item->fresh()->current_stock);
        }

        // After voiding the Delivery Note (stock back to 5), voiding StockIn succeeds
        $transitions->voidDeliveryNote($dn->fresh(), 'Batal kirim');
        $transitions->voidStockIn($issued->fresh(), 'Salah nota');

        $this->assertSame('void', $issued->fresh()->status);
        $this->assertEquals(0.0, $this->item->fresh()->current_stock);
    }

    public function test_stock_reconcile_repairs_cache_drift_and_negative_stock_setting_works(): void
    {
        $stockService = app(StockService::class);
        $stockService->adjust($this->item, 4, 'saldo_awal', '2026-12-01');

        // Simulate cache corruption
        $this->item->update(['current_stock' => 99]);

        $discrepancies = $stockService->reconcile(false);
        $this->assertCount(1, $discrepancies);
        $this->assertEquals(99.0, $discrepancies[0]['cached']);
        $this->assertEquals(4.0, $discrepancies[0]['ledger']);

        $stockService->reconcile(true);
        $this->assertEquals(4.0, $this->item->fresh()->current_stock);
        $this->assertSame([], $stockService->reconcile(false));

        // Allow negative stock when setting is enabled
        Setting::current()->update(['allow_negative_stock' => true]);
        $stockService->adjust($this->item->fresh(), -6, 'keluar', '2026-12-02');
        $this->assertEquals(-2.0, $this->item->fresh()->current_stock);
    }

    public function test_payment_service_partial_full_overpayment_and_void_flow(): void
    {
        $stockService = app(StockService::class);
        $transitions = app(DocumentTransitionService::class);
        $payments = app(PaymentService::class);

        $stockService->adjust($this->item, 10, 'saldo_awal', '2026-12-01');

        $invoice = Invoice::create([
            'date' => '2026-12-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => '2027-01-09',
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 150000,
        ]);

        // Cannot pay draft invoice
        try {
            $payments->recordPayment($invoice, 100000, '2026-12-10');
            $this->fail('Faktur draft tidak boleh dibayar.');
        } catch (DomainException) {
        }

        $invoice = $transitions->issueInvoice($invoice);
        $this->assertSame(300000, $invoice->total);
        $this->assertSame('belum_lunas', $invoice->payment_status);

        // Reject zero/negative or overpayment
        foreach ([0, -5000, 300001] as $invalidAmount) {
            try {
                $payments->recordPayment($invoice->fresh(), $invalidAmount, '2026-12-11');
                $this->fail("Nominal {$invalidAmount} seharusnya ditolak.");
            } catch (DomainException) {
            }
        }

        $p1 = $payments->recordPayment($invoice->fresh(), 100000, '2026-12-11', 'transfer', 'Cicilan 1');
        $invoice->refresh();
        $this->assertSame(100000, $invoice->paid_amount);
        $this->assertSame('sebagian', $invoice->payment_status);
        $this->assertSame(200000, $invoice->remainingAmount());

        // Cannot void invoice with active payment
        try {
            $transitions->voidInvoice($invoice, 'Tes void');
            $this->fail('Faktur dengan pembayaran aktif tidak boleh di-void.');
        } catch (DomainException) {
        }

        $p2 = $payments->recordPayment($invoice, 200000, '2026-12-12', 'tunai', 'Pelunasan');
        $invoice->refresh();
        $this->assertSame(300000, $invoice->paid_amount);
        $this->assertSame('lunas', $invoice->payment_status);

        // Voiding p2 reverts invoice back to sebagian
        $payments->voidPayment($p2, 'Salah nominal');
        $invoice->refresh();
        $this->assertSame(100000, $invoice->paid_amount);
        $this->assertSame('sebagian', $invoice->payment_status);

        // Double-voiding p2 is rejected
        try {
            $payments->voidPayment($p2->fresh(), 'Double void');
            $this->fail('Pembayaran yang sudah dibatalkan tidak boleh dibatalkan ulang.');
        } catch (DomainException) {
        }

        // Voiding p1 reverts to belum_lunas, allowing invoice void
        $payments->voidPayment($p1, 'Batal transaksi');
        $invoice->refresh();
        $this->assertSame(0, $invoice->paid_amount);
        $this->assertSame('belum_lunas', $invoice->payment_status);

        $transitions->voidInvoice($invoice, 'Batal order');
        $this->assertSame('void', $invoice->fresh()->status);
    }

    public function test_quotation_expiry_direct_convert_and_void_dependencies(): void
    {
        $transitions = app(DocumentTransitionService::class);

        $expired = Quotation::create([
            'date' => today()->subDays(20)->toDateString(),
            'valid_until' => today()->subDay()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'draft',
        ]);
        $expired->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 150000,
        ]);
        $transitions->issueQuotation($expired);
        $this->assertSame('kedaluwarsa', $expired->fresh()->effective_status);

        try {
            $transitions->convertQuotationToInvoice($expired->fresh());
            $this->fail('Penawaran kedaluwarsa tidak boleh di-convert.');
        } catch (DomainException) {
        }

        // Valid quotation -> direct Invoice convert & void dependency check
        $active = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(14)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'discount_type' => 'nominal',
            'discount_value' => 10000,
            'ppn_active' => true,
            'ppn_rate' => 11,
            'payment_type' => 'credit',
            'status' => 'draft',
        ]);
        $active->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 150000,
        ]);
        $transitions->issueQuotation($active);

        $invoice = $transitions->convertQuotationToInvoice($active->fresh());
        $this->assertSame($active->id, $invoice->quotation_id);
        $this->assertSame(290000, $invoice->dpp);
        $this->assertSame(321900, $invoice->total);

        // Voiding quotation while active draft invoice exists must fail
        try {
            $transitions->voidQuotation($active->fresh(), 'Batal penawaran');
            $this->fail('Penawaran dengan faktur aktif tidak boleh di-void.');
        } catch (DomainException) {
        }
    }

    public function test_delivery_note_single_active_invoice_rule_stamp_duty_and_below_cost_warning(): void
    {
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', '2026-12-01');
        $transitions = app(DocumentTransitionService::class);

        $dn = DeliveryNote::create([
            'date' => '2026-12-14',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $dn->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
        ]);
        $transitions->issueDeliveryNote($dn);

        $inv1 = $transitions->convertDeliveryNoteToInvoice($dn->fresh());

        // Second convert while inv1 is active draft must fail
        try {
            $transitions->convertDeliveryNoteToInvoice($dn->fresh());
            $this->fail('Satu Surat Jalan tidak boleh memiliki dua Faktur aktif.');
        } catch (DomainException) {
        }

        // Issue and void inv1 -> now SJ can be converted again (even for cash without prior payment)
        $transitions->issueInvoice($inv1);
        $this->assertSame('belum_lunas', $inv1->fresh()->payment_status);
        $transitions->voidInvoice($inv1->fresh(), 'Salah harga');

        $inv2 = $transitions->convertDeliveryNoteToInvoice($dn->fresh());
        $this->assertNotSame($inv1->id, $inv2->id);

        // Stamp duty threshold boundary (total > 5_000_000) & overrides
        $invExact = new Invoice(['total' => 5000000, 'stamp_duty_override' => null]);
        $invOver = new Invoice(['total' => 5000001, 'stamp_duty_override' => null]);
        $invForcedOn = new Invoice(['total' => 100000, 'stamp_duty_override' => true]);
        $invForcedOff = new Invoice(['total' => 9000000, 'stamp_duty_override' => false]);

        $this->assertFalse($invExact->effectiveShowStampDuty(5000000));
        $this->assertTrue($invOver->effectiveShowStampDuty(5000000));
        $this->assertTrue($invForcedOn->effectiveShowStampDuty(5000000));
        $this->assertFalse($invForcedOff->effectiveShowStampDuty(5000000));

        // Below-cost warning check
        $warnings = app(InvoiceCalculatorService::class)->belowCostWarnings([
            ['item_id' => $this->item->id, 'unit_price' => 90000],
            ['item_id' => $this->item->id, 'unit_price' => 100000],
        ]);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('15607-2190', $warnings[0]);
    }
}
