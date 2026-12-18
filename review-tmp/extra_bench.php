<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\ItemResource\Pages\ListItems;
use App\Filament\Resources\StockMovementResource\Pages\ListStockMovements;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

$owner = User::where('role', 'owner')->firstOrFail();
auth()->login($owner);

$mode = $argv[1] ?? 'filament';

if ($mode === 'filament') {
    // 1. allocateLineDiscounts discrepancy proof
    $lines = collect([
        new App\Models\InvoiceItem(['sub_total' => 1]),
        new App\Models\InvoiceItem(['sub_total' => 1]),
        new App\Models\InvoiceItem(['sub_total' => 1]),
        new App\Models\InvoiceItem(['sub_total' => 1]),
    ]);
    $ref = new ReflectionMethod(ReportService::class, 'allocateLineDiscounts');
    $ref->setAccessible(true);
    $alloc = $ref->invoke(app(ReportService::class), $lines, 4, 2);
    echo 'allocateLineDiscounts([1,1,1,1], 4, 2) => '.json_encode($alloc).' sum='.array_sum($alloc)." (expected 2!)\n";

    // 2. ListItems search
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    Livewire::test(ListItems::class)->set('tableSearch', 'PART 50000');
    echo sprintf("Livewire ListItems search('PART 50000'): %.1f ms, %d queries\n", (microtime(true) - $t0) * 1000, count(DB::getQueryLog()));
    foreach (DB::getQueryLog() as $q) {
        if ($q['time'] > 20) {
            echo "  slow SQL ({$q['time']} ms): {$q['query']}\n";
        }
    }

    // 3. ListInvoices filter + search
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    Livewire::test(ListInvoices::class)->set('tableSearch', 'S-050000');
    echo sprintf("Livewire ListInvoices search('S-050000'): %.1f ms, %d queries\n", (microtime(true) - $t0) * 1000, count(DB::getQueryLog()));
    foreach (DB::getQueryLog() as $q) {
        if ($q['time'] > 20) {
            echo "  slow SQL ({$q['time']} ms): {$q['query']}\n";
        }
    }

    // 4. ListStockMovements filter by type='keluar' (Invoice sources!) and search
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    Livewire::test(ListStockMovements::class)->set('tableFilters.type.value', 'keluar');
    echo sprintf("Livewire ListStockMovements filter(keluar): %.1f ms, %d queries\n", (microtime(true) - $t0) * 1000, count(DB::getQueryLog()));
    foreach (DB::getQueryLog() as $q) {
        echo "  SQL ({$q['time']} ms): {$q['query']}\n";
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    Livewire::test(ListStockMovements::class)->set('tableSearch', 'Faktur S-50000');
    echo sprintf("Livewire ListStockMovements search('Faktur S-50000'): %.1f ms, %d queries\n", (microtime(true) - $t0) * 1000, count(DB::getQueryLog()));
    foreach (DB::getQueryLog() as $q) {
        if ($q['time'] > 20) {
            echo "  slow SQL ({$q['time']} ms): {$q['query']}\n";
        }
    }

    // 5. ListStockMovements sort by movement_date
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    Livewire::test(ListStockMovements::class)->call('sortTable', 'movement_date', 'desc');
    echo sprintf("Livewire ListStockMovements sort(movement_date desc): %.1f ms, %d queries\n", (microtime(true) - $t0) * 1000, count(DB::getQueryLog()));
    foreach (DB::getQueryLog() as $q) {
        if ($q['time'] > 20) {
            echo "  slow SQL ({$q['time']} ms): {$q['query']}\n";
        }
    }
} elseif ($mode === 'export_sales_profit') {
    $out1 = __DIR__.'/tmp_sales.xlsx';
    $t0 = microtime(true);
    app(ReportService::class)->exportExcel('sales', '2025-01-01', '2025-12-31', false, $out1);
    echo sprintf("ReportService::exportExcel(sales 1yr ~50k inv): %.1f ms, size=%.2f MB, peak=%.2f MB\n", (microtime(true) - $t0) * 1000, filesize($out1) / 1048576, memory_get_peak_usage(true) / 1048576);
    @unlink($out1);

    $out2 = __DIR__.'/tmp_profit.xlsx';
    $t0 = microtime(true);
    app(ReportService::class)->exportExcel('profit', '2025-01-01', '2025-12-31', false, $out2);
    echo sprintf("ReportService::exportExcel(profit 1yr ~50k inv / 200k lines): %.1f ms, size=%.2f MB, peak=%.2f MB\n", (microtime(true) - $t0) * 1000, filesize($out2) / 1048576, memory_get_peak_usage(true) / 1048576);
    @unlink($out2);
}

