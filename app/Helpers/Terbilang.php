<?php

namespace App\Helpers;

class Terbilang
{
    private const WORDS = [
        '', 'satu', 'dua', 'tiga', 'empat', 'lima',
        'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas',
    ];

    public static function convert(int $number): string
    {
        if ($number < 0) {
            return 'Minus '.strtolower(self::spell(abs($number))).' rupiah';
        }

        if ($number === 0) {
            return 'Nol rupiah';
        }

        return ucfirst(trim(self::spell($number))).' rupiah';
    }

    private static function spell(int $number): string
    {
        return match (true) {
            $number < 12 => self::WORDS[$number],
            $number < 20 => self::spell($number - 10).' belas',
            $number < 100 => self::spell(intdiv($number, 10)).' puluh'.($number % 10 ? ' '.self::spell($number % 10) : ''),
            $number < 200 => 'seratus'.($number % 100 ? ' '.self::spell($number % 100) : ''),
            $number < 1000 => self::spell(intdiv($number, 100)).' ratus'.($number % 100 ? ' '.self::spell($number % 100) : ''),
            $number < 2000 => 'seribu'.($number % 1000 ? ' '.self::spell($number % 1000) : ''),
            $number < 1000000 => self::spell(intdiv($number, 1000)).' ribu'.($number % 1000 ? ' '.self::spell($number % 1000) : ''),
            $number < 1000000000 => self::spell(intdiv($number, 1000000)).' juta'.($number % 1000000 ? ' '.self::spell($number % 1000000) : ''),
            $number < 1000000000000 => self::spell(intdiv($number, 1000000000)).' miliar'.($number % 1000000000 ? ' '.self::spell($number % 1000000000) : ''),
            default => self::spell(intdiv($number, 1000000000000)).' triliun'.($number % 1000000000000 ? ' '.self::spell($number % 1000000000000) : ''),
        };
    }
}
