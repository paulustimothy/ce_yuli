<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportInitialStockPage;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use App\Services\InitialStockImportService;
use DomainException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class InitialStockImportHardeningTest extends TestCase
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

    public function test_deterministic_number_parser_covers_id_intl_numeric_and_empty(): void
    {
        // Format Indonesia (default)
        $this->assertSame(1000, InitialStockImportService::parseNumber('1.000', 'id', false));
        $this->assertSame(1000.0, InitialStockImportService::parseNumber('1.000', 'id', true));
        $this->assertSame(1000.5, InitialStockImportService::parseNumber('1.000,50', 'id', true));
        $this->assertSame(1001, InitialStockImportService::parseNumber('1.000,50', 'id', false));
        $this->assertNull(InitialStockImportService::parseNumber('1,000.50', 'id', true));
        $this->assertSame(1500000, InitialStockImportService::parseNumber('Rp 1.500.000', 'id', false));
        $this->assertSame(0, InitialStockImportService::parseNumber('', 'id', false));
        $this->assertSame(0.0, InitialStockImportService::parseNumber(null, 'id', true));

        // Format Internasional
        $this->assertSame(1000.5, InitialStockImportService::parseNumber('1,000.50', 'intl', true));
        $this->assertSame(1001, InitialStockImportService::parseNumber('1,000.50', 'intl', false));
        $this->assertNull(InitialStockImportService::parseNumber('1.000,50', 'intl', true));
        $this->assertSame(1.0, InitialStockImportService::parseNumber('1.000', 'intl', true));
        $this->assertSame(1500000, InitialStockImportService::parseNumber('Rp 1,500,000', 'intl', false));
        $this->assertSame(0, InitialStockImportService::parseNumber('', 'intl', false));

        // Sel bertipe numerik dipakai apa adanya
        $this->assertSame(1234.567, InitialStockImportService::parseNumber(1234.567, 'id', true));
        $this->assertSame(1234.567, InitialStockImportService::parseNumber(1234.567, 'intl', true));
        $this->assertSame(50000, InitialStockImportService::parseNumber(50000, 'id', false));
    }

    public function test_csv_preview_caps_livewire_rows_at_100_and_cleans_up_staging_file(): void
    {
        Storage::fake('local');
        Item::create(['code' => 'CSV-0001', 'name' => 'Existing', 'unit' => 'PCS']);

        $lines = [implode(',', InitialStockImportService::HEADERS)];
        for ($i = 1; $i <= 150; $i++) {
            $code = sprintf('CSV-%04d', $i);
            $lines[] = "{$code},Barang {$i},,,Umum,PCS,\"Rp 10.000\",\"15.000\",\"2,5\",1,";
        }
        $csvContent = implode("\n", $lines)."\n";
        $upload = UploadedFile::fake()->createWithContent('stok.csv', $csvContent)->mimeType('text/csv');

        $page = Livewire::test(ImportInitialStockPage::class)
            ->set('data.file_path', [$upload])
            ->set('data.number_format', 'id')
            ->set('data.duplicate_mode', 'update')
            ->call('preview')
            ->assertSet('totalRows', 150)
            ->assertSet('validCount', 150)
            ->assertSet('newCount', 149)
            ->assertSet('updateCount', 1)
            ->assertSet('errorCount', 0);

        $this->assertCount(100, $page->get('previewRows'));
        $token = (string) $page->get('stagingToken');
        $this->assertNotEmpty($token);
        $stagingFile = config('import.staging_dir').DIRECTORY_SEPARATOR.$token.'.jsonl';
        $this->assertFileExists($stagingFile);

        $page->call('runImport');
        $this->assertFileDoesNotExist($stagingFile);
        $this->assertSame(150, Item::count());
        $this->assertSame(10000, Item::where('code', 'CSV-0002')->firstOrFail()->cost_price);
        $this->assertEquals(2.5, Item::where('code', 'CSV-0002')->firstOrFail()->current_stock);
    }

    public function test_csv_import_preserves_comma_quote_and_backslash_values(): void
    {
        $specialName = 'Filter, "Oli" \\ A\\';
        $specialSupplier = 'CV. Mitra, "Utama" \\Jkt\\';

        $stream = fopen('php://temp', 'r+b');
        $this->assertNotFalse($stream);
        fputcsv($stream, InitialStockImportService::HEADERS, escape: '');
        fputcsv($stream, ['ESC-01', $specialName, '', '', 'Umum', 'PCS', '10000', '15000', '2', '0', $specialSupplier], escape: '');
        rewind($stream);
        $csvContent = (string) stream_get_contents($stream);
        fclose($stream);

        $path = storage_path('app/test_escape_import.csv');
        file_put_contents($path, $csvContent);

        try {
            $result = app(InitialStockImportService::class)->stagePreview($path);
            $this->assertSame(1, $result['valid_count']);
            $this->assertSame(0, $result['error_count']);
            $this->assertSame($specialName, $result['rows'][0]['name']);
            $this->assertSame($specialSupplier, $result['rows'][0]['supplier']);
        } finally {
            @unlink($path);
            @unlink(config('import.staging_dir').DIRECTORY_SEPARATOR.($result['token'] ?? '').'.jsonl');
        }
    }

    public function test_xlsx_over_configured_row_limit_is_rejected_with_csv_hint(): void
    {
        config(['import.max_xlsx_rows' => 2]);

        $path = storage_path('app/test_over_limit_import.xlsx');
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            InitialStockImportService::HEADERS,
            ['X-1', 'Item 1', '', '', '', 'PCS', 1000, 2000, 1, 0, ''],
            ['X-2', 'Item 2', '', '', '', 'PCS', 1000, 2000, 1, 0, ''],
            ['X-3', 'Item 3', '', '', '', 'PCS', 1000, 2000, 1, 0, ''],
        ], null, 'A1');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        try {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('CSV');
            app(InitialStockImportService::class)->stagePreview($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_import_rejects_file_larger_than_10mb(): void
    {
        Storage::fake('local');
        $upload = UploadedFile::fake()->create('besar.csv', 10241, 'text/csv');

        Livewire::test(ImportInitialStockPage::class)
            ->set('data.file_path', [$upload])
            ->call('preview')
            ->assertHasErrors(['data.file_path']);
    }

    public function test_daily_cleanup_schedule_deletes_only_import_files_older_than_24_hours(): void
    {
        Storage::fake('local');
        $stagingDir = sys_get_temp_dir().'/ce-yuli-staging-cleanup-'.uniqid();
        $importsDir = Storage::disk('local')->path('imports');
        File::ensureDirectoryExists($stagingDir);
        File::ensureDirectoryExists($importsDir);
        config(['import.staging_dir' => $stagingDir]);

        $oldTime = now()->subHours(25)->getTimestamp();
        $freshTime = now()->subHour()->getTimestamp();

        $oldStaging = $stagingDir.'/old.jsonl';
        $freshStaging = $stagingDir.'/fresh.jsonl';
        $oldImport = $importsDir.'/old.csv';
        $freshImport = $importsDir.'/fresh.csv';
        $gitignore = $importsDir.'/.gitignore';

        foreach ([$oldStaging, $freshStaging, $oldImport, $freshImport, $gitignore] as $file) {
            File::put($file, 'data');
        }
        touch($oldStaging, $oldTime);
        touch($oldImport, $oldTime);
        touch($gitignore, $oldTime);
        touch($freshStaging, $freshTime);
        touch($freshImport, $freshTime);

        try {
            $event = collect(app(Schedule::class)->events())
                ->first(fn ($item): bool => $item->description === 'cleanup-import-files');

            $this->assertNotNull($event);
            $this->assertSame('0 0 * * *', $event->expression);

            $event->run($this->app);

            $this->assertFileDoesNotExist($oldStaging);
            $this->assertFileDoesNotExist($oldImport);
            $this->assertFileExists($freshStaging);
            $this->assertFileExists($freshImport);
            $this->assertFileExists($gitignore);
        } finally {
            File::deleteDirectory($stagingDir);
        }
    }
}
