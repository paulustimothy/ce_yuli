<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\StockMovementResource\Pages\ListStockMovements;
use App\Models\Item;
use App\Models\User;
use App\Services\BackupService;
use App\Services\InitialStockImportService;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

$owner = User::where('role', 'owner')->firstOrFail();
auth()->login($owner);

$mode = $argv[1] ?? 'queries';

if ($mode === 'queries') {
    // 1. Worst-case 0-match item search on 100k items
    $t0 = microtime(true);
    $r = Item::searchSelectOptions('ZZZ-TIDAK-ADA-99999', true);
    echo sprintf("Item::searchSelectOptions(0-match on 100k): %.1f ms, count=%d\n", (microtime(true) - $t0) * 1000, count($r));

    // 2. Worst-case StockMovement search on 600k movements
    $t0 = microtime(true);
    $cnt = App\Models\StockMovement::query()->where('notes', 'like', '%ZZZ-TIDAK-ADA%')->orderByDesc('id')->limit(10)->count();
    echo sprintf("StockMovement LIKE %%0-match%% COUNT on 600k: %.1f ms\n", (microtime(true) - $t0) * 1000);

    // 3. CreateInvoice Livewire mount queries (does Customer Select preload 20k?)
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    $lw = Livewire::test(CreateInvoice::class);
    $ms = (microtime(true) - $t0) * 1000;
    $qlog = DB::getQueryLog();
    DB::disableQueryLog();
    $htmlLen = strlen($lw->html());
    echo sprintf("Livewire CreateInvoice mount: %.1f ms, %d queries, html=%.1f KB, peak=%.2f MB\n", $ms, count($qlog), $htmlLen / 1024, memory_get_peak_usage(true) / 1048576);
    foreach ($qlog as $q) {
        echo "  SQL ({$q['time']} ms): {$q['query']}\n";
    }

    // 4. ListStockMovements Livewire render queries
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = microtime(true);
    $lw2 = Livewire::test(ListStockMovements::class);
    $ms2 = (microtime(true) - $t0) * 1000;
    $qlog2 = DB::getQueryLog();
    DB::disableQueryLog();
    echo sprintf("Livewire ListStockMovements render: %.1f ms, %d queries, peak=%.2f MB\n", $ms2, count($qlog2), memory_get_peak_usage(true) / 1048576);
    foreach ($qlog2 as $q) {
        echo "  SQL ({$q['time']} ms): {$q['query']}\n";
    }

    // 5. InitialStockImport 2,000 rows preview against 100k items
    $xlsxPath = __DIR__.'/test_import_2k.xlsx';
    $ss = new Spreadsheet;
    $rows = [InitialStockImportService::HEADERS];
    for ($i = 1; $i <= 2000; $i++) {
        $rows[] = ["IMP2K-{$i}", "Item Import {$i}", '', 'HINO', 'Filter', 'PCS', 10000, 15000, 5, 1, 'PT. SUPPLIER SKALA 1'];
    }
    $ss->getActiveSheet()->fromArray($rows, null, 'A1');
    (new Xlsx($ss))->save($xlsxPath);
    unset($ss, $rows);

    $importer = app(InitialStockImportService::class);
    $t0 = microtime(true);
    $memBefore = memory_get_usage(true);
    $prev = $importer->preview($xlsxPath, 'skip');
    echo sprintf(
        "InitialStockImport preview(2k rows vs 100k DB): %.1f ms, valid=%d, mem_delta=%.2f MB, peak=%.2f MB\n",
        (microtime(true) - $t0) * 1000,
        $prev['valid_count'],
        (memory_get_usage(true) - $memBefore) / 1048576,
        memory_get_peak_usage(true) / 1048576
    );
    @unlink($xlsxPath);
} elseif ($mode === 'export_stock_excel') {
    $out = __DIR__.'/tmp_stock_100k.xlsx';
    $t0 = microtime(true);
    app(ReportService::class)->exportExcel('stock', '2025-01-01', '2026-12-31', false, $out);
    echo sprintf("ReportService::exportExcel(stock 100k): %.1f ms, size=%.2f MB, peak=%.2f MB\n", (microtime(true) - $t0) * 1000, filesize($out) / 1048576, memory_get_peak_usage(true) / 1048576);
    @unlink($out);
} elseif ($mode === 'backup_excel') {
    $out = __DIR__.'/tmp_backup.xlsx';
    $t0 = microtime(true);
    app(BackupService::class)->exportExcel($out);
    echo sprintf("BackupService::exportExcel(100k/600k): %.1f ms, size=%.2f MB, peak=%.2f MB\n", (microtime(true) - $t0) * 1000, filesize($out) / 1048576, memory_get_peak_usage(true) / 1048576);
    @unlink($out);
} elseif ($mode === 'backup_csv') {
    $out = __DIR__.'/tmp_backup_csv.zip';
    $t0 = microtime(true);
    app(BackupService::class)->exportCsvZip($out);
    echo sprintf("BackupService::exportCsvZip(100k/600k): %.1f ms, size=%.2f MB, peak=%.2f MB\n", (microtime(true) - $t0) * 1000, filesize($out) / 1048576, memory_get_peak_usage(true) / 1048576);
    @unlink($out);
} elseif ($mode === 'backup_sql') {
    $out = __DIR__.'/tmp_backup.sql';
    $t0 = microtime(true);
    app(BackupService::class)->exportSql($out);
    echo sprintf("BackupService::exportSql(100k/600k): %.1f ms, size=%.2f MB, peak=%.2f MB\n", (microtime(true) - $t0) * 1000, filesize($out) / 1048576, memory_get_peak_usage(true) / 1048576);
    @unlink($out);
}

