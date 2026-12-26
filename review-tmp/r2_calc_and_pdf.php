<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Helpers\FormatHelper;
use App\Helpers\Terbilang;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Setting;
use App\Services\InvoiceCalculatorService;
use Barryvdh\DomPDF\Facade\Pdf;

$calc = app(InvoiceCalculatorService::class);

echo "=== 1. UJI PEMBULATAN & KALKULASI ===\n";
$cases = [
    ['label' => '1.005 * 1000', 'qty' => 1.005, 'price' => 1000],
    ['label' => '2.3 * 100', 'qty' => 2.3, 'price' => 100],
    ['label' => '0.333 * 100000', 'qty' => 0.333, 'price' => 100000],
    ['label' => '1.5 * 33333', 'qty' => 1.5, 'price' => 33333],
];
foreach ($cases as $c) {
    $res = $calc->calculateLine($c['qty'], $c['price']);
    $raw = $c['qty'] * $c['price'];
    echo sprintf("%-20s raw=%.10f round=%d\n", $c['label'], $raw, $res);
}

$t1 = $calc->calculateTotals([
    ['quantity' => 1, 'unit_price' => 1000000],
    ['quantity' => 1, 'unit_price' => 1000000],
], 'percent', 10, true, 11.0);
echo 'Diskon 10% + PPN 11%: '.json_encode($t1)."\n";

$t2 = $calc->calculateTotals([
    ['quantity' => 1, 'unit_price' => 1000000],
], 'nominal', 1500000, true, 11.0);
echo 'Diskon melebihi subtotal: '.json_encode($t2)."\n";

$t3 = $calc->calculateTotals([
    ['quantity' => 1, 'unit_price' => 1000000],
], 'percent', 100, true, 11.0);
echo 'Diskon 100%: '.json_encode($t3)."\n";

echo 'Cast (int) "100.000" => '.(int) '100.000'."\n";
echo 'Cast (int) "1.500.000" => '.(int) '1.500.000'."\n";

echo "\n=== 2. UJI TERBILANG & FORMAT ===\n";
foreach ([0, 1, 11, 12, 100, 101, 1000, 1001, 1000000, 1000000000, 7437000, -5000] as $n) {
    echo sprintf("%12d => %s\n", $n, Terbilang::convert($n));
}
echo 'qty(1.500) => '.FormatHelper::qty(1.500)."\n";
echo 'qty(10.000) => '.FormatHelper::qty(10.000)."\n";
echo 'qty(0.125) => '.FormatHelper::qty(0.125)."\n";
echo 'qty(1234.5) => '.FormatHelper::qty(1234.5)."\n";

echo "\n=== 3. UJI IMPORT PARSE NUMBER ===\n";
use App\Services\InitialStockImportService;
use Illuminate\Contracts\Console\Kernel;

$parseCases = [
    ['1.500.000', 'id', false],
    ['1.500.000,50', 'id', true],
    ['1,5', 'id', true],
    ['1.5', 'id', true],
    ['1,500', 'intl', false],
    ['1,500.25', 'intl', true],
    ['1.500', 'id', true],
    ['1000', 'id', false],
    ['Rp 50.000', 'id', false],
    ['10,500', 'id', true],
    ['10,500', 'intl', true],
];
foreach ($parseCases as [$v, $fmt, $dec]) {
    $parsed = InitialStockImportService::parseNumber($v, $fmt, $dec);
    echo sprintf("%-15s fmt=%-4s dec=%d => %s\n", $v, $fmt, (int) $dec, var_export($parsed, true));
}

echo "\n=== 4. UJI RENDER PDF (A4 vs A5, Non-PPN Penawaran, Tanda Terima Sebagian) ===\n";
$setting = new Setting([
    'company_name' => 'PT. TOKO SPAREPART CONTOH',
    'company_tagline' => 'General Sparepart & Technical Supply',
    'company_address' => 'Jl. Raya Industri No. 88, Jakarta',
    'company_city' => 'Jakarta',
    'company_phone' => '(021) 555-0199',
    'bank_name' => 'BANK BCA',
    'bank_account_number' => '285 199 0099',
    'bank_account_name' => 'PT. TOKO SPAREPART CONTOH',
    'signer_name' => 'Budi Santoso',
    'ppn_rate' => 11.0,
    'stamp_duty_threshold' => 5000000,
    'show_logo_on_print' => false,
]);

$inv = new Invoice([
    'number' => '00001',
    'date' => '2026-12-25',
    'customer_name' => 'BENGKEL SUMBER REJEKI',
    'customer_address' => "Jl. Trans Sulawesi Km. 15\nGorontalo",
    'payment_type' => 'credit',
    'due_date' => '2027-01-24',
    'sub_total' => 5000000,
    'discount_type' => 'nominal',
    'discount_value' => 500000,
    'discount_amount' => 500000,
    'dpp' => 4500000,
    'ppn_active' => true,
    'ppn_rate' => 11,
    'ppn_amount' => 495000,
    'total' => 4995000,
    'status' => 'terbit',
]);
$invItems = collect();
for ($i = 1; $i <= 5; $i++) {
    $invItems->push(new InvoiceItem([
        'item_code' => "ITEM-00{$i}",
        'item_name' => "SPAREPART CONTOH NOMOR {$i} UNTUK TRUK HINO",
        'item_alt_code' => "ALT-{$i}",
        'unit' => 'PCS',
        'quantity' => 1,
        'unit_price' => 1000000,
        'sub_total' => 1000000,
    ]));
}
$inv->setRelation('items', $invItems);

foreach (['a4' => ['a4', 'portrait'], 'a5' => ['a5', 'landscape']] as $key => [$paper, $orient]) {
    $pdf = Pdf::loadView('pdf.invoice', ['invoice' => $inv, 'setting' => $setting, 'isTest' => false])
        ->setPaper($paper, $orient);
    $dompdf = $pdf->getDomPDF();
    $dompdf->render();
    $pages = $dompdf->getCanvas()->get_page_count();
    $out = __DIR__."/r2_invoice_{$key}.pdf";
    file_put_contents($out, $pdf->output());
    echo "Invoice 5 items ({$paper} {$orient}): {$pages} halaman (".filesize($out)." bytes)\n";
}

$q = new Quotation([
    'number' => 'PN-00001',
    'date' => '2026-12-25',
    'valid_until' => '2027-01-08',
    'customer_name' => 'BENGKEL SUMBER REJEKI',
    'customer_address' => 'Jl. Contoh',
    'payment_type' => 'cash',
    'sub_total' => 1000000,
    'discount_amount' => 0,
    'dpp' => 1000000,
    'ppn_active' => false,
    'ppn_rate' => 11,
    'ppn_amount' => 0,
    'total' => 1000000,
    'status' => 'terbit',
]);
$q->setRelation('items', collect([new QuotationItem([
    'item_code' => 'A-1', 'item_name' => 'FILTER OLI', 'unit' => 'PCS', 'quantity' => 1, 'unit_price' => 1000000, 'sub_total' => 1000000,
])]));
$qHtml = view('pdf.quotation', ['quotation' => $q, 'setting' => $setting])->render();
echo 'Quotation non-PPN HTML mengandung "PPN 11%": '.(str_contains($qHtml, 'PPN 11%') ? 'YA (INKONSISTEN!)' : 'TIDAK')."\n";
$invNoPpn = clone $inv;
$invNoPpn->ppn_active = false;
$invNoPpn->ppn_amount = 0;
$invHtml = view('pdf.invoice', ['invoice' => $invNoPpn, 'setting' => $setting, 'isTest' => false])->render();
echo 'Invoice non-PPN HTML mengandung "PPN 11%": '.(str_contains($invHtml, 'PPN 11%') ? 'YA' : 'TIDAK (disembunyikan)')."\n";

$cust = new Customer(['name' => 'BENGKEL SUMBER REJEKI', 'address' => 'Jl. Contoh']);
$invPartial = new Invoice(['number' => '00002', 'date' => '2026-12-20', 'total' => 10000000, 'paid_amount' => 4000000]);
$rHtml = view('pdf.receipt', [
    'customer' => $cust,
    'invoices' => collect([$invPartial]),
    'totalAmount' => 10000000,
    'receiptDate' => now(),
    'number' => 'TT-00001',
    'setting' => $setting,
])->render();
echo 'Tanda terima (faktur 10jt, sudah bayar 4jt) menampilkan 10.000.000: '.(str_contains($rHtml, '10.000.000') ? 'YA' : 'TIDAK').', menampilkan 6.000.000: '.(str_contains($rHtml, '6.000.000') ? 'YA' : 'TIDAK')."\n";
