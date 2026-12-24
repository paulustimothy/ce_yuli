<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Setting;
use App\Services\DocumentTransitionService;
use App\Services\ReportService;
use App\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class ReportAllocationAndExportTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::current();
        $this->customer = Customer::create(['name' => 'PT. LAPORAN TEST']);
    }

    public function test_allocate_line_discounts_uses_largest_remainder_for_four_ones_and_hundreds_of_random_cases(): void
    {
        $method = new ReflectionMethod(ReportService::class, 'allocateLineDiscounts');
        $method->setAccessible(true);
        $service = app(ReportService::class);

        // Kasus wajib: ([1,1,1,1], total 4, diskon 2) -> jumlah tepat 2
        $fourOnes = collect([1, 1, 1, 1])->map(fn (int $s) => new InvoiceItem(['sub_total' => $s]));
        $alloc = $method->invoke($service, $fourOnes, 4, 2);
        $this->assertSame(2, array_sum($alloc));
        foreach ($alloc as $idx => $d) {
            $this->assertGreaterThanOrEqual(0, $d);
            $this->assertLessThanOrEqual(1, $d, "Index {$idx} melebihi sub_total");
        }

        // Kasus acak ratusan iterasi
        mt_srand(20261218);
        for ($case = 0; $case < 300; $case++) {
            $lineCount = mt_rand(1, 15);
            $subTotals = [];
            for ($i = 0; $i < $lineCount; $i++) {
                $subTotals[] = mt_rand(0, 500000);
            }
            $total = array_sum($subTotals);
            $discount = $total > 0 ? mt_rand(0, $total) : 0;

            $lines = collect($subTotals)->map(fn (int $s) => new InvoiceItem(['sub_total' => $s]));
            $result = $method->invoke($service, $lines, $total, $discount);

            $this->assertCount($lineCount, $result);
            $this->assertSame($discount, array_sum($result), "Mismatch total diskon pada kasus #{$case}");
            foreach ($result as $idx => $lineDiscount) {
                $this->assertGreaterThanOrEqual(0, $lineDiscount);
                $this->assertLessThanOrEqual($subTotals[$idx], $lineDiscount);
            }
        }
    }

    public function test_profit_per_item_equals_profit_per_invoice_to_exact_rupiah_with_complex_discounts(): void
    {
        $items = [];
        for ($i = 1; $i <= 5; $i++) {
            $item = Item::create([
                'code' => "RPT-{$i}",
                'name' => "Barang Laporan {$i}",
                'unit' => 'PCS',
                'cost_price' => 700 + ($i * 111),
                'sell_price' => 1000 + ($i * 17),
                'current_stock' => 0,
            ]);
            app(StockService::class)->adjust($item, 50, 'saldo_awal', today()->toDateString());
            $items[] = $item;
        }

        $transitions = app(DocumentTransitionService::class);

        $inv1 = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'cash',
            'discount_type' => 'nominal',
            'discount_value' => 2,
            'ppn_active' => false,
            'status' => 'draft',
        ]);
        foreach (array_slice($items, 0, 4) as $item) {
            $inv1->items()->create([
                'item_id' => $item->id,
                'item_code' => $item->code,
                'item_name' => $item->name,
                'unit' => $item->unit,
                'quantity' => 1,
                'unit_price' => 1,
            ]);
        }
        $transitions->issueInvoice($inv1);

        $inv2 = Invoice::create([
            'date' => today()->toDateString(),
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'payment_type' => 'credit',
            'due_date' => today()->addDays(14)->toDateString(),
            'discount_type' => 'percent',
            'discount_value' => 13,
            'ppn_active' => true,
            'ppn_rate' => 11,
            'status' => 'draft',
        ]);
        foreach ($items as $idx => $item) {
            $inv2->items()->create([
                'item_id' => $item->id,
                'item_code' => $item->code,
                'item_name' => $item->name,
                'unit' => $item->unit,
                'quantity' => 1.5 + ($idx * 0.25),
                'unit_price' => $item->sell_price,
            ]);
        }
        $transitions->issueInvoice($inv2);

        $profit = app(ReportService::class)->profitReport(today()->toDateString(), today()->toDateString());
        $this->assertSame($profit['total_revenue'], collect($profit['item_rows'])->sum('revenue'));
        $this->assertSame($profit['total_hpp'], collect($profit['item_rows'])->sum('hpp'));
        $this->assertSame($profit['total_profit'], collect($profit['item_rows'])->sum('profit'));

        $pagedItems = app(ReportService::class)->paginate('profit_item', today()->toDateString(), today()->toDateString(), false, null, null, null, 1, 50);
        $this->assertSame($profit['total_profit'], collect($pagedItems->items())->sum('profit'));
    }

    public function test_allocate_line_discounts_handles_large_values_without_bcmath(): void
    {
        $method = new ReflectionMethod(ReportService::class, 'allocateLineDiscounts');
        $service = app(ReportService::class);

        $lines = collect([6_000_000_000, 4_000_000_000])->map(fn (int $s) => new InvoiceItem(['sub_total' => $s]));
        $alloc = $method->invoke($service, $lines, 10_000_000_000, 4_000_000_000);
        $this->assertSame([2_400_000_000, 1_600_000_000], $alloc);

        $oddLines = collect([3_333_333_333, 3_333_333_333, 3_333_333_334])->map(fn (int $s) => new InvoiceItem(['sub_total' => $s]));
        $oddAlloc = $method->invoke($service, $oddLines, 10_000_000_000, 4_000_000_001);
        $this->assertSame(4_000_000_001, array_sum($oddAlloc));
        foreach ($oddAlloc as $idx => $amount) {
            $this->assertGreaterThanOrEqual(0, $amount);
            $this->assertLessThanOrEqual($oddLines[$idx]->sub_total, $amount);
        }

        // Near PHP_INT_MAX scale without overflowing
        $hugeA = 3_000_000_000_000_000;
        $hugeB = 2_000_000_000_000_001;
        $hugeLines = collect([$hugeA, $hugeB])->map(fn (int $s) => new InvoiceItem(['sub_total' => $s]));
        $hugeDiscount = 2_500_000_000_000_001;
        $hugeAlloc = $method->invoke($service, $hugeLines, $hugeA + $hugeB, $hugeDiscount);
        $this->assertSame($hugeDiscount, array_sum($hugeAlloc));
    }

    public function test_report_export_excel_rejects_when_rows_exceed_limit(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            Item::create(['code' => "EXP-{$i}", 'name' => "Item {$i}", 'unit' => 'PCS', 'is_active' => true]);
        }

        $service = new class extends ReportService
        {
            protected function maxExcelRows(): int
            {
                return 2;
            }
        };

        $out = storage_path('app/test_report_limit.xlsx');
        @unlink($out);

        try {
            $service->exportExcel('stock', today()->toDateString(), today()->toDateString(), false, $out);
            $this->fail('Seharusnya menolak ekspor laporan yang melebihi batas baris.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('persempit periode', strtolower($e->getMessage()));
            $this->assertFileDoesNotExist($out);
        }
    }
}
