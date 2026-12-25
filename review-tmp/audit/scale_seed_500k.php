<?php

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$dbName = 'ce_yuli_scale_review';
$cfg = config('database.connections.mysql');
$pdo = new PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'], $cfg['username'], $cfg['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

if (in_array('--create', $argv, true)) {
    $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $pdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "Created empty database {$dbName}\n";
    exit(0);
}

if (in_array('--drop', $argv, true)) {
    $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    echo "Dropped database {$dbName}\n";
    exit(0);
}

$pdo->exec("USE `{$dbName}`");
$pdo->exec('SET sql_log_bin = 0');
$pdo->exec('SET unique_checks = 0');
$pdo->exec('SET foreign_key_checks = 0');
$pdo->exec('SET autocommit = 0');

$tStart = microtime(true);
$now = date('Y-m-d H:i:s');

// 1. Seed owner & settings if empty
if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
    $hash = password_hash('AuditPass123!', PASSWORD_BCRYPT);
    $pdo->exec("INSERT INTO users (name, email, password, role, created_at, updated_at) VALUES ('Owner Audit', 'owner@audit.local', '{$hash}', 'owner', '{$now}', '{$now}')");
    $pdo->exec("INSERT INTO settings (company_name, ppn_rate, stamp_duty_threshold, default_credit_days, allow_negative_stock, paper_size, backup_time, created_at, updated_at) VALUES ('PT. AUDIT SPAREPART', 11.00, 5000000, 30, 0, 'A4', '17:30', '{$now}', '{$now}')");
    $pdo->exec('COMMIT');
}
$ownerId = (int) $pdo->query('SELECT id FROM users LIMIT 1')->fetchColumn();

// 2. Suppliers: 2,000
$existingSup = (int) $pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn();
if ($existingSup < 2000) {
    echo "Seeding suppliers (2,000)...\n";
    $vals = [];
    for ($i = $existingSup + 1; $i <= 2000; $i++) {
        $name = 'PT. SUPPLIER '.$i.' NUSANTARA';
        $cp = 'Kontak '.$i;
        $phone = sprintf('0812%08d', $i);
        $vals[] = "('{$name}','{$cp}','{$phone}','Jl. Supplier No. {$i}',NULL,'{$now}','{$now}')";
        if (count($vals) >= 1000) {
            $pdo->exec('INSERT INTO suppliers (name,contact_person,phone,address,notes,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO suppliers (name,contact_person,phone,address,notes,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

// 3. Customers: 20,000
$existingCust = (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
if ($existingCust < 20000) {
    echo "Seeding customers (20,000)...\n";
    $vals = [];
    for ($i = $existingCust + 1; $i <= 20000; $i++) {
        $name = sprintf('PT. PELANGGAN %05d JAYA', $i);
        $phone = sprintf('0813%08d', $i);
        $vals[] = "('{$name}','Jl. Pelanggan No. {$i}, Jakarta','{$phone}',NULL,NULL,'{$now}','{$now}')";
        if (count($vals) >= 2000) {
            $pdo->exec('INSERT INTO customers (name,address,phone,npwp,notes,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO customers (name,address,phone,npwp,notes,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

// 4. Items: 100,000
$existingItems = (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
if ($existingItems < 100000) {
    echo "Seeding items (100,000)...\n";
    $types = ['FILTER OLI', 'KAMPAS REM', 'GEAR SET', 'BEARING RODA', 'OLI MESIN', 'FILTER SOLAR', 'VAN BELT', 'SEAL RODA', 'PISTON KIT', 'BUSI IRIDIUM'];
    $models = ['HINO DUTRO', 'TOYOTA HILUX', 'ISUZU ELF', 'MITSUBISHI FUSO', 'HONDA VARIO', 'YAMAHA NMAX', 'SUZUKI CARRY', 'DAIHATSU GRANMAX'];
    $units = ['PCS', 'SET', 'LITER', 'BOTOL', 'EA'];
    $vals = [];
    for ($i = $existingItems + 1; $i <= 100000; $i++) {
        $code = sprintf('SP-%06d', $i);
        $type = $types[$i % 10];
        $model = $models[$i % 8];
        $unit = $units[$i % 5];
        $name = "{$type} {$model} TIPE {$i}";
        $alt = sprintf('OEM-%06d', $i);
        $cost = 25000 + (($i * 137) % 500000);
        $sell = $cost + 15000 + (($i * 89) % 200000);
        $minStock = ($i % 20 === 0) ? 10 : 5;
        $curStock = ($i % 20 === 0) ? 2 : (20 + ($i % 80));
        $active = ($i % 50 === 0) ? 0 : 1;
        $vals[] = "('{$code}','{$name}','{$alt}','{$model}','Sparepart',NULL,'{$unit}',{$cost},{$sell},{$minStock},{$curStock},{$active},'{$now}','{$now}')";
        if (count($vals) >= 2000) {
            $pdo->exec('INSERT INTO items (code,name,alt_code,vehicle_model,category,image_path,unit,cost_price,sell_price,min_stock,current_stock,is_active,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
            if ($i % 20000 === 0) {
                $pdo->exec('COMMIT');
                echo "  items: {$i}\n";
            }
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO items (code,name,alt_code,vehicle_model,category,image_path,unit,cost_price,sell_price,min_stock,current_stock,is_active,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

// 5. Invoices: 500,000 (spanning 2024-01-01 to 2026-12-24, ~1,088 days -> ~460 inv/day)
$targetInvoices = 500000;
$existingInv = (int) $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn();
$baseTs = strtotime('2024-01-01');
$spanDays = (int) ((strtotime('2026-12-24') - $baseTs) / 86400); // ~1088
if ($existingInv < $targetInvoices) {
    echo "Seeding invoices (500,000)...\n";
    $vals = [];
    for ($i = $existingInv + 1; $i <= $targetInvoices; $i++) {
        $dayOffset = (int) floor((($i - 1) * $spanDays) / $targetInvoices);
        $date = date('Y-m-d', $baseTs + $dayOffset * 86400);
        $year = (int) substr($date, 0, 4);
        $num = sprintf('%06d', $i);
        $custId = (($i * 7) % 20000) + 1;
        $custName = sprintf('PT. PELANGGAN %05d JAYA', $custId);
        $payType = ($i % 2 === 0) ? 'credit' : 'cash';
        $due = $payType === 'credit' ? "'".date('Y-m-d', $baseTs + ($dayOffset + 30) * 86400)."'" : 'NULL';
        $status = ($i % 50 === 0) ? 'void' : (($i % 50 === 1) ? 'draft' : 'terbit');
        $numSql = $status === 'draft' ? 'NULL' : "'{$num}'";
        $sub = 400000 + (($i * 19) % 400000);
        $ppn = (int) round($sub * 0.11);
        $total = $sub + $ppn;
        $mod = $i % 10;
        if ($status !== 'terbit') {
            $paid = 0;
            $payStatus = 'belum_lunas';
        } elseif ($mod < 7) {
            $paid = $total;
            $payStatus = 'lunas';
        } elseif ($mod < 8) {
            $paid = (int) floor($total / 2);
            $payStatus = 'sebagian';
        } else {
            $paid = 0;
            $payStatus = 'belum_lunas';
        }
        $vals[] = "({$numSql},{$year},'{$date}',{$custId},'{$custName}',NULL,NULL,NULL,NULL,NULL,'{$payType}',{$due},{$sub},'nominal',0,0,{$sub},1,11.00,{$ppn},{$total},{$paid},'{$payStatus}',0,NULL,'Owner',NULL,'{$status}',NULL,'{$now}',NULL,{$ownerId},'{$now}','{$now}')";
        if (count($vals) >= 2000) {
            $pdo->exec('INSERT INTO invoices (number,doc_year,date,customer_id,customer_name,customer_address,delivery_note_id,quotation_id,delivery_note_no,po_no,payment_type,due_date,sub_total,discount_type,discount_value,discount_amount,dpp,ppn_active,ppn_rate,ppn_amount,total,paid_amount,payment_status,show_stamp_duty,stamp_duty_override,signer_name,notes,status,void_reason,issued_at,voided_at,created_by,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
            if ($i % 100000 === 0) {
                $pdo->exec('COMMIT');
                echo "  invoices: {$i}\n";
            }
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO invoices (number,doc_year,date,customer_id,customer_name,customer_address,delivery_note_id,quotation_id,delivery_note_no,po_no,payment_type,due_date,sub_total,discount_type,discount_value,discount_amount,dpp,ppn_active,ppn_rate,ppn_amount,total,paid_amount,payment_status,show_stamp_duty,stamp_duty_override,signer_name,notes,status,void_reason,issued_at,voided_at,created_by,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

// 6. Invoice items: 2,000,000 (4 per invoice)
$targetInvItems = 2000000;
$existingIi = (int) $pdo->query('SELECT COUNT(*) FROM invoice_items')->fetchColumn();
if ($existingIi < $targetInvItems) {
    echo "Seeding invoice_items (2,000,000)...\n";
    $vals = [];
    $startInv = intdiv($existingIi, 4) + 1;
    for ($invId = $startInv; $invId <= $targetInvoices; $invId++) {
        for ($k = 0; $k < 4; $k++) {
            $itemId = (($invId * 4 + $k * 31) % 100000) + 1;
            $code = sprintf('SP-%06d', $itemId);
            $price = 100000;
            $cost = 70000;
            $vals[] = "({$invId},{$itemId},'{$code}','SPAREPART {$itemId}',NULL,'PCS',1.000,{$price},{$cost},{$price},'{$now}','{$now}')";
        }
        if (count($vals) >= 4000) {
            $pdo->exec('INSERT INTO invoice_items (invoice_id,item_id,item_code,item_name,item_alt_code,unit,quantity,unit_price,cost_price_snapshot,sub_total,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
            if ($invId % 100000 === 0) {
                $pdo->exec('COMMIT');
                echo '  invoice_items: '.($invId * 4)."\n";
            }
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO invoice_items (invoice_id,item_id,item_code,item_name,item_alt_code,unit,quantity,unit_price,cost_price_snapshot,sub_total,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

// 7. Payments: 400,000 (1 per paid/partial invoice where mod < 8 -> 80% of 500k = 400k)
$targetPayments = 400000;
$existingPay = (int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
if ($existingPay < $targetPayments) {
    echo "Seeding payments (400,000)...\n";
    $vals = [];
    $count = $existingPay;
    for ($i = 1; $i <= $targetInvoices && $count < $targetPayments; $i++) {
        $mod = $i % 10;
        if ($mod >= 8) {
            continue;
        }
        $dayOffset = (int) floor((($i - 1) * $spanDays) / $targetInvoices);
        $pDate = date('Y-m-d', min(strtotime('2026-12-24'), $baseTs + ($dayOffset + 5) * 86400));
        $sub = 400000 + (($i * 19) % 400000);
        $total = $sub + (int) round($sub * 0.11);
        $amt = ($mod < 7) ? $total : (int) floor($total / 2);
        $method = ($i % 2 === 0) ? 'transfer' : 'tunai';
        $vals[] = "({$i},'{$pDate}',{$amt},'{$method}',NULL,0,NULL,NULL,{$ownerId},'{$now}','{$now}')";
        $count++;
        if (count($vals) >= 4000) {
            $pdo->exec('INSERT INTO payments (invoice_id,payment_date,amount,method,notes,is_void,void_reason,voided_at,created_by,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
            if ($count % 100000 === 0) {
                $pdo->exec('COMMIT');
                echo "  payments: {$count}\n";
            }
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO payments (invoice_id,payment_date,amount,method,notes,is_void,void_reason,voided_at,created_by,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

// 8. Stock movements: 3,000,000 (make item_id=1 a HOT item with 5,000 rows, rest spread across 100,000 items)
$targetMov = 3000000;
$existingMov = (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
if ($existingMov < $targetMov) {
    echo "Seeding stock_movements (3,000,000)...\n";
    $vals = [];
    for ($i = $existingMov + 1; $i <= $targetMov; $i++) {
        $itemId = ($i <= 5000) ? 1 : (($i * 17) % 100000) + 1;
        $dayOffset = (int) floor((($i - 1) * $spanDays) / $targetMov);
        $mDate = date('Y-m-d', $baseTs + $dayOffset * 86400);
        $isOut = ($i % 3 !== 0);
        $type = $isOut ? 'keluar' : 'masuk';
        $qty = $isOut ? -1.000 : 2.000;
        $srcType = $isOut ? 'App\\\\Models\\\\Invoice' : 'App\\\\Models\\\\StockIn';
        $srcId = ($i % 500000) + 1;
        $vals[] = "({$itemId},'{$type}',{$qty},70000,'{$srcType}',{$srcId},'{$mDate}','Mutasi #{$i}',{$ownerId},'{$now}','{$now}')";
        if (count($vals) >= 4000) {
            $pdo->exec('INSERT INTO stock_movements (item_id,type,quantity,unit_cost,source_type,source_id,movement_date,notes,user_id,created_at,updated_at) VALUES '.implode(',', $vals));
            $vals = [];
            if ($i % 300000 === 0) {
                $pdo->exec('COMMIT');
                echo "  stock_movements: {$i}\n";
            }
        }
    }
    if ($vals) {
        $pdo->exec('INSERT INTO stock_movements (item_id,type,quantity,unit_cost,source_type,source_id,movement_date,notes,user_id,created_at,updated_at) VALUES '.implode(',', $vals));
    }
    $pdo->exec('COMMIT');
}

$pdo->exec('SET unique_checks = 1');
$pdo->exec('SET foreign_key_checks = 1');
$pdo->exec('SET autocommit = 1');

echo "ANALYZE TABLE...\n";
$pdo->exec('ANALYZE TABLE items, customers, suppliers, invoices, invoice_items, payments, stock_movements');

echo sprintf("DONE seeding {$dbName} in %.1f s!\n", microtime(true) - $tStart);
foreach ($pdo->query("SELECT table_name AS t, table_rows AS r, ROUND((data_length+index_length)/1024/1024, 1) AS mb FROM information_schema.tables WHERE table_schema = '{$dbName}' AND table_rows > 0 ORDER BY (data_length+index_length) DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo sprintf("  %-20s ~%9d rows | %7.1f MB\n", $r['t'], $r['r'], $r['mb']);
}
