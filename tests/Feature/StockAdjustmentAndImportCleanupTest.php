<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportInitialStockPage;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use App\Services\InitialStockImportService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class StockAdjustmentAndImportCleanupTest extends TestCase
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

    public function test_stock_service_rejects_quantities_that_round_to_zero_at_3_decimals(): void
    {
        $item = Item::create(['code' => 'ZERO-01', 'name' => 'Item Zero Check', 'unit' => 'PCS']);
        $stockService = app(StockService::class);

        foreach ([0.0, 0.0004, -0.0004, 0.0001] as $tinyDelta) {
            try {
                $stockService->adjust($item, $tinyDelta, 'penyesuaian', today()->toDateString());
                $this->fail("Delta {$tinyDelta} seharusnya ditolak karena terbulatkan menjadi 0.");
            } catch (DomainException $e) {
                $this->assertStringContainsString('0', $e->getMessage());
            }
        }

        // 0.001 is accepted
        $movement = $stockService->adjust($item, 0.001, 'penyesuaian', today()->toDateString());
        $this->assertSame(0.001, $movement->quantity);
    }

    public function test_import_initial_stock_deletes_temporary_upload_on_complete_and_cancel(): void
    {
        Storage::fake('local');

        $importer = app(InitialStockImportService::class);

        // 1. Run import deletes temporary file
        $tmp1 = tempnam(sys_get_temp_dir(), 'imp1_').'.xlsx';
        $importer->createTemplate($tmp1);
        $upload1 = UploadedFile::fake()
            ->createWithContent('stok1.xlsx', file_get_contents($tmp1))
            ->mimeType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $page = Livewire::test(ImportInitialStockPage::class)
            ->set('data.file_path', [$upload1])
            ->set('data.duplicate_mode', 'skip')
            ->call('preview')
            ->assertSet('validCount', 1);

        $stored1 = (string) $page->get('uploadedTempPath');
        $this->assertNotEmpty($stored1);
        $this->assertTrue(Storage::disk('local')->exists($stored1));

        $page->call('runImport');
        $this->assertFalse(Storage::disk('local')->exists($stored1));
        $this->assertSame(0, $page->get('validCount'));

        // 2. Cancel import deletes temporary file
        $tmp2 = tempnam(sys_get_temp_dir(), 'imp2_').'.xlsx';
        $importer->createTemplate($tmp2);
        $upload2 = UploadedFile::fake()
            ->createWithContent('stok2.xlsx', file_get_contents($tmp2))
            ->mimeType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $page2 = Livewire::test(ImportInitialStockPage::class)
            ->set('data.file_path', [$upload2])
            ->set('data.duplicate_mode', 'skip')
            ->call('preview');

        $stored2 = (string) $page2->get('uploadedTempPath');
        $this->assertNotEmpty($stored2);
        $this->assertTrue(Storage::disk('local')->exists($stored2));

        $page2->call('cancelImport')
            ->assertSet('validCount', 0);

        $this->assertFalse(Storage::disk('local')->exists($stored2));
    }
}
