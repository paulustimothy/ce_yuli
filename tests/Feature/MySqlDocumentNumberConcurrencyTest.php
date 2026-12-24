<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DocumentCounter;
use App\Models\Invoice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('mysql')]
class MySqlDocumentNumberConcurrencyTest extends TestCase
{
    public function test_six_concurrent_new_year_processes_produce_unique_sequential_numbers_without_deadlock(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Test konkurensi hanya dijalankan pada koneksi MySQL.');
        }

        $testYear = 2099;
        $database = (string) config('database.connections.mysql.database');
        DocumentCounter::where('type', 'invoice')->where('year', $testYear)->delete();

        try {
            $startAt = microtime(true) + 0.8;
            $workerScript = base_path('tests/Support/concurrent_worker.php');
            $procs = [];
            $pipes = [];

            for ($i = 0; $i < 6; $i++) {
                $cmd = sprintf(
                    'DB_CONNECTION=mysql DB_DATABASE=%s %s %s gen_number %d %.6F',
                    escapeshellarg($database),
                    escapeshellarg(PHP_BINARY),
                    escapeshellarg($workerScript),
                    $testYear,
                    $startAt,
                );
                $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
                $this->assertIsResource($procs[$i]);
            }

            $numbers = [];
            $errors = [];

            foreach ($procs as $i => $proc) {
                $stdout = trim((string) stream_get_contents($pipes[$i][1]));
                $stderr = trim((string) stream_get_contents($pipes[$i][2]));
                fclose($pipes[$i][1]);
                fclose($pipes[$i][2]);
                proc_close($proc);

                $decoded = json_decode($stdout, true);
                if (! empty($decoded['ok'])) {
                    $numbers[] = $decoded['number'];
                } else {
                    $errors[] = $stdout.' '.$stderr;
                }
            }

            $this->assertSame([], $errors, 'Ditemukan error/deadlock: '.implode(' | ', $errors));
            sort($numbers);
            $this->assertSame(['00001', '00002', '00003', '00004', '00005', '00006'], $numbers);
        } finally {
            DocumentCounter::where('type', 'invoice')->where('year', $testYear)->delete();
        }
    }

    public function test_mysql_rejects_duplicate_doc_year_and_number_insert(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Test constraint MySQL hanya dijalankan pada koneksi MySQL.');
        }

        $customerId = Customer::value('id');
        if (! $customerId) {
            $this->markTestSkipped('Data customer belum tersedia.');
        }

        DB::beginTransaction();
        try {
            $uniqueNo = 'TEST-DUP-'.uniqid();
            Invoice::create([
                'number' => $uniqueNo,
                'doc_year' => 2098,
                'date' => '2098-01-15',
                'customer_id' => $customerId,
                'customer_name' => 'Test Duplicate MySQL',
                'status' => 'terbit',
            ]);

            $this->expectException(QueryException::class);
            Invoice::create([
                'number' => $uniqueNo,
                'doc_year' => 2098,
                'date' => '2098-02-15',
                'customer_id' => $customerId,
                'customer_name' => 'Test Duplicate MySQL',
                'status' => 'terbit',
            ]);
        } finally {
            DB::rollBack();
        }
    }
}
