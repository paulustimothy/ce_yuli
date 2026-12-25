<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Services\BackupService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

$cfg = config('database.connections.mysql');
$pdo = new PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'], $cfg['username'], $cfg['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$targetRestoreDb = 'ce_yuli_restore_review';
$tmpSql = __DIR__.'/ce_yuli_review_dump.sql';
@unlink($tmpSql);

echo "=== 1. MYSQLDUMP EXPORT (BackupService::exportSql) ===\n";
$t0 = microtime(true);
$backup = app(BackupService::class);
$backup->exportSql($tmpSql);
$dumpSec = microtime(true) - $t0;
$dumpMb = filesize($tmpSql) / 1048576;
$peakDumpMb = memory_get_peak_usage(true) / 1048576;
echo sprintf("  exportSql(ce_yuli_review): %.2f s | size=%.2f MB | peakMem=%.1f MB\n", $dumpSec, $dumpMb, $peakDumpMb);

echo "=== 2. CHECK CONFIG:CACHE SIMULATION ON BackupService ===\n";
// Note: Laravel's env() reads $_ENV/getenv; when config is cached, .env isn't loaded into getenv unless OS provides it.
echo '  env(BACKUP_MYSQLDUMP_PATH)='.(env('BACKUP_MYSQLDUMP_PATH') ?? 'NULL').' | config(database.default)='.config('database.default')."\n";

echo "=== 3. RESTORE INTO EMPTY DB ({$targetRestoreDb}) ===\n";
$pdo->exec("DROP DATABASE IF EXISTS `{$targetRestoreDb}`");
$pdo->exec("CREATE DATABASE `{$targetRestoreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$t1 = microtime(true);
$mysqlCmd = sprintf(
    'mysql -h %s -P %s -u %s --default-character-set=utf8mb4 %s < %s',
    escapeshellarg((string) $cfg['host']),
    escapeshellarg((string) $cfg['port']),
    escapeshellarg((string) $cfg['username']),
    escapeshellarg($targetRestoreDb),
    escapeshellarg($tmpSql),
);
$env = $cfg['password'] !== '' ? ['MYSQL_PWD' => (string) $cfg['password']] : [];
$proc = proc_open(['bash', '-c', $mysqlCmd], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge($_ENV, $env));
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($proc);
$restoreSec = microtime(true) - $t1;
echo sprintf("  mysql restore exit=%d | %.2f s | stderr=%s\n", $exitCode, $restoreSec, trim($stderr) ?: '(none)');

echo "=== 4. COMPARE SOURCE vs RESTORED ===\n";
$checks = [
    'items count' => 'SELECT COUNT(*) FROM items',
    'customers count' => 'SELECT COUNT(*) FROM customers',
    'suppliers count' => 'SELECT COUNT(*) FROM suppliers',
    'invoices count' => 'SELECT COUNT(*) FROM invoices',
    'invoice_items count' => 'SELECT COUNT(*) FROM invoice_items',
    'stock_movements count' => 'SELECT COUNT(*) FROM stock_movements',
    'payments count' => 'SELECT COUNT(*) FROM payments',
    'total current_stock' => 'SELECT COALESCE(ROUND(SUM(current_stock), 3), 0) FROM items',
    'total ledger qty' => 'SELECT COALESCE(ROUND(SUM(quantity), 3), 0) FROM stock_movements',
    'total piutang' => "SELECT COALESCE(SUM(total - paid_amount), 0) FROM invoices WHERE status='terbit' AND payment_status!='lunas'",
    'doc_counters hash' => "SELECT GROUP_CONCAT(CONCAT(type, ':', year, ':', last_number) ORDER BY type, year) FROM document_counters",
];
$allMatch = true;
foreach ($checks as $label => $sql) {
    $src = $pdo->query(str_replace('FROM ', 'FROM `ce_yuli_review`.', $sql))->fetchColumn();
    $dst = $pdo->query(str_replace('FROM ', "FROM `{$targetRestoreDb}`.", $sql))->fetchColumn();
    $ok = ((string) $src === (string) $dst);
    if (! $ok) {
        $allMatch = false;
    }
    echo sprintf("  %-24s | src=%-22s | dst=%-22s | %s\n", $label, $src, $dst, $ok ? 'MATCH' : 'MISMATCH!');
}
echo '  OVERALL RESTORE PARITY: '.($allMatch ? 'PASS' : 'FAIL')."\n";

// Also check BackupService::restoreSql directly using a separate connection override? Skip mutating ce_yuli_review; test CLI mysql parity is verified, and drop temp db + dump.
$pdo->exec("DROP DATABASE IF EXISTS `{$targetRestoreDb}`");
@unlink($tmpSql);
echo "Cleanup complete (dropped {$targetRestoreDb}, deleted temp sql).\n";
