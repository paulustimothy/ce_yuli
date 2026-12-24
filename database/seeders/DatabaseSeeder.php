<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockIn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentTransitionService;
use App\Services\PaymentService;
use App\Services\StockService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $ownerEmail = trim((string) config('seed.owner_email', ''));
        $ownerPassword = (string) config('seed.owner_password', '');
        $ownerName = trim((string) config('seed.owner_name', 'Owner')) ?: 'Owner';

        if ($ownerEmail === '' || $ownerPassword === '') {
            throw new \RuntimeException('SEED_OWNER_EMAIL dan SEED_OWNER_PASSWORD wajib diisi di .env sebelum menjalankan DatabaseSeeder.');
        }

        $owner = User::updateOrCreate(
            ['email' => $ownerEmail],
            [
                'name' => $ownerName,
                'password' => $ownerPassword,
                'role' => 'owner',
                'email_verified_at' => now(),
            ],
        );

        $setting = Setting::current();
        if (! $setting->bank_account_number) {
            $setting->update([
                'company_name' => 'PT. NAMA PERUSAHAAN',
                'company_tagline' => 'GENERAL SPAREPART & TECHNICAL SUPPLY',
                'company_address' => 'Jl. Raya Industri No. 88, Jakarta',
                'company_phone' => '(021) 555-0199',
                'bank_name' => 'BANK BCA',
                'bank_account_number' => '285 199 0099',
                'bank_account_name' => 'PT. NAMA PERUSAHAAN',
                'signer_name' => 'Nama Penandatangan',
                'default_quotation_terms' => "1. Harga berlaku 14 hari sejak tanggal penawaran.\n2. Barang yang sudah dibeli tidak dapat dikembalikan.",
            ]);
        }

        if (Item::exists()) {
            return;
        }

        auth()->login($owner);

        $sup1 = Supplier::create(['name' => 'PT. Mitra Diesel Nusantara', 'contact_person' => 'Budi Santoso', 'phone' => '0812-3456-7890', 'address' => 'Jl. Mangga Dua Raya No. 12, Jakarta']);
        $sup2 = Supplier::create(['name' => 'CV. Jaya Autoparts', 'contact_person' => 'Hendra Wijaya', 'phone' => '0813-9876-5432', 'address' => 'Jl. Basuki Rahmat No. 45, Surabaya']);
        Supplier::create(['name' => 'UD. Sumber Makmur Teknik', 'contact_person' => 'Siti Aminah', 'phone' => '0811-2233-4455', 'address' => 'Jl. Ahmad Yani No. 7, Semarang']);

        $cust1 = Customer::create(['name' => 'PT. KARYA TEHNIK LESTARI', 'address' => "DUSUN 3 RT.001/RW.001\nMALEO POPAYATO TIMUR\nKAB. POHUWATO GORONTALO", 'phone' => '0812-1111-2222']);
        $cust2 = Customer::create(['name' => 'BENGKEL SUMBER REJEKI', 'address' => "Jl. Trans Sulawesi Km. 15\nGorontalo", 'phone' => '0813-3333-4444']);
        $cust3 = Customer::create(['name' => 'CV. MAJU JAYA TRANSPORT', 'address' => "Jl. Pelabuhan Nusantara No. 9\nBitung, Sulawesi Utara", 'phone' => '0852-5555-6666', 'npwp' => '01.234.567.8-821.000']);

        $items = [
            Item::create(['code' => '41201-4110', 'name' => 'GEAR SET DPN 7X41 SAMGONG', 'alt_code' => '41201-JAH01', 'vehicle_model' => 'HINO', 'category' => 'Gear', 'unit' => 'PCS', 'cost_price' => 5800000, 'sell_price' => 6700000, 'min_stock' => 2]),
            Item::create(['code' => '15607-2190', 'name' => 'FILTER OLI HINO LOHAN', 'alt_code' => 'OF-2190', 'vehicle_model' => 'HINO', 'category' => 'Filter', 'unit' => 'PCS', 'cost_price' => 110000, 'sell_price' => 165000, 'min_stock' => 5]),
            Item::create(['code' => '04465-0K240', 'name' => 'KAMPAS REM DEPAN', 'alt_code' => 'BP-0K240', 'vehicle_model' => 'TOYOTA HILUX', 'category' => 'Rem', 'unit' => 'SET', 'cost_price' => 320000, 'sell_price' => 450000, 'min_stock' => 4]),
            Item::create(['code' => 'OL-15W40', 'name' => 'OLI MESIN DIESEL 15W-40', 'alt_code' => 'SAE-15W40', 'vehicle_model' => 'UNIVERSAL', 'category' => 'Oli', 'unit' => 'LITER', 'cost_price' => 45000, 'sell_price' => 65000, 'min_stock' => 20]),
            Item::create(['code' => '90915-YZZD2', 'name' => 'FILTER SOLAR', 'alt_code' => 'FF-YZZD2', 'vehicle_model' => 'MITSUBISHI', 'category' => 'Filter', 'unit' => 'PCS', 'cost_price' => 85000, 'sell_price' => 120000, 'min_stock' => 10]),
            Item::create(['code' => '43401-60080', 'name' => 'AS RODA BELAKANG', 'alt_code' => 'AX-60080', 'vehicle_model' => 'HINO', 'category' => 'Axle', 'unit' => 'EA', 'cost_price' => 7900000, 'sell_price' => 9400000, 'min_stock' => 1]),
        ];

        $transitions = app(DocumentTransitionService::class);
        $stockService = app(StockService::class);
        $paymentService = app(PaymentService::class);

        // 1. Stok Masuk Terbit (stok awal masuk via transaksi resmi)
        $stockIn1 = StockIn::create(['date' => today()->subDays(20), 'supplier_id' => $sup1->id, 'supplier_invoice_no' => 'INV-SUP-001', 'notes' => 'Pengisian stok awal gudang', 'status' => 'draft', 'created_by' => $owner->id]);
        $initialQtys = [10, 25, 15, 50.5, 8, 5]; // Item ke-5 stok 8 <= min_stock 10 (memicu peringatan stok menipis)
        foreach ($items as $idx => $item) {
            $stockIn1->items()->create(['item_id' => $item->id, 'quantity' => $initialQtys[$idx], 'cost_price' => $item->cost_price]);
        }
        $transitions->issueStockIn($stockIn1);

        // 2. Stok Masuk Draft (untuk uji terbit/edit)
        $stockInDraft = StockIn::create(['date' => today(), 'supplier_id' => $sup2->id, 'supplier_invoice_no' => 'INV-SUP-002', 'notes' => 'Draft pembelian restock filter', 'status' => 'draft', 'created_by' => $owner->id]);
        $stockInDraft->items()->create(['item_id' => $items[4]->id, 'quantity' => 12, 'cost_price' => 85000]);

        // 3. Penyesuaian Stok (1 contoh)
        $adj = StockAdjustment::create(['date' => today()->subDays(10), 'item_id' => $items[3]->id, 'quantity' => -0.5, 'reason' => 'koreksi', 'notes' => 'Selisih takaran opname', 'created_by' => $owner->id]);
        $stockService->adjust($items[3], -0.5, 'penyesuaian', today()->subDays(10)->toDateString(), $adj, 'Penyesuaian (koreksi): Selisih takaran opname');

        // 4. Penawaran (Terbit aktif, Draft, Kedaluwarsa)
        $qActive = Quotation::create([
            'date' => today()->subDays(2), 'valid_until' => today()->addDays(12),
            'customer_id' => $cust2->id, 'customer_name' => $cust2->name, 'customer_address' => $cust2->address,
            'subject' => 'Penawaran Sparepart Rutin', 'discount_type' => 'percent', 'discount_value' => 5,
            'ppn_active' => true, 'ppn_rate' => 11, 'payment_type' => 'credit',
            'terms' => $setting->default_quotation_terms, 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $qActive->items()->create(['item_id' => $items[1]->id, 'item_code' => $items[1]->code, 'item_name' => $items[1]->name, 'item_alt_code' => $items[1]->alt_code, 'unit' => $items[1]->unit, 'quantity' => 5, 'unit_price' => $items[1]->sell_price]);
        $qActive->items()->create(['item_id' => $items[3]->id, 'item_code' => $items[3]->code, 'item_name' => $items[3]->name, 'item_alt_code' => $items[3]->alt_code, 'unit' => $items[3]->unit, 'quantity' => 7.5, 'unit_price' => $items[3]->sell_price]);
        $transitions->issueQuotation($qActive);

        $qDraft = Quotation::create([
            'date' => today(), 'valid_until' => today()->addDays(14),
            'customer_id' => $cust3->id, 'customer_name' => $cust3->name, 'customer_address' => $cust3->address,
            'subject' => 'Draft Penawaran Kampas Rem', 'ppn_active' => true, 'ppn_rate' => 11, 'payment_type' => 'cash',
            'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $qDraft->items()->create(['item_id' => $items[2]->id, 'item_code' => $items[2]->code, 'item_name' => $items[2]->name, 'item_alt_code' => $items[2]->alt_code, 'unit' => $items[2]->unit, 'quantity' => 2, 'unit_price' => $items[2]->sell_price]);

        $qExpired = Quotation::create([
            'date' => today()->subDays(25), 'valid_until' => today()->subDays(5),
            'customer_id' => $cust1->id, 'customer_name' => $cust1->name, 'customer_address' => $cust1->address,
            'subject' => 'Penawaran Bulan Lalu', 'ppn_active' => true, 'ppn_rate' => 11, 'payment_type' => 'cash',
            'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $qExpired->items()->create(['item_id' => $items[0]->id, 'item_code' => $items[0]->code, 'item_name' => $items[0]->name, 'item_alt_code' => $items[0]->alt_code, 'unit' => $items[0]->unit, 'quantity' => 1, 'unit_price' => $items[0]->sell_price]);
        $transitions->issueQuotation($qExpired);

        // 5. Surat Jalan (Terbit siap convert ke Faktur, + Draft)
        $dnReady = DeliveryNote::create([
            'date' => today()->subDay(), 'customer_id' => $cust2->id, 'customer_name' => $cust2->name,
            'shipping_address' => $cust2->address, 'reference_no' => 'PO-SR-088',
            'driver_name' => 'Pak Joko', 'vehicle_number' => 'B 9123 KTX',
            'notes' => 'Kirim ke gudang belakang', 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $dnReady->items()->create(['item_id' => $items[1]->id, 'item_code' => $items[1]->code, 'item_name' => $items[1]->name, 'item_alt_code' => $items[1]->alt_code, 'unit' => $items[1]->unit, 'quantity' => 2]);
        $dnReady->items()->create(['item_id' => $items[3]->id, 'item_code' => $items[3]->code, 'item_name' => $items[3]->name, 'item_alt_code' => $items[3]->alt_code, 'unit' => $items[3]->unit, 'quantity' => 2.5]);
        $transitions->issueDeliveryNote($dnReady);

        $dnDraft = DeliveryNote::create([
            'date' => today(), 'customer_id' => $cust3->id, 'customer_name' => $cust3->name,
            'shipping_address' => $cust3->address, 'reference_no' => 'PO-MJ-012',
            'driver_name' => 'Pak Agus', 'vehicle_number' => 'B 4410 TUX', 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $dnDraft->items()->create(['item_id' => $items[2]->id, 'item_code' => $items[2]->code, 'item_name' => $items[2]->name, 'item_alt_code' => $items[2]->alt_code, 'unit' => $items[2]->unit, 'quantity' => 1]);

        // 6. Faktur: Cash Lunas, Kredit Sebagian, Kredit Lewat Jatuh Tempo, Draft, dan Void
        $invCash = Invoice::create([
            'date' => today(), 'customer_id' => $cust1->id, 'customer_name' => $cust1->name, 'customer_address' => $cust1->address,
            'payment_type' => 'cash', 'ppn_active' => true, 'ppn_rate' => 11,
            'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $invCash->items()->create(['item_id' => $items[0]->id, 'item_code' => $items[0]->code, 'item_name' => $items[0]->name, 'item_alt_code' => $items[0]->alt_code, 'unit' => $items[0]->unit, 'quantity' => 1, 'unit_price' => 6700000]);
        $invCash = $transitions->issueInvoice($invCash);
        $paymentService->recordPayment($invCash, $invCash->total, today()->toDateString(), 'tunai', 'Pelunasan Cash');

        $invPartial = Invoice::create([
            'date' => today()->subDays(5), 'customer_id' => $cust2->id, 'customer_name' => $cust2->name, 'customer_address' => $cust2->address,
            'po_no' => 'PO-SR-071', 'payment_type' => 'credit', 'due_date' => today()->addDays(25),
            'ppn_active' => true, 'ppn_rate' => 11, 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $invPartial->items()->create(['item_id' => $items[2]->id, 'item_code' => $items[2]->code, 'item_name' => $items[2]->name, 'item_alt_code' => $items[2]->alt_code, 'unit' => $items[2]->unit, 'quantity' => 3, 'unit_price' => 450000]);
        $transitions->issueInvoice($invPartial);
        $paymentService->recordPayment($invPartial, 500000, today()->subDays(2)->toDateString(), 'transfer', 'DP Pembayaran Tahap 1');

        $invOverdue = Invoice::create([
            'date' => today()->subDays(40), 'customer_id' => $cust3->id, 'customer_name' => $cust3->name, 'customer_address' => $cust3->address,
            'po_no' => 'PO-MJ-003', 'payment_type' => 'credit', 'due_date' => today()->subDays(10),
            'ppn_active' => false, 'ppn_rate' => 11, 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $invOverdue->items()->create(['item_id' => $items[5]->id, 'item_code' => $items[5]->code, 'item_name' => $items[5]->name, 'item_alt_code' => $items[5]->alt_code, 'unit' => $items[5]->unit, 'quantity' => 1, 'unit_price' => 9400000]);
        $transitions->issueInvoice($invOverdue);

        $invDraft = Invoice::create([
            'date' => today(), 'customer_id' => $cust1->id, 'customer_name' => $cust1->name, 'customer_address' => $cust1->address,
            'payment_type' => 'cash', 'ppn_active' => true, 'ppn_rate' => 11, 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $invDraft->items()->create(['item_id' => $items[1]->id, 'item_code' => $items[1]->code, 'item_name' => $items[1]->name, 'item_alt_code' => $items[1]->alt_code, 'unit' => $items[1]->unit, 'quantity' => 2, 'unit_price' => 165000]);

        $invVoid = Invoice::create([
            'date' => today()->subDays(3), 'customer_id' => $cust2->id, 'customer_name' => $cust2->name, 'customer_address' => $cust2->address,
            'payment_type' => 'credit', 'due_date' => today()->addDays(27), 'ppn_active' => true, 'ppn_rate' => 11, 'signer_name' => $setting->signer_name, 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $invVoid->items()->create(['item_id' => $items[1]->id, 'item_code' => $items[1]->code, 'item_name' => $items[1]->name, 'item_alt_code' => $items[1]->alt_code, 'unit' => $items[1]->unit, 'quantity' => 1, 'unit_price' => 165000]);
        $transitions->issueInvoice($invVoid);
        $transitions->voidInvoice($invVoid, 'Salah input pelanggan');

        auth()->logout();
    }
}
