<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryNoteResource;
use App\Filament\Resources\DeliveryNoteResource\Pages\CreateDeliveryNote;
use App\Filament\Resources\DeliveryNoteResource\Pages\EditDeliveryNote;
use App\Filament\Resources\DeliveryNoteResource\Pages\ViewDeliveryNote;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\QuotationResource;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Filament\Resources\QuotationResource\Pages\EditQuotation;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Filament\Resources\QuotationResource\Pages\ViewQuotation;
use App\Filament\Resources\StockInResource;
use App\Filament\Resources\StockInResource\Pages\CreateStockIn;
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
use App\Services\StockService;
use Filament\Support\Enums\Size;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentPrintFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Customer $customer;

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
        $this->actingAs($this->owner);

        $this->customer = Customer::create([
            'name' => 'PT. ALUR CETAK',
            'address' => 'Jl. Merdeka No. 1',
        ]);

        $this->item = Item::create([
            'code' => 'PART-001',
            'name' => 'Filter Oli Mesin',
            'unit' => 'PCS',
            'cost_price' => 60000,
            'sell_price' => 100000,
            'current_stock' => 0,
        ]);
    }

    public function test_invoice_save_and_print_confirms_issues_deducts_stock_once_and_keeps_cash_unpaid(): void
    {
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', today()->toDateString());

        $component = Livewire::test(CreateInvoice::class)
            ->set('data.date', today()->toDateString())
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.payment_type', 'cash')
            ->set('data.ppn_active', true)
            ->set('data.ppn_rate', 11)
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 2,
                    'unit_price' => '100.000',
                    'sub_total' => 200000,
                ],
            ]);

        $summary = InvoiceResource::saveAndPrintSummary($component->instance()->form->getRawState())->toHtml();
        $this->assertStringContainsString('PT. ALUR CETAK', $summary);
        $this->assertStringContainsString('1 barang', $summary);
        $this->assertStringContainsString('Rp 222.000', $summary);
        $this->assertStringContainsString('Aktif (11%)', $summary);
        $this->assertStringContainsString('tidak bisa diedit', $summary);

        $this->assertStringContainsString('mountAction', $component->html());
        $component->assertActionExists('saveAndPrint', fn ($action): bool => $action->isConfirmationRequired());
        $component->callAction('saveAndPrint')->assertHasNoFormErrors();

        $invoice = Invoice::sole();
        $component->assertRedirect(InvoiceResource::getUrl('view', ['record' => $invoice]));
        $this->assertSame('terbit', $invoice->status);
        $this->assertNotNull($invoice->number);
        $this->assertSame(222000, $invoice->total);
        $this->assertSame('belum_lunas', $invoice->payment_status);
        $this->assertEquals(8.0, $this->item->fresh()->current_stock);
        $this->assertFalse($this->owner->can('update', $invoice));
        $this->get(InvoiceResource::getUrl('edit', ['record' => $invoice]))->assertForbidden();

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->assertActionExists('pdf', fn ($action): bool => $action->getLabel() === 'Cetak PDF' && $action->getSize() === Size::Large);
    }

    public function test_invoice_save_and_print_keeps_draft_on_insufficient_stock_and_retry_reuses_same_draft(): void
    {
        app(StockService::class)->adjust($this->item, 1, 'saldo_awal', today()->toDateString());

        $component = Livewire::test(CreateInvoice::class)
            ->set('data.date', today()->toDateString())
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.payment_type', 'cash')
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 3,
                    'unit_price' => 100000,
                    'sub_total' => 300000,
                ],
            ])
            ->callAction('saveAndPrint');

        $draft = Invoice::sole();
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->number);
        $this->assertEquals(1.0, $this->item->fresh()->current_stock);
        $component->assertRedirect(InvoiceResource::getUrl('edit', ['record' => $draft]));

        // Second click on same CreateInvoice instance must not duplicate draft
        $component->callAction('saveAndPrint');
        $component->call('create');
        $this->assertSame(1, Invoice::count());

        // Restock and retry on EditInvoice issues that same draft
        app(StockService::class)->adjust($this->item->fresh(), 4, 'masuk', today()->toDateString());

        Livewire::test(EditInvoice::class, ['record' => $draft->id])
            ->callAction('saveAndPrint')
            ->assertRedirect(InvoiceResource::getUrl('view', ['record' => $draft]));

        $this->assertSame(1, Invoice::count());
        $this->assertSame('terbit', $draft->fresh()->status);
        $this->assertNotNull($draft->fresh()->number);
        $this->assertEquals(2.0, $this->item->fresh()->current_stock);
    }

    public function test_invoice_from_delivery_note_save_and_print_does_not_double_deduct_stock(): void
    {
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', today()->toDateString());
        $transitions = app(DocumentTransitionService::class);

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

        Livewire::test(EditInvoice::class, ['record' => $invoice->id])
            ->callAction('saveAndPrint')
            ->assertRedirect(InvoiceResource::getUrl('view', ['record' => $invoice]));

        $this->assertSame('terbit', $invoice->fresh()->status);
        $this->assertEquals(8.0, $this->item->fresh()->current_stock);
    }

    public function test_delivery_note_save_and_print_failure_retry_and_double_click_guard(): void
    {
        app(StockService::class)->adjust($this->item, 1, 'saldo_awal', today()->toDateString());

        $component = Livewire::test(CreateDeliveryNote::class)
            ->set('data.date', today()->toDateString())
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 3,
                ],
            ]);

        $summary = DeliveryNoteResource::saveAndPrintSummary($component->instance()->form->getRawState())->toHtml();
        $this->assertStringContainsString('PT. ALUR CETAK', $summary);
        $this->assertStringContainsString('1 barang', $summary);
        $this->assertStringContainsString('tidak bisa diedit', $summary);
        $this->assertStringNotContainsString('PPN', $summary);

        $component->callAction('saveAndPrint');

        $draft = DeliveryNote::sole();
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->number);
        $this->assertEquals(1.0, $this->item->fresh()->current_stock);
        $component->assertRedirect(DeliveryNoteResource::getUrl('edit', ['record' => $draft]));

        // Duplicate create/saveAndPrint on same CreateDeliveryNote must not create another SJ
        $component->callAction('saveAndPrint');
        $component->call('create');
        $this->assertSame(1, DeliveryNote::count());

        app(StockService::class)->adjust($this->item->fresh(), 4, 'masuk', today()->toDateString());

        Livewire::test(EditDeliveryNote::class, ['record' => $draft->id])
            ->callAction('saveAndPrint')
            ->assertRedirect(DeliveryNoteResource::getUrl('view', ['record' => $draft]));

        $this->assertSame('terbit', $draft->fresh()->status);
        $this->assertNotNull($draft->fresh()->number);
        $this->assertEquals(2.0, $this->item->fresh()->current_stock);
        $this->assertFalse($this->owner->can('update', $draft->fresh()));
        $this->get(DeliveryNoteResource::getUrl('edit', ['record' => $draft]))->assertForbidden();

        Livewire::test(ViewDeliveryNote::class, ['record' => $draft->id])
            ->assertActionExists('pdf', fn ($action): bool => $action->getLabel() === 'Cetak PDF' && $action->getSize() === Size::Large);
    }

    public function test_quotation_saves_numbered_without_draft_and_hides_issue_action(): void
    {
        $component = Livewire::test(CreateQuotation::class)
            ->set('data.date', '2026-12-25')
            ->set('data.valid_until', '2027-01-08')
            ->set('data.payment_type', 'cash')
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.ppn_active', false)
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 2,
                    'unit_price' => 100000,
                    'sub_total' => 200000,
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = Quotation::sole();
        $component->assertRedirect(QuotationResource::getUrl('view', ['record' => $quotation]));
        $this->assertSame('terbit', $quotation->status);
        $this->assertNotNull($quotation->number);
        $this->assertNull($quotation->revised_at);
        $this->assertSame(200000, $quotation->total);

        $html = view('pdf.quotation', [
            'quotation' => $quotation->fresh(['items', 'customer']),
            'setting' => Setting::current(),
        ])->render();
        $this->assertStringContainsString($quotation->number, $html);
        $this->assertStringNotContainsString('DRAFT', $html);
        $this->assertStringNotContainsString('TANGGAL REVISI', $html);

        Livewire::test(ListQuotations::class)->assertTableActionDoesNotExist('issue');
        Livewire::test(ViewQuotation::class, ['record' => $quotation->id])
            ->assertActionDoesNotExist('issue')
            ->assertActionVisible('edit')
            ->assertActionExists('pdf', fn ($action): bool => $action->getSize() === Size::Large);
        Livewire::test(EditQuotation::class, ['record' => $quotation->id])->assertActionDoesNotExist('issue');
    }

    public function test_quotation_revises_with_same_number_logs_total_change_prints_revision_date_and_locks_after_decision_or_conversion(): void
    {
        $transitions = app(DocumentTransitionService::class);

        $quotation = Quotation::create([
            'date' => '2026-12-20',
            'valid_until' => '2027-01-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 100000,
            'sub_total' => 100000,
        ]);
        $transitions->issueQuotation($quotation);
        $originalNumber = $quotation->fresh()->number;
        $originalYear = $quotation->fresh()->doc_year;

        // Change date into 2027 and change unit_price
        Livewire::test(EditQuotation::class, ['record' => $quotation->id])
            ->set('data.date', '2027-01-05')
            ->set('data.valid_until', '2027-01-20')
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 1,
                    'unit_price' => 150000,
                    'sub_total' => 150000,
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(QuotationResource::getUrl('view', ['record' => $quotation]));

        $quotation->refresh();
        $this->assertSame($originalNumber, $quotation->number);
        $this->assertSame($originalYear, $quotation->doc_year);
        $this->assertSame(150000, $quotation->total);
        $this->assertNotNull($quotation->revised_at);

        $revisiLog = ActivityLog::where('action', 'revisi')
            ->where('subject_id', $quotation->id)
            ->first();
        $this->assertNotNull($revisiLog);
        $this->assertSame(100000, $revisiLog->properties['old_total']);
        $this->assertSame(150000, $revisiLog->properties['new_total']);

        $html = view('pdf.quotation', [
            'quotation' => $quotation->fresh(['items', 'customer']),
            'setting' => Setting::current(),
        ])->render();
        $this->assertStringContainsString('TANGGAL REVISI', $html);

        // Lock after approval
        $transitions->approveQuotation($quotation);
        $this->assertFalse($this->owner->can('update', $quotation->fresh()));
        $this->get(QuotationResource::getUrl('edit', ['record' => $quotation]))->assertForbidden();
        Livewire::test(ViewQuotation::class, ['record' => $quotation->id])->assertActionHidden('edit');

        // Lock after rejection
        $rejected = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $rejected->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 100000,
        ]);
        $transitions->issueQuotation($rejected);
        $transitions->rejectQuotation($rejected);
        $this->assertFalse($this->owner->can('update', $rejected->fresh()));

        // Lock after conversion
        $converted = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $converted->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 100000,
        ]);
        $transitions->issueQuotation($converted);
        $transitions->convertQuotationToDeliveryNote($converted);
        $this->assertFalse($this->owner->can('update', $converted->fresh()));
    }

    public function test_legacy_draft_quotation_can_still_be_printed_and_promoted_on_save(): void
    {
        $legacyDraft = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $legacyDraft->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 100000,
            'sub_total' => 100000,
        ]);

        // Can still print and delete legacy draft
        $this->assertTrue($this->owner->can('update', $legacyDraft));
        $this->assertTrue($this->owner->can('delete', $legacyDraft));
        $this->get(route('print.quotation', $legacyDraft))->assertOk();

        // Saving legacy draft in EditQuotation assigns a number and promotes it to terbit (without revised_at)
        Livewire::test(EditQuotation::class, ['record' => $legacyDraft->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(QuotationResource::getUrl('view', ['record' => $legacyDraft]));

        $legacyDraft->refresh();
        $this->assertSame('terbit', $legacyDraft->status);
        $this->assertNotNull($legacyDraft->number);
        $this->assertNull($legacyDraft->revised_at);

        $html = view('pdf.quotation', [
            'quotation' => $legacyDraft->fresh(['items', 'customer']),
            'setting' => Setting::current(),
        ])->render();
        $this->assertStringNotContainsString('DRAFT', $html);
    }

    public function test_ui1_invoice_select_price_list_badges_and_stock_in_save_and_issue(): void
    {
        $options = Item::searchSelectOptions('PART-001', withStock: true, withPrice: true);
        $this->assertStringContainsString('Rp 100.000', $options[$this->item->id]);
        $this->assertStringContainsString('Stok: 0 PCS', $options[$this->item->id]);

        $draft = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'draft',
            'payment_status' => 'belum_lunas',
        ]);
        $void = Invoice::create([
            'date' => today()->toDateString(),
            'number' => 'VOID-001',
            'doc_year' => (int) now()->year,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'void',
            'payment_status' => 'belum_lunas',
        ]);
        Livewire::test(ListInvoices::class)
            ->assertCanSeeTableRecords([$draft, $void])
            ->assertTableColumnFormattedStateSet('payment_status', '-', $draft)
            ->assertTableColumnFormattedStateSet('payment_status', '-', $void);

        $supplier = Supplier::create(['name' => 'PT. SUPPLIER UI']);
        $component = Livewire::test(CreateStockIn::class)
            ->set('data.date', today()->toDateString())
            ->set('data.supplier_id', $supplier->id)
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'quantity' => 5,
                    'cost_price' => '70.000',
                ],
            ])
            ->assertActionExists('saveAndIssue', fn ($action): bool => $action->getLabel() === 'Simpan & Terbitkan' && $action->isConfirmationRequired())
            ->callAction('saveAndIssue')
            ->assertHasNoFormErrors();

        $stockIn = StockIn::sole();
        $component->assertRedirect(StockInResource::getUrl('view', ['record' => $stockIn]));
        $this->assertSame('terbit', $stockIn->status);
        $this->assertEquals(5.0, $this->item->fresh()->current_stock);
        $this->assertSame(70000, $this->item->fresh()->cost_price);

        // Second click on same CreateStockIn must not duplicate StockIn
        $component->callAction('saveAndIssue');
        $component->call('create');
        $this->assertSame(1, StockIn::count());
    }
}
