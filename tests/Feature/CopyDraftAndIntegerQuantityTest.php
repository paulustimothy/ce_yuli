<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryNoteResource;
use App\Filament\Resources\DeliveryNoteResource\Pages\CreateDeliveryNote;
use App\Filament\Resources\DeliveryNoteResource\Pages\ListDeliveryNotes;
use App\Filament\Resources\DeliveryNoteResource\Pages\ViewDeliveryNote;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\ItemResource\Pages\CreateItem;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use App\Filament\Resources\QuotationResource;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Filament\Resources\QuotationResource\Pages\ViewQuotation;
use App\Filament\Resources\StockAdjustmentResource\Pages\CreateStockAdjustment;
use App\Filament\Resources\StockInResource;
use App\Filament\Resources\StockInResource\Pages\CreateStockIn;
use App\Filament\Resources\StockInResource\Pages\ListStockIns;
use App\Filament\Resources\StockInResource\Pages\ViewStockIn;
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
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CopyDraftAndIntegerQuantityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Customer $customer;

    private Supplier $supplier;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current()->update(['default_credit_days' => 30]);

        $this->owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->customer = Customer::create(['name' => 'PT. COPY TEST', 'address' => 'Jl. Test 1']);
        $this->supplier = Supplier::create(['name' => 'PT. SUPPLIER COPY']);
        $this->item = Item::create([
            'code' => 'CPY-001',
            'name' => 'Kampas Rem',
            'unit' => 'PCS',
            'cost_price' => 50000,
            'sell_price' => 80000,
            'current_stock' => 0,
        ]);

        app(StockService::class)->adjust($this->item, 20, 'saldo_awal', today()->toDateString());
        $this->actingAs($this->owner);
    }

    public function test_quantity_and_stock_forms_enforce_integer_step_and_reject_decimals(): void
    {
        foreach ([CreateQuotation::class, CreateDeliveryNote::class, CreateInvoice::class, CreateStockIn::class, CreateStockAdjustment::class, CreateItem::class] as $pageClass) {
            Livewire::test($pageClass)
                ->assertSee('step="1"', false)
                ->assertDontSee('step="0.001"', false);
        }

        Livewire::test(CreateItem::class)
            ->fillForm([
                'code' => 'INT-001',
                'name' => 'Item Desimal',
                'unit' => 'PCS',
                'cost_price' => '10.000',
                'sell_price' => '20.000',
                'min_stock' => 1.5,
                'initial_stock' => 2.5,
            ])
            ->call('create')
            ->assertHasFormErrors(['min_stock', 'initial_stock']);

        Livewire::test(CreateStockAdjustment::class)
            ->fillForm([
                'date' => today()->toDateString(),
                'item_id' => $this->item->id,
                'quantity' => 1.5,
                'reason' => 'koreksi',
            ])
            ->call('create')
            ->assertHasFormErrors(['quantity']);

        Livewire::test(CreateStockAdjustment::class)
            ->fillForm([
                'date' => today()->toDateString(),
                'item_id' => $this->item->id,
                'quantity' => -2,
                'reason' => 'koreksi',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::test(CreateQuotation::class)
            ->fillForm([
                'date' => today()->toDateString(),
                'valid_until' => today()->addDays(7)->toDateString(),
                'payment_type' => 'cash',
                'customer_name' => $this->customer->name,
                'items' => [[
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 2.5,
                    'unit_price' => '80.000',
                ]],
            ])
            ->call('create')
            ->assertHasFormErrors(['items.0.quantity']);

        Livewire::test(CreateDeliveryNote::class)
            ->fillForm([
                'date' => today()->toDateString(),
                'customer_name' => $this->customer->name,
                'items' => [[
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 2.5,
                ]],
            ])
            ->call('create')
            ->assertHasFormErrors(['items.0.quantity']);

        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'date' => today()->toDateString(),
                'customer_name' => $this->customer->name,
                'payment_type' => 'cash',
                'items' => [[
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 1.5,
                    'unit_price' => '80.000',
                ]],
            ])
            ->call('create')
            ->assertHasFormErrors(['items.0.quantity']);

        Livewire::test(CreateStockIn::class)
            ->fillForm([
                'date' => today()->toDateString(),
                'supplier_id' => $this->supplier->id,
                'items' => [[
                    'item_id' => $this->item->id,
                    'quantity' => 3.5,
                    'cost_price' => '50.000',
                ]],
            ])
            ->call('create')
            ->assertHasFormErrors(['items.0.quantity']);

        // Read-only current_stock on EditItem formats legacy decimals cleanly as integers
        $this->item->update(['current_stock' => 12.5]);
        Livewire::test(EditItem::class, ['record' => $this->item->id])
            ->assertFormSet(['current_stock' => '13']);
    }

    public function test_copy_draft_action_visibility_and_redirect_across_all_documents(): void
    {
        $transitions = app(DocumentTransitionService::class);

        $cases = [
            [
                fn (): Quotation => $this->makeQuotation(today()->subDays(5)->toDateString(), today()->addDays(5)->toDateString()),
                ListQuotations::class,
                ViewQuotation::class,
                QuotationResource::class,
                fn (Quotation $d) => $transitions->issueQuotation($d),
                fn (Quotation $d) => $transitions->voidQuotation($d, 'Salah input'),
                fn (Quotation $d) => $transitions->copyQuotationAsDraft($d),
            ],
            [
                fn (): DeliveryNote => $this->makeDeliveryNote(today()->subDays(3)->toDateString()),
                ListDeliveryNotes::class,
                ViewDeliveryNote::class,
                DeliveryNoteResource::class,
                fn (DeliveryNote $d) => $transitions->issueDeliveryNote($d),
                fn (DeliveryNote $d) => $transitions->voidDeliveryNote($d, 'Salah kirim'),
                fn (DeliveryNote $d) => $transitions->copyDeliveryNoteAsDraft($d),
            ],
            [
                fn (): Invoice => $this->makeInvoice(today()->subDays(4)->toDateString(), 'credit'),
                ListInvoices::class,
                ViewInvoice::class,
                InvoiceResource::class,
                fn (Invoice $d) => $transitions->issueInvoice($d),
                fn (Invoice $d) => $transitions->voidInvoice($d, 'Salah harga'),
                fn (Invoice $d) => $transitions->copyInvoiceAsDraft($d),
            ],
            [
                fn (): StockIn => $this->makeStockIn(today()->subDays(2)->toDateString()),
                ListStockIns::class,
                ViewStockIn::class,
                StockInResource::class,
                fn (StockIn $d) => $transitions->issueStockIn($d),
                fn (StockIn $d) => $transitions->voidStockIn($d, 'Salah nota'),
                fn (StockIn $d) => $transitions->copyStockInAsDraft($d),
            ],
        ];

        foreach ($cases as [$factory, $listPage, $viewPage, $resourceClass, $issue, $void, $copyService]) {
            $draft = $factory();
            Livewire::test($listPage)->assertTableActionHidden('copy_draft', $draft);
            Livewire::test($viewPage, ['record' => $draft->id])->assertActionHidden('copy_draft');

            $issue($draft);
            $draft->refresh();
            Livewire::test($listPage)->assertTableActionHidden('copy_draft', $draft);
            Livewire::test($viewPage, ['record' => $draft->id])->assertActionHidden('copy_draft');

            try {
                $copyService($draft);
                $this->fail('Expected DomainException when copying non-void document');
            } catch (DomainException) {
                // expected
            }

            $void($draft);
            $voided = $draft->fresh();

            $listAction = Livewire::test($listPage)
                ->assertTableActionVisible('copy_draft', $voided)
                ->callTableAction('copy_draft', $voided);

            $listCopy = $voided::where('status', 'draft')->latest('id')->firstOrFail();
            $listAction->assertRedirect($resourceClass::getUrl('edit', ['record' => $listCopy]));
            $this->assertNull($listCopy->number);
            $this->assertSame(today()->toDateString(), $listCopy->date->toDateString());
            $this->assertNull($listCopy->issued_at);
            $this->assertNull($listCopy->void_reason);
            $this->assertNull($listCopy->voided_at);
            $this->assertCount(1, $listCopy->items);
            $this->assertTrue(ActivityLog::where('action', 'salin_draft')->where('subject_id', $listCopy->id)->exists());

            if ($listCopy instanceof Quotation) {
                $this->assertSame(today()->addDays(10)->toDateString(), $listCopy->valid_until->toDateString());
                $this->assertNull($listCopy->revised_at);
            }
            if ($listCopy instanceof Invoice) {
                $this->assertSame(today()->addDays(30)->toDateString(), $listCopy->due_date->toDateString());
                $this->assertSame(0, $listCopy->paid_amount);
                $this->assertSame('belum_lunas', $listCopy->payment_status);
                $this->assertFalse($listCopy->show_stamp_duty);
                $this->assertSame(0, $listCopy->items->first()->cost_price_snapshot);
            }
            if ($listCopy instanceof StockIn) {
                $this->assertNull($listCopy->items->first()->previous_cost_price);
            }

            $listCopy->delete();

            $viewAction = Livewire::test($viewPage, ['record' => $voided->id])
                ->assertActionVisible('copy_draft')
                ->callAction('copy_draft');

            $viewCopy = $voided::where('status', 'draft')->latest('id')->firstOrFail();
            $this->assertNotSame($voided->id, $viewCopy->id);
            $viewAction->assertRedirect($resourceClass::getUrl('edit', ['record' => $viewCopy]));
        }
    }

    public function test_copy_invoice_and_delivery_note_handle_source_links_safely(): void
    {
        $transitions = app(DocumentTransitionService::class);

        // Scenario A: Invoice from active DN -> keeps delivery_note_id & quotation_id, no double stock deduction
        $quotation = $transitions->issueQuotation($this->makeQuotation(today()->toDateString(), today()->addDays(7)->toDateString()));
        $dn = $transitions->issueDeliveryNote($transitions->convertQuotationToDeliveryNote($quotation));
        $stockAfterDn = $this->item->fresh()->current_stock; // 18

        $invoice = $transitions->issueInvoice($transitions->convertDeliveryNoteToInvoice($dn));
        $transitions->voidInvoice($invoice, 'Salah diskon');

        $copiedLinked = $transitions->copyInvoiceAsDraft($invoice);
        $this->assertSame($dn->id, $copiedLinked->delivery_note_id);
        $this->assertSame($dn->number, $copiedLinked->delivery_note_no);
        $this->assertSame($quotation->id, $copiedLinked->quotation_id);

        $transitions->issueInvoice($copiedLinked);
        $this->assertEquals($stockAfterDn, $this->item->fresh()->current_stock);

        // Scenario B: Both Invoice and DN voided -> Invoice detaches DN, keeps active convertible quotation
        $transitions->voidInvoice($copiedLinked->fresh(), 'Qty salah');
        $transitions->voidDeliveryNote($dn->fresh(), 'Qty salah');

        $copiedStandalone = $transitions->copyInvoiceAsDraft($copiedLinked->fresh());
        $this->assertNull($copiedStandalone->delivery_note_id);
        $this->assertNull($copiedStandalone->delivery_note_no);
        $this->assertSame($quotation->id, $copiedStandalone->quotation_id);
        $copiedStandalone->delete();

        // Scenario C: Quotation voided -> DN copy detaches quotation_id
        $transitions->voidQuotation($quotation->fresh(), 'Revisi batal');
        $copiedDn = $transitions->copyDeliveryNoteAsDraft($dn->fresh());
        $this->assertNull($copiedDn->quotation_id);
        $this->assertSame($quotation->number, $copiedDn->reference_no);
    }

    private function makeQuotation(string $date, string $validUntil): Quotation
    {
        $quotation = Quotation::create([
            'date' => $date,
            'valid_until' => $validUntil,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_address' => $this->customer->address,
            'payment_type' => 'cash',
            'ppn_active' => true,
            'ppn_rate' => 11,
            'revised_at' => now(),
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 80000,
        ]);

        return $quotation;
    }

    private function makeDeliveryNote(string $date): DeliveryNote
    {
        $dn = DeliveryNote::create([
            'date' => $date,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'shipping_address' => $this->customer->address,
            'status' => 'draft',
        ]);
        $dn->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
        ]);

        return $dn;
    }

    private function makeInvoice(string $date, string $paymentType = 'cash'): Invoice
    {
        $invoice = Invoice::create([
            'date' => $date,
            'due_date' => $paymentType === 'credit' ? $date : null,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_address' => $this->customer->address,
            'payment_type' => $paymentType,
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
            'unit_price' => 80000,
        ]);

        return $invoice;
    }

    private function makeStockIn(string $date): StockIn
    {
        $stockIn = StockIn::create([
            'date' => $date,
            'supplier_id' => $this->supplier->id,
            'supplier_invoice_no' => 'NOTA-99',
            'notes' => 'Catatan awal',
            'status' => 'draft',
        ]);
        $stockIn->items()->create([
            'item_id' => $this->item->id,
            'quantity' => 3,
            'cost_price' => 55000,
        ]);

        return $stockIn;
    }
}
