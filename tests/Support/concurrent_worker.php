<?php

use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Services\DocumentNumberService;
use App\Services\DocumentTransitionService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';
$arg1 = $argv[2] ?? '';
$arg2 = $argv[3] ?? '';

// Ensure synchronized start for race tests
if ($arg2 !== '' && is_numeric($arg2)) {
    $targetTime = (float) $arg2;
    while (microtime(true) < $targetTime) {
        usleep(1000);
    }
}

try {
    if ($mode === 'issue_invoice') {
        $invoice = Invoice::findOrFail((int) $arg1);
        $issued = app(DocumentTransitionService::class)->issueInvoice($invoice);
        echo json_encode(['ok' => true, 'number' => $issued->number, 'id' => $issued->id])."\n";
    } elseif ($mode === 'gen_number') {
        $year = (int) $arg1;
        $num = app(DocumentNumberService::class)->generate('invoice', $year);
        echo json_encode(['ok' => true, 'number' => $num])."\n";
    } elseif ($mode === 'convert_dn') {
        $dn = DeliveryNote::findOrFail((int) $arg1);
        $inv = app(DocumentTransitionService::class)->convertDeliveryNoteToInvoice($dn);
        echo json_encode(['ok' => true, 'invoice_id' => $inv->id])."\n";
    } elseif ($mode === 'convert_q') {
        $q = Quotation::findOrFail((int) $arg1);
        $dn = app(DocumentTransitionService::class)->convertQuotationToDeliveryNote($q);
        echo json_encode(['ok' => true, 'dn_id' => $dn->id])."\n";
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()])."\n";
    exit(0);
}
