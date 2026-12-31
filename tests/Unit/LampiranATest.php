<?php

namespace Tests\Unit;

use App\Helpers\FormatHelper;
use App\Helpers\Terbilang;
use App\Services\InvoiceCalculatorService;
use PHPUnit\Framework\TestCase;

class LampiranATest extends TestCase
{
    public function test_lampiran_a_case_1_ppn_and_terbilang_and_stamp_duty(): void
    {
        $calc = new InvoiceCalculatorService;
        $res = $calc->calculateTotals([['quantity' => 1, 'unit_price' => 6700000]], 'nominal', 0, true, 11.0);

        $this->assertSame(6700000, $res['sub_total']);
        $this->assertSame(737000, $res['ppn_amount']);
        $this->assertSame(7437000, $res['total']);
        $this->assertSame('Tujuh juta empat ratus tiga puluh tujuh ribu rupiah', Terbilang::convert($res['total']));
        $this->assertTrue($res['total'] > 5000000);
    }

    public function test_lampiran_a_case_2_ppn_off(): void
    {
        $calc = new InvoiceCalculatorService;
        $res = $calc->calculateTotals([['quantity' => 1, 'unit_price' => 9400000]], 'nominal', 0, false, 11.0);

        $this->assertSame(9400000, $res['total']);
        $this->assertSame(0, $res['ppn_amount']);
        $this->assertSame('Sembilan juta empat ratus ribu rupiah', Terbilang::convert($res['total']));
        $this->assertTrue($res['total'] > 5000000);
    }

    public function test_lampiran_a_case_3_percent_discount_and_no_stamp_duty(): void
    {
        $calc = new InvoiceCalculatorService;
        $res = $calc->calculateTotals([['quantity' => 2, 'unit_price' => 1250000]], 'percent', 10, true, 11.0);

        $this->assertSame(2500000, $res['sub_total']);
        $this->assertSame(250000, $res['discount_amount']);
        $this->assertSame(2250000, $res['dpp']);
        $this->assertSame(247500, $res['ppn_amount']);
        $this->assertSame(2497500, $res['total']);
        $this->assertSame('Dua juta empat ratus sembilan puluh tujuh ribu lima ratus rupiah', Terbilang::convert($res['total']));
        $this->assertFalse($res['total'] > 5000000);
    }

    public function test_lampiran_a_case_4_half_up_rounding(): void
    {
        $calc = new InvoiceCalculatorService;
        $res = $calc->calculateTotals([['quantity' => 1, 'unit_price' => 15555]], 'nominal', 0, true, 11.0);

        $this->assertSame(1711, $res['ppn_amount']);
        $this->assertSame(17266, $res['total']);
    }

    public function test_lampiran_a_case_5_terbilang_edge_cases(): void
    {
        $this->assertSame('Seribu rupiah', Terbilang::convert(1000));
        $this->assertSame('Sebelas ribu rupiah', Terbilang::convert(11000));
        $this->assertSame('Seratus ribu rupiah', Terbilang::convert(100000));
        $this->assertSame('Satu juta seratus ribu rupiah', Terbilang::convert(1100000));
    }

    public function test_quantity_formatting_rounds_to_integer(): void
    {
        $this->assertSame('3', FormatHelper::qty(2.500));
        $this->assertSame('1', FormatHelper::qty(1.000));
        $this->assertSame('2', FormatHelper::qty(2.125));
    }
}
