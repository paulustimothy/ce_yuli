<?php

putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=:memory:');
$_ENV['APP_ENV'] = 'testing';
$_ENV['DB_CONNECTION'] = 'sqlite';
$_ENV['DB_DATABASE'] = ':memory:';

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;

Artisan::call('migrate', ['--force' => true]);
Setting::current();

$owner = User::create([
    'name' => 'Owner',
    'email' => 'owner@ux.local',
    'password' => 'Owner12345!',
    'role' => 'owner',
]);
auth()->login($owner);

$customer = Customer::create(['name' => 'Bengkel Maju', 'address' => 'Jl. Test']);
$item = Item::create([
    'code' => 'SP-01',
    'name' => 'FILTER OLI',
    'unit' => 'PCS',
    'cost_price' => 100000,
    'sell_price' => 500000,
    'current_stock' => 10,
]);

// Uji live preview discount_value dengan format Rupiah bertitik ('100.000')
$test = Livewire::test(CreateInvoice::class)
    ->set('data.customer_id', $customer->id)
    ->set('data.customer_name', $customer->name)
    ->set('data.discount_type', 'nominal')
    ->set('data.discount_value', '100.000')
    ->set('data.ppn_active', false)
    ->set('data.items', [
        [
            'item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'item_alt_code' => null,
            'unit' => $item->unit,
            'quantity' => 1,
            'unit_price' => '500.000',
            'sub_total' => 500000,
        ],
    ]);

$html = $test->html();
echo "Mengandung 'Diskon: Rp 100.000'? ".(str_contains($html, 'Diskon: Rp 100.000') ? 'YA (Benar)' : 'TIDAK (BUG!)')."\n";
echo "Mengandung 'Diskon: Rp 100 |'? ".(str_contains($html, 'Diskon: Rp 100 |') ? 'YA (TERBUKTI BUG: 100.000 jadi 100!)' : 'TIDAK')."\n";
echo "Mengandung 'Total: Rp 400.000'? ".(str_contains($html, 'Total: Rp 400.000') ? 'YA' : 'TIDAK')."\n";
echo "Mengandung 'Total: Rp 499.900'? ".(str_contains($html, 'Total: Rp 499.900') ? 'YA (TERBUKTI SALAH!)' : 'TIDAK')."\n";

// Cek juga nilai tersimpan setelah Save (create)
$test->call('create');
$inv = Invoice::first();
if ($inv) {
    echo "Setelah Save DB: discount_value={$inv->discount_value}, discount_amount={$inv->discount_amount}, total={$inv->total}\n";
} else {
    echo 'Create gagal / validation errors: '.json_encode($test->errors()->toArray())."\n";
}

// Uji juga edit StockMovement / Invoice status terbit langsung via Eloquent vs Policy
$canDeleteItem = $owner->can('delete', $item);
echo 'Owner bisa delete item tanpa transaksi: '.($canDeleteItem ? 'YA' : 'TIDAK')."\n";
