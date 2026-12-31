<?php

namespace App\Filament\Widgets;

use App\Helpers\FormatHelper;
use App\Support\DashboardCache;
use Carbon\CarbonPeriod;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

class SalesAndPaymentsChartWidget extends ChartWidget
{
    protected static ?int $sort = 2;

    protected static ?bool $isLazyLoaded = false;

    protected ?string $heading = 'Tren Penjualan & Pembayaran';

    protected ?string $maxHeight = '280px';

    public ?string $filter = '6_months';

    private int $periodSalesTotal = 0;

    private int $periodPaymentsTotal = 0;

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getFilters(): ?array
    {
        return [
            '7_days' => '7 Hari Terakhir',
            '30_days' => '30 Hari Terakhir',
            '6_months' => '6 Bulan Terakhir',
        ];
    }

    public function getDescription(): ?string
    {
        $this->getCachedData();

        return 'Penjualan '.FormatHelper::rupiah($this->periodSalesTotal)
            .' · Pembayaran '.FormatHelper::rupiah($this->periodPaymentsTotal);
    }

    protected function getData(): array
    {
        $filter = match ($this->filter) {
            '7_days', '30_days', '6_months' => $this->filter,
            default => '6_months',
        };

        $cached = DashboardCache::remember("dashboard.sales_chart.{$filter}", function () use ($filter): array {
            $isMonthly = $filter === '6_months';
            $start = match ($filter) {
                '7_days' => today()->subDays(6),
                '30_days' => today()->subDays(29),
                default => today()->startOfMonth()->subMonths(5),
            };
            $end = today();
            $startStr = $start->toDateString();
            $endNextStr = $end->copy()->addDay()->toDateString();

            $buckets = [];
            $labels = [];

            if ($isMonthly) {
                foreach (CarbonPeriod::create($start, '1 month', $end->copy()->startOfMonth()) as $month) {
                    $key = $month->format('Y-m');
                    $buckets[$key] = ['sales' => 0, 'payments' => 0];
                    $labels[] = $month->translatedFormat('M Y');
                }
            } else {
                foreach (CarbonPeriod::create($start, $end) as $day) {
                    $key = $day->toDateString();
                    $buckets[$key] = ['sales' => 0, 'payments' => 0];
                    $labels[] = $day->format('d/m');
                }
            }

            $isSqlite = DB::getDriverName() === 'sqlite';
            $invBucketExpr = $isMonthly
                ? ($isSqlite ? 'substr(date, 1, 7)' : "DATE_FORMAT(date, '%Y-%m')")
                : ($isSqlite ? 'substr(date, 1, 10)' : 'date');
            $payBucketExpr = $isMonthly
                ? ($isSqlite ? 'substr(payment_date, 1, 7)' : "DATE_FORMAT(payment_date, '%Y-%m')")
                : ($isSqlite ? 'substr(payment_date, 1, 10)' : 'payment_date');

            $invoiceTotals = DB::table('invoices')
                ->where('status', 'terbit')
                ->where('date', '>=', $startStr)
                ->where('date', '<', $endNextStr)
                ->selectRaw("{$invBucketExpr} as bucket, COALESCE(SUM(total), 0) as total_sum")
                ->groupByRaw($invBucketExpr)
                ->pluck('total_sum', 'bucket');

            foreach ($invoiceTotals as $key => $sum) {
                $bucketKey = (string) $key;
                if (array_key_exists($bucketKey, $buckets)) {
                    $buckets[$bucketKey]['sales'] = (int) $sum;
                }
            }

            $paymentTotals = DB::table('payments')
                ->where('is_void', false)
                ->where('payment_date', '>=', $startStr)
                ->where('payment_date', '<', $endNextStr)
                ->selectRaw("{$payBucketExpr} as bucket, COALESCE(SUM(amount), 0) as total_sum")
                ->groupByRaw($payBucketExpr)
                ->pluck('total_sum', 'bucket');

            foreach ($paymentTotals as $key => $sum) {
                $bucketKey = (string) $key;
                if (array_key_exists($bucketKey, $buckets)) {
                    $buckets[$bucketKey]['payments'] = (int) $sum;
                }
            }

            $salesSeries = array_column($buckets, 'sales');
            $paymentsSeries = array_column($buckets, 'payments');

            return [
                'sales_series' => $salesSeries,
                'payments_series' => $paymentsSeries,
                'labels' => $labels,
                'sales_total' => array_sum($salesSeries),
                'payments_total' => array_sum($paymentsSeries),
            ];
        });

        $this->periodSalesTotal = $cached['sales_total'];
        $this->periodPaymentsTotal = $cached['payments_total'];

        return [
            'datasets' => [
                [
                    'label' => 'Penjualan',
                    'data' => $cached['sales_series'],
                    'backgroundColor' => 'rgba(245, 158, 11, 0.85)',
                    'borderColor' => '#d97706',
                    'borderWidth' => 1,
                    'borderRadius' => 6,
                ],
                [
                    'label' => 'Pembayaran Masuk',
                    'data' => $cached['payments_series'],
                    'backgroundColor' => 'rgba(16, 185, 129, 0.85)',
                    'borderColor' => '#059669',
                    'borderWidth' => 1,
                    'borderRadius' => 6,
                ],
            ],
            'labels' => $cached['labels'],
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                plugins: {
                    legend: {
                        position: 'bottom',
                    },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => `${ctx.dataset.label}: Rp ${Number(ctx.parsed.y || 0).toLocaleString('id-ID')}`,
                        },
                    },
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: (value) => {
                                const num = Number(value);
                                if (num >= 1000000) return 'Rp ' + (num / 1000000).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' jt';
                                if (num >= 1000) return 'Rp ' + (num / 1000).toLocaleString('id-ID', { maximumFractionDigits: 0 }) + ' rb';
                                return 'Rp ' + num.toLocaleString('id-ID');
                            },
                        },
                    },
                },
            }
        JS);
    }
}
