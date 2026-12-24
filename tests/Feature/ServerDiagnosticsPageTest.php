<?php

namespace Tests\Feature;

use App\Filament\Pages\ServerDiagnosticsPage;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ServerDiagnosticsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_open_page_and_run_checks_even_when_proc_open_and_mysqldump_unavailable(): void
    {
        Setting::current();
        $owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);

        config([
            'app.url' => 'https://toko.test',
            'diagnostics.simulate_proc_open' => false,
            'backup.mysqldump_path' => '/nonexistent/mysqldump',
            'backup.mysql_path' => '/nonexistent/mysql',
        ]);

        Http::fake(['https://toko.test/*' => Http::response('', 404)]);

        $this->actingAs($owner);

        Livewire::test(ServerDiagnosticsPage::class)
            ->assertSet('hasRun', false)
            ->assertSet('results', [])
            ->call('runDiagnostics')
            ->assertSet('hasRun', true)
            ->assertSee('proc_open')
            ->assertSee('mysqldump')
            ->assertSee('Gagal');

        $this->artisan('app:diagnose')->assertFailed();
    }

    public function test_non_owner_cannot_access_server_diagnostics_page(): void
    {
        Setting::current();
        $staff = User::create([
            'name' => 'Staff',
            'email' => 'staff@toko.local',
            'password' => 'Staff12345!',
            'role' => 'staff',
        ]);

        $this->actingAs($staff);
        $this->assertFalse(ServerDiagnosticsPage::canAccess());
    }
}
