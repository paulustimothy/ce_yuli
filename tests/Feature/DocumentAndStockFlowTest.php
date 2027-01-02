<?php

namespace Tests\Feature;

use App\Filament\Pages\CompanySettingsPage;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Services\DocumentTransitionService;
use App\Services\InitialStockImportService;
use App\Services\ReportService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentAndStockFlowTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();
        $this->customer = Customer::create([
            'name' => 'PT. KARYA TEHNIK LESTARI',
            'address' => "DUSUN 3 RT.001/RW.001\nMALEO POPAYATO TIMUR\nKAB. POHUWATO GORONTALO",
        ]);
        $this->item = Item::create([
            'code' => '41201-4110',
            'name' => 'GEAR SET DPN 7X41 SAMGONG',
            'alt_code' => '41201-JAH01',
            'unit' => 'PCS',
            'cost_price' => 5800000,
            'sell_price' => 6700000,
            'current_stock' => 0,
        ]);
    }

    public function test_lampiran_a_case_6_profit_calculation_excludes_ppn(): void
    {
        app(StockService::class)->adjust($this->item, 5, 'saldo_awal', '2026-12-01');
        $invoice = Invoice::create([
            'date' => '2026-12-14',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'ppn_active' => true,
            'ppn_rate' => 11,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 6700000,
        ]);

        app(DocumentTransitionService::class)->issueInvoice($invoice);

        $profit = app(ReportService::class)->profitReport('2026-12-01', '2026-12-31');
        $this->assertSame(6700000, $profit['total_revenue']);
        $this->assertSame(5800000, $profit['total_hpp']);
        $this->assertSame(900000, $profit['total_profit']);
    }

    public function test_lampiran_a_case_7_sj_to_invoice_stock_and_void_chain(): void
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
            'quantity' => 3,
        ]);

        $transitions->issueDeliveryNote($dn);
        $this->assertEquals(7, $this->item->fresh()->current_stock);

        $invoice = $transitions->convertDeliveryNoteToInvoice($dn);
        $transitions->issueInvoice($invoice);
        $this->assertEquals(7, $this->item->fresh()->current_stock);
        $this->assertSame('belum_lunas', $invoice->fresh()->payment_status);

        // Cannot void SJ while active Invoice exists
        try {
            $transitions->voidDeliveryNote($dn->fresh(), 'Tes');
            $this->fail('Seharusnya gagal void SJ saat faktur aktif');
        } catch (DomainException) {
        }

        // Unpaid Cash invoice can be voided directly without voiding an auto-payment first
        $transitions->voidInvoice($invoice->fresh(), 'Salah harga');
        $this->assertEquals(7, $this->item->fresh()->current_stock);

        $transitions->voidDeliveryNote($dn->fresh(), 'Batal kirim');
        $this->assertEquals(10, $this->item->fresh()->current_stock);
    }

    public function test_lampiran_a_case_8_direct_invoice_stock_and_void(): void
    {
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', '2026-12-01');
        $transitions = app(DocumentTransitionService::class);

        $invoice = Invoice::create([
            'date' => '2026-12-14',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => '2027-01-13',
            'ppn_active' => true,
            'ppn_rate' => 11,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 6700000,
        ]);

        $transitions->issueInvoice($invoice);
        $this->assertEquals(8, $this->item->fresh()->current_stock);

        $transitions->voidInvoice($invoice->fresh(), 'Batal order');
        $this->assertEquals(10, $this->item->fresh()->current_stock);
    }

    public function test_lampiran_a_case_9_insufficient_stock_is_rejected(): void
    {
        app(StockService::class)->adjust($this->item, 1, 'saldo_awal', '2026-12-01');

        $invoice = Invoice::create([
            'date' => '2026-12-14',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 6700000,
        ]);

        $this->expectException(DomainException::class);
        app(DocumentTransitionService::class)->issueInvoice($invoice);
    }

    public function test_quotation_to_sj_to_invoice_inherits_pricing_and_terms(): void
    {
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', '2026-12-01');
        $transitions = app(DocumentTransitionService::class);

        $quotation = Quotation::create([
            'date' => '2026-12-10',
            'valid_until' => today()->addDays(14)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'discount_type' => 'percent',
            'discount_value' => 10,
            'ppn_active' => false,
            'ppn_rate' => 11,
            'payment_type' => 'credit',
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 6000000,
        ]);

        $transitions->issueQuotation($quotation);
        $dn = $transitions->convertQuotationToDeliveryNote($quotation->fresh());
        $transitions->issueDeliveryNote($dn);
        $invoice = $transitions->convertDeliveryNoteToInvoice($dn->fresh());

        $this->assertSame('percent', $invoice->discount_type);
        $this->assertSame(10, $invoice->discount_value);
        $this->assertFalse($invoice->ppn_active);
        $this->assertSame('credit', $invoice->payment_type);
        $this->assertSame(6000000, $invoice->items->first()->unit_price);
        $this->assertSame(10800000, $invoice->total);
    }

    public function test_document_number_service_and_yearly_reset(): void
    {
        Setting::current()->update([
            'invoice_prefix' => '',
            'invoice_digits' => 5,
            'invoice_start_number' => 914,
        ]);
        $svc = app(DocumentNumberService::class);

        $this->assertSame('00914', $svc->generate('invoice', 2026));
        $this->assertSame('00915', $svc->generate('invoice', 2026));
        $this->assertSame('00001', $svc->generate('invoice', 2027));
        $this->assertSame('00002', $svc->generate('invoice', 2027));
        $this->assertSame('SJ-00001', $svc->generate('delivery_note', 2026));
    }

    public function test_excel_initial_stock_import_and_reconcile(): void
    {
        $this->item->delete();
        $path = storage_path('app/test_import_stok.xlsx');
        $importer = app(InitialStockImportService::class);
        $importer->createTemplate($path);

        $preview = $importer->preview($path, 'skip');
        $this->assertSame([], $preview['errors']);
        $this->assertSame(1, $preview['valid_count']);

        $res = $importer->import($path, 'skip');
        $this->assertSame(1, $res['created']);
        $this->assertEquals(10, Item::where('code', '41201-4110')->firstOrFail()->current_stock);
        $this->assertSame([], app(StockService::class)->reconcile());
        @unlink($path);
    }

    public function test_admin_panel_and_test_invoice_pdf_endpoints(): void
    {
        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);

        $this->get('/admin/login')->assertStatus(200);
        foreach ([
            '/admin',
            '/admin/items',
            '/admin/suppliers',
            '/admin/customers',
            '/admin/stock-ins',
            '/admin/stock-adjustments',
            '/admin/stock-movements',
            '/admin/quotations',
            '/admin/delivery-notes',
            '/admin/invoices',
            '/admin/reports-page',
            '/admin/company-settings-page',
            '/admin/import-initial-stock-page',
            '/admin/backup-page',
            '/admin/activity-logs',
        ] as $url) {
            $this->actingAs($user)->get($url)->assertStatus(200);
        }

        $pdfResponse = $this->actingAs($user)->get('/admin/print/test-invoice');
        $pdfResponse->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $pdfResponse->getContent());
    }

    public function test_filament_invoice_quotation_create_view_edit_and_company_settings(): void
    {
        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->actingAs($user);

        // Company settings save must allow empty invoice_prefix without SQL NOT NULL error
        Livewire::test(CompanySettingsPage::class)
            ->call('save')
            ->assertHasNoFormErrors();

        // Creating a draft invoice calculates & saves totals after relationship items are saved
        $createInvoice = Livewire::test(CreateInvoice::class)
            ->set('data.date', '2026-12-16')
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.payment_type', 'cash')
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 2,
                    'unit_price' => 50000,
                    'sub_total' => 100000,
                ],
            ]);

        $this->assertSame('auto', $createInvoice->get('data.stamp_duty_override'));

        $createInvoice->call('create')->assertHasNoFormErrors();

        $invoice = Invoice::latest('id')->firstOrFail();
        $this->assertSame(100000, $invoice->sub_total);
        $this->assertSame(11000, $invoice->ppn_amount);
        $this->assertSame(111000, $invoice->total);
        $this->assertNull($invoice->stamp_duty_override);

        // Viewing and editing an invoice with items must return 200 (no Repeater $record type mismatch)
        $this->get("/admin/invoices/{$invoice->id}")->assertStatus(200);
        $this->get("/admin/invoices/{$invoice->id}/edit")->assertStatus(200);

        Livewire::test(EditInvoice::class, ['record' => $invoice->id])
            ->set('data.discount_value', 10000)
            ->call('save')
            ->assertHasNoFormErrors();

        $invoice->refresh();
        $this->assertSame(90000, $invoice->dpp);
        $this->assertSame(9900, $invoice->ppn_amount);
        $this->assertSame(99900, $invoice->total);

        // Creating a draft quotation calculates & saves totals
        Livewire::test(CreateQuotation::class)
            ->set('data.date', '2026-12-16')
            ->set('data.valid_until', '2026-12-30')
            ->set('data.payment_type', 'cash')
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 2,
                    'unit_price' => 50000,
                    'sub_total' => 100000,
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = Quotation::latest('id')->firstOrFail();
        $this->assertSame(100000, $quotation->sub_total);
        $this->assertSame(11000, $quotation->ppn_amount);
        $this->assertSame(111000, $quotation->total);
    }

    public function test_default_ppn_active_setting_controls_new_invoice_and_quotation_forms(): void
    {
        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner-ppn@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->actingAs($user);

        $this->assertTrue(Setting::current()->default_ppn_active);
        Livewire::test(CreateInvoice::class)->assertSet('data.ppn_active', true);
        Livewire::test(CreateQuotation::class)->assertSet('data.ppn_active', true);

        Livewire::test(CompanySettingsPage::class)
            ->set('data.default_ppn_active', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(Setting::current()->fresh()->default_ppn_active);
        Livewire::test(CreateInvoice::class)->assertSet('data.ppn_active', false);
        Livewire::test(CreateQuotation::class)->assertSet('data.ppn_active', false);
    }
}
