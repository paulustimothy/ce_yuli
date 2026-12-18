<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockIn;
use App\Models\Supplier;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DocumentNumberingTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();
        $this->customer = Customer::create(['name' => 'PT. NOMOR TEST']);
        $this->supplier = Supplier::create(['name' => 'PT. SUPPLIER NOMOR']);
    }

    public function test_doc_year_syncs_from_date_and_database_rejects_duplicate_number_per_year(): void
    {
        $draft1 = Invoice::create([
            'date' => '2026-12-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);
        $draft2 = Invoice::create([
            'date' => '2026-12-11',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'draft',
        ]);

        $this->assertSame(2026, $draft1->doc_year);
        $this->assertSame(2026, $draft2->doc_year);

        $draft2->update(['date' => '2027-01-05']);
        $this->assertSame(2027, $draft2->fresh()->doc_year);

        // Nomor sama pada tahun berbeda diizinkan
        Invoice::create([
            'number' => '00001',
            'date' => '2026-12-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]);
        Invoice::create([
            'number' => '00001',
            'date' => '2027-01-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]);

        // Nomor ganda pada tahun sama ditolak database untuk keempat tabel dokumen
        $this->assertDuplicateRejected(fn () => Invoice::create([
            'number' => '00001',
            'date' => '2026-12-20',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]));

        DeliveryNote::create([
            'number' => 'SJ-00001',
            'date' => '2026-12-10',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]);
        $this->assertDuplicateRejected(fn () => DeliveryNote::create([
            'number' => 'SJ-00001',
            'date' => '2026-12-11',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]));

        Quotation::create([
            'number' => 'PN-00001',
            'date' => '2026-12-10',
            'valid_until' => '2026-12-20',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]);
        $this->assertDuplicateRejected(fn () => Quotation::create([
            'number' => 'PN-00001',
            'date' => '2026-12-12',
            'valid_until' => '2026-12-22',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'status' => 'terbit',
        ]));

        StockIn::create([
            'number' => 'SM-00001',
            'date' => '2026-12-10',
            'supplier_id' => $this->supplier->id,
            'status' => 'terbit',
        ]);
        $this->assertDuplicateRejected(fn () => StockIn::create([
            'number' => 'SM-00001',
            'date' => '2026-12-15',
            'supplier_id' => $this->supplier->id,
            'status' => 'terbit',
        ]));
    }

    public function test_migration_aborts_on_duplicate_numbers_and_backfills_doc_year_cleanly(): void
    {
        $sqlitePath = storage_path('app/test_doc_year_migration.sqlite');
        @unlink($sqlitePath);
        touch($sqlitePath);

        $originalDefault = config('database.default');
        config([
            'database.connections.sqlite_doc_year_test' => [
                'driver' => 'sqlite',
                'database' => $sqlitePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => 'sqlite_doc_year_test',
        ]);
        DB::purge('sqlite_doc_year_test');
        DB::reconnect('sqlite_doc_year_test');

        try {
            $baseMigrations = [
                '0001_01_01_000000_create_users_table.php',
                '2026_12_16_000001_create_core_tables.php',
                '2026_12_16_000002_create_master_tables.php',
                '2026_12_16_000003_create_stock_tables.php',
                '2026_12_16_000004_create_sales_tables.php',
                '2026_12_17_104905_add_image_and_previous_cost_columns.php',
            ];
            foreach ($baseMigrations as $file) {
                Artisan::call('migrate', [
                    '--database' => 'sqlite_doc_year_test',
                    '--path' => "database/migrations/{$file}",
                    '--force' => true,
                ]);
            }

            $custId = DB::table('customers')->insertGetId([
                'name' => 'PT. LAMA',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('invoices')->insert([
                ['number' => '00099', 'date' => '2025-11-01', 'customer_id' => $custId, 'customer_name' => 'PT. LAMA', 'status' => 'terbit'],
                ['number' => '00099', 'date' => '2025-12-01', 'customer_id' => $custId, 'customer_name' => 'PT. LAMA', 'status' => 'terbit'],
            ]);

            try {
                Artisan::call('migrate', [
                    '--database' => 'sqlite_doc_year_test',
                    '--path' => 'database/migrations/2026_12_18_072946_add_doc_year_and_unique_numbers.php',
                    '--force' => true,
                ]);
                $this->fail('Migrasi seharusnya berhenti jika ada nomor ganda di tahun yang sama.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('00099', $e->getMessage());
                $this->assertStringContainsString('invoices', $e->getMessage());
                $this->assertFalse(Schema::connection('sqlite_doc_year_test')->hasColumn('invoices', 'doc_year'));
            }

            // Pindahkan duplikat ke tahun berbeda lalu migrasi ulang
            DB::table('invoices')->where('date', '2025-12-01')->update(['date' => '2026-01-02']);

            Artisan::call('migrate', [
                '--database' => 'sqlite_doc_year_test',
                '--path' => 'database/migrations/2026_12_18_072946_add_doc_year_and_unique_numbers.php',
                '--force' => true,
            ]);

            $this->assertTrue(Schema::connection('sqlite_doc_year_test')->hasColumn('invoices', 'doc_year'));
            $this->assertSame(2025, (int) DB::table('invoices')->where('date', '2025-11-01')->value('doc_year'));
            $this->assertSame(2026, (int) DB::table('invoices')->where('date', '2026-01-02')->value('doc_year'));

            Artisan::call('migrate:rollback', [
                '--database' => 'sqlite_doc_year_test',
                '--step' => 1,
                '--force' => true,
            ]);
            $this->assertFalse(Schema::connection('sqlite_doc_year_test')->hasColumn('invoices', 'doc_year'));
        } finally {
            config(['database.default' => $originalDefault]);
            DB::purge('sqlite_doc_year_test');
            @unlink($sqlitePath);
        }
    }

    private function assertDuplicateRejected(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Insert nomor ganda pada tahun yang sama seharusnya ditolak database.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }
}
