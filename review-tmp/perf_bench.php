<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Filament\Pages\ReportsPage;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use App\Filament\Resources\ItemResource\RelationManagers\StockMovementsRelationManager;
use App\Filament\Widgets\InvoicePaymentBreakdownChartWidget;
use App\Filament\Widgets\OverdueInvoicesWidget;
use App\Filament\Widgets\OwnerStatsWidget;
use App\Filament\Widgets\RecentInvoicesWidget;
use App\Filament\Widgets\SalesAndPaymentsChartWidget;
use App\Models\Customer;
use App\Models\Item;
use App\Models\User;
use App\Services\ReportService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

$owner = User::where('role', 'owner')->firstOrFail();
auth()->login($owner);

function bench(string $label, callable $fn): mixed
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $memBefore = memory_get_usage(true);
    $t0 = microtime(true);
    $result = $fn();
    $ms = (microtime(true) - $t0) * 1000;
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $memDelta = (memory_get_usage(true) - $memBefore) / 1048576;
    $peak = memory_get_peak_usage(true) / 1048576;

    echo sprintf(
        "%-52s | %8.1f ms | %4d queries | +%6.2f MB (peak %6.2f MB)\n",
        $label,
        $ms,
        count($queries),
        $memDelta,
        $peak
    );

    return $result;
}

echo "=== COUNTS ===\n";
echo sprintf(
    "items=%d, customers=%d, suppliers=%d, invoices=%d, invoice_items=%d, stock_movements=%d, payments=%d\n\n",
    DB::table('items')->count(),
    DB::table('customers')->count(),
    DB::table('suppliers')->count(),
    DB::table('invoices')->count(),
    DB::table('invoice_items')->count(),
    DB::table('stock_movements')->count(),
    DB::table('payments')->count()
);

echo "=== 1. SERVICE & QUERY BENCHMARKS ===\n";
bench('Item::searchSelectOptions("PART 50000")', fn () => Item::searchSelectOptions('PART 50000', true));
bench('Item::searchSelectOptions("SKL-099999")', fn () => Item::searchSelectOptions('SKL-099999', true));
bench('Item::searchSelectOptions("") empty', fn () => Item::searchSelectOptions('', true));
bench('Item::lowStock()->count()', fn () => Item::lowStock()->count());
bench('Customer::orderBy(name)->pluck (preload 20k)', fn () => Customer::orderBy('name')->pluck('name', 'id')->all());

$sampleItem = Item::orderBy('id', 'desc')->firstOrFail();
bench('StockService::reconcile(false)', fn () => app(StockService::class)->reconcile(false));

$reports = app(ReportService::class);
bench('Report summary: stock (100k items)', fn () => $reports->summary('stock', '2026-01-01', '2026-12-31', false));
bench('Report paginate: stock p1 (100k items)', fn () => $reports->paginate('stock', '2026-01-01', '2026-12-31', false, null, null, null, 1, 25));
bench('Report paginate: stock search "PART 50000"', fn () => $reports->paginate('stock', '2026-01-01', '2026-12-31', false, 'PART 50000', null, null, 1, 25));
bench('Report summary: sales (full year 2025)', fn () => $reports->summary('sales', '2025-01-01', '2025-12-31', false));
bench('Report paginate: sales (full year 2025)', fn () => $reports->paginate('sales', '2025-01-01', '2025-12-31', false, null, null, null, 1, 25));
bench('Report summary: profit_invoice (1 month)', fn () => $reports->summary('profit_invoice', '2025-06-01', '2025-06-30', false));
bench('Report paginate: profit_invoice (1 month)', fn () => $reports->paginate('profit_invoice', '2025-06-01', '2025-06-30', false, null, null, null, 1, 25));
bench('Report paginate: profit_invoice (full year 2025)', fn () => $reports->paginate('profit_invoice', '2025-01-01', '2025-12-31', false, null, null, null, 1, 25));
bench('Report paginate: profit_item (1 month)', fn () => $reports->paginate('profit_item', '2025-06-01', '2025-06-30', false, null, null, null, 1, 25));
bench('Report paginate: profit_item (full year 2025)', fn () => $reports->paginate('profit_item', '2025-01-01', '2025-12-31', false, null, null, null, 1, 25));
bench('Report summary: receivables', fn () => $reports->summary('receivables_invoice', '2025-01-01', '2025-12-31', false));
bench('Report paginate: receivables_invoice', fn () => $reports->paginate('receivables_invoice', '2025-01-01', '2025-12-31', false, null, null, null, 1, 25));
bench('Report paginate: receivables_customer', fn () => $reports->paginate('receivables_customer', '2025-01-01', '2025-12-31', false, null, null, null, 1, 25));

echo "\n=== 2. FILAMENT HTTP & LIVEWIRE PAGE BENCHMARKS ===\n";
$httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
foreach ([
    '/admin',
    '/admin/items',
    '/admin/customers',
    '/admin/invoices',
    '/admin/invoices/create',
    '/admin/stock-movements',
    '/admin/reports-page',
] as $url) {
    $resp = bench("HTTP GET {$url}", function () use ($httpKernel, $url, $owner) {
        $req = Request::create($url, 'GET');
        $req->setUserResolver(fn () => $owner);

        return $httpKernel->handle($req);
    });
    echo sprintf("    -> HTTP %d, HTML size: %.1f KB\n", $resp->getStatusCode(), strlen((string) $resp->getContent()) / 1024);
}

bench('Livewire OwnerStatsWidget', fn () => Livewire::test(OwnerStatsWidget::class));
bench('Livewire SalesAndPaymentsChartWidget (6m)', fn () => Livewire::test(SalesAndPaymentsChartWidget::class));
bench('Livewire InvoicePaymentBreakdownChartWidget', fn () => Livewire::test(InvoicePaymentBreakdownChartWidget::class));
bench('Livewire RecentInvoicesWidget', fn () => Livewire::test(RecentInvoicesWidget::class));
bench('Livewire OverdueInvoicesWidget', fn () => Livewire::test(OverdueInvoicesWidget::class));
bench('Livewire StockMovementsRelationManager', fn () => Livewire::test(StockMovementsRelationManager::class, [
    'ownerRecord' => $sampleItem,
    'pageClass' => EditItem::class,
]));

echo "\n=== 3. EXPLAIN KEY QUERIES ===\n";
$explains = [
    'Item search LIKE %term%' => [
        "SELECT id, code, name, unit, current_stock FROM items WHERE is_active = 1 AND (code LIKE ? OR alt_code LIKE ? OR name LIKE ?) ORDER BY code LIMIT 50",
        ['%PART 50000%', '%PART 50000%', '%PART 50000%'],
    ],
    'Item prefix search LIKE term%' => [
        "SELECT id, code, name, unit, current_stock FROM items WHERE is_active = 1 AND code LIKE ? ORDER BY code LIMIT 50",
        ['SKL-0999%'],
    ],
    'Items lowStock count' => [
        "SELECT COUNT(*) FROM items WHERE is_active = 1 AND min_stock > 0 AND current_stock <= min_stock",
        [],
    ],
    'Invoices date range with whereDate()' => [
        "SELECT SUM(total) FROM invoices WHERE status = 'terbit' AND DATE(date) >= ? AND DATE(date) <= ?",
        ['2025-01-01', '2025-12-31'],
    ],
    'Invoices date range direct comparison' => [
        "SELECT SUM(total) FROM invoices WHERE status = 'terbit' AND date >= ? AND date <= ?",
        ['2025-01-01', '2025-12-31'],
    ],
    'Invoices overdue whereDate(due_date)' => [
        "SELECT COUNT(*) FROM invoices WHERE status = 'terbit' AND payment_status != 'lunas' AND payment_type = 'credit' AND DATE(due_date) < ?",
        ['2026-12-18'],
    ],
    'Profit per invoice derived table (1 year)' => [
        "SELECT * FROM (SELECT invoices.id, invoices.number, invoices.date, invoices.customer_name as customer, invoices.dpp as revenue, COALESCE((SELECT SUM(ROUND(ii.cost_price_snapshot * ii.quantity, 0)) FROM invoice_items ii WHERE ii.invoice_id = invoices.id), 0) as hpp FROM invoices WHERE status = 'terbit' AND DATE(date) >= '2025-01-01' AND DATE(date) <= '2025-12-31') r ORDER BY date ASC, id ASC LIMIT 25 OFFSET 0",
        [],
    ],
    'StockMovements list default sort id desc' => [
        "SELECT * FROM stock_movements ORDER BY id DESC LIMIT 10 OFFSET 0",
        [],
    ],
    'StockMovements search notes LIKE %term%' => [
        "SELECT * FROM stock_movements WHERE notes LIKE ? ORDER BY id DESC LIMIT 10 OFFSET 0",
        ['%Faktur S-50000%'],
    ],
    'StockMovements item card window function' => [
        "SELECT stock_movements.*, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as running_balance FROM stock_movements WHERE item_id = ? ORDER BY id DESC LIMIT 10 OFFSET 0",
        [$sampleItem->id],
    ],
    'Payments monthly sum with whereDate()' => [
        "SELECT SUM(amount) FROM payments WHERE is_void = 0 AND DATE(payment_date) >= ? AND DATE(payment_date) <= ?",
        ['2025-06-01', '2025-06-30'],
    ],
];

foreach ($explains as $name => [$sql, $bindings]) {
    echo "--- EXPLAIN: {$name} ---\n";
    $rows = DB::select("EXPLAIN {$sql}", $bindings);
    foreach ($rows as $row) {
        echo '  '.json_encode((array) $row)."\n";
    }
}

