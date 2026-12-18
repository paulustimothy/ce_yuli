<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryNoteResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\QuotationResource;
use App\Filament\Resources\StockMovementResource;
use App\Filament\Widgets\BackupAlertWidget;
use App\Filament\Widgets\InvoicePaymentBreakdownChartWidget;
use App\Filament\Widgets\OverdueInvoicesWidget;
use App\Filament\Widgets\OwnerStatsWidget;
use App\Filament\Widgets\RecentInvoicesWidget;
use App\Filament\Widgets\SalesAndPaymentsChartWidget;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\PaymentService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthorizationAndGuardsTest extends TestCase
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

        $this->customer = Customer::create(['name' => 'PT. GUARD TEST']);
        $this->supplier = Supplier::create(['name' => 'PT. SUPPLIER GUARD']);
        $this->item = Item::create([
            'code' => 'GRD-001',
            'name' => 'Item Guard',
            'unit' => 'PCS',
            'cost_price' => 50000,
            'sell_price' => 80000,
            'current_stock' => 0,
        ]);
    }

    public function test_sales_gets_403_on_panel_stock_movements_and_widgets_cannot_be_viewed(): void
    {
        $this->assertFalse($this->sales->canAccessPanel(filament()->getPanel('admin')));
        $this->assertTrue($this->owner->canAccessPanel(filament()->getPanel('admin')));

        $this->actingAs($this->sales);
        $this->get('/admin')->assertStatus(403);
        $this->get('/admin/stock-movements')->assertStatus(403);
        $this->get('/admin/invoices')->assertStatus(403);

        $this->assertFalse(OwnerStatsWidget::canView());
        $this->assertFalse(SalesAndPaymentsChartWidget::canView());
        $this->assertFalse(InvoicePaymentBreakdownChartWidget::canView());
        $this->assertFalse(RecentInvoicesWidget::canView());
        $this->assertFalse(OverdueInvoicesWidget::canView());
        $this->assertFalse(BackupAlertWidget::canView());

        $this->assertFalse(StockMovementResource::canViewAny());
        $this->assertFalse(StockMovementResource::canCreate());
        $this->assertFalse(InvoiceResource::canDeleteAny());
        $this->assertFalse(DeliveryNoteResource::canDeleteAny());
        $this->assertFalse(QuotationResource::canDeleteAny());

        $this->actingAs($this->owner);
        $this->assertTrue(OwnerStatsWidget::canView());
        $this->assertTrue(SalesAndPaymentsChartWidget::canView());
        $this->assertTrue(InvoicePaymentBreakdownChartWidget::canView());
        $this->assertTrue(RecentInvoicesWidget::canView());
        $this->assertTrue(OverdueInvoicesWidget::canView());
        $this->assertTrue(BackupAlertWidget::canView());
        $this->assertFalse(InvoiceResource::canDeleteAny());
        $this->assertFalse($this->owner->can('create', StockMovement::class));
    }

    public function test_model_deleting_guards_reject_non_draft_documents_stock_ledger_adjustments_and_payments(): void
    {
        $this->actingAs($this->owner);
        $transitions = app(DocumentTransitionService::class);
        $stockService = app(StockService::class);

        $stockIn = StockIn::create([
            'date' => today()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $stockIn->items()->create(['item_id' => $this->item->id, 'quantity' => 5, 'cost_price' => 50000]);
        $transitions->issueStockIn($stockIn);

        $adjustment = StockAdjustment::create([
            'date' => today()->toDateString(),
            'item_id' => $this->item->id,
            'quantity' => 1,
            'reason' => 'koreksi',
            'created_by' => $this->owner->id,
        ]);
        $movement = $stockService->adjust($this->item, 1, 'penyesuaian', today()->toDateString(), $adjustment);

        $quotation = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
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
            'unit_price' => 80000,
        ]);
        $transitions->issueQuotation($quotation);

        $dn = DeliveryNote::create([
            'date' => today()->toDateString(),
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

        $invoice = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 80000,
        ]);
        $transitions->issueInvoice($invoice);

        $payment = app(PaymentService::class)->recordPayment($invoice->fresh(), 40000, today()->toDateString());

        $this->assertFalse($this->owner->can('delete', $movement));
        $this->assertFalse($this->owner->can('delete', $adjustment));
        $this->assertFalse($this->owner->can('delete', $payment));

        foreach ([$stockIn->fresh(), $quotation->fresh(), $dn->fresh(), $invoice->fresh(), $movement, $adjustment, $payment] as $protected) {
            try {
                $protected->delete();
                $this->fail('Model '.$protected::class.' seharusnya tidak boleh dihapus.');
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }

        // Voiding payment via PaymentService still works
        app(PaymentService::class)->voidPayment($payment, 'Batal');
        $this->assertTrue($payment->fresh()->is_void);
    }

    public function test_issue_invoice_rejects_mismatched_items_from_delivery_note(): void
    {
        $this->actingAs($this->owner);
        $transitions = app(DocumentTransitionService::class);
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', today()->toDateString());

        $dn = DeliveryNote::create([
            'date' => today()->toDateString(),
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

        $invoice = $transitions->convertDeliveryNoteToInvoice($dn->fresh());
        $invoice->items()->first()->update(['quantity' => 5]);

        try {
            $transitions->issueInvoice($invoice->fresh());
            $this->fail('Seharusnya menolak terbit faktur jika jumlah/item tidak cocok dengan Surat Jalan.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Surat Jalan', $e->getMessage());
        }
    }

    public function test_approve_and_reject_quotation_are_transactional_validate_status_and_write_activity_log(): void
    {
        $this->actingAs($this->owner);
        $transitions = app(DocumentTransitionService::class);

        $quotation = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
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
            'unit_price' => 80000,
        ]);

        // Draft cannot be approved
        try {
            $transitions->approveQuotation($quotation);
            $this->fail('Penawaran draft tidak boleh ditandai disetujui.');
        } catch (DomainException) {
        }

        $transitions->issueQuotation($quotation);
        $approved = $transitions->approveQuotation($quotation->fresh());
        $this->assertSame('disetujui', $approved->status);
        $this->assertTrue(ActivityLog::where('action', 'approve')->where('subject_id', $quotation->id)->exists());

        // Cannot reject after already approved
        try {
            $transitions->rejectQuotation($approved);
            $this->fail('Penawaran yang sudah disetujui tidak boleh ditolak ulang.');
        } catch (DomainException) {
        }

        // Second quotation rejected cleanly
        $q2 = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $q2->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 80000,
        ]);
        $transitions->issueQuotation($q2);
        $rejected = $transitions->rejectQuotation($q2->fresh());
        $this->assertSame('ditolak', $rejected->status);
        $this->assertTrue(ActivityLog::where('action', 'reject')->where('subject_id', $q2->id)->exists());
    }

    public function test_all_owner_pages_and_relation_managers_render_cleanly_under_strict_authorization(): void
    {
        $this->actingAs($this->owner);

        $item = $this->item;
        $customer = $this->customer;
        $supplier = $this->supplier;
        $transitions = app(DocumentTransitionService::class);

        app(StockService::class)->adjust($item, 10, 'saldo_awal', today()->toDateString());

        $inv = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'status' => 'draft',
        ]);
        $inv->items()->create([
            'item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'unit' => $item->unit,
            'quantity' => 1,
            'unit_price' => 80000,
        ]);

        $issuedInv = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'status' => 'draft',
        ]);
        $issuedInv->items()->create([
            'item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'unit' => $item->unit,
            'quantity' => 1,
            'unit_price' => 80000,
        ]);
        $transitions->issueInvoice($issuedInv);
        app(PaymentService::class)->recordPayment($issuedInv->fresh(), 50000, today()->toDateString());

        $quotation = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'unit' => $item->unit,
            'quantity' => 1,
            'unit_price' => 80000,
        ]);
        $transitions->issueQuotation($quotation);

        $dn = DeliveryNote::create([
            'date' => today()->toDateString(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'status' => 'draft',
        ]);
        $dn->items()->create([
            'item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'unit' => $item->unit,
            'quantity' => 1,
        ]);
        $transitions->issueDeliveryNote($dn);

        $si = StockIn::create([
            'date' => today()->toDateString(),
            'supplier_id' => $supplier->id,
            'status' => 'draft',
        ]);
        $si->items()->create(['item_id' => $item->id, 'quantity' => 2, 'cost_price' => 50000]);
        $transitions->issueStockIn($si);

        foreach ([
            '/admin',
            '/admin/items',
            '/admin/items/create',
            "/admin/items/{$item->id}/edit",
            '/admin/customers',
            '/admin/customers/create',
            "/admin/customers/{$customer->id}/edit",
            '/admin/suppliers',
            '/admin/suppliers/create',
            "/admin/suppliers/{$supplier->id}/edit",
            '/admin/stock-ins',
            '/admin/stock-ins/create',
            "/admin/stock-ins/{$si->id}",
            '/admin/stock-adjustments',
            '/admin/stock-adjustments/create',
            '/admin/stock-movements',
            '/admin/quotations',
            '/admin/quotations/create',
            "/admin/quotations/{$quotation->id}",
            '/admin/delivery-notes',
            '/admin/delivery-notes/create',
            "/admin/delivery-notes/{$dn->id}",
            '/admin/invoices',
            '/admin/invoices/create',
            "/admin/invoices/{$inv->id}",
            "/admin/invoices/{$inv->id}/edit",
            "/admin/invoices/{$issuedInv->id}",
            '/admin/reports-page',
            '/admin/company-settings-page',
            '/admin/import-initial-stock-page',
            '/admin/backup-page',
            '/admin/activity-logs',
        ] as $url) {
            $this->get($url)->assertStatus(200);
        }
    }
}
