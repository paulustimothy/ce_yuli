<?php

namespace App\Console\Commands;

use App\Services\StockService;
use Illuminate\Console\Command;

class StockReconcileCommand extends Command
{
    protected $signature = 'stock:reconcile {--fix : Perbaiki cache stok item agar sama dengan ledger}';

    protected $description = 'Bandingkan cache stok saat ini dengan total ledger pergerakan stok';

    public function handle(StockService $stockService): int
    {
        $fix = (bool) $this->option('fix');
        if ($fix) {
            $this->warn('PERINGATAN: Jalankan stock:reconcile --fix di luar jam operasional ramai.');
        }

        $discrepancies = $stockService->reconcile($fix);

        if ($discrepancies === []) {
            $this->info('Semua stok item sesuai dengan ledger.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Kode', 'Nama', 'Cache', 'Ledger', 'Selisih'],
            array_map(fn ($r) => [$r['item_id'], $r['code'], $r['name'], $r['cached'], $r['ledger'], $r['diff']], $discrepancies),
        );

        if ($fix) {
            $this->info('Cache stok telah diperbaiki mengikuti ledger.');

            return self::SUCCESS;
        }

        $this->warn('Ditemukan '.count($discrepancies).' selisih. Jalankan dengan --fix untuk memperbaiki.');

        return self::FAILURE;
    }
}
