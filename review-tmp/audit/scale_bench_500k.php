<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BackupService;
use App\Services\ReportService;
use App\Services\StockService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

assert(config('database.connections.mysql.database') === 'ce_yuli_scale_review', 'MUST RUN ON ce_yuli_scale_review ONLY!');

$owner = User::where('role', 'owner')->firstOrFail();
auth()->login($owner);

function bench(string $label, callable $fn, bool $countQueries = false): mixed
{
    Cache::flush();
    DB::flushQueryLog();
    if ($countQueries) {
        DB::enableQueryLog();
    }
    $memBefore = memory_get_usage(true);
    $t0 = microtime(true);
    $result = $fn();
    $ms = (microtime(true) - $t0) * 1000;
    $memDeltaMb = (memory_get_usage(true) - $memBefore) / 1048576;
    $qCount = $countQueries ? count(DB::getQueryLog()) : -1;
    if ($countQueries) {
        DB::disableQueryLog();
    }
    $qInfo = $qCount >= 0 ? sprintf(' | %2d q', $qCount) : '';
    $extra = '';
    if (is_int($result)) {
        $extra = " [n={$result}]";
    } elseif (is_array($result) && isset($result['_info'])) {
        $extra = " [{$result['_info']}]";
    }
    echo sprintf("  %-58s %9.1f ms%s | dMem=%+6.1f MB%s\n", $label, $ms, $qInfo, $memDeltaMb, $extra);

    return $result;
}

function explainQuery(string $label, string $sql, array $bindings = []): void
{
    echo "--- EXPLAIN: {$label} ---\n";
    foreach (DB::select("EXPLAIN {$sql}", $bindings) as $row) {
        $r = (array) $row;
        echo sprintf("  tbl=%-16s type=%-7s key=%-36s rows=%-9s Extra=%s\n",
            $r['table'] ?? '-',
            $r['type'] ?? '-',
            $r['key'] ?? 'NULL',
            $r['rows'] ?? '-',
            $r['Extra'] ?? '-',
        );
    }
}

echo "=== EXACT COUNTS ===\n";
foreach (['items', 'customers', 'suppliers', 'invoices', 'invoice_items', 'payments', 'stock_movements'] as $t) {
    echo sprintf("  %-18s %d\n", $t, DB::table($t)->count());
}

echo "\n=== QUERY BENCHMARKS (500k inv / 2M inv_items / 3M stock_mov / 400k pay) ===\n";
bench('1. Items list page 1 (sort code, limit 10 + COUNT)', function () {
    $p = Item::query()->orderBy('code')->paginate(10);

    return $p->total();
}, true);

bench('2. Items search LIKE %FILTER% (4 cols) + COUNT', function () {
    $p = Item::query()->where(function ($q) {
        $q->where('code', 'like', '%FILTER%')
            ->orWhere('name', 'like', '%FILTER%')
            ->orWhere('alt_code', 'like', '%FILTER%')
            ->orWhere('vehicle_model', 'like', '%FILTER%');
    })->orderBy('code')->paginate(10);

    return $p->total();
}, true);

bench('3. Items prefix search code LIKE SP-0500% + COUNT', function () {
    $p = Item::query()->where('code', 'like', 'SP-0500%')->orderBy('code')->paginate(10);

    return $p->total();
}, true);

bench('4. Item::searchSelectOptions(FILTER) [async select]', fn () => count(Item::searchSelectOptions('FILTER', true)), true);
bench('5. Item::searchSelectOptions(005000) [async select]', fn () => count(Item::searchSelectOptions('005000', true)), true);
bench('6. Item::lowStock()->count() [nav badge cold]', fn () => Item::lowStock()->count(), true);

bench('7. Customer preload (20k pluck name,id)', function () {
    $all = Customer::orderBy('name')->pluck('name', 'id')->all();

    return ['_info' => 'rows='.count($all).', json='.round(strlen(json_encode($all)) / 1024).' KB'];
}, true);

bench('8. Supplier preload (2k pluck name,id)', function () {
    $all = Supplier::orderBy('name')->pluck('name', 'id')->all();

    return ['_info' => 'rows='.count($all).', json='.round(strlen(json_encode($all)) / 1024).' KB'];
}, true);

bench('9. Invoices list page 1 (order id desc, limit 10 + COUNT)', function () {
    $p = Invoice::query()->orderBy('id', 'desc')->paginate(10);

    return $p->total();
}, true);

bench('10. Invoices search LIKE %PELANGGAN 12345% + COUNT', function () {
    $p = Invoice::query()->where(function ($q) {
        $q->where('number', 'like', '%PELANGGAN 12345%')
            ->orWhere('customer_name', 'like', '%PELANGGAN 12345%');
    })->orderBy('id', 'desc')->paginate(10);

    return $p->total();
}, true);

bench('11. Invoices nav badge unpaid COUNT (cold)', fn () => Invoice::where('status', 'terbit')->where('payment_status', '!=', 'lunas')->count(), true);
bench('12. Invoices nav badge overdue EXISTS (cold)', fn () => (int) Invoice::where('status', 'terbit')->where('payment_type', 'credit')->where('payment_status', '!=', 'lunas')->where('due_date', '<', today()->toDateString())->exists(), true);

bench('13. OwnerStatsWidget raw SQL aggregates (cold)', function () {
    $monthStart = now()->startOfMonth()->toDateString();
    $monthEndNext = now()->endOfMonth()->addDay()->toDateString();
    $todayStr = today()->toDateString();
    $tomorrowStr = today()->addDay()->toDateString();
    $weekStart = today()->subDays(6)->toDateString();
    DB::table('invoices')->where('status', 'terbit')->where('date', '>=', $monthStart)->where('date', '<', $monthEndNext)->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total), 0) as total_sum')->first();
    DB::table('payments')->where('is_void', false)->where('payment_date', '>=', $monthStart)->where('payment_date', '<', $monthEndNext)->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total_sum')->first();
    DB::table('invoices')->where('status', 'terbit')->whereIn('payment_status', ['belum_lunas', 'sebagian'])->selectRaw("COUNT(*) as cnt, COALESCE(SUM(total - paid_amount), 0) as sisa, COALESCE(SUM(CASE WHEN payment_type = 'credit' AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_cnt", [$todayStr])->first();
    DB::table('items')->where('is_active', true)->selectRaw('COUNT(*) as active_cnt, COALESCE(SUM(CASE WHEN min_stock > 0 AND current_stock <= min_stock THEN 1 ELSE 0 END), 0) as low_cnt')->first();
    DB::table('invoices')->where('status', 'terbit')->where('date', '>=', $weekStart)->where('date', '<', $tomorrowStr)->selectRaw('date as day_key, COALESCE(SUM(total), 0) as total_sum')->groupByRaw('date')->pluck('total_sum', 'day_key')->all();
    DB::table('payments')->where('is_void', false)->where('payment_date', '>=', $weekStart)->where('payment_date', '<', $tomorrowStr)->selectRaw('payment_date as day_key, COALESCE(SUM(amount), 0) as total_sum')->groupByRaw('payment_date')->pluck('total_sum', 'day_key')->all();

    return 6;
}, true);

bench('14. SalesAndPaymentsChart 6_months SQL (cold)', function () {
    $startStr = today()->startOfMonth()->subMonths(5)->toDateString();
    $endNextStr = today()->copy()->addDay()->toDateString();
    DB::table('invoices')->where('status', 'terbit')->where('date', '>=', $startStr)->where('date', '<', $endNextStr)->selectRaw("DATE_FORMAT(date, '%Y-%m') as bucket, COALESCE(SUM(total), 0) as total_sum")->groupByRaw("DATE_FORMAT(date, '%Y-%m')")->pluck('total_sum', 'bucket');
    DB::table('payments')->where('is_void', false)->where('payment_date', '>=', $startStr)->where('payment_date', '<', $endNextStr)->selectRaw("DATE_FORMAT(payment_date, '%Y-%m') as bucket, COALESCE(SUM(amount), 0) as total_sum")->groupByRaw("DATE_FORMAT(payment_date, '%Y-%m')")->pluck('total_sum', 'bucket');

    return 2;
}, true);

bench('15. InvoicePaymentBreakdownChart (all, UNCACHED)', function () {
    return Invoice::where('status', 'terbit')->selectRaw('payment_status, COUNT(*) as qty, COALESCE(SUM(total), 0) as amount')->groupBy('payment_status')->get()->count();
}, true);

bench('16. OverdueInvoicesWidget (page 1, 5 rows + COUNT)', function () {
    return Invoice::query()->where('status', 'terbit')->where('payment_type', 'credit')->where('payment_status', '!=', 'lunas')->where('due_date', '<', today()->toDateString())->orderBy('due_date')->paginate(5)->total();
}, true);

bench('17. RecentInvoicesWidget (latest 5)', fn () => Invoice::query()->latest('id')->limit(5)->get()->count(), true);

bench('18. StockMovementResource (current month, 10 + COUNT)', function () {
    $from = now()->startOfMonth()->toDateString();
    $until = now()->endOfMonth()->addDay()->toDateString();

    return StockMovement::query()->with(['item:id,code,name,unit'])->where('movement_date', '>=', $from)->where('movement_date', '<', $until)->orderBy('id', 'desc')->paginate(10)->total();
}, true);

bench('19. StockMovementsRelationManager (normal item ~30 rows)', function () {
    return StockMovement::where('item_id', 100)->selectRaw('stock_movements.*, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as running_balance')->orderBy('id', 'desc')->paginate(10)->total();
}, true);

bench('20. StockMovementsRelationManager (HOT item_id=1, 5000 rows)', function () {
    return StockMovement::where('item_id', 1)->selectRaw('stock_movements.*, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as running_balance')->orderBy('id', 'desc')->paginate(10)->total();
}, true);

$reports = app(ReportService::class);
$mStart = '2026-12-01';
$mEnd = '2026-12-24';
$yStart = '2026-01-01';
$yEnd = '2026-12-24';

bench('21. ReportService::summary(sales, 1 month)', fn () => count($reports->summary('sales', $mStart, $mEnd, false)), true);
bench('22. ReportService::summary(sales, 1 year)', fn () => count($reports->summary('sales', $yStart, $yEnd, false)), true);
bench('23. ReportService::summary(profit, 1 month)', fn () => count($reports->summary('profit_invoice', $mStart, $mEnd, false)), true);
bench('24. ReportService::summary(receivables)', fn () => count($reports->summary('receivables_invoice', $mStart, $mEnd, false)), true);
bench('25. ReportService::paginate(profit_invoice, 1 mo, p1)', fn () => $reports->paginate('profit_invoice', $mStart, $mEnd, false, null, null, null, 1, 25)->total(), true);
bench('26. ReportService::paginate(profit_item, 1 mo, p1)', fn () => $reports->paginate('profit_item', $mStart, $mEnd, false, null, null, null, 1, 25)->total(), true);
bench('27. ReportService::paginate(receivables_invoice, p1)', fn () => $reports->paginate('receivables_invoice', $mStart, $mEnd, false, null, null, null, 1, 25)->total(), true);
bench('28. ReportService::paginate(receivables_customer, p1)', fn () => $reports->paginate('receivables_customer', $mStart, $mEnd, false, null, null, null, 1, 25)->total(), true);
bench('29. ReportService::stockReport(false) [100k in PHP RAM]', function () use ($reports) {
    $r = $reports->stockReport(false);

    return ['_info' => 'rows='.count($r['rows'])];
});

echo "\n=== EXPLAIN PLANS ===\n";
explainQuery('Items search LIKE %FILTER%', "SELECT id FROM items WHERE code LIKE '%FILTER%' OR name LIKE '%FILTER%' OR alt_code LIKE '%FILTER%' OR vehicle_model LIKE '%FILTER%' ORDER BY code LIMIT 50");
explainQuery('Items prefix SP-0500%', "SELECT id FROM items WHERE code LIKE 'SP-0500%' ORDER BY code LIMIT 50");
explainQuery('Items lowStock count', 'SELECT COUNT(*) FROM items WHERE is_active = 1 AND min_stock > 0 AND current_stock <= min_stock');
explainQuery('Invoices unpaid ORDER BY customer_name, due_date', "SELECT id FROM invoices WHERE status='terbit' AND payment_status!='lunas' ORDER BY customer_name, due_date LIMIT 25");
explainQuery('Invoices overdue', "SELECT id FROM invoices WHERE status='terbit' AND payment_type='credit' AND payment_status!='lunas' AND due_date < ? ORDER BY due_date LIMIT 5", [today()->toDateString()]);
explainQuery('InvoicePaymentBreakdown all', "SELECT payment_status, COUNT(*), SUM(total) FROM invoices WHERE status='terbit' GROUP BY payment_status");
explainQuery('Sales chart 6 months (invoices)', "SELECT DATE_FORMAT(date, '%Y-%m'), SUM(total) FROM invoices WHERE status='terbit' AND date >= ? AND date < ? GROUP BY DATE_FORMAT(date, '%Y-%m')", [today()->startOfMonth()->subMonths(5)->toDateString(), today()->addDay()->toDateString()]);
explainQuery('Sales chart 6 months (payments)', "SELECT DATE_FORMAT(payment_date, '%Y-%m'), SUM(amount) FROM payments WHERE is_void=0 AND payment_date >= ? AND payment_date < ? GROUP BY DATE_FORMAT(payment_date, '%Y-%m')", [today()->startOfMonth()->subMonths(5)->toDateString(), today()->addDay()->toDateString()]);
explainQuery('StockMovement current month', 'SELECT id FROM stock_movements WHERE movement_date >= ? AND movement_date < ? ORDER BY id DESC LIMIT 10', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->addDay()->toDateString()]);
explainQuery('StockMovementsRelationManager item_id=1', 'SELECT stock_movements.*, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS running_balance FROM stock_movements WHERE item_id = 1 ORDER BY id DESC LIMIT 10');
explainQuery('ReportService profit summary 1 mo', "SELECT COALESCE(SUM(ROUND(invoice_items.cost_price_snapshot * invoice_items.quantity, 0)), 0) FROM invoice_items JOIN invoices ON invoices.id = invoice_items.invoice_id WHERE invoices.status='terbit' AND invoices.date >= '2026-12-01' AND invoices.date < '2026-12-25'");

echo "\n=== HEAVY OPS: RECONCILE, BACKUP SQL, EXCEL REJECT, RECEIVABLES RAM ===\n";
bench('30. StockService::reconcile(false) [3M mov + 100k items]', function () {
    $d = app(StockService::class)->reconcile(false);

    return ['_info' => 'diffs='.count($d).', peak='.round(memory_get_peak_usage(true) / 1048576, 1).' MB'];
});

bench('31. ReportService::receivablesReport() [~100k unpaid RAM]', function () use ($reports) {
    $r = $reports->receivablesReport();

    return ['_info' => 'rows='.count($r['rows']).', peak='.round(memory_get_peak_usage(true) / 1048576, 1).' MB'];
});

$tmpDump = __DIR__.'/scale500k_dump.sql';
@unlink($tmpDump);
bench('32. BackupService::exportSql (500k/2M/3M/400k)', function () use ($tmpDump) {
    app(BackupService::class)->exportSql($tmpDump);

    return ['_info' => 'size='.round(filesize($tmpDump) / 1048576, 1).' MB, peak='.round(memory_get_peak_usage(true) / 1048576, 1).' MB'];
});
@unlink($tmpDump);

$tmpXlsx = __DIR__.'/scale_reject.xlsx';
bench('33. BackupService::exportExcel (reject > 200k)', function () use ($tmpXlsx) {
    try {
        app(BackupService::class)->exportExcel($tmpXlsx);

        return ['_info' => 'UNEXPECTED SUCCESS'];
    } catch (Throwable $e) {
        return ['_info' => 'REJECTED: '.mb_substr($e->getMessage(), 0, 60)];
    }
});
@unlink($tmpXlsx);

echo sprintf("Peak PHP memory overall: %.1f MB\n", memory_get_peak_usage(true) / 1048576);
