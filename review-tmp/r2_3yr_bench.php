<?php

// Skrip uji horizon 3 tahun di database terpisah ce_yuli_3yr_review
// Data target: 10.000 barang, 5.000 pelanggan, 30.000 faktur (~90.000 invoice_items), 100.000 mutasi stok

$env = [];
foreach (file(__DIR__.'/../.env') as $l) {
    if (preg_match('/^(DB_[A-Z_]+)=(.*)$/', trim($l), $m)) {
        $env[$m[1]] = trim($m[2], "\"'");
    }
}

$dbName = 'ce_yuli_3yr_review';
$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = (int) ($env['DB_PORT'] ?? 3306);
$user = $env['DB_USERNAME'] ?? 'root';
$pass = $env['DB_PASSWORD'] ?? '';

$mysqli = new mysqli($host, $user, $pass, '', $port);
$mysqli->query("DROP DATABASE IF EXISTS `{$dbName}`");
$mysqli->query("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mysqli->close();

putenv('DB_CONNECTION=mysql');
putenv("DB_DATABASE={$dbName}");
$_ENV['DB_CONNECTION'] = 'mysql';
$_ENV['DB_DATABASE'] = $dbName;
$_SERVER['DB_CONNECTION'] = 'mysql';
$_SERVER['DB_DATABASE'] = $dbName;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\Item;
use App\Models\Setting;
use App\Services\BackupService;
use App\Services\ReportService;
use App\Services\StockService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::call('migrate', ['--force' => true]);
Setting::current();
$ownerId = DB::table('users')->insertGetId([
    'name' => 'Owner Review',
    'email' => 'owner@review.local',
    'password' => bcrypt('Review12345!'),
    'role' => 'owner',
    'created_at' => now(),
    'updated_at' => now(),
]);

DB::disableQueryLog();
$t0 = microtime(true);

// 100 suppliers
$supRows = [];
for ($i = 1; $i <= 100; $i++) {
    $supRows[] = ['name' => "Supplier {$i}", 'phone' => "0812000{$i}", 'created_at' => now(), 'updated_at' => now()];
}
DB::table('suppliers')->insert($supRows);

// 10.000 items
$chunk = [];
for ($i = 1; $i <= 10000; $i++) {
    $cost = 50000 + (($i * 137) % 500000);
    $sell = (int) round($cost * 1.25);
    $stock = 100 + ($i % 50);
    $min = ($i % 20 === 0) ? $stock + 5 : 10;
    $chunk[] = [
        'code' => sprintf('SP-%05d', $i),
        'name' => "SPAREPART HINO TOYOTA TEST ITEM {$i}",
        'alt_code' => sprintf('OEM-%05d', $i),
        'vehicle_model' => $i % 3 === 0 ? 'HINO' : ($i % 3 === 1 ? 'TOYOTA' : 'MITSUBISHI'),
        'category' => 'Umum',
        'unit' => 'PCS',
        'cost_price' => $cost,
        'sell_price' => $sell,
        'min_stock' => $min,
        'current_stock' => $stock,
        'is_active' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ];
    if (count($chunk) === 1000) {
        DB::table('items')->insert($chunk);
        $chunk = [];
    }
}

// 5.000 customers
$chunk = [];
for ($i = 1; $i <= 5000; $i++) {
    $chunk[] = [
        'name' => "Bengkel Pelanggan {$i}",
        'address' => "Jl. Raya No. {$i}",
        'phone' => "0813000{$i}",
        'created_at' => now(),
        'updated_at' => now(),
    ];
    if (count($chunk) === 1000) {
        DB::table('customers')->insert($chunk);
        $chunk = [];
    }
}

// 1.000 stock_ins + 5.000 stock_in_items (so purchases report has data)
$siChunk = [];
for ($i = 1; $i <= 1000; $i++) {
    $dayOffset = ($i * 1) % 1000;
    $d = date('Y-m-d', strtotime("-{$dayOffset} days"));
    $y = (int) substr($d, 0, 4);
    $siChunk[] = [
        'number' => sprintf('SM-%05d', $i),
        'doc_year' => $y,
        'date' => $d,
        'supplier_id' => (($i - 1) % 100) + 1,
        'supplier_invoice_no' => "NOTA-{$i}",
        'status' => 'terbit',
        'issued_at' => $d.' 10:00:00',
        'created_by' => $ownerId,
        'created_at' => now(),
        'updated_at' => now(),
    ];
}
DB::table('stock_ins')->insert($siChunk);
$siiChunk = [];
for ($i = 1; $i <= 1000; $i++) {
    for ($j = 0; $j < 5; $j++) {
        $itemId = (($i * 5 + $j) % 10000) + 1;
        $cost = 50000 + (($itemId * 137) % 500000);
        $siiChunk[] = [
            'stock_in_id' => $i,
            'item_id' => $itemId,
            'quantity' => 50,
            'cost_price' => $cost,
            'previous_cost_price' => $cost,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
    if (count($siiChunk) >= 1000) {
        DB::table('stock_in_items')->insert($siiChunk);
        $siiChunk = [];
    }
}

// 30.000 invoices over ~3 years (1095 days) + 90.000 invoice_items + ~24.000 payments
$invChunk = [];
$itemChunk = [];
$payChunk = [];
$seqByYear = [];

for ($i = 1; $i <= 30000; $i++) {
    $dayOffset = (int) (($i - 1) * 1094 / 30000);
    $d = date('Y-m-d', strtotime("-{$dayOffset} days"));
    $y = (int) substr($d, 0, 4);
    $seqByYear[$y] = ($seqByYear[$y] ?? 0) + 1;
    $num = sprintf('%05d', $seqByYear[$y]);
    $custId = (($i * 7) % 5000) + 1;

    $subTotal = 0;
    $lines = [];
    for ($j = 0; $j < 3; $j++) {
        $itemId = (($i * 3 + $j) % 10000) + 1;
        $cost = 50000 + (($itemId * 137) % 500000);
        $price = (int) round($cost * 1.25);
        $qty = ($j === 2 && $i % 5 === 0) ? 1.5 : (float) (($j % 3) + 1);
        $lineSub = (int) round($qty * $price, 0, PHP_ROUND_HALF_UP);
        $subTotal += $lineSub;
        $lines[] = [$i, $itemId, sprintf('SP-%05d', $itemId), "ITEM {$itemId}", 'PCS', $qty, $price, $cost, $lineSub];
    }

    $discType = ($i % 4 === 0) ? 'percent' : 'nominal';
    $discVal = ($i % 4 === 0) ? 5 : (($i % 7 === 0) ? 25001 : 0);
    $discAmt = $discType === 'percent'
        ? (int) round($subTotal * $discVal / 100, 0, PHP_ROUND_HALF_UP)
        : min($subTotal, $discVal);
    $dpp = max(0, $subTotal - $discAmt);
    $ppnActive = ($i % 3 !== 0);
    $ppnAmt = $ppnActive ? (int) round($dpp * 11 / 100, 0, PHP_ROUND_HALF_UP) : 0;
    $total = $dpp + $ppnAmt;

    $status = ($i % 50 === 0) ? 'void' : 'terbit';
    $payType = ($i % 2 === 0) ? 'credit' : 'cash';
    $dueDate = $payType === 'credit' ? date('Y-m-d', strtotime($d.' +30 days')) : null;

    $paidAmt = 0;
    $payStatus = 'belum_lunas';
    if ($status === 'terbit') {
        if ($i % 10 === 0) {
            // partial
            $paidAmt = (int) floor($total * 0.4);
            $payStatus = 'sebagian';
            $payChunk[] = [
                'invoice_id' => $i, 'payment_date' => $d, 'amount' => $paidAmt,
                'method' => 'transfer', 'is_void' => 0, 'created_by' => $ownerId,
                'created_at' => now(), 'updated_at' => now(),
            ];
        } elseif ($i % 10 < 8) {
            $paidAmt = $total;
            $payStatus = 'lunas';
            $payChunk[] = [
                'invoice_id' => $i, 'payment_date' => $d, 'amount' => $paidAmt,
                'method' => ($payType === 'cash' ? 'tunai' : 'transfer'), 'is_void' => 0, 'created_by' => $ownerId,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
    }

    $invChunk[] = [
        'id' => $i, 'number' => $num, 'doc_year' => $y, 'date' => $d,
        'customer_id' => $custId, 'customer_name' => "Bengkel Pelanggan {$custId}",
        'payment_type' => $payType, 'due_date' => $dueDate,
        'sub_total' => $subTotal, 'discount_type' => $discType, 'discount_value' => $discVal,
        'discount_amount' => $discAmt, 'dpp' => $dpp, 'ppn_active' => $ppnActive ? 1 : 0,
        'ppn_rate' => 11.00, 'ppn_amount' => $ppnAmt, 'total' => $total,
        'paid_amount' => $paidAmt, 'payment_status' => $payStatus,
        'status' => $status, 'issued_at' => $d.' 09:00:00', 'created_by' => $ownerId,
        'created_at' => now(), 'updated_at' => now(),
    ];

    foreach ($lines as $ln) {
        $itemChunk[] = [
            'invoice_id' => $ln[0], 'item_id' => $ln[1], 'item_code' => $ln[2],
            'item_name' => $ln[3], 'unit' => $ln[4], 'quantity' => $ln[5],
            'unit_price' => $ln[6], 'cost_price_snapshot' => $ln[7], 'sub_total' => $ln[8],
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    if (count($invChunk) === 500) {
        DB::table('invoices')->insert($invChunk);
        $invChunk = [];
        if ($itemChunk) {
            DB::table('invoice_items')->insert($itemChunk);
            $itemChunk = [];
        }
        if ($payChunk) {
            DB::table('payments')->insert($payChunk);
            $payChunk = [];
        }
    }
}
if ($invChunk) {
    DB::table('invoices')->insert($invChunk);
}
if ($itemChunk) {
    DB::table('invoice_items')->insert($itemChunk);
}
if ($payChunk) {
    DB::table('payments')->insert($payChunk);
}

// 100.000 stock_movements
$mvChunk = [];
for ($i = 1; $i <= 100000; $i++) {
    $itemId = (($i - 1) % 10000) + 1;
    $dayOffset = $i % 1094;
    $d = date('Y-m-d', strtotime("-{$dayOffset} days"));
    $type = ($i <= 10000) ? 'saldo_awal' : 'keluar';
    $qty = ($i <= 10000) ? (100 + ($itemId % 50) + 9) : -1;
    $mvChunk[] = [
        'item_id' => $itemId, 'type' => $type, 'quantity' => $qty, 'unit_cost' => 100000,
        'movement_date' => $d, 'notes' => "Test mv {$i}", 'user_id' => $ownerId,
        'created_at' => now(), 'updated_at' => now(),
    ];
    if (count($mvChunk) === 2000) {
        DB::table('stock_movements')->insert($mvChunk);
        $mvChunk = [];
    }
}
if ($mvChunk) {
    DB::table('stock_movements')->insert($mvChunk);
}

printf("Seed horizon 3 tahun selesai dalam %.2f detik\n", microtime(true) - $t0);

// === BENCHMARK QUERIES ===
$bench = function (string $label, callable $fn) {
    $s = microtime(true);
    $res = $fn();
    $ms = (microtime(true) - $s) * 1000;
    printf("%-48s %8.1f ms\n", $label, $ms);

    return $res;
};

echo "\n=== BENCHMARK HORIZON 3 TAHUN (10k items, 5k cust, 30k inv, 100k mv) ===\n";
$rs = app(ReportService::class);
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$yearStart = date('Y-01-01');
$yearEnd = date('Y-12-31');

$bench('Item::searchSelectOptions("FILTER")', fn () => Item::searchSelectOptions('FILTER', true));
$bench('Item::searchSelectOptions("SP-05")', fn () => Item::searchSelectOptions('SP-05', true));
$bench('Item::searchSelectOptions("HINO")', fn () => Item::searchSelectOptions('HINO', true));

$bench('OwnerStats: salesAgg (bulan ini)', fn () => DB::table('invoices')->where('status', 'terbit')->where('date', '>=', $monthStart)->where('date', '<', date('Y-m-d', strtotime($monthEnd.' +1 day')))->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total), 0) as total_sum')->first());
$bench('OwnerStats: unpaidAgg', fn () => DB::table('invoices')->where('status', 'terbit')->whereIn('payment_status', ['belum_lunas', 'sebagian'])->selectRaw("COUNT(*) as cnt, COALESCE(SUM(total - paid_amount), 0) as sisa, COALESCE(SUM(CASE WHEN payment_type = 'credit' AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_cnt", [date('Y-m-d')])->first());
$bench('OwnerStats: itemAgg', fn () => DB::table('items')->where('is_active', true)->selectRaw('COUNT(*) as active_cnt, COALESCE(SUM(CASE WHEN min_stock > 0 AND current_stock <= min_stock THEN 1 ELSE 0 END), 0) as low_cnt')->first());

$bench('SalesChart 6 bulan (invoices)', fn () => DB::table('invoices')->where('status', 'terbit')->where('date', '>=', date('Y-m-01', strtotime('-5 months')))->where('date', '<', date('Y-m-d', strtotime('+1 day')))->selectRaw("DATE_FORMAT(date, '%Y-%m') as bucket, COALESCE(SUM(total), 0) as total_sum")->groupByRaw("DATE_FORMAT(date, '%Y-%m')")->pluck('total_sum', 'bucket'));
$bench('SalesChart 6 bulan (payments)', fn () => DB::table('payments')->where('is_void', false)->where('payment_date', '>=', date('Y-m-01', strtotime('-5 months')))->where('payment_date', '<', date('Y-m-d', strtotime('+1 day')))->selectRaw("DATE_FORMAT(payment_date, '%Y-%m') as bucket, COALESCE(SUM(amount), 0) as total_sum")->groupByRaw("DATE_FORMAT(payment_date, '%Y-%m')")->pluck('total_sum', 'bucket'));

$bench('Reports summary: stock', fn () => $rs->summary('stock', $monthStart, $monthEnd, false));
$salesSumMonth = $bench('Reports summary: sales (bulan ini)', fn () => $rs->summary('sales', $monthStart, $monthEnd, false));
$profitSumMonth = $bench('Reports summary: profit (bulan ini)', fn () => $rs->summary('profit_invoice', $monthStart, $monthEnd, false));
$profitSumYear = $bench('Reports summary: profit (1 tahun)', fn () => $rs->summary('profit_invoice', $yearStart, $yearEnd, false));
$recvSum = $bench('Reports summary: receivables', fn () => $rs->summary('receivables_invoice', $monthStart, $monthEnd, false));
$bench('Reports paginate: profit_invoice (1 thn, p1)', fn () => $rs->paginate('profit_invoice', $yearStart, $yearEnd, false, null, null, null, 1, 25));
$bench('Reports paginate: profit_item (1 thn, p1)', fn () => $rs->paginate('profit_item', $yearStart, $yearEnd, false, null, null, null, 1, 25));
$bench('Reports paginate: receivables_cust (p1)', fn () => $rs->paginate('receivables_customer', $monthStart, $monthEnd, false, null, null, null, 1, 25));
$bench('Reports paginate: purchases (1 thn, p1)', fn () => $rs->paginate('purchases', $yearStart, $yearEnd, false, null, null, null, 1, 25));
$bench('StockMovement relation window fn (item #1)', fn () => DB::table('stock_movements')->where('item_id', 1)->selectRaw('stock_movements.*, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as running_balance')->orderByDesc('id')->limit(10)->get());
$bench('StockService::reconcile(false) 10k/100k', fn () => app(StockService::class)->reconcile(false));

// === REKONSILIASI ANGKA ANTAR HALAMAN ===
echo "\n=== REKONSILIASI ANGKA ANTAR HALAMAN (1 TAHUN) ===\n";
$salesRep = $rs->salesReport($yearStart, $yearEnd);
$profitRep = $rs->profitReport($yearStart, $yearEnd);
$recvRep = $rs->receivablesReport();

$itemRevSum = array_sum(array_column($profitRep['item_rows'], 'revenue'));
$itemHppSum = array_sum(array_column($profitRep['item_rows'], 'hpp'));
$itemProfitSum = array_sum(array_column($profitRep['item_rows'], 'profit'));
$invRevSum = array_sum(array_column($profitRep['invoice_rows'], 'revenue'));
$invHppSum = array_sum(array_column($profitRep['invoice_rows'], 'hpp'));
$invProfitSum = array_sum(array_column($profitRep['invoice_rows'], 'profit'));

echo "SalesReport total_dpp       : {$salesRep['total_dpp']}\n";
echo "ProfitSummary total_revenue : {$profitSumYear['total_revenue']}\n";
echo "ProfitReport(inv) revenue   : {$invRevSum}\n";
echo "ProfitReport(item) revenue  : {$itemRevSum}\n";
echo 'Selisih Sales vs Profit(inv): '.($salesRep['total_dpp'] - $invRevSum)."\n";
echo 'Selisih Profit inv vs item  : rev='.($invRevSum - $itemRevSum).' hpp='.($invHppSum - $itemHppSum).' profit='.($invProfitSum - $itemProfitSum)."\n";

$unpaidDirect = (int) DB::table('invoices')->where('status', 'terbit')->where('payment_status', '!=', 'lunas')->selectRaw('SUM(total - paid_amount)')->value('SUM(total - paid_amount)');
echo "ReceivablesReport total     : {$recvRep['total_remaining']}\n";
echo "ReceivablesSummary total    : {$recvSum['total_remaining']}\n";
echo "Direct SQL SUM(total-paid)  : {$unpaidDirect}\n";
echo 'ByCustomer SUM              : '.array_sum($recvRep['by_customer'])."\n";

// === UKURAN DB & BACKUP .sql.gz ===
echo "\n=== UKURAN DATABASE & BACKUP ===\n";
$dbSize = DB::table('information_schema.tables')->where('table_schema', $dbName)->selectRaw('SUM(data_length + index_length) as bytes')->value('bytes');
printf("Ukuran DB MySQL (data+index): %.2f MB\n", $dbSize / 1048576);
$tmpGz = __DIR__.'/r2_3yr_backup.sql.gz';
$tb = microtime(true);
app(BackupService::class)->exportSql($tmpGz);
printf("Backup .sql.gz              : %.2f MB (%.2f detik)\n", filesize($tmpGz) / 1048576, microtime(true) - $tb);
@unlink($tmpGz);

// === EXPLAIN ===
echo "\n=== EXPLAIN KUNCI ===\n";
$explains = [
    'searchSelectOptions' => "SELECT id, code, name FROM items WHERE is_active = 1 AND (code LIKE '%FILTER%' OR alt_code LIKE '%FILTER%' OR name LIKE '%FILTER%' OR vehicle_model LIKE '%FILTER%') ORDER BY code LIMIT 50",
    'lowStock' => 'SELECT COUNT(*) FROM items WHERE is_active = 1 AND min_stock > 0 AND current_stock <= min_stock',
    'unpaidAgg' => "SELECT COUNT(*), SUM(total - paid_amount) FROM invoices WHERE status = 'terbit' AND payment_status IN ('belum_lunas','sebagian')",
    'salesChart_pay' => "SELECT DATE_FORMAT(payment_date, '%Y-%m'), SUM(amount) FROM payments WHERE is_void = 0 AND payment_date >= '2026-07-01' AND payment_date < '2026-12-26' GROUP BY DATE_FORMAT(payment_date, '%Y-%m')",
    'invList_unpaid' => "SELECT * FROM invoices WHERE status = 'terbit' AND payment_status != 'lunas' ORDER BY id DESC LIMIT 10",
    'stockMv_item' => 'SELECT *, SUM(quantity) OVER (PARTITION BY item_id ORDER BY movement_date ASC, id ASC) FROM stock_movements WHERE item_id = 1 ORDER BY id DESC LIMIT 10',
];
foreach ($explains as $name => $sql) {
    $rows = DB::select("EXPLAIN {$sql}");
    $r = $rows[0];
    echo sprintf("%-22s type=%-8s key=%-36s rows=%-8s extra=%s\n", $name, $r->type ?? '-', $r->key ?? 'NULL', $r->rows ?? '-', $r->Extra ?? '-');
}
