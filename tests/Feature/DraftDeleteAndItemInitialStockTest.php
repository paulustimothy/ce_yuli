<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryNoteResource\Pages\ListDeliveryNotes;
use App\Filament\Resources\DeliveryNoteResource\Pages\ViewDeliveryNote;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\ItemResource\Pages\CreateItem;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use App\Filament\Resources\QuotationResource\Pages\EditQuotation;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Filament\Resources\QuotationResource\Pages\ViewQuotation;
use App\Filament\Resources\StockInResource\Pages\ListStockIns;
use App\Filament\Resources\StockInResource\Pages\ViewStockIn;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DraftDeleteAndItemInitialStockTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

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
        $this->customer = Customer::create(['name' => 'PT. DRAFT TEST']);
        $this->supplier = Supplier::create(['name' => 'PT. SUPPLIER DRAFT']);
        $this->item = Item::create([
            'code' => 'DRF-001',
            'name' => 'Item Draft',
            'unit' => 'PCS',
            'cost_price' => 50000,
            'sell_price' => 80000,
            'current_stock' => 0,
        ]);

        $this->actingAs($this->owner);
    }

    public function test_draft_documents_can_be_deleted_from_list_and_view_pages_and_issued_cannot(): void
    {
        $transitions = app(DocumentTransitionService::class);
        app(StockService::class)->adjust($this->item, 20, 'saldo_awal', today()->toDateString());

        $cases = [
            [fn (): Quotation => $this->makeDraftQuotation(), ListQuotations::class, ViewQuotation::class, fn (Quotation $d) => $transitions->issueQuotation($d)],
            [fn (): DeliveryNote => $this->makeDraftDeliveryNote(), ListDeliveryNotes::class, ViewDeliveryNote::class, fn (DeliveryNote $d) => $transitions->issueDeliveryNote($d)],
            [fn (): Invoice => $this->makeDraftInvoice(), ListInvoices::class, ViewInvoice::class, fn (Invoice $d) => $transitions->issueInvoice($d)],
            [fn (): StockIn => $this->makeDraftStockIn(), ListStockIns::class, ViewStockIn::class, fn (StockIn $d) => $transitions->issueStockIn($d)],
        ];

        foreach ($cases as [$factory, $listPage, $viewPage, $issue]) {
            $draftForList = $factory();
            Livewire::test($listPage)
                ->assertTableActionVisible('delete', $draftForList)
                ->callTableAction('delete', $draftForList);
            $this->assertDatabaseMissing($draftForList->getTable(), ['id' => $draftForList->id]);

            $draftForView = $factory();
            Livewire::test($viewPage, ['record' => $draftForView->id])
                ->assertActionVisible('delete')
                ->callAction('delete')
                ->assertRedirect();
            $this->assertDatabaseMissing($draftForView->getTable(), ['id' => $draftForView->id]);

            $issued = $factory();
            $issue($issued);
            Livewire::test($listPage)->assertTableActionHidden('delete', $issued->fresh());
            Livewire::test($viewPage, ['record' => $issued->id])->assertActionHidden('delete');
        }

        // Issued quotation stays editable, but delete action stays hidden
        $issuedQuotation = Quotation::where('status', 'terbit')->firstOrFail();
        Livewire::test(EditQuotation::class, ['record' => $issuedQuotation->id])
            ->assertActionHidden('delete');

        // Deleting converted drafts frees parent documents to be converted again
        $draftDn = $transitions->convertQuotationToDeliveryNote($issuedQuotation);
        $this->assertTrue($issuedQuotation->fresh()->hasActiveConversion());
        Livewire::test(ListDeliveryNotes::class)->callTableAction('delete', $draftDn);
        $this->assertFalse($issuedQuotation->fresh()->hasActiveConversion());

        $issuedDn = DeliveryNote::where('status', 'terbit')->firstOrFail();
        $draftInv = $transitions->convertDeliveryNoteToInvoice($issuedDn);
        $this->assertTrue($issuedDn->fresh()->hasActiveInvoice());
        Livewire::test(ListInvoices::class)->callTableAction('delete', $draftInv);
        $this->assertFalse($issuedDn->fresh()->hasActiveInvoice());
    }

    public function test_creating_item_with_initial_stock_records_saldo_awal_and_reconciles(): void
    {
        Livewire::test(CreateItem::class)
            ->fillForm([
                'code' => 'AWL-001',
                'name' => 'Filter Oli',
                'unit' => 'PCS',
                'cost_price' => '1.500.000',
                'sell_price' => '2.000.000',
                'min_stock' => 2,
                'initial_stock' => 12.5,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Item::where('code', 'AWL-001')->firstOrFail();
        $this->assertSame(12.5, $created->current_stock);

        $movement = StockMovement::where('item_id', $created->id)->firstOrFail();
        $this->assertSame('saldo_awal', $movement->type);
        $this->assertSame(12.5, $movement->quantity);
        $this->assertSame(1500000, $movement->unit_cost);
        $this->assertSame('Stok Awal', $movement->notes);
        $this->assertSame($this->owner->id, $movement->user_id);
        $this->assertSame([], app(StockService::class)->reconcile());

        Livewire::test(EditItem::class, ['record' => $created->id])
            ->assertFormFieldIsHidden('initial_stock')
            ->assertFormFieldIsDisabled('current_stock');

        // Zero or blank initial stock creates no movement
        Livewire::test(CreateItem::class)
            ->fillForm([
                'code' => 'AWL-002',
                'name' => 'Busi',
                'unit' => 'PCS',
                'cost_price' => '25.000',
                'sell_price' => '40.000',
                'min_stock' => 0,
                'initial_stock' => null,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $blankItem = Item::where('code', 'AWL-002')->firstOrFail();
        $this->assertSame(0.0, $blankItem->current_stock);
        $this->assertSame(0, StockMovement::where('item_id', $blankItem->id)->count());

        // Negative initial stock is rejected
        Livewire::test(CreateItem::class)
            ->fillForm([
                'code' => 'AWL-NEG',
                'name' => 'Barang Minus',
                'unit' => 'PCS',
                'cost_price' => '10.000',
                'sell_price' => '20.000',
                'initial_stock' => -1,
            ])
            ->call('create')
            ->assertHasFormErrors(['initial_stock']);

        $this->assertDatabaseMissing('items', ['code' => 'AWL-NEG']);
    }

    private function makeDraftQuotation(): Quotation
    {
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

        return $quotation;
    }

    private function makeDraftDeliveryNote(): DeliveryNote
    {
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

        return $dn;
    }

    private function makeDraftInvoice(): Invoice
    {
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

        return $invoice;
    }

    private function makeDraftStockIn(): StockIn
    {
        $stockIn = StockIn::create([
            'date' => today()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $stockIn->items()->create([
            'item_id' => $this->item->id,
            'quantity' => 2,
            'cost_price' => 50000,
        ]);

        return $stockIn;
    }
}
