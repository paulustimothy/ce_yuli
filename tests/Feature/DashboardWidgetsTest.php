<?php

namespace Tests\Feature;

use App\Filament\Pages\BackupPage;
use App\Filament\Pages\ImportInitialStockPage;
use App\Filament\Pages\ReportsPage;
use App\Filament\Widgets\BackupAlertWidget;
use App\Filament\Widgets\InvoicePaymentBreakdownChartWidget;
use App\Filament\Widgets\OverdueInvoicesWidget;
use App\Filament\Widgets\OwnerStatsWidget;
use App\Filament\Widgets\RecentInvoicesWidget;
use App\Filament\Widgets\SalesAndPaymentsChartWidget;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardWidgetsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Customer $customer;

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

        $this->customer = Customer::create(['name' => 'PT. TEST']);
        $this->actingAs($this->owner);
    }

    public function test_dashboard_and_widgets_render_with_empty_and_populated_data(): void
    {
        // Empty state
        $this->get('/admin')->assertStatus(200);
        Livewire::test(OwnerStatsWidget::class)->assertStatus(200);
        Livewire::test(SalesAndPaymentsChartWidget::class)->assertStatus(200);
        Livewire::test(InvoicePaymentBreakdownChartWidget::class)->assertStatus(200);
        Livewire::test(RecentInvoicesWidget::class)->assertStatus(200);
        Livewire::test(OverdueInvoicesWidget::class)->assertStatus(200);

        $inv = Invoice::create([
            'number' => 'INV-2026-0001',
            'date' => today(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => today()->subDays(3),
            'total' => 1500000,
            'paid_amount' => 500000,
            'payment_status' => 'sebagian',
            'status' => 'terbit',
        ]);

        Payment::create([
            'invoice_id' => $inv->id,
            'payment_date' => today(),
            'amount' => 500000,
            'method' => 'transfer',
            'is_void' => false,
        ]);

        $this->get('/admin')->assertStatus(200);

        Livewire::test(OwnerStatsWidget::class)
            ->assertSee('Penjualan Bulan Ini')
            ->assertSee('Rp 1.500.000')
            ->assertSee('Pembayaran Masuk')
            ->assertSee('Rp 500.000')
            ->assertSee('Total Piutang')
            ->assertSee('Rp 1.000.000')
            ->assertDontSeeHtml('<svg');

        Livewire::test(SalesAndPaymentsChartWidget::class)
            ->assertSee('Tren Penjualan & Pembayaran')
            ->assertSeeHtml('fi-dropdown')
            ->assertDontSeeHtml('<select')
            ->set('filter', '7_days')
            ->assertSee('Penjualan Rp 1.500.000')
            ->set('filter', '30_days')
            ->assertStatus(200)
            ->set('filter', 'invalid_value')
            ->assertStatus(200);

        Livewire::test(InvoicePaymentBreakdownChartWidget::class)
            ->assertSee('Status Pembayaran Faktur')
            ->assertSeeHtml('fi-dropdown')
            ->assertDontSeeHtml('<select')
            ->set('filter', 'month')
            ->assertSee('Proporsi nilai faktur terbit bulan')
            ->set('filter', 'all')
            ->assertSee('Proporsi nilai seluruh faktur terbit');

        $this->get('/admin/reports-page')
            ->assertStatus(200)
            ->assertSee('Total Penjualan')
            ->assertSee('Ekspor Excel');

        Livewire::test(ReportsPage::class)
            ->assertSee('INV-2026-0001')
            ->set('data.report_type', 'receivables')
            ->assertSee('Total Piutang Belum Lunas')
            ->set('data.receivables_mode', 'customer')
            ->assertSee('Subtotal Piutang per Pelanggan')
            ->set('data.report_type', 'profit')
            ->assertSee('Laba Kotor')
            ->set('data.profit_mode', 'item')
            ->assertSee('Nama Item')
            ->set('data.report_type', 'stock')
            ->assertSee('Total Nilai Persediaan')
            ->set('data.report_type', 'purchases')
            ->assertSee('Total Pembelian');

        Livewire::test(BackupPage::class)
            ->assertStatus(200)
            ->assertSee('Daftar File Backup')
            ->assertSee('Jalankan Backup Sekarang');

        Livewire::test(ImportInitialStockPage::class)
            ->assertStatus(200)
            ->assertSee('Pratinjau Data');

        Livewire::test(RecentInvoicesWidget::class)
            ->assertSee('INV-2026-0001')
            ->assertSee('Sebagian');

        Livewire::test(OverdueInvoicesWidget::class)
            ->assertSee('INV-2026-0001');
    }

    public function test_dashboard_performance_settings_and_chart_cache(): void
    {
        $this->assertFalse(BackupAlertWidget::isLazyLoaded());
        $this->assertFalse(OwnerStatsWidget::isLazyLoaded());
        $this->assertFalse(SalesAndPaymentsChartWidget::isLazyLoaded());
        $this->assertFalse(InvoicePaymentBreakdownChartWidget::isLazyLoaded());
        $this->assertTrue(RecentInvoicesWidget::isLazyLoaded());
        $this->assertTrue(OverdueInvoicesWidget::isLazyLoaded());
        $this->assertSame('24rem', (new RecentInvoicesWidget)->getPlaceholderHeight());
        $this->assertSame('16rem', (new OverdueInvoicesWidget)->getPlaceholderHeight());

        $this->get('/admin')
            ->assertStatus(200)
            ->assertDontSee('fonts.bunny.net')
            ->assertSeeHtml('.dark .fi-ta-cell .fi-ta-placeholder{color:var(--gray-400)}');

        Invoice::create([
            'number' => 'INV-2026-CACHE',
            'date' => today(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'total' => 250000,
            'paid_amount' => 250000,
            'payment_status' => 'lunas',
            'status' => 'terbit',
        ]);

        // First render warms cache
        Livewire::test(InvoicePaymentBreakdownChartWidget::class)->assertStatus(200);

        // Second render hits cache without querying invoices
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(InvoicePaymentBreakdownChartWidget::class)->assertStatus(200);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $invoiceQueries = array_filter(
            $queries,
            fn (array $q): bool => str_contains($q['query'], '"invoices"') || str_contains($q['query'], '`invoices`'),
        );
        $this->assertSame([], array_values($invoiceQueries));

        // Mutating an invoice invalidates the cached chart dataset
        Invoice::create([
            'number' => 'INV-2026-CACHE-2',
            'date' => today(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => today()->addDays(7),
            'total' => 100000,
            'paid_amount' => 0,
            'payment_status' => 'belum_lunas',
            'status' => 'terbit',
        ]);

        Livewire::test(InvoicePaymentBreakdownChartWidget::class)
            ->assertSee('Lunas (1)')
            ->assertSee('Belum Lunas (1)');
    }
}
