<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ValidationAndReconcileWp6Test extends TestCase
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

        $this->customer = Customer::create(['name' => 'PT. VALIDASI']);
        $this->item = Item::create([
            'code' => 'VAL-01',
            'name' => 'Barang Validasi',
            'unit' => 'PCS',
            'cost_price' => 10000,
            'sell_price' => 15000,
        ]);
    }

    public function test_calculator_and_transition_service_reject_invalid_quantities(): void
    {
        $calc = app(InvoiceCalculatorService::class);

        try {
            $calc->calculateTotals([['quantity' => -2, 'unit_price' => 10000]]);
            $this->fail('Seharusnya menolak qty negatif.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('negatif', $e->getMessage());
        }

        $inv = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $inv->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 0,
            'unit_price' => 10000,
        ]);

        try {
            app(DocumentTransitionService::class)->issueInvoice($inv);
            $this->fail('Seharusnya menolak qty 0 saat terbit faktur.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('lebih dari 0', $e->getMessage());
        }
    }

    public function test_invoice_and_quotation_forms_validate_dates_ppn_and_percent_discount(): void
    {
        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'date' => '2026-12-20',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'payment_type' => 'credit',
                'due_date' => '2026-12-19',
                'discount_type' => 'percent',
                'discount_value' => 120,
                'ppn_rate' => 150,
            ])
            ->call('create')
            ->assertHasFormErrors(['due_date', 'discount_value', 'ppn_rate']);

        Livewire::test(CreateQuotation::class)
            ->fillForm([
                'date' => '2026-12-20',
                'valid_until' => '2026-12-18',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'payment_type' => 'cash',
                'discount_type' => 'percent',
                'discount_value' => 101,
                'ppn_rate' => -5,
            ])
            ->call('create')
            ->assertHasFormErrors(['valid_until', 'discount_value', 'ppn_rate']);
    }

    public function test_stock_reconcile_fix_warns_and_recomputes_per_item(): void
    {
        StockMovement::create([
            'item_id' => $this->item->id,
            'type' => 'saldo_awal',
            'quantity' => 7.5,
            'unit_cost' => 10000,
            'movement_date' => today()->toDateString(),
        ]);
        $this->item->update(['current_stock' => 2.0]);

        $this->artisan('stock:reconcile --fix')
            ->expectsOutputToContain('di luar jam operasional ramai')
            ->assertSuccessful();

        $this->assertEquals(7.5, $this->item->fresh()->current_stock);
        $this->assertSame([], app(StockService::class)->reconcile(false));
    }
}
