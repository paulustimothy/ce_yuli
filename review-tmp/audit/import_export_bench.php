<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Services\BackupService;
use App\Services\InitialStockImportService;
use App\Services\ReportService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

echo "=== 1. SECURITY HEADERS & AUTH REDIRECT CHECK (via HTTP Kernel) ===\n";
$httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
foreach (['/admin', '/admin/login', '/admin/print/invoice/1', '/admin/print/test-invoice', '/admin/print/receipt?customer_id=1&receipt_date=2026-12-24&number=TT-00001&invoice_ids=1', '/admin/backup-page', '/up'] as $uri) {
    $req = Request::create($uri, 'GET');
    $res = $httpKernel->handle($req);
    $hdrs = [
        'X-Frame-Options' => $res->headers->get('X-Frame-Options'),
        'X-Content-Type-Options' => $res->headers->get('X-Content-Type-Options'),
        'Referrer-Policy' => $res->headers->get('Referrer-Policy'),
        'CSP' => $res->headers->get('Content-Security-Policy'),
        'HSTS' => $res->headers->get('Strict-Transport-Security'),
        'Location' => $res->headers->get('Location'),
    ];
    echo sprintf("  GET %-45s => %d | %s\n", $uri, $res->getStatusCode(), json_encode(array_filter($hdrs, fn ($v) => $v !== null)));
    $httpKernel->terminate($req, $res);
}

echo "\n=== 2. INITIAL STOCK IMPORT PREVIEW MEMORY/TIME (10,000 rows xlsx) ===\n";
$xlsx10k = __DIR__.'/import_10k.xlsx';
@unlink($xlsx10k);
$ss = new Spreadsheet;
$sheet = $ss->getActiveSheet();
$rows = [InitialStockImportService::HEADERS];
for ($i = 1; $i <= 10000; $i++) {
    $rows[] = ["IMP-{$i}", "FILTER OLI IMPORT {$i}", "ALT-{$i}", 'HINO', 'FILTER', 'PCS', 50000, 75000, 10, 2, 'PT. SUPPLIER IMPORT'];
}
$sheet->fromArray($rows, null, 'A1');
(new Xlsx($ss))->save($xlsx10k);
unset($ss, $sheet, $rows);
gc_collect_cycles();

$xlsxKb = filesize($xlsx10k) / 1024;
$baseMem = memory_get_usage(true) / 1048576;
$t0 = microtime(true);
$svc = app(InitialStockImportService::class);
$prev = $svc->preview($xlsx10k, 'skip');
$prevMs = (microtime(true) - $t0) * 1000;
$peakMb = memory_get_peak_usage(true) / 1048576;
$jsonPayloadMb = strlen(json_encode($prev['rows'])) / 1048576;
echo sprintf("  10k rows preview: %.1f ms | xlsx=%.1f KB | valid=%d | baseMem=%.1f MB | peakMem=%.1f MB | Livewire previewRows JSON=%.2f MB\n",
    $prevMs, $xlsxKb, $prev['valid_count'], $baseMem, $peakMb, $jsonPayloadMb);
unset($prev);
@unlink($xlsx10k);

echo "\n=== 3. BACKUP CSV ZIP STREAMING (ce_yuli_review: 100k/400k/600k/80k) ===\n";
if (config('database.connections.mysql.database') === 'ce_yuli_review') {
    $csvZip = __DIR__.'/review_csv_backup.zip';
    @unlink($csvZip);
    $memBefore = memory_get_usage(true) / 1048576;
    $t1 = microtime(true);
    app(BackupService::class)->exportCsvZip($csvZip);
    $csvSec = microtime(true) - $t1;
    $csvMb = filesize($csvZip) / 1048576;
    $peakCsvMb = memory_get_peak_usage(true) / 1048576;
    echo sprintf("  exportCsvZip(ce_yuli_review): %.2f s | zip=%.2f MB | memBefore=%.1f MB | peakMem=%.1f MB\n",
        $csvSec, $csvMb, $memBefore, $peakCsvMb);
    @unlink($csvZip);

    echo "\n=== 4. REPORT EXCEL EXPORT (profit 1 month ~4k inv / 16k lines) ===\n";
    $repXlsx = __DIR__.'/review_profit_1m.xlsx';
    @unlink($repXlsx);
    $t2 = microtime(true);
    $memR = memory_get_usage(true) / 1048576;
    app(ReportService::class)->exportExcel('profit', '2026-11-01', '2026-11-30', false, $repXlsx);
    $repSec = microtime(true) - $t2;
    echo sprintf("  ReportService::exportExcel(profit 2026-11): %.2f s | xlsx=%.2f MB | memBefore=%.1f MB | peakMem=%.1f MB\n",
        $repSec, filesize($repXlsx) / 1048576, $memR, memory_get_peak_usage(true) / 1048576);
    @unlink($repXlsx);
}
