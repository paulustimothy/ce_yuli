<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private array $tables = ['invoices', 'delivery_notes', 'quotations', 'stock_ins'];

    public function up(): void
    {
        $yearExpr = DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', date) AS INTEGER)"
            : 'YEAR(date)';

        // Cek seluruh tabel sebelum DDL agar migrasi berhenti bersih tanpa perubahan parsial.
        foreach ($this->tables as $table) {
            $duplicate = DB::table($table)
                ->selectRaw("{$yearExpr} as conflict_year, number, COUNT(*) as duplicate_count")
                ->whereNotNull('number')
                ->groupByRaw("{$yearExpr}, number")
                ->havingRaw('COUNT(*) > 1')
                ->first();

            if ($duplicate !== null) {
                throw new RuntimeException(
                    "Migrasi dibatalkan: nomor dokumen ganda pada tabel {$table} "
                    ."(tahun {$duplicate->conflict_year}, nomor '{$duplicate->number}', {$duplicate->duplicate_count} baris). "
                    .'Rapikan nomor ganda terlebih dahulu sebelum menjalankan migrasi.'
                );
            }
        }

        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $tableBlueprint): void {
                $tableBlueprint->unsignedSmallInteger('doc_year')->default(0)->after('number');
            });

            DB::statement("UPDATE {$table} SET doc_year = {$yearExpr} WHERE date IS NOT NULL");

            Schema::table($table, function (Blueprint $tableBlueprint): void {
                $tableBlueprint->unique(['doc_year', 'number']);
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->tables) as $table) {
            Schema::table($table, function (Blueprint $tableBlueprint): void {
                $tableBlueprint->dropUnique(['doc_year', 'number']);
                $tableBlueprint->dropColumn('doc_year');
            });
        }
    }
};
