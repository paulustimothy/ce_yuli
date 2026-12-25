<?php

namespace Tests\Feature;

use App\Filament\Pages\BackupPage;
use App\Filament\Pages\CompanySettingsPage;
use App\Filament\Widgets\BackupAlertWidget;
use App\Filament\Widgets\OwnerStatsWidget;
use App\Models\BackupLog;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use DomainException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class BackupHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private string $tempBackupRoot = '';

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

        $this->tempBackupRoot = sys_get_temp_dir().'/ce-yuli-backup-hardening-'.uniqid();
        File::ensureDirectoryExists($this->tempBackupRoot);
        config(['backup.path' => $this->tempBackupRoot]);
    }

    protected function tearDown(): void
    {
        if ($this->tempBackupRoot !== '' && File::isDirectory($this->tempBackupRoot)) {
            File::deleteDirectory($this->tempBackupRoot);
        }

        parent::tearDown();
    }

    public function test_default_backup_time_validation_overlapping_and_no_db_query_on_console_boot(): void
    {
        $this->assertSame('17:30', Setting::current()->backup_time);

        Livewire::test(CompanySettingsPage::class)
            ->set('data.backup_time', '23.00')
            ->call('save')
            ->assertHasFormErrors(['backup_time']);

        Livewire::test(CompanySettingsPage::class)
            ->set('data.backup_time', '18:45')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('18:45', Setting::current()->fresh()->backup_time);

        // Schedule has withoutOverlapping and booting other commands executes zero DB queries
        $schedule = app(Schedule::class);
        $events = collect($schedule->events())->filter(fn ($e) => str_contains((string) $e->command, 'backup:run'));
        $this->assertCount(1, $events);
        $this->assertTrue($events->first()->withoutOverlapping);

        DB::flushQueryLog();
        DB::enableQueryLog();
        require base_path('routes/console.php');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], $queries);
    }

    public function test_automatic_backup_is_sql_only_while_csv_and_excel_work_manually_and_reject_over_limit(): void
    {
        Customer::create(['name' => 'PT. BACKUP TEST']);
        Item::create(['code' => 'BK-100', 'name' => 'Bearing Test', 'unit' => 'PCS']);

        $this->artisan('backup:run')->assertSuccessful();

        $log = BackupLog::latest('id')->firstOrFail();
        $this->assertSame('automatic', $log->type);
        $this->assertSame('sql', $log->formats);
        $this->assertSame('success', $log->status);

        $dir = app(BackupService::class)->backupRoot().DIRECTORY_SEPARATOR.$log->folder;
        $files = collect(File::files($dir))->map->getFilename()->all();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.sql.gz', $files[0]);

        // Manual CSV Zip streaming includes detail line item datasets (T-21)
        $csvZip = storage_path('app/test_manual_csv.zip');
        @unlink($csvZip);
        app(BackupService::class)->exportCsvZip($csvZip);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($csvZip) === true);
        $itemsCsv = (string) $zip->getFromName('Items.csv');
        $invoiceItemsCsv = (string) $zip->getFromName('Item_Faktur.csv');
        $this->assertNotFalse($zip->locateName('Item_Surat_Jalan.csv'));
        $this->assertNotFalse($zip->locateName('Item_Penawaran.csv'));
        $this->assertNotFalse($zip->locateName('Item_Stok_Masuk.csv'));
        $this->assertNotFalse($zip->locateName('Penyesuaian_Stok.csv'));
        $fakturCsv = (string) $zip->getFromName('Faktur.csv');
        $zip->close();
        @unlink($csvZip);
        $this->assertStringContainsString('BK-100', $itemsCsv);
        $this->assertStringContainsString('Harga Modal Snapshot', $invoiceItemsCsv);
        $this->assertStringContainsString('Nominal Diskon', $fakturCsv);

        // Manual Excel streaming succeeds under limit & rejects above limit
        $xlsxPath = storage_path('app/test_manual_excel.xlsx');
        @unlink($xlsxPath);
        app(BackupService::class)->exportExcel($xlsxPath);
        $this->assertFileExists($xlsxPath);
        $this->assertGreaterThan(0, filesize($xlsxPath));
        @unlink($xlsxPath);

        $overLimitService = new class extends BackupService
        {
            protected function maxExcelRows(): int
            {
                return 1;
            }
        };

        try {
            $overLimitService->exportExcel($xlsxPath);
            $this->fail('Ekspor Excel seharusnya ditolak jika melebihi batas baris.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CSV', $e->getMessage());
            $this->assertStringContainsString('SQL', $e->getMessage());
        }
    }

    public function test_csv_export_preserves_comma_quote_and_backslash_values(): void
    {
        $specialName = 'Bearing, "SKF" \\ 6205\\';
        Item::create(['code' => 'CSV-ESC-1', 'name' => $specialName, 'unit' => 'PCS']);

        $csvZip = $this->tempBackupRoot.'/test_escape_csv.zip';
        app(BackupService::class)->exportCsvZip($csvZip);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($csvZip) === true);
        $itemsCsv = (string) $zip->getFromName('Items.csv');
        $zip->close();

        $stream = fopen('php://temp', 'r+b');
        $this->assertNotFalse($stream);
        fwrite($stream, $itemsCsv);
        rewind($stream);

        $headers = fgetcsv($stream, 0, ',', '"', escape: '');
        $rows = [];
        while (($row = fgetcsv($stream, 0, ',', '"', escape: '')) !== false) {
            $rows[] = array_combine($headers, $row);
        }
        fclose($stream);

        $match = collect($rows)->firstWhere('Kode', 'CSV-ESC-1');
        $this->assertNotNull($match);
        $this->assertSame($specialName, $match['Nama']);
    }

    public function test_export_sql_checks_disk_space_before_running(): void
    {
        $lowDiskService = new class extends BackupService
        {
            protected function freeDiskSpace(string $directory): float|false
            {
                return 1024.0;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ruang disk tidak mencukupi');
        $lowDiskService->exportSql(storage_path('app/should_not_exist.sql'));
    }

    public function test_stale_running_backup_over_30_minutes_is_treated_as_failed_and_catch_up_banner_works(): void
    {
        // Stale running > 30 minutes
        BackupLog::create([
            'type' => 'automatic',
            'formats' => 'sql',
            'status' => 'running',
            'started_at' => now()->subMinutes(35),
            'message' => 'Backup sedang berjalan...',
        ]);

        $summary = app(BackupService::class)->statusSummary();
        $this->assertSame('failed', $summary['status']);
        $this->assertTrue($summary['is_stale_running']);
        $this->assertTrue($summary['needs_catch_up']);

        Livewire::test(OwnerStatsWidget::class)
            ->assertSee('PERINGATAN: Backup terakhir gagal!');

        Livewire::test(BackupPage::class)
            ->assertSee('Gagal');

        Livewire::test(BackupAlertWidget::class)
            ->assertSee('Backup sekarang')
            ->call('runBackupNow')
            ->assertDontSee('Backup sekarang');

        // Backdate last successful SQL backup > 24h -> banner reappears
        BackupLog::where('status', 'success')->update([
            'started_at' => now()->subHours(26),
            'finished_at' => now()->subHours(25),
        ]);

        Livewire::test(BackupAlertWidget::class)
            ->assertSee('Backup SQL Harian Belum Berjalan')
            ->assertSee('Backup sekarang');
    }

    public function test_process_death_mid_backup_triggers_shutdown_handler_to_mark_failed(): void
    {
        $sqlitePath = storage_path('app/test_shutdown_backup.sqlite');
        @unlink($sqlitePath);
        touch($sqlitePath);

        $originalDefault = config('database.default');
        config([
            'database.connections.sqlite_shutdown_test' => [
                'driver' => 'sqlite',
                'database' => $sqlitePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => 'sqlite_shutdown_test',
        ]);
        DB::purge('sqlite_shutdown_test');
        DB::reconnect('sqlite_shutdown_test');
        Artisan::call('migrate', ['--database' => 'sqlite_shutdown_test', '--force' => true]);
        Setting::current();

        $scriptPath = storage_path('app/test_dying_backup.php');
        $script = str_replace(
            '__BASE_PATH__',
            var_export(base_path(), true),
            <<<'PHP'
<?php
$basePath = __BASE_PATH__;
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

class DyingBackupService extends App\Services\BackupService
{
    public function exportSql(string $targetPath): string
    {
        exit(1);
    }
}

(new DyingBackupService())->run(true);
PHP
        );
        File::put($scriptPath, $script);

        try {
            $process = new Process([PHP_BINARY, $scriptPath], base_path(), [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $sqlitePath,
                'BACKUP_PATH' => $this->tempBackupRoot,
            ]);
            $process->run();

            $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());

            $log = BackupLog::on('sqlite_shutdown_test')->latest('id')->firstOrFail();
            $this->assertSame('failed', $log->status);
            $this->assertNotNull($log->finished_at);

            $setting = Setting::on('sqlite_shutdown_test')->firstOrFail();
            $this->assertSame('failed', $setting->last_backup_status);
        } finally {
            @unlink($scriptPath);
            config(['database.default' => $originalDefault]);
            DB::purge('sqlite_shutdown_test');
            @unlink($sqlitePath);
        }
    }

    public function test_artisan_backup_restore_requires_confirmation_and_restores_sqlite_round_trip(): void
    {
        $sqlitePath = storage_path('app/test_cmd_restore.sqlite');
        @unlink($sqlitePath);
        touch($sqlitePath);

        $originalDefault = config('database.default');
        config([
            'database.connections.sqlite_cmd_restore' => [
                'driver' => 'sqlite',
                'database' => $sqlitePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => 'sqlite_cmd_restore',
        ]);
        DB::purge('sqlite_cmd_restore');
        DB::reconnect('sqlite_cmd_restore');
        Artisan::call('migrate', ['--database' => 'sqlite_cmd_restore', '--force' => true]);
        auth()->logout();

        try {
            $owner = User::create([
                'name' => 'Owner',
                'email' => 'owner@toko.local',
                'password' => 'Owner12345!',
                'role' => 'owner',
            ]);
            $this->actingAs($owner);

            Item::create(['code' => 'REST-01', 'name' => 'Barang Sebelum Restore', 'unit' => 'PCS']);
            $backup = app(BackupService::class)->run(false, formats: ['sql']);

            Item::where('code', 'REST-01')->delete();
            Item::create(['code' => 'REST-99', 'name' => 'Barang Sementara', 'unit' => 'PCS']);

            // Menolak konfirmasi membatalkan restore
            $this->artisan('backup:restore', ['file' => $backup['sql']])
                ->expectsConfirmation(
                    "PERINGATAN: Seluruh data saat ini akan ditimpa dari '{$backup['sql']}' dan semua sesi login akan berakhir setelah restore. Backup pengaman akan dibuat otomatis sebelum restore. Lanjutkan?",
                    'no',
                )
                ->assertSuccessful();
            $this->assertSame(0, Item::where('code', 'REST-01')->count());

            // Menyetujui konfirmasi menjalankan pre-backup & restore
            $this->artisan('backup:restore', ['file' => $backup['sql']])
                ->expectsConfirmation(
                    "PERINGATAN: Seluruh data saat ini akan ditimpa dari '{$backup['sql']}' dan semua sesi login akan berakhir setelah restore. Backup pengaman akan dibuat otomatis sebelum restore. Lanjutkan?",
                    'yes',
                )
                ->assertSuccessful();

            $this->assertSame(1, Item::where('code', 'REST-01')->count());
            $this->assertSame(0, Item::where('code', 'REST-99')->count());
        } finally {
            config(['database.default' => $originalDefault]);
            DB::purge('sqlite_cmd_restore');
            @unlink($sqlitePath);
        }
    }
}
