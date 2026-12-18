<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Helpers\Terbilang;
use App\Models\DocumentCounter;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\User;
use App\Services\InvoiceCalculatorService;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

echo "=== A. TRUE SYNCHRONIZED NEW-YEAR NUMBERING RACE (year 2031) ===\n";
DocumentCounter::where('year', 2031)->delete();
$startAt = microtime(true) + 1.8;
$procs = [];
$pipes = [];
for ($i = 0; $i < 6; $i++) {
    $cmd = "DB_DATABASE=ce_yuli_review php ".__DIR__."/concurrent_worker.php gen_number 2031 {$startAt}";
    $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
foreach ($procs as $i => $proc) {
    $out = trim(stream_get_contents($pipes[$i][1]));
    $err = trim(stream_get_contents($pipes[$i][2]));
    fclose($pipes[$i][1]);
    fclose($pipes[$i][2]);
    proc_close($proc);
    echo "  Worker {$i}: {$out} {$err}\n";
}

echo "\n=== B. HTTP ACCESS CHECK FOR NON-OWNER (SALES) USER ===\n";
$sales = User::where('email', 'sales_review@toko.local')->firstOrFail();
$kernelHttp = $app->make(Illuminate\Contracts\Http\Kernel::class);
auth()->login($sales);
foreach (['/admin', '/admin/stock-movements', '/admin/invoices', '/admin/company-settings-page', '/admin/backup-page', '/admin/reports-page'] as $path) {
    $req = Illuminate\Http\Request::create($path, 'GET');
    $req->setUserResolver(fn () => $sales);
    try {
        $resp = $kernelHttp->handle($req);
        echo "  GET {$path} as sales => HTTP ".$resp->getStatusCode()."\n";
    } catch (Throwable $e) {
        echo "  GET {$path} as sales => EXCEPTION ".get_class($e).': '.$e->getMessage()."\n";
    }
}

echo "\n=== C. FLOAT / ROUNDING / ALLOCATE DISCOUNTS EDGE CASES ===\n";
$calc = new InvoiceCalculatorService;
// Test 100% discount allocation with odd subtotal lines
$inv1 = new Invoice(['sub_total' => 100, 'discount_amount' => 100]);
$lines = collect([
    new App\Models\InvoiceItem(['sub_total' => 33]),
    new App\Models\InvoiceItem(['sub_total' => 33]),
    new App\Models\InvoiceItem(['sub_total' => 34]),
]);
$ref = new ReflectionMethod(ReportService::class, 'allocateLineDiscounts');
$ref->setAccessible(true);
$alloc = $ref->invoke(app(ReportService::class), $lines, 100, 100);
echo '  allocateLineDiscounts([33,33,34], 100, 100) => '.json_encode($alloc).' sum='.array_sum($alloc)."\n";

// Odd case: [33, 33, 33] sum 99, discount 99 vs [34, 33, 33] sum 100, discount 50
$lines2 = collect([
    new App\Models\InvoiceItem(['sub_total' => 1]),
    new App\Models\InvoiceItem(['sub_total' => 1]),
    new App\Models\InvoiceItem(['sub_total' => 1]),
]);
$alloc2 = $ref->invoke(app(ReportService::class), $lines2, 3, 2);
echo '  allocateLineDiscounts([1,1,1], 3, 2) => '.json_encode($alloc2).' sum='.array_sum($alloc2)." (expected sum=2!)\n";

$lines3 = collect([
    new App\Models\InvoiceItem(['sub_total' => 10]),
    new App\Models\InvoiceItem(['sub_total' => 10]),
    new App\Models\InvoiceItem(['sub_total' => 10]),
]);
$alloc3 = $ref->invoke(app(ReportService::class), $lines3, 30, 29);
echo '  allocateLineDiscounts([10,10,10], 30, 29) => '.json_encode($alloc3).' sum='.array_sum($alloc3)." (expected sum=29!)\n";

// Terbilang huge number > 1000 triliun
echo '  Terbilang(1000000000000000000) => '.Terbilang::convert(1000000000000000000)."\n";
echo '  Terbilang(1500000000000) => '.Terbilang::convert(1500000000000)."\n";

// Check Setting::ppn_rate float precision
$resFloatRate = $calc->calculateTotals([['quantity' => 1, 'unit_price' => 100000]], 'nominal', 0, true, 11.5);
echo '  100000 * 11.5% => '.json_encode($resFloatRate)."\n";

// Check backdated year numbering bug
DocumentCounter::where('year', 2025)->delete();
app(App\Models\Setting::class)->current()->update(['invoice_start_number' => 914]);
$num2025 = app(App\Services\DocumentNumberService::class)->generate('invoice', 2025);
echo "  Backdated 2025 invoice number when 2026 exists & start_number=914 => {$num2025}\n";

