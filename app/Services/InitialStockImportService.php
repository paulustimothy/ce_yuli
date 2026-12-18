<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class InitialStockImportService
{
    public const HEADERS = [
        'kode', 'nama', 'kode_alternatif', 'merk_kendaraan', 'kategori',
        'satuan', 'harga_modal', 'harga_jual', 'stok_awal', 'stok_minimum', 'supplier',
    ];

    public function __construct(private readonly StockService $stockService) {}

    public function createTemplate(string $targetPath): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Stok Awal');
        $sheet->fromArray([
            self::HEADERS,
            ['41201-4110', 'GEAR SET DPN 7X41 SAMGONG', '41201-JAH01', 'HINO', 'GEAR', 'PCS', 5800000, 6700000, 10, 2, 'PT. SUPPLIER CONTOH'],
        ], null, 'A1');

        (new Xlsx($spreadsheet))->save($targetPath);

        return $targetPath;
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, errors: array<int, string>, valid_count: int}
     */
    public function preview(string $filePath, string $duplicateMode = 'skip'): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $rawRows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        if (count($rawRows) < 2) {
            return ['rows' => [], 'errors' => ['File Excel kosong atau tidak memiliki baris data.'], 'valid_count' => 0];
        }

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $rawRows[0]);
        $existingCodes = Item::pluck('id', 'code')->all();
        $rows = [];
        $errors = [];
        $seenCodes = [];

        foreach (array_slice($rawRows, 1) as $idx => $raw) {
            $lineNo = $idx + 2;
            $assoc = [];
            foreach ($header as $colIdx => $key) {
                if ($key !== '') {
                    $assoc[$key] = trim((string) ($raw[$colIdx] ?? ''));
                }
            }

            if (collect($assoc)->every(fn ($v) => $v === '')) {
                continue;
            }

            $rowErrors = [];
            $code = $assoc['kode'] ?? '';
            $name = $assoc['nama'] ?? '';
            $unit = ($assoc['satuan'] ?? '') ?: 'PCS';
            $cost = $this->parseInt($assoc['harga_modal'] ?? '0');
            $sell = $this->parseInt($assoc['harga_jual'] ?? '0');
            $qty = $this->parseDecimal($assoc['stok_awal'] ?? '0');
            $minStock = $this->parseDecimal($assoc['stok_minimum'] ?? '0');

            if ($code === '') {
                $rowErrors[] = 'Kode item wajib diisi';
            } elseif (isset($seenCodes[$code])) {
                $rowErrors[] = "Kode {$code} duplikat di file";
            }
            $seenCodes[$code] = true;

            if ($name === '') {
                $rowErrors[] = 'Nama item wajib diisi';
            }
            if ($cost === null || $cost < 0) {
                $rowErrors[] = 'Harga modal tidak valid';
            }
            if ($sell === null || $sell < 0) {
                $rowErrors[] = 'Harga jual tidak valid';
            }
            if ($qty === null || $qty < 0) {
                $rowErrors[] = 'Stok awal tidak valid';
            }
            if ($minStock === null || $minStock < 0) {
                $rowErrors[] = 'Stok minimum tidak valid';
            }

            $exists = isset($existingCodes[$code]);
            $status = $rowErrors !== []
                ? 'error'
                : ($exists ? ($duplicateMode === 'update' ? 'update' : 'skip') : 'new');

            if ($rowErrors !== []) {
                $errors[] = "Baris {$lineNo}: ".implode('; ', $rowErrors);
            }

            $rows[] = [
                'line' => $lineNo,
                'code' => $code,
                'name' => $name,
                'alt_code' => ($assoc['kode_alternatif'] ?? '') ?: null,
                'vehicle_model' => ($assoc['merk_kendaraan'] ?? '') ?: null,
                'category' => ($assoc['kategori'] ?? '') ?: null,
                'unit' => $unit,
                'cost_price' => $cost ?? 0,
                'sell_price' => $sell ?? 0,
                'initial_stock' => $qty ?? 0.0,
                'min_stock' => $minStock ?? 0.0,
                'supplier' => ($assoc['supplier'] ?? '') ?: null,
                'status' => $status,
                'error' => implode('; ', $rowErrors),
            ];
        }

        $validCount = collect($rows)->whereIn('status', ['new', 'update'])->count();

        return ['rows' => $rows, 'errors' => $errors, 'valid_count' => $validCount];
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function import(string $filePath, string $duplicateMode = 'skip'): array
    {
        $preview = $this->preview($filePath, $duplicateMode);
        if ($preview['errors'] !== []) {
            throw new \DomainException("Import dibatalkan karena ada error:\n".implode("\n", $preview['errors']));
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;

        DB::transaction(function () use ($preview, $duplicateMode, &$created, &$updated, &$skipped): void {
            foreach ($preview['rows'] as $row) {
                if ($row['supplier']) {
                    Supplier::firstOrCreate(['name' => $row['supplier']]);
                }

                $item = Item::where('code', $row['code'])->first();

                if ($item && $duplicateMode === 'skip') {
                    $skipped++;

                    continue;
                }

                if ($item) {
                    $item->update([
                        'name' => $row['name'],
                        'alt_code' => $row['alt_code'],
                        'vehicle_model' => $row['vehicle_model'],
                        'category' => $row['category'],
                        'unit' => $row['unit'],
                        'cost_price' => $row['cost_price'],
                        'sell_price' => $row['sell_price'],
                        'min_stock' => $row['min_stock'],
                    ]);
                    $diff = round($row['initial_stock'] - (float) $item->current_stock, 3);
                    if (abs($diff) > 0.0001) {
                        $this->stockService->adjust(
                            $item,
                            $diff,
                            'saldo_awal',
                            now()->toDateString(),
                            null,
                            'Import Excel Saldo Awal (Perbarui)',
                            $row['cost_price'],
                            true,
                        );
                    }
                    $updated++;

                    continue;
                }

                $newItem = Item::create([
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'alt_code' => $row['alt_code'],
                    'vehicle_model' => $row['vehicle_model'],
                    'category' => $row['category'],
                    'unit' => $row['unit'],
                    'cost_price' => $row['cost_price'],
                    'sell_price' => $row['sell_price'],
                    'min_stock' => $row['min_stock'],
                    'current_stock' => 0,
                    'is_active' => true,
                ]);

                if ($row['initial_stock'] > 0) {
                    $this->stockService->adjust(
                        $newItem,
                        $row['initial_stock'],
                        'saldo_awal',
                        now()->toDateString(),
                        null,
                        'Import Excel Saldo Awal',
                        $row['cost_price'],
                    );
                }
                $created++;
            }

            ActivityLog::record(
                'import_stok',
                "Import stok awal selesai: {$created} baru, {$updated} diperbarui, {$skipped} dilewati.",
            );
        });

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    private function parseInt(string $val): ?int
    {
        $clean = trim(str_ireplace(['Rp', ' '], '', $val));
        if ($clean === '') {
            return 0;
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) || preg_match('/^\d{1,3}(,\d{3})+$/', $clean)) {
            $clean = str_replace(['.', ','], '', $clean);
        } else {
            $clean = str_replace(',', '.', $clean);
        }
        if (! is_numeric($clean)) {
            return null;
        }

        return (int) round((float) $clean, 0, PHP_ROUND_HALF_UP);
    }

    private function parseDecimal(string $val): ?float
    {
        $clean = str_replace(',', '.', str_replace(' ', '', $val));
        if ($clean === '') {
            return 0.0;
        }
        if (! is_numeric($clean)) {
            return null;
        }

        return round((float) $clean, 3);
    }
}
