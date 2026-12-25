<?php

namespace App\Filament\Pages;

use App\Helpers\FormatHelper;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Services\DocumentNumberService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Illuminate\Support\Collection;
use UnitEnum;

class ReceiptPrintPage extends Page
{
    private const MONTH_OPTIONS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Tanda Terima';

    protected static ?string $title = 'Cetak Tanda Terima';

    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    protected static ?int $navigationSort = 4;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', Invoice::class) ?? false;
    }

    public function mount(): void
    {
        $this->data = [
            'customer_id' => null,
            'receipt_date' => today()->toDateString(),
            'period_mode' => 'month',
            'month' => (int) now()->month,
            'year' => (int) now()->year,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'invoice_ids' => [],
        ];

        $this->form->fill($this->data);
    }

    public function form(Schema $form): Schema
    {
        $refreshSelection = fn (Get $get, Set $set) => $this->syncSelectedInvoices($get, $set);

        return $form
            ->schema([
                Section::make('Filter Tanda Terima')
                    ->columns(3)
                    ->schema([
                        Select::make('customer_id')
                            ->label('Pelanggan')
                            ->searchable()
                            ->searchDebounce(300)
                            ->getSearchResultsUsing(fn (string $search): array => Customer::query()
                                ->when(trim($search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($search).'%'))
                                ->orderBy('name')
                                ->limit(50)
                                ->pluck('name', 'id')
                                ->all())
                            ->getOptionLabelUsing(fn ($value): ?string => $value ? Customer::whereKey($value)->value('name') : null)
                            ->required()
                            ->live()
                            ->afterStateUpdated($refreshSelection),
                        DatePicker::make('receipt_date')
                            ->label('Tanggal Tanda Terima')
                            ->default(today())
                            ->required(),
                        ToggleButtons::make('period_mode')
                            ->label('Periode Faktur')
                            ->options([
                                'month' => '1 Bulan Kalender',
                                'custom' => 'Rentang Tanggal',
                            ])
                            ->inline()
                            ->grouped()
                            ->default('month')
                            ->required()
                            ->live()
                            ->afterStateUpdated($refreshSelection),
                        Select::make('month')
                            ->label('Bulan')
                            ->options(self::MONTH_OPTIONS)
                            ->default((int) now()->month)
                            ->visible(fn (Get $get): bool => ($get('period_mode') ?? 'month') === 'month')
                            ->required(fn (Get $get): bool => ($get('period_mode') ?? 'month') === 'month')
                            ->live()
                            ->afterStateUpdated($refreshSelection),
                        TextInput::make('year')
                            ->label('Tahun')
                            ->numeric()
                            ->minValue(2000)
                            ->maxValue(2100)
                            ->default((int) now()->year)
                            ->visible(fn (Get $get): bool => ($get('period_mode') ?? 'month') === 'month')
                            ->required(fn (Get $get): bool => ($get('period_mode') ?? 'month') === 'month')
                            ->live(onBlur: true)
                            ->afterStateUpdated($refreshSelection),
                        DatePicker::make('start_date')
                            ->label('Dari Tanggal')
                            ->visible(fn (Get $get): bool => $get('period_mode') === 'custom')
                            ->required(fn (Get $get): bool => $get('period_mode') === 'custom')
                            ->live()
                            ->afterStateUpdated($refreshSelection),
                        DatePicker::make('end_date')
                            ->label('Sampai Tanggal')
                            ->afterOrEqual('start_date')
                            ->visible(fn (Get $get): bool => $get('period_mode') === 'custom')
                            ->required(fn (Get $get): bool => $get('period_mode') === 'custom')
                            ->live()
                            ->afterStateUpdated($refreshSelection),
                    ]),
                Section::make('Daftar Faktur Belum Lunas')
                    ->schema([
                        CheckboxList::make('invoice_ids')
                            ->label('Faktur yang Dimasukkan')
                            ->options(fn (Get $get): array => $this->eligibleInvoicesFromGet($get)
                                ->mapWithKeys(fn (Invoice $invoice): array => [
                                    (string) $invoice->id => "{$invoice->number} · {$invoice->date->format('j-M-y')} · Total: ".FormatHelper::rupiah($invoice->total).' · Sudah Dibayar: '.FormatHelper::rupiah($invoice->paid_amount).' · Sisa Tagihan: '.FormatHelper::rupiah($invoice->remainingAmount()),
                                ])
                                ->all())
                            ->bulkToggleable()
                            ->columns(1)
                            ->live()
                            ->helperText(function (Get $get): ?string {
                                if (! $get('customer_id')) {
                                    return 'Pilih pelanggan untuk menampilkan faktur terbit yang belum lunas.';
                                }

                                if ($this->eligibleInvoicesFromGet($get)->isEmpty()) {
                                    return 'Tidak ada faktur terbit yang belum lunas pada periode ini.';
                                }

                                return 'Menampilkan faktur berstatus terbit dan belum lunas beserta Total, Sudah Dibayar, dan Sisa Tagihan.';
                            }),
                        TextEntry::make('selected_summary')
                            ->label('Ringkasan')
                            ->weight(FontWeight::SemiBold)
                            ->state(function (Get $get): string {
                                $eligible = $this->eligibleInvoicesFromGet($get);
                                $selectedIds = collect($get('invoice_ids') ?? [])
                                    ->map(fn ($id): int => (int) $id)
                                    ->all();
                                $selected = $eligible->whereIn('id', $selectedIds);
                                $total = (int) $selected->sum('total');
                                $paid = (int) $selected->sum('paid_amount');
                                $remaining = (int) $selected->sum(fn (Invoice $invoice): int => $invoice->remainingAmount());

                                return "{$selected->count()} faktur dipilih | Total: ".FormatHelper::rupiah($total)
                                    .' | Sudah Dibayar: '.FormatHelper::rupiah($paid)
                                    .' | Sisa Tagihan: '.FormatHelper::rupiah($remaining);
                            }),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('print')
                    ->footer([
                        Actions::make([
                            Action::make('print')
                                ->label('Cetak Tanda Terima (PDF)')
                                ->icon('heroicon-o-printer')
                                ->submit('print'),
                        ])->alignment(Alignment::End),
                    ]),
            ]);
    }

    public function print(): void
    {
        $state = $this->form->getState();
        [$startDate, $endDate] = $this->resolveDateRange($state);

        $eligible = $this->eligibleInvoices($state['customer_id'] ?? null, $startDate, $endDate);
        $selectedIds = collect($state['invoice_ids'] ?? [])
            ->map(fn ($id): int => (int) $id)
            ->intersect($eligible->pluck('id'))
            ->values();

        if ($selectedIds->isEmpty()) {
            Notification::make()
                ->title('Pilih minimal satu faktur terbit yang belum lunas.')
                ->warning()
                ->send();

            return;
        }

        $receiptDate = Carbon::parse($state['receipt_date']);
        $number = app(DocumentNumberService::class)->generate('receipt', $receiptDate->year);

        ActivityLog::record(
            'cetak',
            "Mencetak tanda terima {$number} ({$selectedIds->count()} faktur)",
            Customer::find($state['customer_id']),
            [
                'receipt_number' => $number,
                'receipt_date' => $receiptDate->toDateString(),
                'invoice_ids' => $selectedIds->all(),
            ],
        );

        $url = route('print.receipt', [
            'customer_id' => $state['customer_id'],
            'receipt_date' => $receiptDate->toDateString(),
            'number' => $number,
            'invoice_ids' => $selectedIds->implode(','),
        ]);

        Notification::make()
            ->title("Tanda terima {$number} siap dicetak")
            ->success()
            ->persistent()
            ->actions([
                Action::make('openPdf')
                    ->label('Buka PDF')
                    ->url($url, shouldOpenInNewTab: true),
            ])
            ->send();

        $this->js('window.open('.json_encode($url).', "_blank")');
    }

    private function syncSelectedInvoices(Get $get, Set $set): void
    {
        $ids = $this->eligibleInvoicesFromGet($get)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $set('invoice_ids', $ids);
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function eligibleInvoicesFromGet(Get $get): Collection
    {
        [$startDate, $endDate] = $this->resolveDateRange([
            'period_mode' => $get('period_mode') ?? 'month',
            'month' => $get('month'),
            'year' => $get('year'),
            'start_date' => $get('start_date'),
            'end_date' => $get('end_date'),
        ]);

        return $this->eligibleInvoices($get('customer_id'), $startDate, $endDate);
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function eligibleInvoices(mixed $customerId, ?string $startDate, ?string $endDate): Collection
    {
        if (! $customerId || ! $startDate || ! $endDate || $startDate > $endDate) {
            return collect();
        }

        return Invoice::query()
            ->where('customer_id', $customerId)
            ->where('status', 'terbit')
            ->where('payment_status', '!=', 'lunas')
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date')
            ->orderBy('number')
            ->orderBy('id')
            ->get(['id', 'number', 'date', 'total', 'paid_amount']);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveDateRange(array $state): array
    {
        if (($state['period_mode'] ?? 'month') === 'month') {
            $month = (int) ($state['month'] ?? 0);
            $year = (int) ($state['year'] ?? 0);

            if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
                return [null, null];
            }

            $start = Carbon::create($year, $month, 1);

            return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
        }

        return [
            filled($state['start_date'] ?? null) ? Carbon::parse($state['start_date'])->toDateString() : null,
            filled($state['end_date'] ?? null) ? Carbon::parse($state['end_date'])->toDateString() : null,
        ];
    }
}
