<?php

namespace Tests\Feature;

use App\Filament\Pages\CompanySettingsPage;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityAndAuditWp8Test extends TestCase
{
    use RefreshDatabase;

    private User $owner;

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
    }

    public function test_activity_log_is_append_only(): void
    {
        $log = ActivityLog::record('uji', 'Pesan awal');

        try {
            $log->update(['description' => 'Diubah']);
            $this->fail('ActivityLog tidak boleh bisa diubah.');
        } catch (DomainException) {
            $this->assertSame('Pesan awal', $log->fresh()->description);
        }

        try {
            $log->delete();
            $this->fail('ActivityLog tidak boleh bisa dihapus.');
        } catch (DomainException) {
            $this->assertDatabaseHas('activity_logs', ['id' => $log->id]);
        }
    }

    public function test_edit_item_logs_cost_and_sell_price_changes(): void
    {
        $item = Item::create([
            'code' => 'PRC-01',
            'name' => 'Kampas Rem Audit',
            'unit' => 'PCS',
            'cost_price' => 100000,
            'sell_price' => 150000,
        ]);

        Livewire::test(EditItem::class, ['record' => $item->getRouteKey()])
            ->fillForm([
                'cost_price' => 120000,
                'sell_price' => 175000,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $log = ActivityLog::where('action', 'ubah_harga')->latest('id')->firstOrFail();
        $this->assertSame(['old' => 100000, 'new' => 120000], $log->properties['changes']['cost_price']);
        $this->assertSame(['old' => 150000, 'new' => 175000], $log->properties['changes']['sell_price']);
    }

    public function test_company_settings_logs_old_and_new_values(): void
    {
        Setting::current()->update(['company_name' => 'TOKO LAMA', 'company_city' => 'Bandung']);

        Livewire::test(CompanySettingsPage::class)
            ->set('data.company_name', 'TOKO BARU')
            ->set('data.company_city', 'Surabaya')
            ->call('save')
            ->assertHasNoFormErrors();

        $log = ActivityLog::where('action', 'pengaturan')->latest('id')->firstOrFail();
        $this->assertSame(['old' => 'TOKO LAMA', 'new' => 'TOKO BARU'], $log->properties['changes']['company_name']);
        $this->assertSame(['old' => 'Bandung', 'new' => 'Surabaya'], $log->properties['changes']['company_city']);
    }
}
