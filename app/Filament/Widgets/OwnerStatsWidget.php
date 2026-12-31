<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ItemResource;
use App\Helpers\FormatHelper;
use App\Services\BackupService;
use App\Support\DashboardCache;
use Carbon\CarbonPeriod;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class OwnerStatsWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected static ?bool $isLazyLoaded = false;

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected function getStats(): array
    {
        $metrics = DashboardCache::remember('dashboard.owner_stats', function (): array {
            $monthStart = now()->startOfMonth()->toDateString();
            $monthEndNext = now()->endOfMonth()->addDay()->toDateString();
            $todayStr = today()->toDateString();
            $tomorrowStr = today()->addDay()->toDateString();
            $weekStart = today()->subDays(6)->toDateString();

            $salesAgg = DB::table('invoices')
                ->where('status', 'terbit')
                ->where('date', '>=', $monthStart)
                ->where('date', '<', $monthEndNext)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total), 0) as total_sum')
                ->first();

            $paymentsAgg = DB::table('payments')
                ->where('is_void', false)
                ->where('payment_date', '>=', $monthStart)
                ->where('payment_date', '<', $monthEndNext)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total_sum')
                ->first();

            $unpaidAgg = DB::table('invoices')
                ->where('status', 'terbit')
                ->whereIn('payment_status', ['belum_lunas', 'sebagian'])
                ->selectRaw(
                    'COUNT(*) as cnt, COALESCE(SUM(total - paid_amount), 0) as sisa, '
                    ."COALESCE(SUM(CASE WHEN payment_type = 'credit' AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_cnt",
                    [$todayStr],
                )
                ->first();

            $itemAgg = DB::table('items')
                ->where('is_active', true)
                ->selectRaw('COUNT(*) as active_cnt, COALESCE(SUM(CASE WHEN min_stock > 0 AND current_stock <= min_stock THEN 1 ELSE 0 END), 0) as low_cnt')
                ->first();

            $isSqlite = DB::getDriverName() === 'sqlite';
            $invDayExpr = $isSqlite ? 'substr(date, 1, 10)' : 'date';
            $payDayExpr = $isSqlite ? 'substr(payment_date, 1, 10)' : 'payment_date';

            $dailySalesRows = DB::table('invoices')
                ->where('status', 'terbit')
                ->where('date', '>=', $weekStart)
                ->where('date', '<', $tomorrowStr)
                ->selectRaw("{$invDayExpr} as day_key, COALESCE(SUM(total), 0) as total_sum")
                ->groupByRaw($invDayExpr)
                ->pluck('total_sum', 'day_key')
                ->all();

            $dailyPaymentRows = DB::table('payments')
                ->where('is_void', false)
                ->where('payment_date', '>=', $weekStart)
                ->where('payment_date', '<', $tomorrowStr)
                ->selectRaw("{$payDayExpr} as day_key, COALESCE(SUM(amount), 0) as total_sum")
                ->groupByRaw($payDayExpr)
                ->pluck('total_sum', 'day_key')
                ->all();

            return [
                'sales_month' => (int) ($salesAgg->total_sum ?? 0),
                'sales_count' => (int) ($salesAgg->cnt ?? 0),
                'payments_month' => (int) ($paymentsAgg->total_sum ?? 0),
                'payments_count' => (int) ($paymentsAgg->cnt ?? 0),
                'receivables' => (int) ($unpaidAgg->sisa ?? 0),
                'unpaid_count' => (int) ($unpaidAgg->cnt ?? 0),
                'overdue_count' => (int) ($unpaidAgg->overdue_cnt ?? 0),
                'low_stock_count' => (int) ($itemAgg->low_cnt ?? 0),
                'active_item_count' => (int) ($itemAgg->active_cnt ?? 0),
                'daily_sales' => $this->mapSevenDays($dailySalesRows),
                'daily_payments' => $this->mapSevenDays($dailyPaymentRows),
            ];
        });

        $backupStatus = app(BackupService::class)->statusSummary();
        $backupFailed = $backupStatus['status'] === 'failed';
        $stockDescription = $backupFailed
            ? 'PERINGATAN: Backup terakhir gagal!'
            : "Dari {$metrics['active_item_count']} item aktif";

        return [
            Stat::make('Penjualan Bulan Ini', FormatHelper::rupiah($metrics['sales_month']))
                ->description($metrics['sales_count'].' faktur terbit · '.now()->translatedFormat('F Y'))
                ->chart($metrics['daily_sales'])
                ->color('success')
                ->url(InvoiceResource::getUrl('index')),
            Stat::make('Pembayaran Masuk', FormatHelper::rupiah($metrics['payments_month']))
                ->description($metrics['payments_count'].' transaksi · '.now()->translatedFormat('F Y'))
                ->chart($metrics['daily_payments'])
                ->color('info')
                ->url(InvoiceResource::getUrl('index')),
            Stat::make('Total Piutang', FormatHelper::rupiah($metrics['receivables']))
                ->description($metrics['overdue_count'] > 0
                    ? "{$metrics['overdue_count']} faktur lewat jatuh tempo"
                    : "{$metrics['unpaid_count']} faktur belum lunas")
                ->color($metrics['overdue_count'] > 0 ? 'danger' : 'warning')
                ->url(InvoiceResource::getUrl('index')),
            Stat::make('Item Stok Menipis', (string) $metrics['low_stock_count'])
                ->description($stockDescription)
                ->color($metrics['low_stock_count'] > 0 || $backupFailed ? 'danger' : 'success')
                ->url(ItemResource::getUrl('index')),
        ];
    }

    /**
     * @param  array<string, int|float|string>  $grouped
     * @return array<int, int>
     */
    private function mapSevenDays(array $grouped): array
    {
        $totals = [];
        foreach (CarbonPeriod::create(today()->subDays(6), today()) as $date) {
            $key = $date->toDateString();
            $totals[] = (int) ($grouped[$key] ?? 0);
        }

        return $totals;
    }
}
