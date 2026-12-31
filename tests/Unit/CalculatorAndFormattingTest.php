<?php

namespace Tests\Unit;

use App\Helpers\FormatHelper;
use App\Helpers\Terbilang;
use App\Services\InvoiceCalculatorService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class CalculatorAndFormattingTest extends TestCase
{
    public function test_terbilang_handles_zero_negative_and_large_numbers(): void
    {
        $this->assertSame('Nol rupiah', Terbilang::convert(0));
        $this->assertSame('Minus lima belas ribu rupiah', Terbilang::convert(-15000));
        $this->assertSame('Sebelas rupiah', Terbilang::convert(11));
        $this->assertSame('Sembilan belas rupiah', Terbilang::convert(19));
        $this->assertSame('Seratus rupiah', Terbilang::convert(100));
        $this->assertSame('Seratus satu ribu seratus rupiah', Terbilang::convert(101100));
        $this->assertSame('Satu miliar dua ratus juta rupiah', Terbilang::convert(1200000000));
        $this->assertSame('Satu triliun rupiah', Terbilang::convert(1000000000000));
    }

    public function test_format_helper_outputs_indonesian_currency_dates_and_quantities(): void
    {
        $this->assertSame('Rp 0', FormatHelper::rupiah(0));
        $this->assertSame('Rp 6.700.000', FormatHelper::rupiah(6700000));
        $this->assertSame('1.250', FormatHelper::number(1250.4));
        $this->assertSame('1.251', FormatHelper::number(1250.5));
        $this->assertSame('-', FormatHelper::dateIndonesian(null));
        $this->assertSame('14 Desember 2026', FormatHelper::dateIndonesian('2026-12-14'));
        $this->assertSame('1 Januari 2027', FormatHelper::dateIndonesian(Carbon::parse('2027-01-01')));
        $this->assertSame('10', FormatHelper::qty(10));
        $this->assertSame('3', FormatHelper::qty('2.500'));
        $this->assertSame('0', FormatHelper::qty(0.125));
        $this->assertSame('1.250', FormatHelper::qty(1250));
    }

    public function test_calculator_caps_discounts_and_rounds_fractional_lines_half_up(): void
    {
        $calc = new InvoiceCalculatorService;

        // 1.5 * 333 = 499.5 -> 500 (half-up)
        $this->assertSame(500, $calc->calculateLine(1.5, 333));
        // 0.333 * 1000 = 333
        $this->assertSame(333, $calc->calculateLine(0.333, 1000));

        // Nominal discount larger than subtotal is capped at subtotal
        $overNominal = $calc->calculateTotals(
            [['quantity' => 1, 'unit_price' => 100000]],
            'nominal',
            250000,
            true,
            11.0,
        );
        $this->assertSame(100000, $overNominal['discount_amount']);
        $this->assertSame(0, $overNominal['dpp']);
        $this->assertSame(0, $overNominal['ppn_amount']);
        $this->assertSame(0, $overNominal['total']);

        // Percent discount > 100 is capped at 100%
        $overPercent = $calc->calculateTotals(
            [['quantity' => 2, 'unit_price' => 50000]],
            'percent',
            150,
            true,
            11.0,
        );
        $this->assertSame(100000, $overPercent['discount_amount']);
        $this->assertSame(0, $overPercent['total']);

        // Empty items
        $empty = $calc->calculateTotals([]);
        $this->assertSame(0, $empty['sub_total']);
        $this->assertSame(0, $empty['total']);
    }
}
