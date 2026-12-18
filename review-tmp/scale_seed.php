<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

assert(config('database.connections.mysql.database') === 'ce_yuli_review', 'MUST RUN ON ce_yuli_review ONLY!');

$pdo = DB::connection('mysql')->getPdo();
$pdo->exec('SET sql_log_bin = 0');
$pdo->exec('SET unique_checks = 0');
$pdo->exec('SET foreign_key_checks = 0');

$targetItems = (int) ($argv[1] ?? 100000);
$targetCustomers = (int) ($argv[2] ?? 20000);
$targetSuppliers = (int) ($argv[3] ?? 2000);
$targetInvoices = (int) ($argv[4] ?? 100000); // 4 items per invoice -> 400k invoice_items
$targetPayments = (int) ($argv[5] ?? 80000);
$targetExtraMovements = (int) ($argv[6] ?? 200000); // + 400k from invoices = 600k stock_movements

$now = now()->format('Y-m-d H:i:s');
$t0 = microtime(true);

// 1. Suppliers
$existingSuppliers = (int) $pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn();
if ($existingSuppliers < $targetSuppliers) {
    $stmt = $pdo->prepare('INSERT INTO suppliers (name, contact_person, phone, address, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
    $pdo->beginTransaction();
    for ($i = $existingSuppliers + 1; $i <= $targetSuppliers; $i++) {
        $stmt->execute(["PT. SUPPLIER SKALA {$i}", "Kontak {$i}", "0812".str_pad((string) $i, 8, '0', STR_PAD_LEFT), "Jl. Industri No. {$i}", $now, $now]);
        if ($i % 1000 === 0) {
            $pdo->commit();
            $pdo->beginTransaction();
        }
    }
    $pdo->commit();
}
echo sprintf("[%.1fs] Suppliers ready: %d\n", microtime(true) - $t0, $pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn());

// 2. Customers
$existingCustomers = (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
if ($existingCustomers < $targetCustomers) {
    $pdo->beginTransaction();
    $batch = [];
    for ($i = $existingCustomers + 1; $i <= $targetCustomers; $i++) {
        $batch[] = sprintf(
            "(%s,%s,%s,%s,%s,%s)",
            $pdo->quote("PT. PELANGGAN SKALA {$i}"),
            $pdo->quote("Jl. Pelanggan No. {$i}\nJakarta"),
            $pdo->quote("0813".str_pad((string) $i, 8, '0', STR_PAD_LEFT)),
            $pdo->quote(null),
            $pdo->quote($now),
            $pdo->quote($now)
        );
        if (count($batch) === 2000 || $i === $targetCustomers) {
            $pdo->exec('INSERT INTO customers (name, address, phone, npwp, created_at, updated_at) VALUES '.implode(',', $batch));
            $batch = [];
        }
    }
    $pdo->commit();
}
echo sprintf("[%.1fs] Customers ready: %d\n", microtime(true) - $t0, $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn());

// 3. Items (100,000)
$existingItems = (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
if ($existingItems < $targetItems) {
    $pdo->beginTransaction();
    $batch = [];
    $brands = ['HINO', 'MITSUBISHI', 'TOYOTA', 'ISUZU', 'NISSAN', 'DAIHATSU'];
    $cats = ['Filter', 'Gear', 'Rem', 'Oli', 'Axle', 'Kopling'];
    for ($i = $existingItems + 1; $i <= $targetItems; $i++) {
        $brand = $brands[$i % 6];
        $cat = $cats[$i % 6];
        $cost = 50000 + (($i % 500) * 1000);
        $sell = (int) ($cost * 1.3);
        $stock = ($i % 10 === 0) ? 1.500 : 25.000;
        $min = ($i % 10 === 0) ? 5.000 : 3.000;
        $code = sprintf('SKL-%06d', $i);
        $alt = sprintf('OEM-%06d', $i);
        $name = "{$cat} {$brand} PART {$i} HEAVY DUTY";
        $batch[] = sprintf(
            "(%s,%s,%s,%s,%s,'PCS',%d,%d,%.3f,%.3f,1,%s,%s)",
            $pdo->quote($code),
            $pdo->quote($name),
            $pdo->quote($alt),
            $pdo->quote($brand),
            $pdo->quote($cat),
            $cost,
            $sell,
            $min,
            $stock,
            $pdo->quote($now),
            $pdo->quote($now)
        );
        if (count($batch) === 2000 || $i === $targetItems) {
            $pdo->exec('INSERT INTO items (code, name, alt_code, vehicle_model, category, unit, cost_price, sell_price, min_stock, current_stock, is_active, created_at, updated_at) VALUES '.implode(',', $batch));
            $batch = [];
            if ($i % 20000 === 0) {
                $pdo->commit();
                $pdo->beginTransaction();
            }
        }
    }
    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
}
echo sprintf("[%.1fs] Items ready: %d\n", microtime(true) - $t0, $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn());

$maxCustomerId = (int) $pdo->query('SELECT MAX(id) FROM customers')->fetchColumn();
$maxItemId = (int) $pdo->query('SELECT MAX(id) FROM items')->fetchColumn();
$minItemId = (int) $pdo->query('SELECT MIN(id) FROM items')->fetchColumn();

// 4. Invoices + InvoiceItems (4 items/invoice) + StockMovements (1/item)
$existingInvoices = (int) $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn();
if ($existingInvoices < $targetInvoices) {
    $startInv = $existingInvoices + 1;
    $batchInv = [];
    $startDateTs = strtotime('2025-01-01');
    $daysSpan = 700;

    for ($i = $startInv; $i <= $targetInvoices; $i++) {
        $custId = 1 + ($i % $maxCustomerId);
        $dateStr = date('Y-m-d', $startDateTs + (($i % $daysSpan) * 86400));
        $isCredit = ($i % 3 === 0);
        $payType = $isCredit ? 'credit' : 'cash';
        $dueDate = $isCredit ? date('Y-m-d', strtotime($dateStr.' +30 days')) : null;
        $status = ($i % 20 === 0) ? 'void' : 'terbit';
        $payStatus = ($status === 'void') ? 'belum_lunas' : (($i % 5 === 0) ? 'belum_lunas' : (($i % 7 === 0) ? 'sebagian' : 'lunas'));
        $total = 444000;
        $paid = $payStatus === 'lunas' ? $total : ($payStatus === 'sebagian' ? 200000 : 0);
        $num = sprintf('S-%06d', $i);

        $batchInv[] = sprintf(
            "(%s,%s,%d,%s,'Jl. Pelanggan','%s',%s,400000,'nominal',0,0,400000,1,11.00,44000,%d,%d,%s,0,'%s',%s,%s)",
            $pdo->quote($num),
            $pdo->quote($dateStr),
            $custId,
            $pdo->quote("PT. PELANGGAN SKALA {$custId}"),
            $payType,
            $dueDate ? $pdo->quote($dueDate) : 'NULL',
            $total,
            $paid,
            $pdo->quote($payStatus),
            $status,
            $pdo->quote($now),
            $pdo->quote($now)
        );

        if (count($batchInv) === 2000 || $i === $targetInvoices) {
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO invoices (number, date, customer_id, customer_name, customer_address, payment_type, due_date, sub_total, discount_type, discount_value, discount_amount, dpp, ppn_active, ppn_rate, ppn_amount, total, paid_amount, payment_status, show_stamp_duty, status, created_at, updated_at) VALUES '.implode(',', $batchInv));
            $firstInvId = (int) $pdo->lastInsertId();
            $countInserted = count($batchInv);
            $batchInv = [];

            $batchLine = [];
            $batchMov = [];
            for ($k = 0; $k < $countInserted; $k++) {
                $invId = $firstInvId + $k;
                $invSeq = $i - $countInserted + 1 + $k;
                $dStr = date('Y-m-d', $startDateTs + (($invSeq % $daysSpan) * 86400));
                for ($line = 0; $line < 4; $line++) {
                    $itemId = $minItemId + (($invSeq * 4 + $line) % ($maxItemId - $minItemId + 1));
                    $code = sprintf('SKL-%06d', $itemId);
                    $batchLine[] = "({$invId},{$itemId},'{$code}','SPAREPART {$itemId}','PCS',1.000,100000,70000,100000,'{$now}','{$now}')";
                    $batchMov[] = "({$itemId},'keluar',-1.000,70000,'App\\\\Models\\\\Invoice',{$invId},'{$dStr}','Pelanggan — Faktur S-{$invSeq}','{$now}','{$now}')";
                }
                if (count($batchLine) >= 2000) {
                    $pdo->exec('INSERT INTO invoice_items (invoice_id, item_id, item_code, item_name, unit, quantity, unit_price, cost_price_snapshot, sub_total, created_at, updated_at) VALUES '.implode(',', $batchLine));
                    $pdo->exec('INSERT INTO stock_movements (item_id, type, quantity, unit_cost, source_type, source_id, movement_date, notes, created_at, updated_at) VALUES '.implode(',', $batchMov));
                    $batchLine = [];
                    $batchMov = [];
                }
            }
            if ($batchLine !== []) {
                $pdo->exec('INSERT INTO invoice_items (invoice_id, item_id, item_code, item_name, unit, quantity, unit_price, cost_price_snapshot, sub_total, created_at, updated_at) VALUES '.implode(',', $batchLine));
                $pdo->exec('INSERT INTO stock_movements (item_id, type, quantity, unit_cost, source_type, source_id, movement_date, notes, created_at, updated_at) VALUES '.implode(',', $batchMov));
            }
            $pdo->commit();
        }
    }
}
echo sprintf(
    "[%.1fs] Invoices: %d, InvoiceItems: %d, StockMovements: %d\n",
    microtime(true) - $t0,
    $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM invoice_items')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn()
);

// 5. Payments
$existingPayments = (int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
if ($existingPayments < $targetPayments) {
    $maxInvId = (int) $pdo->query('SELECT MAX(id) FROM invoices')->fetchColumn();
    $batchPay = [];
    $startDateTs = strtotime('2025-01-01');
    for ($i = $existingPayments + 1; $i <= $targetPayments; $i++) {
        $invId = 1 + ($i % $maxInvId);
        $dStr = date('Y-m-d', $startDateTs + (($i % 700) * 86400));
        $method = ($i % 2 === 0) ? 'transfer' : 'tunai';
        $batchPay[] = "({$invId},'{$dStr}',444000,'{$method}',0,'{$now}','{$now}')";
        if (count($batchPay) === 2000 || $i === $targetPayments) {
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO payments (invoice_id, payment_date, amount, method, is_void, created_at, updated_at) VALUES '.implode(',', $batchPay));
            $pdo->commit();
            $batchPay = [];
        }
    }
}
echo sprintf("[%.1fs] Payments ready: %d\n", microtime(true) - $t0, $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());

// 6. Extra StockMovements (e.g. saldo_awal / masuk so items have balanced movements)
$existingMovs = (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
$targetTotalMovs = ($targetInvoices * 4) + $targetExtraMovements;
if ($existingMovs < $targetTotalMovs) {
    $needed = $targetTotalMovs - $existingMovs;
    $batchMov = [];
    for ($i = 1; $i <= $needed; $i++) {
        $itemId = $minItemId + ($i % ($maxItemId - $minItemId + 1));
        $batchMov[] = "({$itemId},'masuk',10.000,70000,NULL,NULL,'2025-01-01','Restock Massal','{$now}','{$now}')";
        if (count($batchMov) === 2000 || $i === $needed) {
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO stock_movements (item_id, type, quantity, unit_cost, source_type, source_id, movement_date, notes, created_at, updated_at) VALUES '.implode(',', $batchMov));
            $pdo->commit();
            $batchMov = [];
        }
    }
}

$pdo->exec('SET unique_checks = 1');
$pdo->exec('SET foreign_key_checks = 1');

echo sprintf(
    "[%.1fs] DONE! Final counts => items:%d customers:%d suppliers:%d invoices:%d invoice_items:%d stock_movements:%d payments:%d\n",
    microtime(true) - $t0,
    $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM invoice_items')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn(),
    $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn()
);

