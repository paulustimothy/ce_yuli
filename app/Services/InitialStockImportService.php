<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\Supplier;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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
        $spreadsheet->disconnectWorksheets();

        return $targetPath;
    }

    /**
     * Backward-compatible preview that returns up to preview_limit rows and cleans up staging.
     *
     * @return array{rows: array<int, array<string, mixed>>, errors: array<int, string>, valid_count: int, total_rows: int, new_count: int, update_count: int, skip_count: int, error_count: int}
     */
    public function preview(string $filePath, string $duplicateMode = 'skip', string $numberFormat = 'id'): array
    {
        $staged = $this->stagePreview($filePath, $duplicateMode, $numberFormat);
        $this->deleteStaging($staged['token']);
        unset($staged['token']);

        return $staged;
    }

    /**
     * @return array{token: string, rows: array<int, array<string, mixed>>, errors: array<int, string>, valid_count: int, total_rows: int, new_count: int, update_count: int, skip_count: int, error_count: int}
     */
    public function stagePreview(string $filePath, string $duplicateMode = 'skip', string $numberFormat = 'id'): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new DomainException('File import tidak ditemukan atau tidak dapat dibaca.');
        }

        $stagingDir = $this->stagingDir();
        File::ensureDirectoryExists($stagingDir);
        $token = (string) Str::uuid();
        $stagingPath = $this->stagingPath($token);
        $stagingHandle = fopen($stagingPath, 'wb');
        if ($stagingHandle === false) {
            throw new \RuntimeException('Gagal membuat file staging import.');
        }

        $previewLimit = (int) config('import.preview_limit', 100);
        $maxErrorMessages = (int) config('import.max_error_messages', 50);
        $chunkSize = max(50, (int) config('import.lookup_chunk_size', 500));

        $previewRows = [];
        $errors = [];
        $seenCodes = [];
        $batch = [];
        $header = null;

        $totalRows = 0;
        $validCount = 0;
        $errorCount = 0;
        $newCount = 0;
        $updateCount = 0;
        $skipCount = 0;

        $flushBatch = function () use (
            &$batch,
            &$previewRows,
            &$errors,
            &$seenCodes,
            &$totalRows,
            &$validCount,
            &$errorCount,
            &$newCount,
            &$updateCount,
            &$skipCount,
            $stagingHandle,
            $duplicateMode,
            $numberFormat,
            $previewLimit,
            $maxErrorMessages,
        ): void {
            if ($batch === []) {
                return;
            }

            $codes = array_values(array_unique(array_filter(array_map(
                static fn (array $entry): string => trim((string) ($entry['assoc']['kode'] ?? '')),
                $batch,
            ))));

            $existingMap = $codes !== []
                ? Item::whereIn('code', $codes)->pluck('id', 'code')->all()
                : [];

            foreach ($batch as $entry) {
                $lineNo = $entry['line'];
                $assoc = $entry['assoc'];

                $rowErrors = [];
                $code = trim((string) ($assoc['kode'] ?? ''));
                $name = trim((string) ($assoc['nama'] ?? ''));
                $unit = trim((string) ($assoc['satuan'] ?? '')) ?: 'PCS';
                $cost = self::parseNumber($assoc['harga_modal'] ?? 0, $numberFormat, false);
                $sell = self::parseNumber($assoc['harga_jual'] ?? 0, $numberFormat, false);
                $qty = self::parseNumber($assoc['stok_awal'] ?? 0, $numberFormat, true);
                $minStock = self::parseNumber($assoc['stok_minimum'] ?? 0, $numberFormat, true);

                if ($code === '') {
                    $rowErrors[] = 'Kode item wajib diisi';
                } elseif (isset($seenCodes[$code])) {
                    $rowErrors[] = "Kode {$code} duplikat di file";
                }
                if ($code !== '') {
                    $seenCodes[$code] = true;
                }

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

                $exists = $code !== '' && isset($existingMap[$code]);
                if ($rowErrors !== []) {
                    $status = 'error';
                    $errorCount++;
                    if (count($errors) < $maxErrorMessages) {
                        $errors[] = "Baris {$lineNo}: ".implode('; ', $rowErrors);
                    }
                } elseif ($exists) {
                    if ($duplicateMode === 'update') {
                        $status = 'update';
                        $updateCount++;
                        $validCount++;
                    } else {
                        $status = 'skip';
                        $skipCount++;
                    }
                } else {
                    $status = 'new';
                    $newCount++;
                    $validCount++;
                }

                $totalRows++;
                $parsedRow = [
                    'line' => $lineNo,
                    'code' => $code,
                    'name' => $name,
                    'alt_code' => $this->nullableTrim($assoc['kode_alternatif'] ?? null),
                    'vehicle_model' => $this->nullableTrim($assoc['merk_kendaraan'] ?? null),
                    'category' => $this->nullableTrim($assoc['kategori'] ?? null),
                    'unit' => $unit,
                    'cost_price' => $cost ?? 0,
                    'sell_price' => $sell ?? 0,
                    'initial_stock' => $qty ?? 0.0,
                    'min_stock' => $minStock ?? 0.0,
                    'supplier' => $this->nullableTrim($assoc['supplier'] ?? null),
                    'status' => $status,
                    'error' => implode('; ', $rowErrors),
                ];

                fwrite($stagingHandle, json_encode($parsedRow, JSON_UNESCAPED_UNICODE)."\n");

                if (count($previewRows) < $previewLimit) {
                    $previewRows[] = $parsedRow;
                }
            }

            $batch = [];
        };

        try {
            $this->iterateRows($filePath, function (int $lineNo, array $raw) use (&$header, &$batch, $chunkSize, $flushBatch): void {
                if ($header === null) {
                    $header = array_map(static function (mixed $h): string {
                        $text = ltrim((string) $h, "\xEF\xBB\xBF");

                        return strtolower(trim($text));
                    }, $raw);

                    return;
                }

                $assoc = [];
                $allEmpty = true;
                foreach ($header as $colIdx => $key) {
                    if ($key === '') {
                        continue;
                    }

                    $value = $raw[$colIdx] ?? null;
                    if ($value !== null && trim((string) $value) !== '') {
                        $allEmpty = false;
                    }
                    $assoc[$key] = $value;
                }

                if ($allEmpty) {
                    return;
                }

                $batch[] = ['line' => $lineNo, 'assoc' => $assoc];
                if (count($batch) >= $chunkSize) {
                    $flushBatch();
                }
            });

            $flushBatch();
        } catch (\Throwable $e) {
            fclose($stagingHandle);
            $this->deleteStaging($token);

            throw $e;
        }

        fclose($stagingHandle);

        if ($header === null || $totalRows === 0) {
            $this->deleteStaging($token);

            return [
                'token' => '',
                'rows' => [],
                'errors' => ['File import kosong atau tidak memiliki baris data.'],
                'valid_count' => 0,
                'total_rows' => 0,
                'new_count' => 0,
                'update_count' => 0,
                'skip_count' => 0,
                'error_count' => 1,
            ];
        }

        return [
            'token' => $token,
            'rows' => $previewRows,
            'errors' => $errors,
            'valid_count' => $validCount,
            'total_rows' => $totalRows,
            'new_count' => $newCount,
            'update_count' => $updateCount,
            'skip_count' => $skipCount,
            'error_count' => $errorCount,
        ];
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function import(string $filePath, string $duplicateMode = 'skip', string $numberFormat = 'id'): array
    {
        $staged = $this->stagePreview($filePath, $duplicateMode, $numberFormat);
        try {
            if ($staged['error_count'] > 0) {
                throw new DomainException("Import dibatalkan karena ada error:\n".implode("\n", $staged['errors']));
            }

            return $this->importFromStaging($staged['token'], $duplicateMode);
        } finally {
            $this->deleteStaging($staged['token']);
        }
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function importFromStaging(string $token, string $duplicateMode = 'skip'): array
    {
        $stagingPath = $this->stagingPath($token);
        if ($token === '' || ! is_file($stagingPath)) {
            throw new DomainException('Data pratinjau import tidak ditemukan atau sudah kedaluwarsa. Silakan ulangi pratinjau.');
        }

        $checkHandle = fopen($stagingPath, 'rb');
        if ($checkHandle === false) {
            throw new \RuntimeException('Gagal membaca file staging import.');
        }

        try {
            $foundErrors = [];
            while (($line = fgets($checkHandle)) !== false) {
                $row = json_decode($line, true);
                if (is_array($row) && ($row['status'] ?? '') === 'error') {
                    $foundErrors[] = "Baris {$row['line']}: {$row['error']}";
                    if (count($foundErrors) >= 20) {
                        break;
                    }
                }
            }
            if ($foundErrors !== []) {
                throw new DomainException("Import dibatalkan karena ada error:\n".implode("\n", $foundErrors));
            }
        } finally {
            fclose($checkHandle);
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $supplierCache = [];

        $handle = fopen($stagingPath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Gagal membuka file staging import.');
        }

        try {
            DB::transaction(function () use ($handle, $duplicateMode, &$created, &$updated, &$skipped, &$supplierCache): void {
                $today = now()->toDateString();

                while (($line = fgets($handle)) !== false) {
                    $row = json_decode($line, true);
                    if (! is_array($row)) {
                        continue;
                    }

                    $supplierName = $row['supplier'] ?? null;
                    if ($supplierName && ! isset($supplierCache[$supplierName])) {
                        Supplier::firstOrCreate(['name' => $supplierName]);
                        $supplierCache[$supplierName] = true;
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
                            'cost_price' => (int) $row['cost_price'],
                            'sell_price' => (int) $row['sell_price'],
                            'min_stock' => (float) $row['min_stock'],
                        ]);
                        $diff = round((float) $row['initial_stock'] - (float) $item->current_stock, 3);
                        if (abs($diff) > 0.0001) {
                            $this->stockService->adjust(
                                $item,
                                $diff,
                                'saldo_awal',
                                $today,
                                null,
                                'Import Saldo Awal (Perbarui)',
                                (int) $row['cost_price'],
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
                        'cost_price' => (int) $row['cost_price'],
                        'sell_price' => (int) $row['sell_price'],
                        'min_stock' => (float) $row['min_stock'],
                        'current_stock' => 0,
                        'is_active' => true,
                    ]);

                    if ((float) $row['initial_stock'] > 0) {
                        $this->stockService->adjust(
                            $newItem,
                            (float) $row['initial_stock'],
                            'saldo_awal',
                            $today,
                            null,
                            'Import Saldo Awal',
                            (int) $row['cost_price'],
                        );
                    }
                    $created++;
                }

                ActivityLog::record(
                    'import_stok',
                    "Import stok awal selesai: {$created} baru, {$updated} diperbarui, {$skipped} dilewati.",
                );
            });
        } finally {
            fclose($handle);
            $this->deleteStaging($token);
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    public function deleteStaging(?string $token): void
    {
        if ($token === null || $token === '' || preg_match('/^[a-f0-9-]{16,64}$/i', $token) !== 1) {
            return;
        }

        $path = $this->stagingPath($token);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public static function parseNumber(mixed $val, string $format = 'id', bool $allowDecimal = true): int|float|null
    {
        if ($val === null) {
            return $allowDecimal ? 0.0 : 0;
        }

        if (is_int($val) || is_float($val)) {
            if (is_nan($val) || is_infinite($val)) {
                return null;
            }

            return $allowDecimal
                ? round((float) $val, 3)
                : (int) round((float) $val, 0, PHP_ROUND_HALF_UP);
        }

        $clean = str_replace(["\xC2\xA0", ' '], '', (string) $val);
        $clean = trim(str_ireplace('Rp', '', $clean));
        if ($clean === '') {
            return $allowDecimal ? 0.0 : 0;
        }

        if (preg_match('/^-?[\d.,]+$/', $clean) !== 1) {
            return null;
        }

        if ($format === 'intl') {
            $normalized = self::normalizeInternationalNumber($clean);
        } else {
            $normalized = self::normalizeIndonesianNumber($clean);
        }

        if ($normalized === null || ! is_numeric($normalized)) {
            return null;
        }

        return $allowDecimal
            ? round((float) $normalized, 3)
            : (int) round((float) $normalized, 0, PHP_ROUND_HALF_UP);
    }

    private static function normalizeIndonesianNumber(string $clean): ?string
    {
        $hasComma = str_contains($clean, ',');
        $hasDot = str_contains($clean, '.');

        if ($hasComma && substr_count($clean, ',') > 1) {
            return null;
        }

        if ($hasComma && $hasDot) {
            $lastDot = strrpos($clean, '.');
            $commaPos = strpos($clean, ',');
            if ($lastDot === false || $commaPos === false || $lastDot > $commaPos) {
                return null;
            }

            $intPart = substr($clean, 0, $commaPos);
            if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $intPart) !== 1) {
                return null;
            }

            return str_replace('.', '', $intPart).'.'.substr($clean, $commaPos + 1);
        }

        if ($hasComma) {
            return str_replace(',', '.', $clean);
        }

        if ($hasDot) {
            if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $clean) !== 1) {
                return null;
            }

            return str_replace('.', '', $clean);
        }

        return $clean;
    }

    private static function normalizeInternationalNumber(string $clean): ?string
    {
        $hasComma = str_contains($clean, ',');
        $hasDot = str_contains($clean, '.');

        if ($hasDot && substr_count($clean, '.') > 1) {
            return null;
        }

        if ($hasComma && $hasDot) {
            $lastComma = strrpos($clean, ',');
            $dotPos = strpos($clean, '.');
            if ($lastComma === false || $dotPos === false || $lastComma > $dotPos) {
                return null;
            }

            $intPart = substr($clean, 0, $dotPos);
            if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $intPart) !== 1) {
                return null;
            }

            return str_replace(',', '', $intPart).'.'.substr($clean, $dotPos + 1);
        }

        if ($hasComma) {
            if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $clean) !== 1) {
                return null;
            }

            return str_replace(',', '', $clean);
        }

        return $clean;
    }

    /**
     * @param  callable(int, array<int, mixed>): void  $callback
     */
    private function iterateRows(string $filePath, callable $callback): void
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (in_array($ext, ['csv', 'txt'], true)) {
            $this->iterateCsvRows($filePath, $callback);

            return;
        }

        $maxXlsxRows = (int) config('import.max_xlsx_rows', 5000);
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);

        if (method_exists($reader, 'listWorksheetInfo')) {
            $info = $reader->listWorksheetInfo($filePath);
            $totalWorksheetRows = (int) ($info[0]['totalRows'] ?? 0);
            $dataRows = max(0, $totalWorksheetRows - 1);
            if ($dataRows > $maxXlsxRows) {
                throw new DomainException(
                    'File Excel memiliki '.number_format($dataRows, 0, ',', '.').' baris, melebihi batas '
                    .number_format($maxXlsxRows, 0, ',', '.').' baris. '
                    .'Silakan simpan file sebagai CSV (.csv) di Excel lalu upload ulang.'
                );
            }
        }

        $spreadsheet = $reader->load($filePath);
        try {
            $sheet = $spreadsheet->getActiveSheet();
            $lineNo = 0;

            foreach ($sheet->getRowIterator() as $row) {
                $lineNo++;
                if ($lineNo - 1 > $maxXlsxRows) {
                    throw new DomainException(
                        'File Excel melebihi batas '.number_format($maxXlsxRows, 0, ',', '.').' baris. '
                        .'Silakan simpan file sebagai CSV (.csv) di Excel lalu upload ulang.'
                    );
                }

                $cellIterator = $row->getCellIterator();
                $cellIterator->setIterateOnlyExistingCells(false);
                $values = [];
                foreach ($cellIterator as $cell) {
                    $values[] = $cell->getValue();
                }

                $callback($lineNo, $values);
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }
    }

    /**
     * @param  callable(int, array<int, mixed>): void  $callback
     */
    private function iterateCsvRows(string $filePath, callable $callback): void
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new DomainException('Gagal membuka file CSV.');
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return;
            }

            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            rewind($handle);
            $lineNo = 0;

            while (($row = fgetcsv($handle, 0, $delimiter, escape: '')) !== false) {
                $lineNo++;
                $callback($lineNo, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function stagingDir(): string
    {
        return (string) config('import.staging_dir', storage_path('app/import-staging'));
    }

    private function stagingPath(string $token): string
    {
        return $this->stagingDir().DIRECTORY_SEPARATOR.$token.'.jsonl';
    }
}
