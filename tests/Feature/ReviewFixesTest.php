<?php

namespace Tests\Feature;

use App\Filament\Pages\BackupPage;
use App\Filament\Pages\ReportsPage;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\DeliveryNoteResource\Pages\ListDeliveryNotes;
use App\Filament\Resources\DeliveryNoteResource\Pages\ViewDeliveryNote;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\ItemResource\Pages\CreateItem;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use App\Filament\Resources\ItemResource\RelationManagers\StockMovementsRelationManager;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Filament\Resources\QuotationResource\Pages\ViewQuotation;
use App\Filament\Resources\StockMovementResource\Pages\ListStockMovements;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DocumentTransitionService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StockService;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Customer $customer;

    private Supplier $supplier;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();

        $this->owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->actingAs($this->owner);

        $this->customer = Customer::create([
            'name' => 'PT. PELANGGAN UTAMA',
            'address' => 'Jl. Merdeka No. 1',
        ]);

        $this->supplier = Supplier::create([
            'name' => 'PT. SUPPLIER UTAMA',
        ]);

        $this->item = Item::create([
            'code' => 'PART-001',
            'name' => 'Kampas Kopling',
            'alt_code' => 'ALT-KOPLING',
            'unit' => 'PCS',
            'cost_price' => 100000,
            'sell_price' => 150000,
            'min_stock' => 2,
            'current_stock' => 0,
        ]);
    }

    public function test_quotation_cannot_be_converted_twice_until_child_is_voided_or_deleted(): void
    {
        $transitions = app(DocumentTransitionService::class);
        $quotation = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 150000,
        ]);
        $transitions->issueQuotation($quotation);

        $dn = $transitions->convertQuotationToDeliveryNote($quotation->fresh());

        try {
            $transitions->convertQuotationToDeliveryNote($quotation->fresh());
            $this->fail('Penawaran tidak boleh di-convert ke SJ dua kali.');
        } catch (DomainException) {
        }

        try {
            $transitions->convertQuotationToInvoice($quotation->fresh());
            $this->fail('Penawaran yang sudah punya SJ aktif tidak boleh di-convert ke Faktur.');
        } catch (DomainException) {
        }

        // Removing the draft DN unlocks conversion again
        $dn->delete();
        $inv = $transitions->convertQuotationToInvoice($quotation->fresh());

        try {
            $transitions->convertQuotationToDeliveryNote($quotation->fresh());
            $this->fail('Penawaran yang sudah punya Faktur aktif tidak boleh di-convert ke SJ.');
        } catch (DomainException) {
        }

        app(StockService::class)->adjust($this->item, 5, 'saldo_awal', today()->toDateString());
        $transitions->issueInvoice($inv);
        $transitions->voidInvoice($inv->fresh(), 'Salah input');

        $dn2 = $transitions->convertQuotationToDeliveryNote($quotation->fresh());
        $this->assertNotSame($dn->id, $dn2->id);
    }

    public function test_void_stock_in_rolls_back_cost_and_blocks_negative_stock_even_when_enabled(): void
    {
        Setting::current()->update(['allow_negative_stock' => true]);
        $transitions = app(DocumentTransitionService::class);

        $si1 = StockIn::create([
            'date' => today()->subDays(2)->toDateString(),
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $si1->items()->create(['item_id' => $this->item->id, 'quantity' => 5, 'cost_price' => 120000]);
        $transitions->issueStockIn($si1);
        $this->assertSame(120000, $this->item->fresh()->cost_price);

        // Consume 2 pcs
        $dn = DeliveryNote::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $dn->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
        ]);
        $transitions->issueDeliveryNote($dn);

        // Voiding StockIn must fail even when allow_negative_stock is true
        try {
            $transitions->voidStockIn($si1->fresh(), 'Batal nota');
            $this->fail('Void Stok Masuk tidak boleh membuat stok minus.');
        } catch (DomainException) {
            $this->assertEquals(3.0, $this->item->fresh()->current_stock);
            $this->assertSame(120000, $this->item->fresh()->cost_price);
        }

        $transitions->voidDeliveryNote($dn->fresh(), 'Batal kirim');

        // Newer StockIn raises cost to 130000 -> voiding older StockIn must keep 130000
        $si2 = StockIn::create([
            'date' => today()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $si2->items()->create(['item_id' => $this->item->id, 'quantity' => 2, 'cost_price' => 130000]);
        $transitions->issueStockIn($si2);
        $this->assertSame(130000, $this->item->fresh()->cost_price);

        $transitions->voidStockIn($si1->fresh(), 'Koreksi nota lama');
        $this->assertSame(130000, $this->item->fresh()->cost_price);

        // Voiding latest StockIn rolls cost back to its previous_cost_price (120000)
        $transitions->voidStockIn($si2->fresh(), 'Koreksi nota baru');
        $this->assertSame(120000, $this->item->fresh()->cost_price);
    }

    public function test_cash_invoice_starts_unpaid_supports_payments_and_appears_in_receivables(): void
    {
        app(StockService::class)->adjust($this->item, 5, 'saldo_awal', today()->toDateString());
        $transitions = app(DocumentTransitionService::class);
        $payments = app(PaymentService::class);

        $invoice = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 150000,
        ]);

        $invoice = $transitions->issueInvoice($invoice);
        $this->assertSame('belum_lunas', $invoice->payment_status);
        $this->assertSame(0, $invoice->paid_amount);

        $receivables = app(ReportService::class)->receivablesReport();
        $this->assertSame(300000, $receivables['total_remaining']);
        $this->assertCount(1, $receivables['rows']);

        $payments->recordPayment($invoice->fresh(), 100000, today()->toDateString(), 'tunai', 'DP COD');
        $this->assertSame('sebagian', $invoice->fresh()->payment_status);

        $payments->recordPayment($invoice->fresh(), 200000, today()->toDateString(), 'transfer', 'Pelunasan COD');
        $this->assertSame('lunas', $invoice->fresh()->payment_status);
        $this->assertSame(0, app(ReportService::class)->receivablesReport()['total_remaining']);
    }

    public function test_profit_report_and_paginated_profit_allocate_discount_remainder_accurately(): void
    {
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', today()->toDateString());
        $itemB = Item::create([
            'code' => 'PART-002',
            'name' => 'Filter Solar',
            'unit' => 'PCS',
            'cost_price' => 5000,
            'sell_price' => 10000,
            'current_stock' => 10,
        ]);

        $invoice = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'discount_type' => 'nominal',
            'discount_value' => 1,
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        $invoice->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 10000,
        ]);
        $invoice->items()->create([
            'item_id' => $itemB->id,
            'item_code' => $itemB->code,
            'item_name' => $itemB->name,
            'unit' => $itemB->unit,
            'quantity' => 1,
            'unit_price' => 10000,
        ]);

        app(DocumentTransitionService::class)->issueInvoice($invoice);

        $reports = app(ReportService::class);
        $profit = $reports->profitReport(today()->toDateString(), today()->toDateString());

        $this->assertSame(19999, $profit['invoice_rows'][0]['revenue']);
        $this->assertSame(19999, collect($profit['item_rows'])->sum('revenue'));
        $this->assertSame($profit['invoice_rows'][0]['profit'], collect($profit['item_rows'])->sum('profit'));

        $pagedItems = $reports->paginate('profit_item', today()->toDateString(), today()->toDateString(), false, null, null, null, 1, 25);
        $this->assertSame(19999, collect($pagedItems->items())->sum('revenue'));
        $this->assertSame($profit['total_profit'], collect($pagedItems->items())->sum('profit'));
    }

    public function test_backup_sqlite_exports_data_and_restores_cleanly(): void
    {
        $sqlitePath = storage_path('app/test_backup_restore.sqlite');
        File::put($sqlitePath, '');

        $originalDefault = config('database.default');
        $originalBackupPath = config('backup.path');
        $tempBackupRoot = sys_get_temp_dir().'/ce-yuli-review-backup-'.uniqid();
        File::ensureDirectoryExists($tempBackupRoot);
        config(['backup.path' => $tempBackupRoot]);

        config([
            'database.connections.sqlite_backup_test' => [
                'driver' => 'sqlite',
                'database' => $sqlitePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => 'sqlite_backup_test',
        ]);
        DB::purge('sqlite_backup_test');
        DB::reconnect('sqlite_backup_test');
        Artisan::call('migrate', ['--database' => 'sqlite_backup_test', '--force' => true]);
        auth()->logout();

        try {
            $owner = User::create([
                'name' => 'Backup Owner',
                'email' => 'backup@toko.local',
                'password' => 'Secret123!',
                'role' => 'owner',
            ]);
            $this->actingAs($owner);

            Customer::create(['name' => 'PT. DATA BACKUP']);
            Item::create(['code' => 'BK-01', 'name' => 'Barang Backup', 'unit' => 'PCS', 'cost_price' => 5000, 'sell_price' => 8000]);

            $backupService = app(BackupService::class);
            $res = $backupService->run(false);
            $this->assertStringEndsWith('.sql.gz', (string) $res['sql']);
            $sql = (string) gzdecode(File::get($res['sql']));

            $this->assertStringContainsString('INSERT INTO "customers"', $sql);
            $this->assertStringContainsString('PT. DATA BACKUP', $sql);
            $this->assertStringContainsString('BK-01', $sql);

            // Mutate database after backup
            Item::where('code', 'BK-01')->delete();
            Customer::where('name', 'PT. DATA BACKUP')->delete();
            $this->assertSame(0, Item::count());

            // Restore from SQL
            $restoreRes = $backupService->restoreSql($res['sql']);
            $this->assertNotEmpty($restoreRes['pre_backup_folder']);
            $this->assertSame(1, Item::where('code', 'BK-01')->count());
            $this->assertSame(1, Customer::where('name', 'PT. DATA BACKUP')->count());
        } finally {
            config([
                'database.default' => $originalDefault,
                'backup.path' => $originalBackupPath,
            ]);
            DB::purge('sqlite_backup_test');
            @unlink($sqlitePath);
            File::deleteDirectory($tempBackupRoot);
        }
    }

    public function test_item_async_search_limits_to_50_and_matches_code_alt_code_and_name(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            Item::create([
                'code' => sprintf('SKU-%03d', $i),
                'name' => "Sparepart {$i}",
                'alt_code' => sprintf('OEM-%03d', $i),
                'unit' => 'PCS',
            ]);
        }

        $initial = Item::searchSelectOptions('');
        $this->assertCount(50, $initial);

        $byAlt = Item::searchSelectOptions('OEM-058', withStock: true);
        $this->assertCount(1, $byAlt);
        $this->assertStringContainsString('SKU-058 — Sparepart 58 (Stok:', reset($byAlt));

        $label = Item::selectOptionLabel($this->item->id, withStock: true);
        $this->assertStringContainsString('PART-001 — Kampas Kopling (Stok:', (string) $label);
    }

    public function test_stock_movements_show_customer_and_supplier_names_and_running_balance(): void
    {
        $transitions = app(DocumentTransitionService::class);

        $si = StockIn::create([
            'date' => today()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'status' => 'draft',
        ]);
        $si->items()->create(['item_id' => $this->item->id, 'quantity' => 5, 'cost_price' => 100000]);
        $transitions->issueStockIn($si);

        $inv = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'draft',
        ]);
        $inv->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 2,
            'unit_price' => 150000,
        ]);
        $transitions->issueInvoice($inv);

        Livewire::test(ListStockMovements::class)
            ->loadTable()
            ->assertSee($this->supplier->name)
            ->assertSee($this->customer->name);

        Livewire::test(StockMovementsRelationManager::class, [
            'ownerRecord' => $this->item,
            'pageClass' => EditItem::class,
        ])
            ->assertSee($this->supplier->name)
            ->assertSee($this->customer->name)
            ->assertSee('3');
    }

    public function test_ux_redirects_conversion_hiding_locked_dn_no_pdf_auth_and_seeder_env(): void
    {
        // Redirect to index after Create & Edit
        Livewire::test(CreateCustomer::class)
            ->set('data.name', 'PT. PELANGGAN BARU')
            ->call('create')
            ->assertRedirect(CustomerResource::getUrl('index'));

        Livewire::test(CreateInvoice::class)
            ->set('data.date', today()->toDateString())
            ->set('data.customer_id', $this->customer->id)
            ->set('data.customer_name', $this->customer->name)
            ->set('data.payment_type', 'cash')
            ->set('data.items', [
                'row-1' => [
                    'item_id' => $this->item->id,
                    'item_code' => $this->item->code,
                    'item_name' => $this->item->name,
                    'unit' => $this->item->unit,
                    'quantity' => 1,
                    'unit_price' => 150000,
                    'sub_total' => 150000,
                ],
            ])
            ->call('create')
            ->assertRedirect(InvoiceResource::getUrl('index'));

        $directInvoice = Invoice::latest('id')->firstOrFail();

        Livewire::test(EditInvoice::class, ['record' => $directInvoice->id])
            ->set('data.notes', 'Diubah')
            ->call('save')
            ->assertRedirect(InvoiceResource::getUrl('index'));

        // Converted Quotation & DeliveryNote hide convert buttons
        app(StockService::class)->adjust($this->item, 10, 'saldo_awal', today()->toDateString());
        $transitions = app(DocumentTransitionService::class);

        $quotation = Quotation::create([
            'date' => today()->toDateString(),
            'valid_until' => today()->addDays(7)->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'status' => 'draft',
        ]);
        $quotation->items()->create([
            'item_id' => $this->item->id,
            'item_code' => $this->item->code,
            'item_name' => $this->item->name,
            'unit' => $this->item->unit,
            'quantity' => 1,
            'unit_price' => 150000,
        ]);
        $transitions->issueQuotation($quotation);
        $dn = $transitions->convertQuotationToDeliveryNote($quotation->fresh());

        Livewire::test(ViewQuotation::class, ['record' => $quotation->id])
            ->assertActionHidden('convert_sj')
            ->assertActionHidden('convert_inv');

        Livewire::test(ListQuotations::class)
            ->assertTableActionHidden('convert_sj', $quotation)
            ->assertTableActionHidden('convert_inv', $quotation);

        $transitions->issueDeliveryNote($dn->fresh());
        $convertedInvoice = $transitions->convertDeliveryNoteToInvoice($dn->fresh());

        Livewire::test(ViewDeliveryNote::class, ['record' => $dn->id])
            ->assertActionHidden('convert_inv');

        Livewire::test(ListDeliveryNotes::class)
            ->assertTableActionHidden('convert_inv', $dn);

        // delivery_note_no is disabled when invoice originates from DeliveryNote
        Livewire::test(EditInvoice::class, ['record' => $convertedInvoice->id])
            ->assertFormFieldIsDisabled('delivery_note_no');

        // ReportsPage & BackupPage render with new features
        Livewire::test(ReportsPage::class)->assertStatus(200);
        Livewire::test(BackupPage::class)
            ->assertStatus(200)
            ->assertActionExists('restoreUpload');

        // ItemResource has image_path form field configured to resize to max 1024px & CreateInvoice customer_id has createOption modal
        Livewire::test(CreateItem::class)->assertFormFieldExists('image_path', fn ($field): bool => $field->getAutomaticallyResizeImagesMode() === 'contain'
            && $field->getAutomaticallyResizeImagesWidth() === '1024'
            && $field->getAutomaticallyResizeImagesHeight() === '1024'
            && $field->shouldAutomaticallyUpscaleImagesWhenResizing() === false);
        Livewire::test(CreateInvoice::class)->assertFormFieldExists('customer_id');

        // Non-owner cannot print PDFs
        $staff = User::create([
            'name' => 'Staff',
            'email' => 'staff@toko.local',
            'password' => 'Staff12345!',
            'role' => 'sales',
        ]);
        $this->actingAs($staff);

        foreach ([
            route('print.test-invoice'),
            route('print.quotation', $quotation),
            route('print.delivery-note', $dn),
            route('print.invoice', $convertedInvoice),
        ] as $url) {
            $this->get($url)->assertStatus(403);
        }

        // DatabaseSeeder requires configured owner credentials
        config(['seed.owner_email' => '', 'seed.owner_password' => '']);
        putenv('SEED_OWNER_EMAIL=');
        putenv('SEED_OWNER_PASSWORD=');
        $_ENV['SEED_OWNER_EMAIL'] = '';
        $_ENV['SEED_OWNER_PASSWORD'] = '';

        try {
            app(DatabaseSeeder::class)->run();
            $this->fail('DatabaseSeeder seharusnya mewajibkan SEED_OWNER_EMAIL dan SEED_OWNER_PASSWORD.');
        } catch (RuntimeException) {
        }
    }
}
