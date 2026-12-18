<?php

namespace App\Helpers;

use Carbon\Carbon;
use Carbon\CarbonInterface;

class FormatHelper
{
    private const MONTHS = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public static function rupiah(int|float $amount): string
    {
        return 'Rp '.self::number($amount);
    }

    public static function number(int|float $amount): string
    {
        return number_format((int) round($amount, 0, PHP_ROUND_HALF_UP), 0, ',', '.');
    }

    public static function qty(float|int|string $qty): string
    {
        $formatted = number_format((float) $qty, 3, ',', '.');

        return str_contains($formatted, ',')
            ? rtrim(rtrim($formatted, '0'), ',')
            : $formatted;
    }

    public static function dateIndonesian(CarbonInterface|string|null $date): string
    {
        if (! $date) {
            return '-';
        }

        $carbon = $date instanceof CarbonInterface ? $date : Carbon::parse($date);

        return $carbon->day.' '.self::MONTHS[$carbon->month].' '.$carbon->year;
    }
}
