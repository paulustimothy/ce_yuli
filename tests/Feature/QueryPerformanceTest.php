<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ItemResource;
use App\Filament\Resources\ItemResource\Pages\ListItems;
use App\Filament\Resources\StockMovementResource\Pages\ListStockMovements;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class QueryPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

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
    }

    public function test_setting_current_is_memoized_per_request_and_refreshed_on_update(): void
    {
        Setting::clearCache();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = Setting::current();
        $second = Setting::current();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $queries);

        $first->update(['company_name' => 'PT. UPDATED']);
        $this->assertSame('PT. UPDATED', Setting::current()->company_name);
    }

    public function test_navigation_badges_are_cached_and_invalidated_on_write(): void
    {
        Item::create([
            'code' => 'LOW-01',
            'name' => 'Low Stock Item',
            'unit' => 'PCS',
            'min_stock' => 5,
            'current_stock' => 2,
            'is_active' => true,
        ]);

        // First call warms cache
        $this->assertSame('1', ItemResource::getNavigationBadge());

        // Second call hits cache with zero SQL queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame('1', ItemResource::getNavigationBadge());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], $queries);

        // Creating another low-stock item invalidates the cache
        Item::create([
            'code' => 'LOW-02',
            'name' => 'Low Stock Item 2',
            'unit' => 'PCS',
            'min_stock' => 5,
            'current_stock' => 1,
            'is_active' => true,
        ]);
        $this->assertSame('2', ItemResource::getNavigationBadge());

        $customer = Customer::create(['name' => 'PT. BADGE']);
        Invoice::create([
            'number' => 'INV-001',
            'date' => today(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'payment_type' => 'credit',
            'due_date' => today()->subDay(),
            'total' => 100000,
            'payment_status' => 'belum_lunas',
            'status' => 'terbit',
        ]);

        $this->assertSame('1', InvoiceResource::getNavigationBadge());
        $this->assertSame('danger', InvoiceResource::getNavigationBadgeColor());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame('1', InvoiceResource::getNavigationBadge());
        $this->assertSame('danger', InvoiceResource::getNavigationBadgeColor());
        $invQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], $invQueries);
    }

    public function test_stock_movements_defers_loading_defaults_to_current_month_and_skips_like_search(): void
    {
        $item = Item::create(['code' => 'MOV-01', 'name' => 'Item Mutasi', 'unit' => 'PCS']);
        $stockService = app(StockService::class);
        $stockService->adjust($item, 5, 'masuk', today()->toDateString(), null, 'Mutasi Bulan Ini');
        $stockService->adjust($item, 5, 'masuk', today()->subMonths(2)->toDateString(), null, 'Mutasi Lama');

        // Initial render with deferLoading does not display table rows yet
        Livewire::test(ListStockMovements::class)
            ->assertDontSee('Mutasi Bulan Ini')
            ->assertDontSee('Mutasi Lama')
            ->loadTable()
            ->assertSee('Mutasi Bulan Ini')
            ->assertDontSee('Mutasi Lama');
    }

    public function test_vehicle_model_is_searchable_in_async_select_and_item_resource(): void
    {
        Item::create([
            'code' => 'VH-001',
            'name' => 'Kampas Rem Depan',
            'vehicle_model' => 'HINO DUTRO 130HD',
            'unit' => 'SET',
        ]);
        Item::create([
            'code' => 'VH-002',
            'name' => 'Kampas Rem Belakang',
            'vehicle_model' => 'ISUZU ELF',
            'unit' => 'SET',
        ]);

        $results = Item::searchSelectOptions('DUTRO');
        $this->assertCount(1, $results);
        $this->assertStringContainsString('VH-001', reset($results));

        Livewire::test(ListItems::class)
            ->set('tableSearch', 'DUTRO')
            ->assertSee('VH-001')
            ->assertDontSee('VH-002');
    }
}
