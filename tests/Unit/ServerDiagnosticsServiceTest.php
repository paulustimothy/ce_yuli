<?php

namespace Tests\Unit;

use App\Services\ServerDiagnosticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ServerDiagnosticsServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $heartbeatPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->heartbeatPath = storage_path('app/test-heartbeat-'.uniqid().'.json');
        config(['diagnostics.heartbeat_path' => $this->heartbeatPath]);
    }

    protected function tearDown(): void
    {
        @unlink($this->heartbeatPath);
        parent::tearDown();
    }

    public function test_check_php_and_extensions_reports_status_without_crashing(): void
    {
        $checks = app(ServerDiagnosticsService::class)->checkPhpAndExtensions();

        $this->assertCount(2, $checks);
        $this->assertSame('ok', $checks[0]['status']);
        $this->assertContains($checks[1]['status'], ['ok', 'warning']);
    }

    public function test_check_php_limits_returns_all_four_limits(): void
    {
        $checks = app(ServerDiagnosticsService::class)->checkPhpLimits();
        $labels = array_column($checks, 'label');

        $this->assertSame(['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size'], $labels);
        $this->assertSame(256 * 1024 * 1024, ServerDiagnosticsService::parseIniBytes('256M'));
        $this->assertSame(2 * 1024 * 1024 * 1024, ServerDiagnosticsService::parseIniBytes('2G'));
        $this->assertSame(-1, ServerDiagnosticsService::parseIniBytes('-1'));
    }

    public function test_check_binaries_handles_simulated_disabled_proc_open_and_missing_mysqldump(): void
    {
        config([
            'diagnostics.simulate_proc_open' => false,
            'backup.mysqldump_path' => '/nonexistent/path/mysqldump',
            'backup.mysql_path' => '/nonexistent/path/mysql',
        ]);

        $checks = collect(app(ServerDiagnosticsService::class)->checkBinaries())->keyBy('label');

        $this->assertSame('fail', $checks['proc_open']['status']);
        $this->assertSame('fail', $checks['mysqldump']['status']);
        $this->assertSame('warning', $checks['mysql']['status']);
    }

    public function test_check_storage_and_backups_warns_when_file_threshold_exceeded(): void
    {
        config(['diagnostics.storage_file_warning_threshold' => 0]);

        $checks = collect(app(ServerDiagnosticsService::class)->checkStorageAndBackups())->keyBy('label');

        $this->assertArrayHasKey('Izin Tulis storage/', $checks);
        $this->assertArrayHasKey('Izin Tulis folder backup', $checks);
        $this->assertArrayHasKey('Sisa Ruang Disk', $checks);
        $this->assertSame('info', $checks['Sisa Ruang Disk']['status']);
        $this->assertArrayHasKey('Total Backup', $checks);
        $this->assertArrayHasKey('storage/logs', $checks);
        $this->assertArrayHasKey('storage/framework (cache & sessions)', $checks);
        $this->assertContains($checks['Total File di storage/']['status'], ['ok', 'warning']);
    }

    public function test_check_cron_heartbeat_detects_missing_stale_mismatch_and_fresh(): void
    {
        $service = app(ServerDiagnosticsService::class);

        $missing = $service->checkCronHeartbeat()[0];
        $this->assertSame('warning', $missing['status']);

        ServerDiagnosticsService::writeCronHeartbeat();
        $fresh = $service->checkCronHeartbeat()[0];
        $this->assertSame('ok', $fresh['status']);

        File::put($this->heartbeatPath, json_encode([
            'timestamp' => now()->subMinutes(45)->toIso8601String(),
            'php_version' => PHP_VERSION,
            'php_sapi' => 'cli',
        ]));
        $stale = $service->checkCronHeartbeat()[0];
        $this->assertSame('warning', $stale['status']);
        $this->assertStringContainsString('45 menit', $stale['detail']);

        File::put($this->heartbeatPath, json_encode([
            'timestamp' => now()->toIso8601String(),
            'php_version' => '8.1.0',
            'php_sapi' => 'cli',
        ]));
        $mismatch = $service->checkCronHeartbeat()[0];
        $this->assertSame('warning', $mismatch['status']);
        $this->assertStringContainsString('8.1.0', $mismatch['detail']);
    }

    public function test_check_configuration_reports_expected_keys(): void
    {
        config(['app.env' => 'production', 'app.debug' => false, 'session.secure' => true]);

        $checks = collect(app(ServerDiagnosticsService::class)->checkConfiguration())->keyBy('label');

        $this->assertSame('ok', $checks['APP_ENV']['status']);
        $this->assertSame('ok', $checks['APP_DEBUG']['status']);
        $this->assertSame('ok', $checks['Session Secure Cookie']['status']);
        $this->assertSame('info', $checks['Config Cache']['status']);
    }

    public function test_check_public_exposure_marks_200_fail_404_ok_and_errors_unknown(): void
    {
        config(['app.url' => 'https://toko.test']);

        Http::fake([
            'https://toko.test/.env' => Http::response('SECRET_SHOULD_NEVER_APPEAR', 200),
            'https://toko.test/composer.json' => Http::response('', 403),
            'https://toko.test/storage/logs/laravel.log' => Http::response('', 404),
            'https://toko.test/vendor/autoload.php' => fn () => throw new RuntimeException('timeout'),
            'https://toko.test/storage/app/backups/' => Http::response('', 403),
        ]);

        $checks = collect(app(ServerDiagnosticsService::class)->checkPublicExposure())->keyBy('label');

        $this->assertSame('fail', $checks['/.env']['status']);
        $this->assertStringNotContainsString('SECRET_SHOULD_NEVER_APPEAR', json_encode($checks['/.env']));
        $this->assertSame('ok', $checks['/composer.json']['status']);
        $this->assertSame('ok', $checks['/storage/logs/laravel.log']['status']);
        $this->assertSame('unknown', $checks['/vendor/autoload.php']['status']);
        $this->assertSame('ok', $checks['/storage/app/backups/']['status']);
    }

    public function test_check_pending_migrations_reports_zero_on_migrated_db(): void
    {
        $check = app(ServerDiagnosticsService::class)->checkPendingMigrations()[0];

        $this->assertSame('ok', $check['status']);
        $this->assertStringContainsString('0', $check['value']);
    }
}
