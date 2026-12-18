<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Helpers\Terbilang;
use App\Http\Controllers\PdfPrintController;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\DocumentCounter;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DocumentNumberService;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;

echo 'DB: '.config('database.connections.mysql.database')."\n";
assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

$owner = User::where('role', 'owner')->firstOrFail();
auth()->login($owner);

$stockService = app(StockService::class);
$transitions = app(DocumentTransitionService::class);
$payments = app(PaymentService::class);
$calc = app(InvoiceCalculatorService::class);
$reports = app(ReportService::class);
$customer = Customer::firstOrFail();
$supplier = Supplier::firstOrFail();

echo "\n=== 1. TERBILANG & CALCULATOR EDGE CASES ===\n";
$terbilangTests = [0, 1000, 11000, 100000, 1100000, 7437000, -15000, 999999999999, 1000000000000, 1000000000000000];
foreach ($terbilangTests as $n) {
    echo "  {$n} => ".Terbilang::convert($n)."\n";
}

$t1 = $calc->calculateTotals([['quantity' => 1, 'unit_price' => 6700000]], 'nominal', 0, true, 11.0);
$t2 = $calc->calculateTotals([['quantity' => 2.5, 'unit_price' => 45000]], 'nominal', 0, true, 11.0);
$t3 = $calc->calculateTotals([['quantity' => 1.5, 'unit_price' => 9999]], 'nominal', 0, true, 11.0);
echo '  6.700.000 + PPN11% = '.json_encode($t1)."\n";
echo '  2.5 x 45.000 + PPN11% = '.json_encode($t2)."\n";
echo '  1.5 x 9.999 (no ppn line subtotal) = '.json_encode($t3)."\n";

// Float bug check
$floatCases = [
    ['1.005', 100, '100.5 -> expected 101'],
    ['1.235', 100, '123.5 -> expected 124'],
    ['2.005', 100, '200.5 -> expected 201'],
    ['0.145', 1000, '145 -> expected 145'],
    ['19.99', 100, '1999 -> expected 1999'],
    ['0.285', 1000, '285 -> expected 285'],
];
foreach ($floatCases as [$q, $p, $expected]) {
    $res = $calc->calculateLine((float) $q, $p);
    $raw = (float) $q * $p;
    echo sprintf("  Float check %s * %d = raw %.17f => calculateLine=%d (%s)\n", $q, $p, $raw, $res, $expected);
}

// Allocate discount edge case (100% discount or small rounding)
$invDisc = Invoice::create([
    'date' => today()->toDateString(),
    'customer_id' => $customer->id,
    'customer_name' => $customer->name,
    'discount_type' => 'nominal',
    'discount_value' => 10000,
    'ppn_active' => false,
    'status' => 'draft',
]);
$itemTest = Item::create(['code' => 'TEST-CALC-1', 'name' => 'Test Calc', 'unit' => 'PCS', 'cost_price' => 3000, 'sell_price' => 5000, 'current_stock' => 10]);
$stockService->adjust($itemTest, 10, 'saldo_awal', today()->toDateString());
$invDisc->items()->create(['item_id' => $itemTest->id, 'item_code' => $itemTest->code, 'item_name' => $itemTest->name, 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 5000]);
$invDisc->items()->create(['item_id' => $itemTest->id, 'item_code' => $itemTest->code, 'item_name' => $itemTest->name, 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 5000]);
$transitions->issueInvoice($invDisc);
// Snapshot check: mutate master cost_price after issuing!
$itemTest->update(['cost_price' => 999999]);
$profitData = $reports->profitReport(today()->toDateString(), today()->toDateString());
$foundInvRow = collect($profitData['invoice_rows'])->firstWhere('number', $invDisc->number);
echo '  Snapshot profit check after item cost changed to 999999: '.json_encode($foundInvRow)."\n";

echo "\n=== 2. MODEL IMMUTABILITY & AUTHORIZATION CHECK ===\n";
$issuedInv = Invoice::where('status', 'terbit')->firstOrFail();
$origTotal = $issuedInv->total;
$issuedInv->update(['total' => 12345]);
$afterDirectUpdate = $issuedInv->fresh()->total;
echo "  Direct Eloquent update on issued invoice total ({$origTotal} -> {$afterDirectUpdate}): "
    .($afterDirectUpdate === 12345 ? 'ALLOWED (NO MODEL GUARD!)' : 'BLOCKED')."\n";
// Restore it back
$issuedInv->update(['total' => $origTotal]);

// Check StockMovement delete/viewAny as sales user
$salesUser = User::updateOrCreate(
    ['email' => 'sales_review@toko.local'],
    ['name' => 'Sales Test', 'password' => 'Secret123!', 'role' => 'sales']
);
$canAccessPanel = $salesUser->canAccessPanel(filament()->getPanel('admin'));
$canViewStockMovements = App\Filament\Resources\StockMovementResource::canViewAny();
auth()->login($salesUser);
$salesCanViewStockMovements = App\Filament\Resources\StockMovementResource::canViewAny();
$salesCanDeleteStockMovement = App\Filament\Resources\StockMovementResource::canDelete(StockMovement::firstOrFail());
$salesCanDeleteAnyInvoice = App\Filament\Resources\InvoiceResource::canDeleteAny();
$salesCanViewInvoices = App\Filament\Resources\InvoiceResource::canViewAny();
auth()->login($owner);
echo "  Sales user canAccessPanel: ".($canAccessPanel ? 'YES' : 'NO')."\n";
echo "  Sales user canViewAny(InvoiceResource): ".($salesCanViewInvoices ? 'YES' : 'NO')."\n";
echo "  Sales user canViewAny(StockMovementResource - NO POLICY!): ".($salesCanViewStockMovements ? 'YES (VULNERABLE!)' : 'NO')."\n";
echo "  Sales user canDelete(StockMovement - NO POLICY!): ".($salesCanDeleteStockMovement ? 'YES (VULNERABLE!)' : 'NO')."\n";
echo "  Sales user canDeleteAny(InvoiceResource - NO deleteAny on Policy!): ".($salesCanDeleteAnyInvoice ? 'YES (VULNERABLE!)' : 'NO')."\n";

echo "\n=== 3. CONCURRENT RACE TESTS (MULTI-PROCESS MYSQL) ===\n";
function runConcurrent(array $commands): array
{
    $procs = [];
    foreach ($commands as $idx => $cmd) {
        $procs[$idx] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$idx]);
    }
    $results = [];
    foreach ($procs as $idx => $proc) {
        $stdout = stream_get_contents($pipes[$idx][1]);
        $stderr = stream_get_contents($pipes[$idx][2]);
        fclose($pipes[$idx][1]);
        fclose($pipes[$idx][2]);
        $code = proc_close($proc);
        $results[] = ['exit' => $code, 'out' => trim($stdout), 'err' => trim($stderr)];
    }

    return $results;
}

// 3a. Race stock: item with stock = 1, 4 concurrent draft invoices each requesting qty 1
$raceItem = Item::create(['code' => 'RACE-STK-1', 'name' => 'Race Stock Item', 'unit' => 'PCS', 'cost_price' => 10000, 'sell_price' => 20000, 'current_stock' => 0]);
$stockService->adjust($raceItem, 1, 'saldo_awal', today()->toDateString());
$raceInvIds = [];
for ($i = 0; $i < 4; $i++) {
    $inv = Invoice::create([
        'date' => today()->toDateString(),
        'customer_id' => $customer->id,
        'customer_name' => $customer->name,
        'payment_type' => 'cash',
        'status' => 'draft',
    ]);
    $inv->items()->create([
        'item_id' => $raceItem->id,
        'item_code' => $raceItem->code,
        'item_name' => $raceItem->name,
        'unit' => 'PCS',
        'quantity' => 1,
        'unit_price' => 20000,
    ]);
    $raceInvIds[] = $inv->id;
}
$startAt = microtime(true) + 0.4;
$cmds = array_map(
    fn ($id) => "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php issue_invoice {$id} {$startAt}",
    $raceInvIds
);
$raceStockOut = runConcurrent($cmds);
echo "  3a. Stock race (stock=1, 4 concurrent invoices qty=1):\n";
foreach ($raceStockOut as $r) {
    echo "    -> {$r['out']} {$r['err']}\n";
}
echo '    Final stock in DB: '.$raceItem->fresh()->current_stock
    .', StockMovement SUM: '.StockMovement::where('item_id', $raceItem->id)->sum('quantity')."\n";

// 3b. Race document numbering on EXISTING year (2026)
$startAt = microtime(true) + 0.4;
$cmds = [];
for ($i = 0; $i < 6; $i++) {
    $cmds[] = "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php gen_number 2026 {$startAt}";
}
$numOut2026 = runConcurrent($cmds);
echo "  3b. Document numbering race (existing year 2026, 6 concurrent):\n";
foreach ($numOut2026 as $r) {
    echo "    -> {$r['out']} {$r['err']}\n";
}

// 3c. Race document numbering on NEW year (2029 - row does NOT exist yet!)
DocumentCounter::where('year', 2029)->delete();
$startAt = microtime(true) + 0.4;
$cmds = [];
for ($i = 0; $i < 5; $i++) {
    $cmds[] = "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php gen_number 2029 {$startAt}";
}
$numOut2029 = runConcurrent($cmds);
echo "  3c. Document numbering race (NEW year 2029 first insert, 5 concurrent):\n";
foreach ($numOut2029 as $r) {
    echo "    -> {$r['out']} {$r['err']}\n";
}

// 3d. Race same-invoice double issue
$sameInv = Invoice::create([
    'date' => today()->toDateString(),
    'customer_id' => $customer->id,
    'customer_name' => $customer->name,
    'payment_type' => 'cash',
    'status' => 'draft',
]);
$stockService->adjust($raceItem, 5, 'saldo_awal', today()->toDateString());
$sameInv->items()->create([
    'item_id' => $raceItem->id,
    'item_code' => $raceItem->code,
    'item_name' => $raceItem->name,
    'unit' => 'PCS',
    'quantity' => 1,
    'unit_price' => 20000,
]);
$startAt = microtime(true) + 0.4;
$cmds = array_fill(0, 4, "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php issue_invoice {$sameInv->id} {$startAt}");
$sameOut = runConcurrent($cmds);
echo "  3d. Double-submit same invoice (4 concurrent):\n";
foreach ($sameOut as $r) {
    echo "    -> {$r['out']} {$r['err']}\n";
}

// 3e. Race convert DeliveryNote -> Invoice
$dnRace = DeliveryNote::create([
    'date' => today()->toDateString(),
    'customer_id' => $customer->id,
    'customer_name' => $customer->name,
    'status' => 'draft',
]);
$dnRace->items()->create([
    'item_id' => $raceItem->id,
    'item_code' => $raceItem->code,
    'item_name' => $raceItem->name,
    'unit' => 'PCS',
    'quantity' => 1,
]);
$transitions->issueDeliveryNote($dnRace);
$startAt = microtime(true) + 0.4;
$cmds = array_fill(0, 4, "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php convert_dn {$dnRace->id} {$startAt}");
$dnConvOut = runConcurrent($cmds);
echo "  3e. Concurrent convert DeliveryNote -> Invoice (4 concurrent):\n";
foreach ($dnConvOut as $r) {
    echo "    -> {$r['out']} {$r['err']}\n";
}

// 3f. Race convert Quotation -> DeliveryNote
$qRace = Quotation::create([
    'date' => today()->toDateString(),
    'valid_until' => today()->addDays(7)->toDateString(),
    'customer_id' => $customer->id,
    'customer_name' => $customer->name,
    'status' => 'draft',
]);
$qRace->items()->create([
    'item_id' => $raceItem->id,
    'item_code' => $raceItem->code,
    'item_name' => $raceItem->name,
    'unit' => 'PCS',
    'quantity' => 1,
    'unit_price' => 20000,
]);
$transitions->issueQuotation($qRace);
$startAt = microtime(true) + 0.4;
$cmds = array_fill(0, 4, "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php convert_q {$qRace->id} {$startAt}");
$qConvOut = runConcurrent($cmds);
echo "  3f. Concurrent convert Quotation -> DeliveryNote (4 concurrent):\n";
foreach ($qConvOut as $r) {
    echo "    -> {$r['out']} {$r['err']}\n";
}

echo "\n=== 4. BACKUP & RESTORE ROUND-TRIP ON MYSQL ===\n";
$beforeStats = [
    'items' => Item::count(),
    'customers' => Customer::count(),
    'invoices' => Invoice::count(),
    'payments' => Payment::count(),
    'total_stock' => (float) Item::sum('current_stock'),
    'total_receivables' => (int) Invoice::where('status', 'terbit')->where('payment_status', '!=', 'lunas')->selectRaw('COALESCE(SUM(total - paid_amount), 0) as s')->value('s'),
    'counters' => DocumentCounter::orderBy('type')->orderBy('year')->get(['type', 'year', 'last_number'])->toArray(),
];
$backupService = app(BackupService::class);
$existingDirs = File::isDirectory($backupService->backupRoot()) ? File::directories($backupService->backupRoot()) : [];
$resBackup = $backupService->run(false, rotate: false);
echo "  Backup created at: {$resBackup['folder']} (sql size=".filesize($resBackup['sql'])." bytes)\n";

// Mutate data after backup
$tempItem = Item::create(['code' => 'TEMP-DEL', 'name' => 'Temp', 'unit' => 'PCS']);
$restoreRes = $backupService->restoreSql($resBackup['sql']);
$afterStats = [
    'items' => Item::count(),
    'customers' => Customer::count(),
    'invoices' => Invoice::count(),
    'payments' => Payment::count(),
    'total_stock' => (float) Item::sum('current_stock'),
    'total_receivables' => (int) Invoice::where('status', 'terbit')->where('payment_status', '!=', 'lunas')->selectRaw('COALESCE(SUM(total - paid_amount), 0) as s')->value('s'),
    'counters' => DocumentCounter::orderBy('type')->orderBy('year')->get(['type', 'year', 'last_number'])->toArray(),
];
echo '  Before vs After Restore Match: '.($beforeStats == $afterStats ? 'MATCH' : 'MISMATCH')."\n";
if ($beforeStats != $afterStats) {
    echo '    Before: '.json_encode($beforeStats)."\n";
    echo '    After:  '.json_encode($afterStats)."\n";
}

// Cleanup temporary backup dirs created during review
$afterDirs = File::isDirectory($backupService->backupRoot()) ? File::directories($backupService->backupRoot()) : [];
foreach (array_diff($afterDirs, $existingDirs) as $d) {
    File::deleteDirectory($d);
}
// Reset Setting last_backup_* from review run
Setting::current()->update(['last_backup_at' => null, 'last_backup_status' => null, 'last_backup_message' => null]);

echo "\n=== 5. PDF GENERATION BENCHMARK (1 LINE vs 200 LINES) ===\n";
$pdfCtrl = app(PdfPrintController::class);
$inv1 = Invoice::with(['items', 'customer'])->firstOrFail();
$tStart = microtime(true);
$memBefore = memory_get_peak_usage(true);
$resp1 = $pdfCtrl->invoice($inv1);
$time1 = (microtime(true) - $tStart) * 1000;
$len1 = strlen($resp1->getContent());

// 200-line virtual invoice
$inv200 = new Invoice([
    'id' => 999999,
    'number' => '99999',
    'date' => today(),
    'customer_name' => 'PT. UJI 200 BARIS',
    'customer_address' => "Jl. Raya Industri No. 1\nJakarta",
    'payment_type' => 'credit',
    'due_date' => today()->addDays(30),
    'sub_total' => 200 * 100000,
    'discount_amount' => 0,
    'dpp' => 20000000,
    'ppn_active' => true,
    'ppn_rate' => 11,
    'ppn_amount' => 2200000,
    'total' => 22200000,
    'status' => 'terbit',
]);
$lines200 = collect();
for ($i = 1; $i <= 200; $i++) {
    $lines200->push(new App\Models\InvoiceItem([
        'item_code' => sprintf('CODE-%04d', $i),
        'item_name' => "SPAREPART UJI PERFORMA BARIS KE-{$i} DIESEL HEAVY DUTY",
        'item_alt_code' => sprintf('OEM-%04d', $i),
        'unit' => 'PCS',
        'quantity' => 2.5,
        'unit_price' => 40000,
        'sub_total' => 100000,
    ]));
}
$inv200->setRelation('items', $lines200);
$setting = Setting::current();

$tStart = microtime(true);
$pdf200 = Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.invoice', [
    'invoice' => $inv200,
    'setting' => $setting,
    'isTest' => false,
])->setPaper('a4', 'portrait')->output();
$time200 = (microtime(true) - $tStart) * 1000;
$memPeak = memory_get_peak_usage(true);
$len200 = strlen($pdf200);
echo sprintf("  1-line PDF: %.1f ms, size=%d bytes\n", $time1, $len1);
echo sprintf("  200-line PDF: %.1f ms, size=%d bytes, peak_mem=%.2f MB\n", $time200, $len200, $memPeak / 1048576);

