<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Helpers\Terbilang;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StockService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

echo "=== 1. CALCULATION & FLOAT PRECISION TESTS ===\n";
$calc = new InvoiceCalculatorService;
$cases = [
    ['6.700.000 + PPN 11%', [['quantity' => 1, 'unit_price' => 6700000]], 'nominal', 0, true, 11.0],
    ['2.5 x 45.000 + PPN 11%', [['quantity' => 2.5, 'unit_price' => 45000]], 'nominal', 0, true, 11.0],
    ['1.5 x 9.999 (per line half-up)', [['quantity' => 1.5, 'unit_price' => 9999]], 'nominal', 0, false, 11.0],
    ['1.5 x 9.999 x 2 lines + PPN 11%', [['quantity' => 1.5, 'unit_price' => 9999], ['quantity' => 1.5, 'unit_price' => 9999]], 'nominal', 0, true, 11.0],
    ['Float trap: 1.005 x 100 (expect 101)', [['quantity' => 1.005, 'unit_price' => 100]], 'nominal', 0, false, 11.0],
    ['Float trap: 1.005 x 1000 (expect 1005)', [['quantity' => 1.005, 'unit_price' => 1000]], 'nominal', 0, false, 11.0],
    ['Float trap: 1.005 x 300 (expect 302)', [['quantity' => 1.005, 'unit_price' => 300]], 'nominal', 0, false, 11.0],
    ['Float trap: 1.15 x 1000 (expect 1150)', [['quantity' => 1.15, 'unit_price' => 1000]], 'nominal', 0, false, 11.0],
    ['Float trap: 2.3 x 10000 (expect 23000)', [['quantity' => 2.3, 'unit_price' => 10000]], 'nominal', 0, false, 11.0],
    ['Float trap: 0.005 x 100 (expect 1)', [['quantity' => 0.005, 'unit_price' => 100]], 'nominal', 0, false, 11.0],
    ['Float trap: 0.005 x 500 (expect 3)', [['quantity' => 0.005, 'unit_price' => 500]], 'nominal', 0, false, 11.0],
    ['Float trap: 2.005 x 500 (expect 1003)', [['quantity' => 2.005, 'unit_price' => 500]], 'nominal', 0, false, 11.0],
    ['PPN half-up: 10.050 x 11% (=1105.5 -> 1106)', [['quantity' => 1, 'unit_price' => 10050]], 'nominal', 0, true, 11.0],
    ['PPN half-up: 45.050 x 11% (=4955.5 -> 4956)', [['quantity' => 1, 'unit_price' => 45050]], 'nominal', 0, true, 11.0],
    ['PPN 11.5% trap: 1000 x 11.5% (=115)', [['quantity' => 1, 'unit_price' => 1000]], 'nominal', 0, true, 11.5],
    ['PPN 11% trap: 50 x 11% (=5.5 -> 6)', [['quantity' => 1, 'unit_price' => 50]], 'nominal', 0, true, 11.0],
    ['PPN 11% trap: 150 x 11% (=16.5 -> 17)', [['quantity' => 1, 'unit_price' => 150]], 'nominal', 0, true, 11.0],
    ['PPN 11% trap: 250 x 11% (=27.5 -> 28)', [['quantity' => 1, 'unit_price' => 250]], 'nominal', 0, true, 11.0],
    ['PPN 11% trap: 350 x 11% (=38.5 -> 39)', [['quantity' => 1, 'unit_price' => 350]], 'nominal', 0, true, 11.0],
    ['PPN 11% trap: 1.000.050 x 11% (=110005.5 -> 110006)', [['quantity' => 1, 'unit_price' => 1000050]], 'nominal', 0, true, 11.0],
    ['Discount > 100% clamp: 150% on 100.000', [['quantity' => 1, 'unit_price' => 100000]], 'percent', 150, true, 11.0],
    ['Negative qty test: -2 x 10000', [['quantity' => -2, 'unit_price' => 10000]], 'nominal', 0, false, 11.0],
];
foreach ($cases as [$label, $items, $dt, $dv, $ppn, $rate]) {
    $r = $calc->calculateTotals($items, $dt, $dv, $ppn, $rate);
    echo sprintf("  %-52s => sub=%d disc=%d dpp=%d ppn=%d total=%d (lines=%s)\n",
        $label, $r['sub_total'], $r['discount_amount'], $r['dpp'], $r['ppn_amount'], $r['total'], json_encode($r['line_subtotals']));
}

// Exhaustive scan for IEEE float trap in round(qty * price, 0, PHP_ROUND_HALF_UP) vs exact integer math!
echo "--- Float trap scan: qty=x.xx5 * price (half-up) vs exact int/1000 ---\n";
$mismatches = [];
foreach ([0.005, 0.015, 0.025, 1.005, 1.015, 1.145, 2.005, 2.015, 3.005, 10.005, 100.005] as $q) {
    foreach ([100, 300, 500, 700, 900, 1100, 1300, 9999] as $p) {
        $got = $calc->calculateLine($q, $p);
        $qtyMilli = (int) round($q * 1000);
        $prod = $qtyMilli * $p;
        $intPart = intdiv($prod, 1000);
        $rem = $prod % 1000;
        $expected = ($rem >= 500) ? $intPart + 1 : $intPart;
        if ($got !== $expected) {
            $mismatches[] = "qty={$q} * price={$p}: got={$got}, expected={$expected} (float=".sprintf('%.17f', $q * $p).')';
        }
    }
}
echo '  Line float mismatches found: '.count($mismatches)."\n";
foreach (array_slice($mismatches, 0, 10) as $m) {
    echo "    $m\n";
}

$ppnMismatches = [];
for ($dpp = 50; $dpp <= 50000; $dpp += 50) {
    $got = $calc->calculateTotals([['quantity' => 1, 'unit_price' => $dpp]], 'nominal', 0, true, 11.0)['ppn_amount'];
    $prod = $dpp * 11;
    $q = intdiv($prod, 100);
    $rem = $prod % 100;
    $expected = $rem >= 50 ? $q + 1 : $q;
    if ($got !== $expected) {
        $ppnMismatches[] = "dpp={$dpp}: got={$got}, expected={$expected}";
    }
}
echo '  PPN 11% float mismatches (dpp 50..50000 step 50): '.count($ppnMismatches)."\n";
foreach (array_slice($ppnMismatches, 0, 10) as $m) {
    echo "    $m\n";
}

echo "--- Check bcmath & ReportService overflow when bcmath missing ---\n";
echo '  extension_loaded(bcmath)='.(extension_loaded('bcmath') ? 'YES' : 'NO')."\n";
echo '  extension_loaded(intl)='.(extension_loaded('intl') ? 'YES' : 'NO')."\n";
echo '  extension_loaded(gd)='.(extension_loaded('gd') ? 'YES' : 'NO')."\n";
echo '  extension_loaded(zip)='.(extension_loaded('zip') ? 'YES' : 'NO')."\n";
try {
    $rm = new ReflectionMethod(ReportService::class, 'allocateLineDiscounts');
    $lines = collect([
        new InvoiceItem(['sub_total' => 5_000_000_000]),
        new InvoiceItem(['sub_total' => 5_000_000_000]),
    ]);
    $res = $rm->invoke(app(ReportService::class), $lines, 10_000_000_000, 4_000_000_000);
    echo '  allocateLineDiscounts(>Rp 3Mld without bcmath): '.json_encode($res)."\n";
} catch (Throwable $e) {
    echo '  allocateLineDiscounts(>Rp 3Mld without bcmath): CRASH '.$e::class.': '.$e->getMessage()."\n";
}

echo "\n=== 2. TERBILANG TESTS ===\n";
foreach ([0, 1000, 11000, 100000, 1100000, 7437000, -5000, 1000000000, 1000000000000, 1000000000000000, 999999999999] as $n) {
    echo sprintf("  %18d => %s\n", $n, Terbilang::convert($n));
}
try {
    echo '  PHP_INT_MIN => '.Terbilang::convert(PHP_INT_MIN)."\n";
} catch (Throwable $e) {
    echo '  PHP_INT_MIN => ERROR: '.$e::class.': '.$e->getMessage()."\n";
}

echo "\n=== 3. CONCURRENT STOCK RACE & DOUBLE-ISSUE TESTS ===\n";
$transitions = app(DocumentTransitionService::class);
$stockService = app(StockService::class);
$paymentService = app(PaymentService::class);
$owner = User::where('role', 'owner')->firstOrFail();
auth()->login($owner);

$cust = Customer::firstOrFail();
$sup = Supplier::firstOrFail();
$tag = 'AUDIT-'.uniqid();
$item = Item::create([
    'code' => $tag,
    'name' => 'Audit Race Item',
    'unit' => 'PCS',
    'cost_price' => 100000,
    'sell_price' => 150000,
    'min_stock' => 0,
    'current_stock' => 0,
    'is_active' => true,
]);
$stockService->adjust($item, 1, 'saldo_awal', '2097-01-01', null, 'Audit seed');

$invA = Invoice::create(['date' => '2097-01-02', 'customer_id' => $cust->id, 'customer_name' => $cust->name, 'payment_type' => 'cash', 'ppn_active' => true, 'ppn_rate' => 11, 'status' => 'draft', 'created_by' => $owner->id]);
$invA->items()->create(['item_id' => $item->id, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 150000]);
$invB = Invoice::create(['date' => '2097-01-02', 'customer_id' => $cust->id, 'customer_name' => $cust->name, 'payment_type' => 'cash', 'ppn_active' => true, 'ppn_rate' => 11, 'status' => 'draft', 'created_by' => $owner->id]);
$invB->items()->create(['item_id' => $item->id, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 150000]);

$workerPath = __DIR__.'/worker.php';
$startAt = microtime(true) + 0.6;
$cmds = [
    sprintf('DB_CONNECTION=mysql DB_DATABASE=ce_yuli_review %s %s issue_invoice %d %.6F', escapeshellarg(PHP_BINARY), escapeshellarg($workerPath), $invA->id, $startAt),
    sprintf('DB_CONNECTION=mysql DB_DATABASE=ce_yuli_review %s %s issue_invoice %d %.6F', escapeshellarg(PHP_BINARY), escapeshellarg($workerPath), $invB->id, $startAt),
];
$procs = [];
$pipes = [];
foreach ($cmds as $i => $c) {
    $procs[$i] = proc_open($c, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$okCount = 0;
foreach ($procs as $i => $p) {
    $out = trim(stream_get_contents($pipes[$i][1]));
    $err = trim(stream_get_contents($pipes[$i][2]));
    fclose($pipes[$i][1]);
    fclose($pipes[$i][2]);
    proc_close($p);
    echo "  Stock race worker {$i}: {$out}".($err ? " ERR={$err}" : '')."\n";
    if (str_contains($out, '"ok":true')) {
        $okCount++;
    }
}
$item->refresh();
echo "  Stock race result: okCount={$okCount} finalStock={$item->current_stock} (expect okCount=1, finalStock=0)\n";

// Double-issue same draft invoice (idempotency / double click)
$invC = Invoice::create(['date' => '2097-01-03', 'customer_id' => $cust->id, 'customer_name' => $cust->name, 'payment_type' => 'cash', 'ppn_active' => true, 'ppn_rate' => 11, 'status' => 'draft', 'created_by' => $owner->id]);
$invC->items()->create(['item_id' => $item->id, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 150000]);
$stockService->adjust($item, 2, 'masuk', '2097-01-03', null, 'Audit refill');
$startAt2 = microtime(true) + 0.6;
$procs = [];
$pipes = [];
for ($i = 0; $i < 2; $i++) {
    $cmd = sprintf('DB_CONNECTION=mysql DB_DATABASE=ce_yuli_review %s %s issue_invoice %d %.6F', escapeshellarg(PHP_BINARY), escapeshellarg($workerPath), $invC->id, $startAt2);
    $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$dblOk = 0;
foreach ($procs as $i => $p) {
    $out = trim(stream_get_contents($pipes[$i][1]));
    fclose($pipes[$i][1]);
    fclose($pipes[$i][2]);
    proc_close($p);
    echo "  Double-issue worker {$i}: {$out}\n";
    if (str_contains($out, '"ok":true')) {
        $dblOk++;
    }
}
$item->refresh();
$invC->refresh();
echo "  Double-issue result: okCount={$dblOk} stock={$item->current_stock} (expect okCount=1, stock=1) invC_payment_status={$invC->payment_status} (payment_type={$invC->payment_type})\n";

echo "\n=== 4. BUSINESS SCENARIOS: VOID BERANTAI, SNAPSHOT, IMMUTABILITY ===\n";
// Void invoice with payment
$pay = $paymentService->recordPayment($invC, 50000, '2097-01-04', 'transfer', 'DP audit');
try {
    $transitions->voidInvoice($invC, 'Test void with payment');
    echo "  Void Invoice with active payment: UNEXPECTEDLY SUCCEEDED!\n";
} catch (Throwable $e) {
    echo "  Void Invoice with active payment: BLOCKED ({$e->getMessage()})\n";
}
// Partial payment check on receipt logic
$invC->refresh();
echo "  Partial invoice total={$invC->total} paid={$invC->paid_amount} remaining={$invC->remainingAmount()}\n";

// Snapshot check: change master item cost & sell price, check profitReport
$item->update(['cost_price' => 999999, 'sell_price' => 1999999]);
$profit = app(ReportService::class)->profitReport('2097-01-01', '2097-01-31');
$lineMatch = collect($profit['item_rows'])->firstWhere('invoice_number', $invC->number);
echo "  Snapshot profit check after master cost=999999: hpp={$lineMatch['hpp']} (expect 100000), revenue={$lineMatch['revenue']} (expect 150000)\n";

// Void SJ with active invoice
$stockService->adjust($item, 5, 'masuk', '2097-01-05', null, 'Audit SJ refill');
$dn = DeliveryNote::create(['date' => '2097-01-05', 'customer_id' => $cust->id, 'customer_name' => $cust->name, 'status' => 'draft', 'created_by' => $owner->id]);
$dn->items()->create(['item_id' => $item->id, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => 'PCS', 'quantity' => 1]);
$dn = $transitions->issueDeliveryNote($dn);
$stockAfterDn = (float) $item->fresh()->current_stock;
$invFromDn = $transitions->convertDeliveryNoteToInvoice($dn);
$invFromDn = $transitions->issueInvoice($invFromDn);
$stockAfterInv = (float) $item->fresh()->current_stock;
echo "  SJ->Invoice stock check: afterDN={$stockAfterDn}, afterInv={$stockAfterInv} (must be equal, deducted once!)\n";
try {
    $transitions->voidDeliveryNote($dn, 'Test void SJ with active inv');
    echo "  Void SJ with active Invoice: UNEXPECTEDLY SUCCEEDED!\n";
} catch (Throwable $e) {
    echo "  Void SJ with active Invoice: BLOCKED ({$e->getMessage()})\n";
}

// Void StockIn causing negative stock
$si = StockIn::create(['date' => '2097-01-06', 'supplier_id' => $sup->id, 'status' => 'draft', 'created_by' => $owner->id]);
$si->items()->create(['item_id' => $item->id, 'quantity' => 3, 'cost_price' => 120000]);
$si = $transitions->issueStockIn($si);
$stockService->adjust($item, -(float) $item->fresh()->current_stock, 'penyesuaian', '2097-01-06', null, 'Drain to zero');
try {
    $transitions->voidStockIn($si, 'Test void SI negative');
    echo "  Void StockIn causing negative stock: UNEXPECTEDLY SUCCEEDED!\n";
} catch (Throwable $e) {
    echo "  Void StockIn causing negative stock: BLOCKED ({$e->getMessage()})\n";
}

// Immutability tests at Eloquent level on issued invoice
try {
    $invC->delete();
    echo "  Eloquent Invoice::delete() on terbit: UNEXPECTEDLY SUCCEEDED!\n";
} catch (Throwable $e) {
    echo "  Eloquent Invoice::delete() on terbit: BLOCKED ({$e->getMessage()})\n";
}
$origTotal = $invC->total;
$invC->update(['total' => 1]);
echo "  Eloquent Invoice::update(['total' => 1]) on terbit: fresh total={$invC->fresh()->total} (was {$origTotal}) — ".($invC->fresh()->total === 1 ? 'MUTATED (NO updating GUARD!)' : 'blocked')."\n";
$invC->update(['total' => $origTotal]);

$firstLine = $invC->items()->first();
$origLineQty = $firstLine->quantity;
$firstLine->update(['quantity' => 99]);
echo "  Eloquent InvoiceItem::update(['quantity' => 99]) on terbit: fresh qty={$firstLine->fresh()->quantity} (was {$origLineQty}) — ".((float) $firstLine->fresh()->quantity === 99.0 ? 'MUTATED (NO updating GUARD!)' : 'blocked')."\n";
$firstLine->update(['quantity' => $origLineQty]);

// ActivityLog deletion check
$tmpLog = ActivityLog::record('audit_tmp', 'temporary audit check');
$tmpLogId = $tmpLog->id;
$tmpLog->delete();
echo '  Eloquent ActivityLog::delete(): '.(ActivityLog::find($tmpLogId) === null ? 'DELETED (NO deleting GUARD!)' : 'blocked')."\n";

// Check year rollover (2097) & Asia/Jakarta timezone
$tz = config('app.timezone');
echo "  Timezone: {$tz} | now()->timezoneName=".now()->timezoneName."\n";
echo "  Doc year check: invC.doc_year={$invC->doc_year} invC.number={$invC->number}\n";

echo "\n=== 5. DOMPDF BENCHMARK: 1 LINE vs 200 LINES ===\n";
$setting = Setting::current();
foreach ([1, 200] as $lineCount) {
    $fakeInv = new Invoice([
        'number' => '99999',
        'date' => '2026-12-24',
        'customer_name' => 'PT. BENCHMARK SPAREPART',
        'customer_address' => "Jl. Raya Industri No. 1\nJakarta",
        'payment_type' => 'credit',
        'due_date' => '2027-01-23',
        'sub_total' => 100000 * $lineCount,
        'discount_type' => 'nominal',
        'discount_value' => 0,
        'discount_amount' => 0,
        'dpp' => 100000 * $lineCount,
        'ppn_active' => true,
        'ppn_rate' => 11,
        'ppn_amount' => (int) round(100000 * $lineCount * 0.11, 0, PHP_ROUND_HALF_UP),
        'total' => (int) round(100000 * $lineCount * 1.11, 0, PHP_ROUND_HALF_UP),
        'show_stamp_duty' => true,
        'signer_name' => 'Owner',
        'status' => 'terbit',
    ]);
    $lines = collect();
    for ($i = 1; $i <= $lineCount; $i++) {
        $lines->push(new InvoiceItem([
            'item_code' => "PART-{$i}",
            'item_name' => "FILTER OLI MESIN DIESEL TEST BARIS KE-{$i}",
            'item_alt_code' => "OEM-{$i}",
            'unit' => 'PCS',
            'quantity' => 2.5,
            'unit_price' => 40000,
            'sub_total' => 100000,
        ]));
    }
    $fakeInv->setRelation('items', $lines);
    $memBefore = memory_get_usage(true);
    $t0 = microtime(true);
    $pdfOutput = Pdf::loadView('pdf.invoice', ['invoice' => $fakeInv, 'setting' => $setting, 'isTest' => false])
        ->setPaper('a4', 'portrait')
        ->output();
    $ms = (microtime(true) - $t0) * 1000;
    $peakMb = memory_get_peak_usage(true) / 1048576;
    $pages = preg_match_all('/\/Type\s*\/Page\b/', $pdfOutput);
    echo sprintf("  DomPDF %3d lines: %.1f ms | size=%.1f KB | pages=%d | peakMem=%.1f MB\n", $lineCount, $ms, strlen($pdfOutput) / 1024, $pages, $peakMb);
}

// Cleanup audit test rows created in year 2097
DB::statement('SET FOREIGN_KEY_CHECKS=0');
DB::table('payments')->whereIn('invoice_id', [$invA->id, $invB->id, $invC->id, $invFromDn->id])->delete();
DB::table('invoice_items')->whereIn('invoice_id', [$invA->id, $invB->id, $invC->id, $invFromDn->id])->delete();
DB::table('invoices')->whereIn('id', [$invA->id, $invB->id, $invC->id, $invFromDn->id])->delete();
DB::table('delivery_note_items')->where('delivery_note_id', $dn->id)->delete();
DB::table('delivery_notes')->where('id', $dn->id)->delete();
DB::table('stock_in_items')->where('stock_in_id', $si->id)->delete();
DB::table('stock_ins')->where('id', $si->id)->delete();
DB::table('stock_movements')->where('item_id', $item->id)->delete();
DB::table('items')->where('id', $item->id)->delete();
DB::table('document_counters')->where('year', 2097)->delete();
DB::table('activity_logs')->where('description', 'like', '%'.$tag.'%')->orWhere('description', 'like', '%2097%')->orWhere('created_at', '>=', now()->subMinutes(2))->delete();
DB::statement('SET FOREIGN_KEY_CHECKS=1');
echo "Cleanup complete.\n";
