<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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
        $invoice = App\Models\Invoice::findOrFail((int) $arg1);
        $issued = app(App\Services\DocumentTransitionService::class)->issueInvoice($invoice);
        echo json_encode(['ok' => true, 'number' => $issued->number, 'id' => $issued->id])."\n";
    } elseif ($mode === 'gen_number') {
        $year = (int) $arg1;
        $num = app(App\Services\DocumentNumberService::class)->generate('invoice', $year);
        echo json_encode(['ok' => true, 'number' => $num])."\n";
    } elseif ($mode === 'convert_dn') {
        $dn = App\Models\DeliveryNote::findOrFail((int) $arg1);
        $inv = app(App\Services\DocumentTransitionService::class)->convertDeliveryNoteToInvoice($dn);
        echo json_encode(['ok' => true, 'invoice_id' => $inv->id])."\n";
    } elseif ($mode === 'convert_q') {
        $q = App\Models\Quotation::findOrFail((int) $arg1);
        $dn = app(App\Services\DocumentTransitionService::class)->convertQuotationToDeliveryNote($q);
        echo json_encode(['ok' => true, 'dn_id' => $dn->id])."\n";
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()])."\n";
    exit(0);
}

