<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Models\Invoice;
use App\Models\User;
use App\Services\DocumentTransitionService;
use Illuminate\Contracts\Console\Kernel;

$mode = $argv[1] ?? '';
$id = (int) ($argv[2] ?? 0);
$startAt = (float) ($argv[3] ?? 0);

if ($startAt > 0) {
    $wait = $startAt - microtime(true);
    if ($wait > 0) {
        usleep((int) ($wait * 1_000_000));
    }
}

$owner = User::where('role', 'owner')->first();
if ($owner) {
    auth()->login($owner);
}

try {
    if ($mode === 'issue_invoice') {
        $inv = Invoice::findOrFail($id);
        $issued = app(DocumentTransitionService::class)->issueInvoice($inv);
        echo json_encode(['ok' => true, 'number' => $issued->number, 'status' => $issued->status])."\n";
    } else {
        echo json_encode(['ok' => false, 'error' => 'unknown mode'])."\n";
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class.': '.$e->getMessage()])."\n";
}
