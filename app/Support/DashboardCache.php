<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardCache
{
    private const TTL_SECONDS = 60;

    private const KEYS = [
        'nav.items_low_stock',
        'nav.invoices_unpaid',
        'nav.invoices_overdue',
        'dashboard.owner_stats',
        'dashboard.sales_chart.7_days',
        'dashboard.sales_chart.30_days',
        'dashboard.sales_chart.6_months',
        'dashboard.invoice_payment_chart.month',
        'dashboard.invoice_payment_chart.all',
    ];

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function remember(string $key, callable $callback): mixed
    {
        return Cache::remember(self::scopedKey($key), self::TTL_SECONDS, $callback);
    }

    public static function forget(): void
    {
        foreach (self::KEYS as $key) {
            Cache::forget(self::scopedKey($key));
            Cache::forget(self::scopedKey($key, -1));
        }
    }

    private static function scopedKey(string $key, int $dayOffset = 0): string
    {
        $conn = DB::getDefaultConnection();
        $db = (string) config("database.connections.{$conn}.database", '');
        $day = now()->addDays($dayOffset)->toDateString();

        return 'app_cache:'.md5("{$conn}|{$db}|{$day}|{$key}");
    }
}
