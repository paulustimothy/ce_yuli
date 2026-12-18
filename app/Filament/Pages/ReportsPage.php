<?php

namespace App\Filament\Pages;

use App\Helpers\FormatHelper;
use App\Services\ReportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use UnitEnum;

class ReportsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Laporan';

    protected static ?string $title = 'Laporan Usaha';

    protected static string|UnitEnum|null $navigationGroup = 'Laporan';

    protected static ?int $navigationSort = 1;

    public ?array $data = [];

    /** @var array<string, int>|null */
    private ?array $resolvedSummary = null;

    private ?string $resolvedSummaryKey = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    public function mount(): void
    {
        $this->data = [
            'report_type' => 'sales',
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'only_low_stock' => false,
            'profit_mode' => 'invoice',
            'receivables_mode' => 'invoice',
        ];
        $this->form->fill($this->data);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportExcel')
                ->label('Ekspor Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->action('exportExcel'),
        ];
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Section::make('Filter Laporan')
                    ->columns(4)
                    ->schema([
                        Select::make('report_type')
                            ->label('Jenis Laporan')
                            ->options([
                                'stock' => 'Stok & Nilai Persediaan',
                                'sales' => 'Penjualan',
                                'profit' => 'Laba per Transaksi',
                                'receivables' => 'Piutang Pelanggan',
                                'purchases' => 'Pembelian per Supplier',
                            ])
                            ->live()
                            ->required(),
                        DatePicker::make('start_date')
                            ->label('Dari Tanggal')
                            ->visible(fn (Get $get) => in_array($get('report_type'), ['sales', 'profit', 'purchases'], true))
                            ->live(),
                        DatePicker::make('end_date')
                            ->label('Sampai Tanggal')
                            ->visible(fn (Get $get) => in_array($get('report_type'), ['sales', 'profit', 'purchases'], true))
                            ->live(),
                        Toggle::make('only_low_stock')
                            ->label('Hanya Stok Menipis')
                            ->visible(fn (Get $get) => $get('report_type') === 'stock')
                            ->live(),
                        ToggleButtons::make('profit_mode')
                            ->label('Tampilan Laba')
                            ->options([
                                'invoice' => 'Per Faktur',
                                'item' => 'Per Item',
                            ])
                            ->inline()
                            ->grouped()
                            ->default('invoice')
                            ->visible(fn (Get $get) => $get('report_type') === 'profit')
                            ->live(),
                        ToggleButtons::make('receivables_mode')
                            ->label('Tampilan Piutang')
                            ->options([
                                'invoice' => 'Per Faktur',
                                'customer' => 'Subtotal Pelanggan',
                            ])
                            ->inline()
                            ->grouped()
                            ->default('invoice')
                            ->visible(fn (Get $get) => $get('report_type') === 'receivables')
                            ->live(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedSchema::make('form'),
                EmbeddedTable::make(),
            ]);
    }

    public function updatedData(): void
    {
        $this->resolvedSummary = null;
        $this->resolvedSummaryKey = null;
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        $view = $this->currentViewKey();

        return $table
            ->heading(fn (): string => $this->tableHeading())
            ->records(fn (
                ?string $search,
                ?string $sortColumn,
                ?string $sortDirection,
                int|string $page = 1,
                int|string $recordsPerPage = 25,
            ): LengthAwarePaginator => $this->tableRecords(
                $view,
                $search,
                $sortColumn,
                $sortDirection,
                max(1, (int) $page),
                max(1, (int) $recordsPerPage),
            ))
            ->columns($this->columnsForView($view))
            ->searchable()
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Tidak ada data untuk filter ini');
    }

    /**
     * @return array<string, int>
     */
    public function getReportSummaryProperty(): array
    {
        $view = $this->currentViewKey();
        $start = $this->data['start_date'] ?? now()->startOfMonth()->toDateString();
        $end = $this->data['end_date'] ?? now()->endOfMonth()->toDateString();
        $low = (bool) ($this->data['only_low_stock'] ?? false);
        $key = "{$view}|{$start}|{$end}|".($low ? '1' : '0');

        if ($this->resolvedSummary !== null && $this->resolvedSummaryKey === $key) {
            return $this->resolvedSummary;
        }

        $this->resolvedSummaryKey = $key;

        return $this->resolvedSummary = app(ReportService::class)->summary($view, $start, $end, $low);
    }

    public function exportExcel()
    {
        $type = $this->data['report_type'] ?? 'sales';
        $start = $this->data['start_date'] ?? now()->startOfMonth()->toDateString();
        $end = $this->data['end_date'] ?? now()->endOfMonth()->toDateString();
        $low = (bool) ($this->data['only_low_stock'] ?? false);

        $path = storage_path("app/laporan_{$type}_".now()->format('YmdHis').'.xlsx');

        try {
            app(ReportService::class)->exportExcel($type, $start, $end, $low, $path);

            return response()->download($path, "laporan_{$type}.xlsx")->deleteFileAfterSend();
        } catch (\Throwable $e) {
            @unlink($path);
            Notification::make()->title($e->getMessage())->danger()->send();

            return null;
        }
    }

    private function currentViewKey(): string
    {
        $type = $this->data['report_type'] ?? 'sales';

        return match ($type) {
            'profit' => ($this->data['profit_mode'] ?? 'invoice') === 'item' ? 'profit_item' : 'profit_invoice',
            'receivables' => ($this->data['receivables_mode'] ?? 'invoice') === 'customer' ? 'receivables_customer' : 'receivables_invoice',
            default => $type,
        };
    }

    private function tableHeading(): string
    {
        $report = $this->reportSummary;

        return match ($this->currentViewKey()) {
            'stock' => 'Total Nilai Persediaan: '.FormatHelper::rupiah($report['total_value']),
            'sales' => 'Total DPP: '.FormatHelper::rupiah($report['total_dpp'])
                .' | PPN: '.FormatHelper::rupiah($report['total_ppn'])
                .' | Total Penjualan: '.FormatHelper::rupiah($report['total_amount']),
            'profit_invoice', 'profit_item' => 'Pendapatan (DPP): '.FormatHelper::rupiah($report['total_revenue'])
                .' | HPP: '.FormatHelper::rupiah($report['total_hpp'])
                .' | Laba Kotor: '.FormatHelper::rupiah($report['total_profit']),
            'receivables_invoice' => 'Total Piutang Belum Lunas: '.FormatHelper::rupiah($report['total_remaining']),
            'receivables_customer' => 'Subtotal Piutang per Pelanggan — Total: '.FormatHelper::rupiah($report['total_remaining']),
            default => 'Total Pembelian: '.FormatHelper::rupiah($report['total_value']),
        };
    }

    private function tableRecords(
        string $view,
        ?string $search,
        ?string $sortColumn,
        ?string $sortDirection,
        int $page,
        int $perPage,
    ): LengthAwarePaginator {
        $start = $this->data['start_date'] ?? now()->startOfMonth()->toDateString();
        $end = $this->data['end_date'] ?? now()->endOfMonth()->toDateString();
        $low = (bool) ($this->data['only_low_stock'] ?? false);

        return app(ReportService::class)->paginate(
            $view,
            $start,
            $end,
            $low,
            $search,
            $sortColumn,
            $sortDirection,
            $page,
            $perPage,
        );
    }

    /**
     * @return array<int, Tables\Columns\Column>
     */
    private function columnsForView(string $view): array
    {
        return match ($view) {
            'stock' => [
                Tables\Columns\TextColumn::make('code')->label('Kode')->sortable(),
                Tables\Columns\TextColumn::make('name')->label('Nama')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('low_stock')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Menipis' : 'Aman')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'success')
                    ->sortable(),
                Tables\Columns\TextColumn::make('stock')
                    ->label('Stok')
                    ->formatStateUsing(fn ($state, array $record): string => FormatHelper::qty((float) $state).' '.$record['unit'])
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('cost_price')
                    ->label('Modal')
                    ->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('inventory_value')
                    ->label('Nilai Persediaan')
                    ->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd()
                    ->sortable(),
            ],
            'sales' => [
                Tables\Columns\TextColumn::make('number')->label('No. Faktur')->weight(FontWeight::SemiBold)->sortable(),
                Tables\Columns\TextColumn::make('date')->label('Tanggal')->formatStateUsing(fn ($state): string => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('customer')->label('Pelanggan')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('dpp')->label('DPP')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('ppn')->label('PPN')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->weight(FontWeight::SemiBold)->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Pembayaran')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'lunas' => 'Lunas',
                        'sebagian' => 'Sebagian',
                        default => 'Belum Lunas',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'lunas' => 'success',
                        'sebagian' => 'warning',
                        default => 'danger',
                    })
                    ->sortable(),
            ],
            'profit_invoice' => [
                Tables\Columns\TextColumn::make('number')->label('No. Faktur')->weight(FontWeight::SemiBold)->sortable(),
                Tables\Columns\TextColumn::make('date')->label('Tanggal')->formatStateUsing(fn ($state): string => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('customer')->label('Pelanggan')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('revenue')->label('Pendapatan')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('hpp')->label('HPP')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('profit')->label('Laba Kotor')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->weight(FontWeight::SemiBold)->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('margin')->label('Margin')->formatStateUsing(fn ($state): string => $state.'%')->alignEnd()->sortable(),
            ],
            'profit_item' => [
                Tables\Columns\TextColumn::make('invoice_number')->label('Faktur')->sortable(),
                Tables\Columns\TextColumn::make('item_code')->label('Kode')->sortable(),
                Tables\Columns\TextColumn::make('item_name')->label('Nama Item')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('qty')->label('Qty')->formatStateUsing(fn ($state, array $record): string => FormatHelper::qty((float) $state).' '.$record['unit'])->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('revenue')->label('Pendapatan')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('hpp')->label('HPP')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('profit')->label('Laba')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->weight(FontWeight::SemiBold)->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('margin')->label('Margin')->formatStateUsing(fn ($state): string => $state.'%')->alignEnd()->sortable(),
            ],
            'receivables_invoice' => [
                Tables\Columns\TextColumn::make('number')->label('No. Faktur')->weight(FontWeight::SemiBold)->sortable(),
                Tables\Columns\TextColumn::make('customer')->label('Pelanggan')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('due_date')->label('Jatuh Tempo')->formatStateUsing(fn ($state): string => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('days_late')
                    ->label('Terlambat')
                    ->badge()
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? "{$state} hari" : '-')
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray')
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('paid')->label('Terbayar')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('remaining')->label('Sisa')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->weight(FontWeight::SemiBold)->alignEnd()->sortable(),
            ],
            'receivables_customer' => [
                Tables\Columns\TextColumn::make('customer')->label('Pelanggan')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('amount')->label('Total Piutang')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->weight(FontWeight::SemiBold)->alignEnd()->sortable(),
            ],
            default => [
                Tables\Columns\TextColumn::make('number')->label('No. Stok Masuk')->weight(FontWeight::SemiBold)->sortable(),
                Tables\Columns\TextColumn::make('date')->label('Tanggal')->formatStateUsing(fn ($state): string => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('supplier')->label('Supplier')->wrap()->sortable(),
                Tables\Columns\TextColumn::make('supplier_invoice_no')->label('No. Nota')->sortable(),
                Tables\Columns\TextColumn::make('total_qty')->label('Total Qty')->formatStateUsing(fn ($state): string => FormatHelper::qty((float) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('total_value')->label('Nilai')->formatStateUsing(fn ($state): string => FormatHelper::rupiah((int) $state))->weight(FontWeight::SemiBold)->alignEnd()->sortable(),
            ],
        };
    }
}
