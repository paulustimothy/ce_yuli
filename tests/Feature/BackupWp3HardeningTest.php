<?php

namespace Tests\Feature;

use App\Filament\Pages\BackupPage;
use App\Filament\Widgets\BackupAlertWidget;
use App\Models\BackupLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DocumentTransitionService;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BackupWp3HardeningTest extends TestCase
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

        $this->tempBackupRoot = sys_get_temp_dir().'/ce-yuli-backup-wp3-'.uniqid();
        File::ensureDirectoryExists($this->tempBackupRoot);
        config(['backup.path' => $this->tempBackupRoot]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->tempBackupRoot !== '' && File::isDirectory($this->tempBackupRoot)) {
            File::deleteDirectory($this->tempBackupRoot);
        }

        parent::tearDown();
    }

    public function test_backup_root_has_htaccess_and_empty_index_html(): void
    {
        $service = app(BackupService::class);
        $res = $service->run(true);

        $root = $service->backupRoot();
        $this->assertSame($this->tempBackupRoot, $root);
        $this->assertFileExists($root.'/.htaccess');
        $htaccess = File::get($root.'/.htaccess');
        $this->assertStringContainsString('Require all denied', $htaccess);
        $this->assertStringContainsString('Deny from all', $htaccess);
        $this->assertFileExists($root.'/index.html');
        $this->assertSame('', File::get($root.'/index.html'));
        $this->assertFileExists($res['sql']);
        $this->assertSame(0600, fileperms($res['sql']) & 0777);
    }

    public function test_if_due_schedule_runs_once_after_configured_time(): void
    {
        Setting::current()->update(['backup_time' => '17:30']);

        Carbon::setTestNow(Carbon::parse('2026-12-24 17:29:00', 'Asia/Jakarta'));
        $this->artisan('backup:run', ['--if-due' => true])->assertSuccessful();
        $this->assertSame(0, BackupLog::count());

        Carbon::setTestNow(Carbon::parse('2026-12-24 17:35:00', 'Asia/Jakarta'));
        $this->artisan('backup:run', ['--if-due' => true])->assertSuccessful();
        $this->assertSame(1, BackupLog::where('type', 'automatic')->where('status', 'success')->count());

        Carbon::setTestNow(Carbon::parse('2026-12-24 18:10:00', 'Asia/Jakarta'));
        $this->artisan('backup:run', ['--if-due' => true])->assertSuccessful();
        $this->assertSame(1, BackupLog::where('type', 'automatic')->where('status', 'success')->count());
    }

    public function test_failed_automatic_backup_waits_30_minutes_and_stops_after_3_attempts_per_day(): void
    {
        Setting::current()->update(['backup_time' => '17:30']);
        $service = app(BackupService::class);

        // Attempt 1 failed at 17:30
        BackupLog::create([
            'type' => 'automatic',
            'formats' => 'sql',
            'status' => 'failed',
            'started_at' => Carbon::parse('2026-12-24 17:30:00', 'Asia/Jakarta'),
            'finished_at' => Carbon::parse('2026-12-24 17:31:00', 'Asia/Jakarta'),
        ]);

        // 29 minutes after finish -> still cooling down
        $this->assertFalse($service->isAutomaticBackupDue(Carbon::parse('2026-12-24 18:00:00', 'Asia/Jakarta')));
        // 30 minutes after finish -> retry allowed
        $this->assertTrue($service->isAutomaticBackupDue(Carbon::parse('2026-12-24 18:01:00', 'Asia/Jakarta')));

        // Manual failure does not count toward automatic retry limit
        BackupLog::create([
            'type' => 'manual',
            'formats' => 'sql',
            'status' => 'failed',
            'started_at' => Carbon::parse('2026-12-24 18:02:00', 'Asia/Jakarta'),
            'finished_at' => Carbon::parse('2026-12-24 18:02:00', 'Asia/Jakarta'),
        ]);
        $this->assertTrue($service->isAutomaticBackupDue(Carbon::parse('2026-12-24 18:05:00', 'Asia/Jakarta')));

        // Attempts 2 and 3 failed
        BackupLog::create([
            'type' => 'automatic',
            'formats' => 'sql',
            'status' => 'failed',
            'started_at' => Carbon::parse('2026-12-24 18:05:00', 'Asia/Jakarta'),
            'finished_at' => Carbon::parse('2026-12-24 18:05:00', 'Asia/Jakarta'),
        ]);
        BackupLog::create([
            'type' => 'automatic',
            'formats' => 'sql',
            'status' => 'failed',
            'started_at' => Carbon::parse('2026-12-24 18:40:00', 'Asia/Jakarta'),
            'finished_at' => Carbon::parse('2026-12-24 18:40:00', 'Asia/Jakarta'),
        ]);

        // 3 failed today -> blocked even hours later, resets next day
        $this->assertFalse($service->isAutomaticBackupDue(Carbon::parse('2026-12-24 22:00:00', 'Asia/Jakarta')));
        $this->assertTrue($service->isAutomaticBackupDue(Carbon::parse('2026-12-25 17:30:00', 'Asia/Jakarta')));
    }

    public function test_retention_enforces_size_limit_but_always_keeps_at_least_three_newest(): void
    {
        $service = app(BackupService::class);
        $root = $service->ensureProtectedBackupRoot();
        $folders = [];

        for ($i = 1; $i <= 5; $i++) {
            $name = sprintf('2026-12-2%d_100000', $i);
            $dir = $root.DIRECTORY_SEPARATOR.$name;
            File::ensureDirectoryExists($dir);
            // 1 MB file each -> total 5 MB
            File::put($dir.'/database_'.$name.'.sql.gz', str_repeat('a', 1024 * 1024));
            $folders[] = $dir;
        }

        // Limit 2 MB forces deleting oldest down to minimum 3 backups (cannot go below 3)
        $pruned = $service->rotateOldBackups(30, 2);

        $this->assertTrue($pruned);
        $remaining = collect(File::directories($root))
            ->filter(fn (string $d): bool => in_array($d, $folders, true))
            ->sort()
            ->values()
            ->all();

        $this->assertCount(3, $remaining);
        $this->assertSame(array_slice($folders, 2), $remaining);
    }

    public function test_download_updates_last_downloaded_at_and_clears_overdue_alert(): void
    {
        $res = app(BackupService::class)->run(true);

        Livewire::test(BackupPage::class)
            ->assertSee('Arsip untuk dibaca. Bukan backup pemulihan. Backup pemulihan adalah SQL.');

        Livewire::test(BackupAlertWidget::class)
            ->assertSee('Backup Belum Diunduh ke Luar Server');

        $page = new BackupPage;
        $response = $page->downloadFile($res['sql']);
        $this->assertNotNull($response);

        $log = BackupLog::findOrFail($res['log_id']);
        $this->assertNotNull($log->last_downloaded_at);

        Livewire::test(BackupAlertWidget::class)
            ->assertDontSee('Backup Belum Diunduh ke Luar Server');
    }

    public function test_missing_mysqldump_records_failed_status_with_cpanel_hint_and_no_partial_file(): void
    {
        $originalDefault = config('database.default');
        $target = storage_path('app/test_missing_bin.sql.gz');
        @unlink($target);

        config([
            'database.default' => 'mysql_missing_bin',
            'database.connections.mysql_missing_bin' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'ce_yuli_missing_bin_test',
                'username' => 'fake',
                'password' => 'fake',
            ],
            'backup.mysqldump_path' => '/nonexistent/binary/mysqldump',
        ]);

        try {
            app(BackupService::class)->exportSql($target);
            $this->fail('Seharusnya gagal ketika mysqldump tidak ditemukan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cPanel atau phpMyAdmin', $e->getMessage());
            $this->assertFileDoesNotExist($target);
        } finally {
            config(['database.default' => $originalDefault]);
        }

        // Pastikan BackupService::run() mencatat status failed + membersihkan folder kosong
        $failingService = new class extends BackupService
        {
            public function exportSql(string $targetPath): string
            {
                throw new RuntimeException('Binary mysqldump tidak ditemukan. Sementara lakukan backup lewat cPanel atau phpMyAdmin.');
            }
        };

        $beforeDirs = File::isDirectory($failingService->backupRoot()) ? File::directories($failingService->backupRoot()) : [];

        try {
            $failingService->run(true);
            $this->fail('Seharusnya melempar RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cPanel atau phpMyAdmin', $e->getMessage());
        }

        $afterDirs = File::isDirectory($failingService->backupRoot()) ? File::directories($failingService->backupRoot()) : [];
        $this->assertSame($beforeDirs, $afterDirs);

        $log = BackupLog::latest('id')->firstOrFail();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('cPanel atau phpMyAdmin', (string) $log->message);
    }

    public function test_mysql_password_is_not_passed_in_process_arguments(): void
    {
        $secretPassword = 'SuperSecretPass!9876';
        $argsLog = tempnam(sys_get_temp_dir(), 'ceyuli_argv_');
        $fakeDump = tempnam(sys_get_temp_dir(), 'ceyuli_dump_');
        $script = <<<PHP
<?php
file_put_contents('{$argsLog}', implode("\n", \$argv));
echo "-- Fake MySQL dump\n-- Dump completed on 2026-12-24 12:00:00\n";
PHP;
        File::put($fakeDump, "#!/usr/bin/env php\n".$script);
        @chmod($fakeDump, 0755);

        $originalDefault = config('database.default');
        $target = storage_path('app/test_argv_check.sql.gz');
        @unlink($target);

        config([
            'database.default' => 'mysql_argv_test',
            'database.connections.mysql_argv_test' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'fake_db',
                'username' => 'fake_user',
                'password' => $secretPassword,
            ],
            'backup.mysqldump_path' => $fakeDump,
        ]);

        try {
            app(BackupService::class)->exportSql($target);
            $recordedArgs = (string) File::get($argsLog);

            $this->assertStringNotContainsString($secretPassword, $recordedArgs);
            $this->assertStringContainsString('--defaults-extra-file=', $recordedArgs);
            $this->assertStringContainsString('--single-transaction', $recordedArgs);
            $this->assertStringContainsString('--quick', $recordedArgs);
            $this->assertStringContainsString('--skip-lock-tables', $recordedArgs);
            $this->assertStringContainsString('--no-tablespaces', $recordedArgs);
            $this->assertStringContainsString('--default-character-set=utf8mb4', $recordedArgs);
            $this->assertStringNotContainsString('--set-gtid-purged', $recordedArgs);

            // Defaults temp file must have been deleted after completion
            preg_match('/--defaults-extra-file=(.+)/', $recordedArgs, $matches);
            $this->assertNotEmpty($matches[1] ?? '');
            $this->assertFileDoesNotExist(trim($matches[1]));
            $this->assertFileExists($target);
        } finally {
            config(['database.default' => $originalDefault]);
            @unlink($target);
            @unlink($argsLog);
            @unlink($fakeDump);
        }
    }

    public function test_wrong_mysql_credentials_fail_cleanly_without_partial_file(): void
    {
        if (BackupService::resolveBinary((string) config('backup.mysqldump_path', 'mysqldump'), 'mysqldump') === null) {
            $this->markTestSkipped('mysqldump tidak tersedia.');
        }

        $target = storage_path('app/test_bad_creds.sql.gz');
        @unlink($target);
        $originalDefault = config('database.default');

        config([
            'database.default' => 'mysql_bad_creds_test',
            'database.connections.mysql_bad_creds_test' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'nonexistent_db_ce_yuli',
                'username' => 'bad_user_ce_yuli',
                'password' => 'bad_password_ce_yuli',
            ],
        ]);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('cPanel atau phpMyAdmin');
            app(BackupService::class)->exportSql($target);
        } finally {
            config(['database.default' => $originalDefault]);
            $this->assertFileDoesNotExist($target);
        }
    }

    public function test_restore_aborts_when_pre_restore_backup_fails(): void
    {
        $item = Item::create(['code' => 'KEEP-01', 'name' => 'Jangan Hilang', 'unit' => 'PCS']);
        $sqlPath = storage_path('app/test_abort_restore.sql');
        File::put($sqlPath, "DELETE FROM items;\n");

        $failingService = new class extends BackupService
        {
            public function exportSql(string $targetPath): string
            {
                throw new RuntimeException('Disk penuh saat backup pra-restore.');
            }
        };

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Disk penuh saat backup pra-restore.');
            $failingService->restoreSql($sqlPath);
        } finally {
            @unlink($sqlPath);
            $this->assertDatabaseHas('items', ['id' => $item->id]);
        }
    }

    public function test_restore_clears_sessions_table_after_success(): void
    {
        $sqliteFile = tempnam(sys_get_temp_dir(), 'ceyuli_restore_sess_');
        $originalDefault = config('database.default');
        config([
            'database.default' => 'sqlite_restore_sessions',
            'database.connections.sqlite_restore_sessions' => [
                'driver' => 'sqlite',
                'database' => $sqliteFile,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('sqlite_restore_sessions');

        try {
            auth()->logout();
            $this->artisan('migrate', ['--database' => 'sqlite_restore_sessions', '--force' => true])->assertSuccessful();
            DB::connection('sqlite_restore_sessions')->table('sessions')->insert([
                'id' => 'stale-session-id',
                'user_id' => null,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'phpunit',
                'payload' => base64_encode('{}'),
                'last_activity' => now()->timestamp,
            ]);

            $service = app(BackupService::class);
            $backup = $service->run(false, rotate: false, formats: ['sql']);
            $this->assertSame(1, DB::connection('sqlite_restore_sessions')->table('sessions')->count());

            $service->restoreSql((string) $backup['sql']);

            $this->assertSame(0, DB::connection('sqlite_restore_sessions')->table('sessions')->count());
        } finally {
            config(['database.default' => $originalDefault]);
            DB::purge('sqlite_restore_sessions');
            @unlink($sqliteFile);
        }
    }

    public function test_restore_uses_sandbox_for_mariadb_and_binary_mode_for_mysql(): void
    {
        $fakeClient = tempnam(sys_get_temp_dir(), 'ceyuli_mysql_');
        $service = app(BackupService::class);
        $method = new \ReflectionMethod($service, 'mysqlRestoreSafetyFlag');
        $cases = [
            'mysql  Ver 15.1 Distrib 10.11.8-MariaDB, for Linux (x86_64)' => '--sandbox',
            'mysql  Ver 8.0.46-0ubuntu0.24.04.6 for Linux on x86_64' => '--binary-mode',
            '' => '--binary-mode',
        ];

        try {
            foreach ($cases as $versionOutput => $expectedFlag) {
                File::put($fakeClient, "#!/usr/bin/env php\n<?php echo ".var_export($versionOutput, true).";\n");
                @chmod($fakeClient, 0755);

                $this->assertSame($expectedFlag, $method->invoke($service, $fakeClient));
            }
        } finally {
            @unlink($fakeClient);
        }
    }

    #[Group('mysql')]
    public function test_mysql_compressed_backup_and_restore_round_trip_matches_all_tables_stock_and_receivables(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Hanya berjalan pada koneksi MySQL (--group mysql).');
        }

        $sourceDb = (string) config('database.connections.mysql.database');
        $restoreDb = $sourceDb.'_restore_wp3_tmp';
        $conn = DB::connection('mysql');

        $conn->statement("DROP DATABASE IF EXISTS `{$restoreDb}`");
        $conn->statement("CREATE DATABASE `{$restoreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        try {
            $item = Item::create([
                'code' => 'MY-BK-01',
                'name' => 'Filter Solar MySQL',
                'unit' => 'PCS',
                'cost_price' => 50000,
                'sell_price' => 100000,
            ]);
            app(StockService::class)->adjust($item, 10, 'saldo_awal', today()->toDateString());
            $customer = Customer::create(['name' => 'PT. RESTORE TEST']);
            $inv = Invoice::create([
                'date' => today()->toDateString(),
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'payment_type' => 'credit',
                'due_date' => today()->addDays(14)->toDateString(),
                'ppn_active' => true,
                'ppn_rate' => 11,
                'status' => 'draft',
            ]);
            $inv->items()->create([
                'item_id' => $item->id,
                'item_code' => $item->code,
                'item_name' => $item->name,
                'unit' => $item->unit,
                'quantity' => 3,
                'unit_price' => 100000,
            ]);
            app(DocumentTransitionService::class)->issueInvoice($inv);

            $service = app(BackupService::class);
            $backup = $service->run(false, rotate: false, formats: ['sql']);
            $gzFile = (string) $backup['sql'];
            $this->assertStringEndsWith('.sql.gz', $gzFile);

            $gunzip = new Process(['gunzip', '-t', $gzFile]);
            $gunzip->run();
            $this->assertSame(0, $gunzip->getExitCode(), $gunzip->getErrorOutput());

            $sourceTables = collect($conn->select('SHOW TABLES'))
                ->map(fn (object $r): string => (string) array_values((array) $r)[0])
                ->all();
            $sourceCounts = [];
            foreach ($sourceTables as $table) {
                $sourceCounts[$table] = (int) $conn->table($table)->count();
            }
            $sourceStock = (float) $conn->table('items')->sum('current_stock');
            $sourceReceivables = (int) $conn->table('invoices')
                ->where('status', 'terbit')
                ->where('payment_status', '!=', 'lunas')
                ->selectRaw('COALESCE(SUM(total - paid_amount), 0) as sisa')
                ->value('sisa');

            config([
                'database.connections.mysql_restore_wp3' => array_merge(
                    config('database.connections.mysql'),
                    ['database' => $restoreDb],
                ),
                'database.default' => 'mysql_restore_wp3',
            ]);
            DB::purge('mysql_restore_wp3');
            DB::reconnect('mysql_restore_wp3');

            $service->restoreSql($gzFile);

            $restoredConn = DB::connection('mysql_restore_wp3');
            foreach ($sourceCounts as $table => $expectedCount) {
                $this->assertSame($expectedCount, (int) $restoredConn->table($table)->count(), "Row count mismatch on {$table}");
            }
            $restoredStock = (float) $restoredConn->table('items')->sum('current_stock');
            $restoredReceivables = (int) $restoredConn->table('invoices')
                ->where('status', 'terbit')
                ->where('payment_status', '!=', 'lunas')
                ->selectRaw('COALESCE(SUM(total - paid_amount), 0) as sisa')
                ->value('sisa');

            $this->assertSame($sourceStock, $restoredStock);
            $this->assertSame($sourceReceivables, $restoredReceivables);
        } finally {
            config(['database.default' => 'mysql']);
            DB::purge('mysql_restore_wp3');
            $conn->statement("DROP DATABASE IF EXISTS `{$restoreDb}`");
        }
    }
}
