<?php

namespace App\Filament\Widgets;

use App\Models\Invoice;
use App\Support\DashboardCache;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class InvoicePaymentBreakdownChartWidget extends ChartWidget
{
    protected static ?int $sort = 3;

    protected static ?bool $isLazyLoaded = false;

    public static function canView(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected ?string $heading = 'Status Pembayaran Faktur';

    protected ?string $maxHeight = '280px';

    protected ?string $emptyStateHeading = 'Belum ada faktur terbit';

    protected ?string $emptyStateDescription = 'Grafik akan muncul setelah ada faktur yang diterbitkan.';

    public ?string $filter = 'all';

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getFilters(): ?array
    {
        return [
            'month' => 'Bulan Ini',
            'all' => 'Semua Faktur Terbit',
        ];
    }

    public function getDescription(): ?string
    {
        return $this->filter === 'month'
            ? 'Proporsi nilai faktur terbit bulan '.now()->translatedFormat('F Y')
            : 'Proporsi nilai seluruh faktur terbit';
    }

    protected function getData(): array
    {
        $filter = $this->filter === 'month' ? 'month' : 'all';

        return DashboardCache::remember("dashboard.invoice_payment_chart.{$filter}", function () use ($filter): array {
            $query = Invoice::where('status', 'terbit');

            if ($filter === 'month') {
                $query->where('date', '>=', now()->startOfMonth()->toDateString())
                    ->where('date', '<', now()->endOfMonth()->addDay()->toDateString());
            }

            $rows = $query
                ->selectRaw('payment_status, COUNT(*) as qty, COALESCE(SUM(total), 0) as amount')
                ->groupBy('payment_status')
                ->get()
                ->keyBy('payment_status');

            $totalInvoices = (int) $rows->sum('qty');
            if ($totalInvoices === 0) {
                return [];
            }

            $statuses = [
                'lunas' => ['label' => 'Lunas', 'color' => '#10b981'],
                'sebagian' => ['label' => 'Sebagian', 'color' => '#f59e0b'],
                'belum_lunas' => ['label' => 'Belum Lunas', 'color' => '#ef4444'],
            ];

            $labels = [];
            $data = [];
            $colors = [];

            foreach ($statuses as $key => $meta) {
                $qty = (int) ($rows[$key]->qty ?? 0);
                $amount = (int) ($rows[$key]->amount ?? 0);
                $labels[] = "{$meta['label']} ({$qty})";
                $data[] = $amount;
                $colors[] = $meta['color'];
            }

            return [
                'datasets' => [
                    [
                        'data' => $data,
                        'backgroundColor' => $colors,
                        'borderWidth' => 0,
                        'hoverOffset' => 6,
                    ],
                ],
                'labels' => $labels,
            ];
        });
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                cutout: '65%',
                plugins: {
                    legend: {
                        position: 'bottom',
                    },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => `${ctx.label}: Rp ${Number(ctx.parsed || 0).toLocaleString('id-ID')}`,
                        },
                    },
                },
            }
        JS);
    }
}
