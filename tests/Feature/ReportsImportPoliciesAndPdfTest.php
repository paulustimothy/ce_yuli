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
use App\Services\InitialStockImportService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ReportsImportPoliciesAndPdfTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Customer $customer;

    private Supplier $supplier;

    private Item $itemA;

    private Item $itemB;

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
        $this->actingAs($this->owner);

        $this->customer = Customer::create(['name' => 'PT. PELANGGAN TEST']);
        $this->supplier = Supplier::create(['name' => 'PT. SUPPLIER TEST']);

        $this->itemA = Item::create([
            'code' => 'PART-A',
            'name' => 'Kampas Rem',
            'unit' => 'SET',
            'cost_price' => 100000,
            'sell_price' => 150000,
            'min_stock' => 5,
            'current_stock' => 0,
        ]);
        $this->itemB = Item::create([
            'code' => 'PART-B',
            'name' => 'Oli Diesel',
            'unit' => 'LITER',
            'cost_price' => 40000,
            'sell_price' => 60000,
            'min_stock' => 10,
            'current_stock' => 0,
        ]);
    }

    public function test_reports_service_filters_and_aggregates_accurately(): void
    {
        $stockService = app(StockService::class);
        $transitions = app(DocumentTransitionService::class);
        $payments = app(PaymentService::class);
        $reports = app(ReportService::class);

        // StockIn Terbit & Draft
        $siTerbit = StockIn::create([
            'date' => '2026-12-05',
            'supplier_id' => $this->supplier->id,
            'supplier_invoice_no' => 'NOTA-1',
            'status' => 'draft',
        ]);
        $siTerbit->items()->create(['item_id' => $this->itemA->id, 'quantity' => 3, 'cost_price' => 100000]);
        $siTerbit->items()->create(['item_id' => $this->itemB->id, 'quantity' => 20, 'cost_price' => 40000]);
        $transitions->issueStockIn($siTerbit);

        $siDraft = StockIn::create([
            'date' => '2026-12-06',
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $siDraft->items()->create(['item_id' => $this->itemA->id, 'quantity' => 10, 'cost_price' => 100000]);

        // Stock report: itemA (3 <= 5 low), itemB (20 > 10 not low)
        $allStock = $reports->stockReport(false);
        $this->assertCount(2, $allStock['rows']);
        $this->assertSame(1100000, $allStock['total_value']);

        $lowStock = $reports->stockReport(true);
        $this->assertCount(1, $lowStock['rows']);
        $this->assertSame('PART-A', $lowStock['rows'][0]['code']);

        // Purchases report only counts terbit
        $purchases = $reports->purchasesReport('2026-12-01', '2026-12-31');
        $this->assertCount(1, $purchases['rows']);
        $this->assertSame(1100000, $purchases['total_value']);

        // Create Credit Overdue Invoice, Cash Invoice, and Voided Invoice
        $invOverdue = Invoice::create([
            'date' => today()->subDays(10)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => today()->subDays(3)->toDateString(),
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invOverdue->items()->create([
            'item_id' => $this->itemA->id,
            'item_code' => $this->itemA->code,
            'item_name' => $this->itemA->name,
            'unit' => $this->itemA->unit,
            'quantity' => 1,
            'unit_price' => 150000,
        ]);
        $transitions->issueInvoice($invOverdue);
        $payments->recordPayment($invOverdue->fresh(), 50000, today()->toDateString());

        $invVoid = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => today()->addDays(10)->toDateString(),
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invVoid->items()->create([
            'item_id' => $this->itemB->id,
            'item_code' => $this->itemB->code,
            'item_name' => $this->itemB->name,
            'unit' => $this->itemB->unit,
            'quantity' => 1,
            'unit_price' => 60000,
        ]);
        $transitions->issueInvoice($invVoid);
        $transitions->voidInvoice($invVoid->fresh(), 'Batal');

        $sales = $reports->salesReport(today()->subDays(30)->toDateString(), today()->toDateString());
        $this->assertCount(1, $sales['rows']);
        $this->assertSame(150000, $sales['total_amount']);

        $receivables = $reports->receivablesReport();
        $this->assertCount(1, $receivables['rows']);
        $this->assertSame(3, $receivables['rows'][0]['days_late']);
        $this->assertSame(100000, $receivables['total_remaining']);
        $this->assertSame(100000, $receivables['by_customer'][$this->customer->name]);

        // Keep $stockService referenced to confirm ledger matches cache
        $this->assertSame([], $stockService->reconcile(false));
    }

    public function test_initial_stock_import_handles_duplicates_update_mode_and_indonesian_numbers(): void
    {
        $importer = app(InitialStockImportService::class);
        $path = storage_path('app/test_import_edge.xlsx');

        // 1. File with duplicate code in file must report error and throw on import
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            InitialStockImportService::HEADERS,
            ['DUP-1', 'Item Satu', '', '', '', 'PCS', 'Rp 10.000', 'Rp 15.000', '2,5', '1', ''],
            ['DUP-1', 'Item Duplikat', '', '', '', 'PCS', '10000', '15000', '1', '1', ''],
        ], null, 'A1');
        (new Xlsx($spreadsheet))->save($path);

        $previewErr = $importer->preview($path, 'skip');
        $this->assertNotEmpty($previewErr['errors']);

        try {
            $importer->import($path, 'skip');
            $this->fail('Import dengan kode duplikat harus gagal.');
        } catch (DomainException) {
        }

        // 2. Update mode on existing item PART-A + new item with Indonesian formatting
        $spreadsheet2 = new Spreadsheet;
        $spreadsheet2->getActiveSheet()->fromArray([
            InitialStockImportService::HEADERS,
            ['PART-A', 'Kampas Rem Updated', 'ALT-A', 'HINO', 'Rem', 'SET', 'Rp 120.000', 'Rp 180.000', '7,5', '3', 'Supplier Baru'],
            ['PART-C', 'Baut Roda', '', 'MITSUBISHI', 'Baut', 'PCS', 'Rp 5.000', 'Rp 8.000', '12,25', '5', ''],
        ], null, 'A1');
        (new Xlsx($spreadsheet2))->save($path);

        $res = $importer->import($path, 'update');
        $this->assertSame(1, $res['created']);
        $this->assertSame(1, $res['updated']);
        $this->assertSame(0, $res['skipped']);

        $this->itemA->refresh();
        $this->assertSame('Kampas Rem Updated', $this->itemA->name);
        $this->assertSame(120000, $this->itemA->cost_price);
        $this->assertEquals(7.5, $this->itemA->current_stock);

        $partC = Item::where('code', 'PART-C')->firstOrFail();
        $this->assertEquals(12.25, $partC->current_stock);
        $this->assertSame([], app(StockService::class)->reconcile(false));

        @unlink($path);
    }

    public function test_policies_protect_issued_documents_referenced_masters_and_non_owners(): void
    {
        $nonOwner = User::create([
            'name' => 'Staff',
            'email' => 'staff@toko.local',
            'password' => 'Staff12345!',
            'role' => 'sales',
        ]);

        $invoice = Invoice::create([
            'date' => '2026-12-14',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);

        $this->assertTrue($this->owner->can('update', $invoice));
        $this->assertTrue($this->owner->can('delete', $invoice));
        $this->assertFalse($nonOwner->can('viewAny', Invoice::class));
        $this->assertFalse($nonOwner->can('update', $invoice));

        // Master delete allowed before transaction, denied once referenced
        $unusedCustomer = Customer::create(['name' => 'Pelanggan Kosong']);
        $this->assertTrue($this->owner->can('delete', $unusedCustomer));
        $this->assertFalse($this->owner->can('delete', $this->customer));

        $invoice->items()->create([
            'item_id' => $this->itemA->id,
            'item_code' => $this->itemA->code,
            'item_name' => $this->itemA->name,
            'unit' => $this->itemA->unit,
            'quantity' => 1,
            'unit_price' => 150000,
        ]);
        $this->assertFalse($this->owner->can('delete', $this->itemA));
        $this->assertTrue($this->owner->can('delete', $this->itemB));

        app(StockService::class)->adjust($this->itemA, 5, 'saldo_awal', '2026-12-01');
        app(DocumentTransitionService::class)->issueInvoice($invoice);
        $invoice->refresh();

        $this->assertFalse($this->owner->can('update', $invoice));
        $this->assertFalse($this->owner->can('delete', $invoice));
    }

    public function test_pdf_endpoints_render_invoice_quotation_and_delivery_note(): void
    {
        app(StockService::class)->adjust($this->itemA, 10, 'saldo_awal', '2026-12-01');
        $transitions = app(DocumentTransitionService::class);

        $quotation = Quotation::create([
            'date' => '2026-12-10',
            'valid_until' => '2026-12-24',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->itemA->id,
            'item_code' => $this->itemA->code,
            'item_name' => $this->itemA->name,
            'unit' => $this->itemA->unit,
            'quantity' => 2,
            'unit_price' => 150000,
        ]);
        $transitions->issueQuotation($quotation);

        $dn = DeliveryNote::create([
            'date' => '2026-12-11',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'quotation_id' => $quotation->id,
            'status' => 'draft',
        ]);
        $dn->items()->create([
            'item_id' => $this->itemA->id,
            'item_code' => $this->itemA->code,
            'item_name' => $this->itemA->name,
            'unit' => $this->itemA->unit,
            'quantity' => 2,
        ]);
        $transitions->issueDeliveryNote($dn);

        $invoice = $transitions->convertDeliveryNoteToInvoice($dn->fresh());
        $transitions->issueInvoice($invoice);

        foreach ([
            route('print.quotation', $quotation),
            route('print.delivery-note', $dn),
            route('print.invoice', $invoice),
        ] as $url) {
            $resp = $this->get($url);
            $resp->assertStatus(200);
            $this->assertStringStartsWith('%PDF', $resp->getContent());
        }

        // Logo & watermark DIBATALKAN pada Blade template
        $logoRel = 'logos/test-logo.png';
        $logoFull = storage_path('app/public/'.$logoRel);
        File::ensureDirectoryExists(dirname($logoFull));
        // Minimal 1x1 valid PNG
        File::put($logoFull, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        try {
            $setting = Setting::current();
            $setting->update(['logo_path' => $logoRel, 'show_logo_on_print' => false]);

            $dnHtmlOff = view('pdf.delivery_note', ['deliveryNote' => $dn->fresh(['items', 'customer', 'quotation']), 'setting' => $setting])->render();
            $qHtmlOff = view('pdf.quotation', ['quotation' => $quotation->fresh(['items', 'customer']), 'setting' => $setting])->render();
            $this->assertStringNotContainsString($logoRel, $dnHtmlOff);
            $this->assertStringNotContainsString($logoRel, $qHtmlOff);

            $setting->update(['show_logo_on_print' => true]);
            $dnHtmlOn = view('pdf.delivery_note', ['deliveryNote' => $dn->fresh(['items', 'customer', 'quotation']), 'setting' => $setting])->render();
            $qHtmlOn = view('pdf.quotation', ['quotation' => $quotation->fresh(['items', 'customer']), 'setting' => $setting])->render();
            $this->assertStringContainsString($logoRel, $dnHtmlOn);
            $this->assertStringContainsString($logoRel, $qHtmlOn);

            // Watermark DIBATALKAN
            $invVoid = new Invoice(['status' => 'void', 'sub_total' => 0, 'discount_amount' => 0, 'ppn_amount' => 0, 'total' => 0]);
            $invVoid->setRelation('items', collect());
            $dnVoid = new DeliveryNote(['status' => 'void']);
            $dnVoid->setRelation('items', collect());
            $qVoid = new Quotation(['status' => 'void', 'sub_total' => 0, 'discount_amount' => 0, 'ppn_amount' => 0, 'total' => 0]);
            $qVoid->setRelation('items', collect());

            $this->assertStringContainsString('DIBATALKAN', view('pdf.invoice', ['invoice' => $invVoid, 'setting' => $setting, 'isTest' => false])->render());
            $this->assertStringContainsString('DIBATALKAN', view('pdf.delivery_note', ['deliveryNote' => $dnVoid, 'setting' => $setting])->render());
            $this->assertStringContainsString('DIBATALKAN', view('pdf.quotation', ['quotation' => $qVoid, 'setting' => $setting])->render());

            // PDF Penawaran tanpa PPN tidak mencetak baris PPN
            $qNoPpn = new Quotation(['status' => 'terbit', 'sub_total' => 100000, 'discount_amount' => 0, 'ppn_active' => false, 'ppn_rate' => 11, 'ppn_amount' => 0, 'total' => 100000]);
            $qNoPpn->setRelation('items', collect());
            $this->assertStringNotContainsString('PPN 11%', view('pdf.quotation', ['quotation' => $qNoPpn, 'setting' => $setting])->render());

            $qWithPpn = new Quotation(['status' => 'terbit', 'sub_total' => 100000, 'discount_amount' => 0, 'ppn_active' => true, 'ppn_rate' => 11, 'ppn_amount' => 11000, 'total' => 111000]);
            $qWithPpn->setRelation('items', collect());
            $qWithPpnHtml = view('pdf.quotation', ['quotation' => $qWithPpn, 'setting' => $setting])->render();
            $this->assertStringContainsString('PPN 11%', $qWithPpnHtml);
            $this->assertStringContainsString('11.000', $qWithPpnHtml);
        } finally {
            @unlink($logoFull);
        }
    }
}
