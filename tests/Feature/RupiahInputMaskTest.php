<?php

namespace Tests\Feature;

use App\Filament\Pages\CompanySettingsPage;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\InvoiceResource\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\ItemResource\Pages\CreateItem;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Filament\Resources\StockInResource\Pages\CreateStockIn;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RupiahInputMaskTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();

        $owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->actingAs($owner);

        $this->customer = Customer::create([
            'name' => 'PT. UJI MASK',
            'address' => 'Jl. Test No. 1',
        ]);
        $this->item = Item::create([
            'code' => 'MSK-001',
            'name' => 'Sparepart Jutaan',
            'unit' => 'PCS',
            'cost_price' => 5800000,
            'sell_price' => 6700000,
            'current_stock' => 0,
        ]);
    }

    public function test_item_stock_in_and_settings_strip_thousand_separator_dots(): void
    {
        $expectedMask = 'x-mask:dynamic="$money($input, \',\', \'.\', 0)"';

        Livewire::test(CreateItem::class)
            ->assertSee($expectedMask, false)
            ->fillForm([
                'code' => 'MSK-002',
                'name' => 'Barang Baru',
                'unit' => 'PCS',
                'cost_price' => '1.500.000',
                'sell_price' => '2.250.000',
                'min_stock' => 0,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Item::where('code', 'MSK-002')->firstOrFail();
        $this->assertSame(1500000, $created->cost_price);
        $this->assertSame(2250000, $created->sell_price);

        $supplier = Supplier::create(['name' => 'Supplier A']);
        Livewire::test(CreateStockIn::class)
            ->assertSee($expectedMask, false)
            ->fillForm([
                'date' => '2026-12-25',
                'supplier_id' => $supplier->id,
                'items' => [
                    [
                        'item_id' => $created->id,
                        'quantity' => 2,
                        'cost_price' => '1.200.000',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1200000, StockIn::latest('id')->firstOrFail()->items()->firstOrFail()->cost_price);

        Livewire::test(CompanySettingsPage::class)
            ->assertSee($expectedMask, false)
            ->set('data.stamp_duty_threshold', '10.000.000')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(10000000, Setting::current()->fresh()->stamp_duty_threshold);
    }

    public function test_invoice_and_quotation_forms_calculate_and_save_masked_values(): void
    {
        $expectedMask = 'x-mask:dynamic="$money($input, \',\', \'.\', 0)"';

        Livewire::test(CreateInvoice::class)
            ->assertSee($expectedMask, false)
            ->fillForm([
                'date' => '2026-12-25',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'payment_type' => 'cash',
                'discount_type' => 'nominal',
                'discount_value' => '700.000',
                'ppn_active' => true,
                'ppn_rate' => 11,
                'items' => [
                    [
                        'item_id' => $this->item->id,
                        'item_code' => $this->item->code,
                        'item_name' => $this->item->name,
                        'unit' => $this->item->unit,
                        'quantity' => 1,
                        'unit_price' => '6.700.000',
                        'sub_total' => 6700000,
                    ],
                ],
            ])
            ->assertSee('Rp 6.700.000')
            ->assertSee('Rp 6.660.000')
            ->assertDontSee('di bawah modal')
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::latest('id')->firstOrFail();
        $this->assertSame(6700000, $invoice->sub_total);
        $this->assertSame(700000, $invoice->discount_amount);
        $this->assertSame(6000000, $invoice->dpp);
        $this->assertSame(660000, $invoice->ppn_amount);
        $this->assertSame(6660000, $invoice->total);

        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'date' => '2026-12-25',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'payment_type' => 'cash',
                'items' => [
                    [
                        'item_id' => $this->item->id,
                        'quantity' => 1,
                        'unit_price' => '5.000.000',
                    ],
                ],
            ])
            ->assertSee('di bawah modal')
            ->assertSee('Rp 5.000.000');

        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'date' => '2026-12-25',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'payment_type' => 'cash',
                'discount_type' => 'percent',
                'discount_value' => '100.000',
                'ppn_rate' => 11,
            ])
            ->call('create')
            ->assertHasFormErrors(['discount_value']);

        Livewire::test(CreateQuotation::class)
            ->assertSee($expectedMask, false)
            ->fillForm([
                'date' => '2026-12-25',
                'valid_until' => '2026-12-30',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'payment_type' => 'cash',
                'discount_type' => 'nominal',
                'discount_value' => '700.000',
                'ppn_active' => true,
                'ppn_rate' => 11,
                'items' => [
                    [
                        'item_id' => $this->item->id,
                        'item_code' => $this->item->code,
                        'item_name' => $this->item->name,
                        'unit' => $this->item->unit,
                        'quantity' => 1,
                        'unit_price' => '6.700.000',
                        'sub_total' => 6700000,
                    ],
                ],
            ])
            ->assertSee('Rp 6.660.000')
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = Quotation::latest('id')->firstOrFail();
        $this->assertSame(6660000, $quotation->total);
        $this->assertSame(700000, $quotation->discount_value);
    }

    public function test_payment_actions_strip_thousand_separator_dots(): void
    {
        app(StockService::class)->adjust($this->item, 5, 'saldo_awal', '2026-12-01');

        $invoice = Invoice::create([
            'date' => '2026-12-25',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => '2027-01-25',
            'discount_type' => 'nominal',
            'discount_value' => 0,
            'ppn_active' => false,
            'ppn_rate' => 0,
            'sub_total' => 6000000,
            'dpp' => 6000000,
            'ppn_amount' => 0,
            'total' => 6000000,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 6000000,
            'sub_total' => 6000000,
        ]);
        app(DocumentTransitionService::class)->issueInvoice($invoice);

        Livewire::test(ListInvoices::class)
            ->callTableAction('pay', $invoice, [
                'payment_date' => '2026-12-25',
                'amount' => '1.500.000',
                'method' => 'transfer',
            ])
            ->assertHasNoTableActionErrors();

        Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
            ->callAction('pay', [
                'payment_date' => '2026-12-25',
                'amount' => '1.000.000',
                'method' => 'transfer',
            ])
            ->assertHasNoActionErrors();

        Livewire::test(PaymentsRelationManager::class, [
            'ownerRecord' => $invoice->fresh(),
            'pageClass' => ViewInvoice::class,
        ])
            ->callTableAction('add_payment', data: [
                'payment_date' => '2026-12-25',
                'amount' => '500.000',
                'method' => 'tunai',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(3000000, $invoice->fresh()->paid_amount);
    }
}
