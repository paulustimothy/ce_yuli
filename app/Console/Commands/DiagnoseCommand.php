<?php

namespace App\Console\Commands;

use App\Services\ServerDiagnosticsService;
use Illuminate\Console\Command;

class DiagnoseCommand extends Command
{
    protected $signature = 'app:diagnose';

    protected $description = 'Jalankan pemeriksaan diagnostik server untuk kesiapan hosting';

    public function handle(ServerDiagnosticsService $diagnostics): int
    {
        $results = $diagnostics->runAll();
        $hasFailure = false;

        $rows = [];
        foreach ($results as $item) {
            if ($item['status'] === 'fail') {
                $hasFailure = true;
            }

            $statusLabel = match ($item['status']) {
                'ok' => 'OK',
                'warning' => 'PERINGATAN',
                'fail' => 'GAGAL',
                'unknown' => 'TIDAK DAPAT DICEK',
                default => 'INFO',
            };

            $rows[] = [$item['group'], $item['label'], $statusLabel, $item['value'], $item['detail']];
        }

        $this->table(['Kategori', 'Pemeriksaan', 'Status', 'Nilai', 'Keterangan'], $rows);

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}
