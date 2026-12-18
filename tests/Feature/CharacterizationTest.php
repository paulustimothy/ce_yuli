<?php

namespace Tests\Feature;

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
use App\Services\ReportService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $sales;

    private Customer $customer;

    private Supplier $supplier;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();

        $this->owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);

        $this->sales = User::create([
            'name' => 'Sales',
            'email' => 'sales@toko.local',
            'password' => 'Sales12345!',
            'role' => 'sales',
        ]);

        $this->customer = Customer::create(['name' => 'PT. KARAKTERISTIK']);
        $this->supplier = Supplier::create(['name' => 'PT. SUPPLIER KARAKTER']);
        $this->item = Item::create([
            'code' => 'CHR-001',
            'name' => 'Part Karakteristik',
            'unit' => 'PCS',
            'cost_price' => 40000,
            'sell_price' => 60000,
            'current_stock' => 0,
        ]);

        $this->actingAs($this->owner);
    }

    public function test_draft_documents_can_be_deleted_and_cascade_items(): void
    {
        $quotation = Quotation::create([
            'date' => '2026-12-10',
            'valid_until' => '2026-12-20',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 60000,
        ]);

        $dn = DeliveryNote::create([
            'date' => '2026-12-10',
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

        $invoice = Invoice::create([
            'date' => '2026-12-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 60000,
        ]);

        $stockIn = StockIn::create([
            'date' => '2026-12-10',
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $stockIn->items()->create([
            'item_id' => $this->item->id,
            'quantity' => 2,
            'cost_price' => 40000,
        ]);

        $this->assertTrue($quotation->delete());
        $this->assertTrue($dn->delete());
        $this->assertTrue($invoice->delete());
        $this->assertTrue($stockIn->delete());

        $this->assertDatabaseCount('quotation_items', 0);
        $this->assertDatabaseCount('delivery_note_items', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertDatabaseCount('stock_in_items', 0);
    }

    public function test_owner_panel_access(): void
    {
        $this->actingAs($this->owner)->get('/admin')->assertStatus(200);
        $this->actingAs($this->owner)->get('/admin/invoices')->assertStatus(200);
        $this->actingAs($this->owner)->get('/admin/stock-movements')->assertStatus(200);
    }

    public function test_non_owner_policy_blocks_and_current_panel_behavior(): void
    {
        $this->assertFalse($this->sales->can('viewAny', Invoice::class));
        $this->assertFalse($this->sales->can('viewAny', Customer::class));
        $this->assertFalse($this->sales->can('viewAny', Item::class));
        $this->assertFalse($this->sales->can('viewAny', Setting::class));

        $this->actingAs($this->sales);
        $this->get('/admin/invoices')->assertStatus(403);
        $this->get('/admin/company-settings-page')->assertStatus(403);
        $this->get('/admin/backup-page')->assertStatus(403);
        $this->get('/admin/reports-page')->assertStatus(403);
        $this->get('/admin/print/test-invoice')->assertStatus(403);
    }

    public function test_discount_and_profit_calculation_baseline(): void
    {
        $calc = app(InvoiceCalculatorService::class);
        $totals = $calc->calculateTotals([
            ['quantity' => 1, 'unit_price' => 10000],
            ['quantity' => 1, 'unit_price' => 20000],
        ], 'nominal', 3000, false, 11.0);

        $this->assertSame(30000, $totals['sub_total']);
        $this->assertSame(3000, $totals['discount_amount']);
        $this->assertSame(27000, $totals['dpp']);
        $this->assertSame(27000, $totals['total']);

        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', '2026-12-01');
        $itemB = Item::create([
            'code' => 'CHR-002',
            'name' => 'Part Dua',
            'unit' => 'PCS',
            'cost_price' => 10000,
            'sell_price' => 20000,
            'current_stock' => 10,
        ]);

        $invoice = Invoice::create([
            'date' => '2026-12-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'discount_type' => 'nominal',
            'discount_value' => 3000,
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 10000,
        ]);
        $invoice->items()->create([
            'item_id' => $itemB->id,
            'item_code' => $itemB->code,
            'item_name' => $itemB->name,
            'unit' => $itemB->unit,
            'quantity' => 1,
            'unit_price' => 20000,
        ]);

        app(DocumentTransitionService::class)->issueInvoice($invoice);

        $profit = app(ReportService::class)->profitReport('2026-12-01', '2026-12-31');
        $this->assertSame(27000, $profit['total_revenue']);
        $this->assertSame(50000, $profit['total_hpp']);
        $this->assertSame(-23000, $profit['total_profit']);
        $this->assertSame(27000, collect($profit['item_rows'])->sum('revenue'));
        $this->assertSame(-23000, collect($profit['item_rows'])->sum('profit'));
    }
}
