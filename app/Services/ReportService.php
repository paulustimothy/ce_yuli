<?php

namespace App\Services;

use App\Helpers\FormatHelper;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\StockIn;
use Carbon\Carbon;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class ReportService
{
    public const EXCEL_MAX_ROWS = 50000;

    public function stockReport(bool $onlyLowStock = false): array
    {
        $query = Item::where('is_active', true)->orderBy('code');
        if ($onlyLowStock) {
            $query->lowStock();
        }

        $rows = [];
        $totalValue = 0;

        foreach ($query->cursor() as $item) {
            $value = (int) round($item->current_stock * $item->cost_price, 0, PHP_ROUND_HALF_UP);
            $totalValue += $value;
            $rows[] = [
                'code' => $item->code,
                'name' => $item->name,
                'unit' => $item->unit,
                'stock' => $item->current_stock,
                'min_stock' => $item->min_stock,
                'cost_price' => $item->cost_price,
                'inventory_value' => $value,
                'low_stock' => $item->isLowStock(),
            ];
        }

        return ['rows' => $rows, 'total_value' => $totalValue];
    }

    public function salesReport(string $startDate, string $endDate): array
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $invoices = Invoice::where('status', 'terbit')
            ->where('date', '>=', $start)
            ->where('date', '<', $endNext)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $rows = $invoices->map(fn (Invoice $inv) => [
            'number' => $inv->number,
            'date' => $inv->date?->toDateString(),
            'customer' => $inv->customer_name,
            'dpp' => $inv->dpp,
            'ppn' => $inv->ppn_amount,
            'total' => $inv->total,
            'payment_status' => $inv->payment_status,
        ])->all();

        return [
            'rows' => $rows,
            'total_dpp' => $invoices->sum('dpp'),
            'total_ppn' => $invoices->sum('ppn_amount'),
            'total_amount' => $invoices->sum('total'),
        ];
    }

    public function profitReport(string $startDate, string $endDate): array
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $invoices = Invoice::with('items')
            ->where('status', 'terbit')
            ->where('date', '>=', $start)
            ->where('date', '<', $endNext)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $invoiceRows = [];
        $itemRows = [];
        $totalRevenue = 0;
        $totalHpp = 0;

        foreach ($invoices as $inv) {
            $invHpp = 0;
            $lines = $inv->items->values();
            $lineDiscounts = $this->allocateLineDiscounts($lines, (int) $inv->sub_total, (int) $inv->discount_amount);

            foreach ($lines as $idx => $line) {
                $hpp = (int) round($line->cost_price_snapshot * $line->quantity, 0, PHP_ROUND_HALF_UP);
                $revenue = max(0, $line->sub_total - $lineDiscounts[$idx]);
                $profit = $revenue - $hpp;
                $margin = $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0.0;
                $invHpp += $hpp;

                $itemRows[] = [
                    'invoice_number' => $inv->number,
                    'date' => $inv->date?->toDateString(),
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'qty' => $line->quantity,
                    'unit' => $line->unit,
                    'revenue' => $revenue,
                    'hpp' => $hpp,
                    'profit' => $profit,
                    'margin' => $margin,
                ];
            }

            $invProfit = $inv->dpp - $invHpp;
            $invMargin = $inv->dpp > 0 ? round(($invProfit / $inv->dpp) * 100, 1) : 0.0;
            $totalRevenue += $inv->dpp;
            $totalHpp += $invHpp;

            $invoiceRows[] = [
                'number' => $inv->number,
                'date' => $inv->date?->toDateString(),
                'customer' => $inv->customer_name,
                'revenue' => $inv->dpp,
                'hpp' => $invHpp,
                'profit' => $invProfit,
                'margin' => $invMargin,
            ];
        }

        return [
            'invoice_rows' => $invoiceRows,
            'item_rows' => $itemRows,
            'total_revenue' => $totalRevenue,
            'total_hpp' => $totalHpp,
            'total_profit' => $totalRevenue - $totalHpp,
        ];
    }

    public function receivablesReport(): array
    {
        $invoices = Invoice::where('status', 'terbit')
            ->where('payment_status', '!=', 'lunas')
            ->orderBy('customer_name')
            ->orderBy('due_date')
            ->get(['id', 'number', 'date', 'customer_name', 'due_date', 'total', 'paid_amount']);

        $rows = [];
        $byCustomer = [];
        $totalRemaining = 0;

        foreach ($invoices as $inv) {
            $remaining = $inv->remainingAmount();
            $daysLate = $inv->due_date && $inv->due_date->lt(today())
                ? (int) $inv->due_date->diffInDays(today())
                : 0;
            $totalRemaining += $remaining;
            $byCustomer[$inv->customer_name] = ($byCustomer[$inv->customer_name] ?? 0) + $remaining;

            $rows[] = [
                'number' => $inv->number,
                'date' => $inv->date?->toDateString(),
                'customer' => $inv->customer_name,
                'due_date' => $inv->due_date?->toDateString(),
                'days_late' => $daysLate,
                'total' => $inv->total,
                'paid' => $inv->paid_amount,
                'remaining' => $remaining,
            ];
        }

        return [
            'rows' => $rows,
            'by_customer' => $byCustomer,
            'total_remaining' => $totalRemaining,
        ];
    }

    public function purchasesReport(string $startDate, string $endDate): array
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $stockIns = StockIn::with(['supplier:id,name', 'items:id,stock_in_id,quantity,cost_price'])
            ->where('status', 'terbit')
            ->where('date', '>=', $start)
            ->where('date', '<', $endNext)
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'number', 'date', 'supplier_id', 'supplier_invoice_no']);

        $rows = [];
        $totalValue = 0;

        foreach ($stockIns as $si) {
            $docValue = 0;
            $docQty = 0.0;
            foreach ($si->items as $line) {
                $docValue += (int) round($line->quantity * $line->cost_price, 0, PHP_ROUND_HALF_UP);
                $docQty += (float) $line->quantity;
            }
            $totalValue += $docValue;

            $rows[] = [
                'number' => $si->number,
                'date' => $si->date?->toDateString(),
                'supplier' => $si->supplier?->name ?? '-',
                'supplier_invoice_no' => $si->supplier_invoice_no ?: '-',
                'total_qty' => round($docQty, 3),
                'total_value' => $docValue,
            ];
        }

        return ['rows' => $rows, 'total_value' => $totalValue];
    }

    /**
     * @return array<string, int>
     */
    public function summary(string $view, string $startDate, string $endDate, bool $onlyLowStock): array
    {
        return match ($view) {
            'stock' => [
                'total_value' => (int) Item::query()
                    ->where('is_active', true)
                    ->when($onlyLowStock, fn (Builder $q): Builder => $q->lowStock())
                    ->selectRaw('COALESCE(SUM(ROUND(current_stock * cost_price, 0)), 0) as total_value')
                    ->value('total_value'),
            ],
            'sales' => (function () use ($startDate, $endDate): array {
                [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

                $agg = Invoice::query()
                    ->where('status', 'terbit')
                    ->where('date', '>=', $start)
                    ->where('date', '<', $endNext)
                    ->selectRaw('COALESCE(SUM(dpp), 0) as total_dpp, COALESCE(SUM(ppn_amount), 0) as total_ppn, COALESCE(SUM(total), 0) as total_amount')
                    ->first();

                return [
                    'total_dpp' => (int) ($agg->total_dpp ?? 0),
                    'total_ppn' => (int) ($agg->total_ppn ?? 0),
                    'total_amount' => (int) ($agg->total_amount ?? 0),
                ];
            })(),
            'profit_invoice', 'profit_item' => (function () use ($startDate, $endDate): array {
                [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

                $totalRevenue = (int) Invoice::query()
                    ->where('status', 'terbit')
                    ->where('date', '>=', $start)
                    ->where('date', '<', $endNext)
                    ->sum('dpp');
                $totalHpp = (int) DB::table('invoice_items')
                    ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
                    ->where('invoices.status', 'terbit')
                    ->where('invoices.date', '>=', $start)
                    ->where('invoices.date', '<', $endNext)
                    ->selectRaw('COALESCE(SUM(ROUND(invoice_items.cost_price_snapshot * invoice_items.quantity, 0)), 0) as total_hpp')
                    ->value('total_hpp');

                return [
                    'total_revenue' => $totalRevenue,
                    'total_hpp' => $totalHpp,
                    'total_profit' => $totalRevenue - $totalHpp,
                ];
            })(),
            'receivables_invoice', 'receivables_customer' => [
                'total_remaining' => (int) Invoice::query()
                    ->where('status', 'terbit')
                    ->where('payment_status', '!=', 'lunas')
                    ->selectRaw('COALESCE(SUM(total - paid_amount), 0) as total_remaining')
                    ->value('total_remaining'),
            ],
            default => (function () use ($startDate, $endDate): array {
                [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

                return [
                    'total_value' => (int) DB::table('stock_in_items')
                        ->join('stock_ins', 'stock_ins.id', '=', 'stock_in_items.stock_in_id')
                        ->where('stock_ins.status', 'terbit')
                        ->where('stock_ins.date', '>=', $start)
                        ->where('stock_ins.date', '<', $endNext)
                        ->selectRaw('COALESCE(SUM(ROUND(stock_in_items.quantity * stock_in_items.cost_price, 0)), 0) as total_value')
                        ->value('total_value'),
                ];
            })(),
        };
    }

    public function paginate(
        string $view,
        string $startDate,
        string $endDate,
        bool $onlyLowStock,
        ?string $search,
        ?string $sortColumn,
        ?string $sortDirection,
        int $page,
        int $perPage,
    ): LengthAwarePaginator {
        $dir = $sortDirection === 'desc' ? 'desc' : 'asc';
        $like = filled($search) ? '%'.trim($search).'%' : null;

        return match ($view) {
            'stock' => $this->paginateStock($onlyLowStock, $like, $sortColumn, $dir, $page, $perPage),
            'sales' => $this->paginateSales($startDate, $endDate, $like, $sortColumn, $dir, $page, $perPage),
            'profit_invoice' => $this->paginateProfitInvoices($startDate, $endDate, $like, $sortColumn, $dir, $page, $perPage),
            'profit_item' => $this->paginateProfitItems($startDate, $endDate, $like, $sortColumn, $dir, $page, $perPage),
            'receivables_invoice' => $this->paginateReceivablesInvoices($like, $sortColumn, $dir, $page, $perPage),
            'receivables_customer' => $this->paginateReceivablesCustomers($like, $sortColumn, $dir, $page, $perPage),
            default => $this->paginatePurchases($startDate, $endDate, $like, $sortColumn, $dir, $page, $perPage),
        };
    }

    private function paginateStock(bool $onlyLowStock, ?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        $query = Item::query()
            ->where('is_active', true)
            ->when($onlyLowStock, fn (Builder $q): Builder => $q->lowStock())
            ->when($like !== null, fn (Builder $q): Builder => $q->where(function (Builder $sub) use ($like): void {
                $sub->where('code', 'like', $like)->orWhere('name', 'like', $like);
            }));

        match ($sortColumn) {
            'name' => $query->orderBy('name', $dir),
            'low_stock' => $query->orderByRaw('CASE WHEN min_stock > 0 AND current_stock <= min_stock THEN 1 ELSE 0 END '.$dir),
            'stock' => $query->orderBy('current_stock', $dir),
            'cost_price' => $query->orderBy('cost_price', $dir),
            'inventory_value' => $query->orderByRaw('(current_stock * cost_price) '.$dir),
            default => $query->orderBy('code', $sortColumn === 'code' ? $dir : 'asc'),
        };

        return $query
            ->paginate($perPage, ['id', 'code', 'name', 'unit', 'current_stock', 'min_stock', 'cost_price'], page: $page)
            ->through(fn (Item $item): array => [
                '__key' => "stock_{$item->id}",
                'code' => $item->code,
                'name' => $item->name,
                'unit' => $item->unit,
                'stock' => $item->current_stock,
                'min_stock' => $item->min_stock,
                'cost_price' => $item->cost_price,
                'inventory_value' => (int) round($item->current_stock * $item->cost_price, 0, PHP_ROUND_HALF_UP),
                'low_stock' => $item->isLowStock(),
            ]);
    }

    private function paginateSales(string $startDate, string $endDate, ?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $query = Invoice::query()
            ->where('status', 'terbit')
            ->where('date', '>=', $start)
            ->where('date', '<', $endNext)
            ->when($like !== null, fn (Builder $q): Builder => $q->where(function (Builder $sub) use ($like): void {
                $sub->where('number', 'like', $like)->orWhere('customer_name', 'like', $like);
            }));

        match ($sortColumn) {
            'number' => $query->orderBy('number', $dir),
            'date' => $query->orderBy('date', $dir)->orderBy('id', $dir),
            'customer' => $query->orderBy('customer_name', $dir),
            'dpp' => $query->orderBy('dpp', $dir),
            'ppn' => $query->orderBy('ppn_amount', $dir),
            'total' => $query->orderBy('total', $dir),
            'payment_status' => $query->orderBy('payment_status', $dir),
            default => $query->orderBy('date')->orderBy('id'),
        };

        return $query
            ->paginate($perPage, ['id', 'number', 'date', 'customer_name', 'dpp', 'ppn_amount', 'total', 'payment_status'], page: $page)
            ->through(fn (Invoice $inv): array => [
                '__key' => "sales_{$inv->id}",
                'number' => $inv->number,
                'date' => $inv->date?->toDateString(),
                'customer' => $inv->customer_name,
                'dpp' => $inv->dpp,
                'ppn' => $inv->ppn_amount,
                'total' => $inv->total,
                'payment_status' => $inv->payment_status,
            ]);
    }

    private function paginateProfitInvoices(string $startDate, string $endDate, ?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $base = Invoice::query()
            ->where('status', 'terbit')
            ->where('date', '>=', $start)
            ->where('date', '<', $endNext)
            ->when($like !== null, fn (Builder $q): Builder => $q->where(function (Builder $sub) use ($like): void {
                $sub->where('number', 'like', $like)->orWhere('customer_name', 'like', $like);
            }))
            ->selectRaw(
                'invoices.id, invoices.number, invoices.date, invoices.customer_name as customer, invoices.dpp as revenue, '
                .'COALESCE((SELECT SUM(ROUND(ii.cost_price_snapshot * ii.quantity, 0)) FROM invoice_items ii WHERE ii.invoice_id = invoices.id), 0) as hpp'
            );

        $query = DB::query()->fromSub($base, 'r');

        match ($sortColumn) {
            'number' => $query->orderBy('number', $dir),
            'date' => $query->orderBy('date', $dir)->orderBy('id', $dir),
            'customer' => $query->orderBy('customer', $dir),
            'revenue' => $query->orderBy('revenue', $dir),
            'hpp' => $query->orderBy('hpp', $dir),
            'profit' => $query->orderByRaw('(revenue - hpp) '.$dir),
            'margin' => $query->orderByRaw('CASE WHEN revenue > 0 THEN (revenue - hpp) * 1.0 / revenue ELSE 0 END '.$dir),
            default => $query->orderBy('date')->orderBy('id'),
        };

        return $query->paginate($perPage, ['*'], page: $page)->through(function (object $row): array {
            $revenue = (int) $row->revenue;
            $hpp = (int) $row->hpp;
            $profit = $revenue - $hpp;

            return [
                '__key' => "profit_invoice_{$row->id}",
                'number' => $row->number,
                'date' => $row->date ? Carbon::parse($row->date)->toDateString() : null,
                'customer' => $row->customer,
                'revenue' => $revenue,
                'hpp' => $hpp,
                'profit' => $profit,
                'margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0.0,
            ];
        });
    }

    private function paginateProfitItems(string $startDate, string $endDate, ?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $query = InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.status', 'terbit')
            ->where('invoices.date', '>=', $start)
            ->where('invoices.date', '<', $endNext)
            ->when($like !== null, fn (Builder $q): Builder => $q->where(function (Builder $sub) use ($like): void {
                $sub->where('invoices.number', 'like', $like)
                    ->orWhere('invoice_items.item_code', 'like', $like)
                    ->orWhere('invoice_items.item_name', 'like', $like);
            }));

        match ($sortColumn) {
            'invoice_number' => $query->orderBy('invoices.number', $dir),
            'item_code' => $query->orderBy('invoice_items.item_code', $dir),
            'item_name' => $query->orderBy('invoice_items.item_name', $dir),
            'qty' => $query->orderBy('invoice_items.quantity', $dir),
            'revenue' => $query->orderBy('invoice_items.sub_total', $dir),
            'hpp' => $query->orderByRaw('ROUND(invoice_items.cost_price_snapshot * invoice_items.quantity, 0) '.$dir),
            'profit' => $query->orderByRaw('(invoice_items.sub_total - ROUND(invoice_items.cost_price_snapshot * invoice_items.quantity, 0)) '.$dir),
            default => $query->orderBy('invoices.date')->orderBy('invoices.id')->orderBy('invoice_items.id'),
        };

        $paginator = $query->paginate($perPage, [
            'invoice_items.id',
            'invoice_items.invoice_id',
            'invoice_items.item_code',
            'invoice_items.item_name',
            'invoice_items.quantity',
            'invoice_items.unit',
            'invoice_items.cost_price_snapshot',
            'invoice_items.sub_total',
            'invoices.number as invoice_number',
            'invoices.date as invoice_date',
        ], page: $page);

        $invoiceIds = collect($paginator->items())->pluck('invoice_id')->unique()->values();
        $invoices = $invoiceIds->isNotEmpty()
            ? Invoice::with(['items' => fn ($q) => $q->select(['id', 'invoice_id', 'sub_total'])->orderBy('id')])
                ->whereIn('id', $invoiceIds)
                ->get(['id', 'sub_total', 'discount_amount'])
                ->keyBy('id')
            : collect();

        $discountsByLineId = [];
        foreach ($invoices as $inv) {
            $lines = $inv->items->values();
            $allocated = $this->allocateLineDiscounts($lines, (int) $inv->sub_total, (int) $inv->discount_amount);
            foreach ($lines as $idx => $line) {
                $discountsByLineId[$line->id] = $allocated[$idx];
            }
        }

        return $paginator->through(function (InvoiceItem $line) use ($discountsByLineId): array {
            $hpp = (int) round($line->cost_price_snapshot * $line->quantity, 0, PHP_ROUND_HALF_UP);
            $revenue = max(0, (int) $line->sub_total - ($discountsByLineId[$line->id] ?? 0));
            $profit = $revenue - $hpp;

            return [
                '__key' => "profit_item_{$line->id}",
                'invoice_number' => $line->getAttribute('invoice_number'),
                'date' => $line->getAttribute('invoice_date') ? Carbon::parse($line->getAttribute('invoice_date'))->toDateString() : null,
                'item_code' => $line->item_code,
                'item_name' => $line->item_name,
                'qty' => $line->quantity,
                'unit' => $line->unit,
                'revenue' => $revenue,
                'hpp' => $hpp,
                'profit' => $profit,
                'margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0.0,
            ];
        });
    }

    private function paginateReceivablesInvoices(?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        $query = Invoice::query()
            ->where('status', 'terbit')
            ->where('payment_status', '!=', 'lunas')
            ->when($like !== null, fn (Builder $q): Builder => $q->where(function (Builder $sub) use ($like): void {
                $sub->where('number', 'like', $like)->orWhere('customer_name', 'like', $like);
            }));

        match ($sortColumn) {
            'number' => $query->orderBy('number', $dir),
            'customer' => $query->orderBy('customer_name', $dir),
            'due_date', 'days_late' => $query->orderBy('due_date', $sortColumn === 'days_late' ? ($dir === 'asc' ? 'desc' : 'asc') : $dir),
            'total' => $query->orderBy('total', $dir),
            'paid' => $query->orderBy('paid_amount', $dir),
            'remaining' => $query->orderByRaw('(total - paid_amount) '.$dir),
            default => $query->orderBy('customer_name')->orderBy('due_date'),
        };

        return $query
            ->paginate($perPage, ['id', 'number', 'date', 'customer_name', 'due_date', 'total', 'paid_amount'], page: $page)
            ->through(function (Invoice $inv): array {
                $daysLate = $inv->due_date && $inv->due_date->lt(today())
                    ? (int) $inv->due_date->diffInDays(today())
                    : 0;

                return [
                    '__key' => "receivables_invoice_{$inv->id}",
                    'number' => $inv->number,
                    'date' => $inv->date?->toDateString(),
                    'customer' => $inv->customer_name,
                    'due_date' => $inv->due_date?->toDateString(),
                    'days_late' => $daysLate,
                    'total' => $inv->total,
                    'paid' => $inv->paid_amount,
                    'remaining' => $inv->remainingAmount(),
                ];
            });
    }

    private function paginateReceivablesCustomers(?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        $sub = Invoice::query()
            ->where('status', 'terbit')
            ->where('payment_status', '!=', 'lunas')
            ->when($like !== null, fn (Builder $q): Builder => $q->where('customer_name', 'like', $like))
            ->selectRaw('customer_name as customer, COALESCE(SUM(total - paid_amount), 0) as amount')
            ->groupBy('customer_name');

        /** @var QueryBuilder $query */
        $query = DB::query()->fromSub($sub, 'r');

        match ($sortColumn) {
            'amount' => $query->orderBy('amount', $dir),
            default => $query->orderBy('customer', $sortColumn === 'customer' ? $dir : 'asc'),
        };

        return $query->paginate($perPage, ['*'], page: $page)->through(fn (object $row): array => [
            '__key' => 'receivables_customer_'.md5((string) $row->customer),
            'customer' => $row->customer,
            'amount' => (int) $row->amount,
        ]);
    }

    private function paginatePurchases(string $startDate, string $endDate, ?string $like, ?string $sortColumn, string $dir, int $page, int $perPage): LengthAwarePaginator
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        $base = StockIn::query()
            ->leftJoin('suppliers', 'suppliers.id', '=', 'stock_ins.supplier_id')
            ->where('stock_ins.status', 'terbit')
            ->where('stock_ins.date', '>=', $start)
            ->where('stock_ins.date', '<', $endNext)
            ->when($like !== null, fn (Builder $q): Builder => $q->where(function (Builder $sub) use ($like): void {
                $sub->where('stock_ins.number', 'like', $like)
                    ->orWhere('suppliers.name', 'like', $like)
                    ->orWhere('stock_ins.supplier_invoice_no', 'like', $like);
            }))
            ->selectRaw(
                "stock_ins.id, stock_ins.number, stock_ins.date, COALESCE(suppliers.name, '-') as supplier, "
                ."COALESCE(NULLIF(stock_ins.supplier_invoice_no, ''), '-') as supplier_invoice_no, "
                .'COALESCE((SELECT SUM(sii.quantity) FROM stock_in_items sii WHERE sii.stock_in_id = stock_ins.id), 0) as total_qty, '
                .'COALESCE((SELECT SUM(ROUND(sii.quantity * sii.cost_price, 0)) FROM stock_in_items sii WHERE sii.stock_in_id = stock_ins.id), 0) as total_value'
            );

        $query = DB::query()->fromSub($base, 'r');

        match ($sortColumn) {
            'number' => $query->orderBy('number', $dir),
            'date' => $query->orderBy('date', $dir)->orderBy('id', $dir),
            'supplier' => $query->orderBy('supplier', $dir),
            'supplier_invoice_no' => $query->orderBy('supplier_invoice_no', $dir),
            'total_qty' => $query->orderBy('total_qty', $dir),
            'total_value' => $query->orderBy('total_value', $dir),
            default => $query->orderBy('date')->orderBy('id'),
        };

        return $query->paginate($perPage, ['*'], page: $page)->through(fn (object $row): array => [
            '__key' => "purchases_{$row->id}",
            'number' => $row->number,
            'date' => $row->date ? Carbon::parse($row->date)->toDateString() : null,
            'supplier' => $row->supplier,
            'supplier_invoice_no' => $row->supplier_invoice_no,
            'total_qty' => round((float) $row->total_qty, 3),
            'total_value' => (int) $row->total_value,
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function dateRangeBounds(string $startDate, string $endDate): array
    {
        return [
            Carbon::parse($startDate)->toDateString(),
            Carbon::parse($endDate)->addDay()->toDateString(),
        ];
    }

    /**
     * Alokasi diskon faktur proporsional per baris menggunakan largest-remainder pada bilangan bulat.
     *
     * @param  Collection<int, InvoiceItem>  $lines
     * @return array<int, int>
     */
    private function allocateLineDiscounts(Collection $lines, int $subTotal, int $discountAmount): array
    {
        if ($discountAmount <= 0 || $lines->isEmpty()) {
            return array_fill(0, $lines->count(), 0);
        }

        $lineSubTotals = [];
        $effectiveSubTotal = 0;
        foreach ($lines as $idx => $line) {
            $val = max(0, (int) $line->sub_total);
            $lineSubTotals[$idx] = $val;
            $effectiveSubTotal += $val;
        }

        if ($effectiveSubTotal <= 0) {
            return array_fill(0, $lines->count(), 0);
        }

        $targetDiscount = min($discountAmount, $effectiveSubTotal);
        $lineDiscounts = [];
        $remainders = [];
        $allocated = 0;
        $useBcMath = function_exists('bcdiv');

        foreach ($lineSubTotals as $idx => $lineSubTotal) {
            if ($lineSubTotal === 0) {
                $lineDiscounts[$idx] = 0;
                $remainders[$idx] = 0;

                continue;
            }

            if ($useBcMath && ($targetDiscount > 2000000000 || $lineSubTotal > 2000000000)) {
                $numerator = bcmul((string) $targetDiscount, (string) $lineSubTotal, 0);
                $base = (int) bcdiv($numerator, (string) $effectiveSubTotal, 0);
                $rem = (int) bcmod($numerator, (string) $effectiveSubTotal);
            } elseif ($targetDiscount <= intdiv(PHP_INT_MAX, $lineSubTotal)) {
                $numerator = $targetDiscount * $lineSubTotal;
                $base = intdiv($numerator, $effectiveSubTotal);
                $rem = $numerator % $effectiveSubTotal;
            } else {
                [$base, $rem] = $this->divmodProduct($targetDiscount, $lineSubTotal, $effectiveSubTotal);
            }

            $base = min($lineSubTotal, max(0, $base));
            $lineDiscounts[$idx] = $base;
            $remainders[$idx] = $rem;
            $allocated += $base;
        }

        $remaining = $targetDiscount - $allocated;
        if ($remaining > 0) {
            $indices = array_keys($lineSubTotals);
            usort($indices, function (int $a, int $b) use ($remainders, $lineSubTotals): int {
                return ($remainders[$b] <=> $remainders[$a])
                    ?: ($lineSubTotals[$b] <=> $lineSubTotals[$a])
                    ?: ($a <=> $b);
            });

            foreach ($indices as $idx) {
                if ($remaining <= 0) {
                    break;
                }
                if ($lineDiscounts[$idx] < $lineSubTotals[$idx]) {
                    $lineDiscounts[$idx]++;
                    $remaining--;
                }
            }
        }

        return $lineDiscounts;
    }

    /**
     * Exact integer floor((a * b) / c) and remainder without overflowing PHP_INT_MAX.
     * Precondition: 0 <= a <= c, 0 <= b <= c, c > 0.
     *
     * @return array{0: int, 1: int}
     */
    private function divmodProduct(int $a, int $b, int $c): array
    {
        if ($a > $b) {
            [$a, $b] = [$b, $a];
        }

        $q = 0;
        $r = 0;
        $addQ = intdiv($b, $c);
        $addR = $b % $c;

        for ($x = $a; $x > 0; $x >>= 1) {
            if (($x & 1) === 1) {
                $q += $addQ;
                if ($addR >= $c - $r) {
                    $q++;
                    $r = $addR - ($c - $r);
                } else {
                    $r += $addR;
                }
            }

            if ($x > 1) {
                $addQ <<= 1;
                if ($addR >= $c - $addR) {
                    $addQ++;
                    $addR = $addR - ($c - $addR);
                } else {
                    $addR <<= 1;
                }
            }
        }

        return [$q, $r];
    }

    public function exportExcel(string $type, string $startDate, string $endDate, bool $onlyLowStock, string $targetPath): string
    {
        $rowCount = $this->countExportRows($type, $startDate, $endDate, $onlyLowStock);
        $maxRows = $this->maxExcelRows();

        if ($rowCount > $maxRows) {
            throw new DomainException(
                'Ekspor Excel ditolak: jumlah data ('.number_format($rowCount, 0, ',', '.').' baris) melebihi batas '
                .number_format($maxRows, 0, ',', '.').' baris. '
                .'Silakan persempit periode tanggal atau gunakan filter sebelum mengekspor.'
            );
        }

        $writer = new Writer;
        $writer->openToFile($targetPath);

        try {
            if ($type === 'profit') {
                $this->writeProfitExcelSheets($writer, $startDate, $endDate);
            } else {
                $rows = match ($type) {
                    'stock' => array_merge(
                        [['Kode', 'Nama Item', 'Satuan', 'Stok', 'Stok Min', 'Harga Modal', 'Nilai Persediaan']],
                        array_map(fn ($r) => [
                            $r['code'], $r['name'], $r['unit'], $r['stock'], $r['min_stock'], $r['cost_price'], $r['inventory_value'],
                        ], $this->stockReport($onlyLowStock)['rows']),
                    ),
                    'sales' => array_merge(
                        [['No. Faktur', 'Tanggal', 'Pelanggan', 'DPP', 'PPN', 'Total', 'Status Bayar']],
                        array_map(fn ($r) => [
                            $r['number'], FormatHelper::dateIndonesian($r['date']), $r['customer'], $r['dpp'], $r['ppn'], $r['total'], $r['payment_status'],
                        ], $this->salesReport($startDate, $endDate)['rows']),
                    ),
                    'receivables' => array_merge(
                        [['No. Faktur', 'Tanggal', 'Pelanggan', 'Jatuh Tempo', 'Terlambat (Hari)', 'Total', 'Terbayar', 'Sisa Tagihan']],
                        array_map(fn ($r) => [
                            $r['number'], FormatHelper::dateIndonesian($r['date']), $r['customer'],
                            FormatHelper::dateIndonesian($r['due_date']), $r['days_late'], $r['total'], $r['paid'], $r['remaining'],
                        ], $this->receivablesReport()['rows']),
                    ),
                    default => array_merge(
                        [['No. Dokumen', 'Tanggal', 'Supplier', 'No. Nota', 'Total Qty', 'Nilai Pembelian']],
                        array_map(fn ($r) => [
                            $r['number'], FormatHelper::dateIndonesian($r['date']), $r['supplier'], $r['supplier_invoice_no'], $r['total_qty'], $r['total_value'],
                        ], $this->purchasesReport($startDate, $endDate)['rows']),
                    ),
                };

                foreach ($rows as $row) {
                    $writer->addRow(Row::fromValues($row));
                }
            }
        } finally {
            $writer->close();
        }

        return $targetPath;
    }

    protected function maxExcelRows(): int
    {
        return self::EXCEL_MAX_ROWS;
    }

    private function countExportRows(string $type, string $startDate, string $endDate, bool $onlyLowStock): int
    {
        [$start, $endNext] = $this->dateRangeBounds($startDate, $endDate);

        return match ($type) {
            'stock' => (int) Item::where('is_active', true)
                ->when($onlyLowStock, fn (Builder $q): Builder => $q->lowStock())
                ->count(),
            'sales' => (int) Invoice::where('status', 'terbit')
                ->where('date', '>=', $start)
                ->where('date', '<', $endNext)
                ->count(),
            'profit' => (int) Invoice::where('status', 'terbit')
                ->where('date', '>=', $start)
                ->where('date', '<', $endNext)
                ->count()
                + (int) DB::table('invoice_items')
                    ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
                    ->where('invoices.status', 'terbit')
                    ->where('invoices.date', '>=', $start)
                    ->where('invoices.date', '<', $endNext)
                    ->count(),
            'receivables' => (int) Invoice::where('status', 'terbit')
                ->where('payment_status', '!=', 'lunas')
                ->count(),
            default => (int) StockIn::where('status', 'terbit')
                ->where('date', '>=', $start)
                ->where('date', '<', $endNext)
                ->count(),
        };
    }

    private function writeProfitExcelSheets(Writer $writer, string $startDate, string $endDate): void
    {
        $report = $this->profitReport($startDate, $endDate);
        $writer->getCurrentSheet()->setName('Per Faktur');
        $writer->addRow(Row::fromValues(['No. Faktur', 'Tanggal', 'Pelanggan', 'Pendapatan (DPP)', 'HPP', 'Laba Kotor', 'Margin (%)']));

        foreach ($report['invoice_rows'] as $r) {
            $writer->addRow(Row::fromValues([
                $r['number'], FormatHelper::dateIndonesian($r['date']), $r['customer'], $r['revenue'], $r['hpp'], $r['profit'], $r['margin'],
            ]));
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Per Item');
        $writer->addRow(Row::fromValues(['No. Faktur', 'Tanggal', 'Kode', 'Nama Item', 'Qty', 'Satuan', 'Pendapatan', 'HPP', 'Laba Kotor', 'Margin (%)']));

        foreach ($report['item_rows'] as $r) {
            $writer->addRow(Row::fromValues([
                $r['invoice_number'], FormatHelper::dateIndonesian($r['date']), $r['item_code'], $r['item_name'],
                $r['qty'], $r['unit'], $r['revenue'], $r['hpp'], $r['profit'], $r['margin'],
            ]));
        }
    }
}
