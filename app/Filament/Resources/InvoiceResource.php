<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Filament\Resources\InvoiceResource\RelationManagers\PaymentsRelationManager;
use App\Helpers\FormatHelper;
use App\Helpers\Terbilang;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Setting;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
use App\Services\PaymentService;
use App\Support\DashboardCache;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\RawJs;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    protected static ?string $modelLabel = 'Faktur';

    protected static ?string $pluralModelLabel = 'Faktur & Piutang';

    protected static ?int $navigationSort = 3;

    public static function getNavigationBadge(): ?string
    {
        $count = DashboardCache::remember(
            'nav.invoices_unpaid',
            fn (): int => Invoice::where('status', 'terbit')
                ->where('payment_status', '!=', 'lunas')
                ->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $hasOverdue = DashboardCache::remember(
            'nav.invoices_overdue',
            fn (): bool => Invoice::where('status', 'terbit')
                ->where('payment_type', 'credit')
                ->where('payment_status', '!=', 'lunas')
                ->where('due_date', '<', today()->toDateString())
                ->exists(),
        );

        return $hasOverdue ? 'danger' : 'warning';
    }

    public static function form(Schema $form): Schema
    {
        $setting = Setting::current();

        return $form->schema([
            Section::make('Informasi Faktur')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextInput::make('number')->label('Faktur No.')->disabled()->placeholder('Otomatis saat Terbit'),
                    DatePicker::make('date')->label('Tanggal')->default(today())->required(),
                    CustomerResource::selectField('customer_address'),
                    TextInput::make('delivery_note_no')
                        ->label('Surat Jalan No.')
                        ->disabled(fn (Get $get): bool => (bool) $get('delivery_note_id'))
                        ->dehydrated()
                        ->maxLength(100),
                    TextInput::make('customer_name')->label('Nama Pelanggan (Cetakan)')->required()->maxLength(255),
                    TextInput::make('po_no')->label('PO No.')->maxLength(100),
                    Textarea::make('customer_address')->label('Alamat Pelanggan (Cetakan)')->rows(2),
                    Select::make('payment_type')
                        ->label('Pembayaran')
                        ->options(['cash' => 'Cash', 'credit' => 'Kredit'])
                        ->default('cash')
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set) use ($setting): void {
                            if ($state === 'credit') {
                                $set('due_date', today()->addDays($setting->default_credit_days)->toDateString());
                            } else {
                                $set('due_date', null);
                            }
                        }),
                    DatePicker::make('due_date')
                        ->label('Jatuh Tempo')
                        ->afterOrEqual('date')
                        ->validationMessages([
                            'after_or_equal' => 'Tanggal jatuh tempo tidak boleh lebih awal dari tanggal faktur.',
                        ])
                        ->visible(fn (Get $get) => $get('payment_type') === 'credit')
                        ->required(fn (Get $get) => $get('payment_type') === 'credit'),
                    Hidden::make('delivery_note_id')->dehydrated(false),
                ]),
            Section::make('Daftar Barang')
                ->columnSpanFull()
                ->schema([
                    Repeater::make('items')
                        ->relationship()
                        ->label('')
                        ->table([
                            TableColumn::make('Barang')->markAsRequired(),
                            TableColumn::make('Jumlah')->markAsRequired()->width('110px')->alignEnd(),
                            TableColumn::make('Harga Satuan (Rp)')->markAsRequired()->width('180px')->alignEnd(),
                            TableColumn::make('Subtotal')->width('160px')->alignEnd(),
                        ])
                        ->addActionLabel('Tambah Barang')
                        ->minItems(1)
                        ->addable(fn (?Invoice $record) => ! $record?->delivery_note_id)
                        ->deletable(fn (?Invoice $record) => ! $record?->delivery_note_id)
                        ->live()
                        ->schema([
                            Item::selectField(true, true)
                                ->disabled(fn (Get $get): bool => (bool) $get('../../delivery_note_id'))
                                ->dehydrated()
                                ->reactive()
                                ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                    if ($state && ($item = Item::find($state))) {
                                        $set('item_code', $item->code);
                                        $set('item_name', $item->name);
                                        $set('item_alt_code', $item->alt_code);
                                        $set('unit', $item->unit);
                                        $set('unit_price', $item->sell_price);
                                        $qty = $get('quantity') ?: 1;
                                        $set('quantity', $qty);
                                        $set('sub_total', app(InvoiceCalculatorService::class)->calculateLine((float) $qty, $item->sell_price));
                                    }
                                }),
                            TextInput::make('quantity')
                                ->label('Jumlah')
                                ->numeric()
                                ->step(1)
                                ->inputMode('numeric')
                                ->rule('integer')
                                ->minValue(1)
                                ->default(1)
                                ->required()
                                ->validationMessages([
                                    'integer' => 'Jumlah harus berupa bilangan bulat.',
                                ])
                                ->disabled(fn (Get $get): bool => (bool) $get('../../delivery_note_id'))
                                ->dehydrated()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, Set $set, Get $get) => $set(
                                    'sub_total',
                                    app(InvoiceCalculatorService::class)->calculateLine((float) $state, (int) $get('unit_price')),
                                )),
                            TextInput::make('unit_price')
                                ->label('Harga Satuan (Rp)')
                                ->integer()
                                ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                                ->stripCharacters('.')
                                ->minValue(0)
                                ->required()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, Set $set, Get $get) => $set(
                                    'sub_total',
                                    app(InvoiceCalculatorService::class)->calculateLine((float) $get('quantity'), (int) $state),
                                )),
                            TextEntry::make('line_subtotal')
                                ->hiddenLabel()
                                ->alignEnd()
                                ->weight(FontWeight::Medium)
                                ->state(fn (Get $get): string => FormatHelper::rupiah(
                                    app(InvoiceCalculatorService::class)->calculateLine(
                                        (float) ($get('quantity') ?? 0),
                                        self::parseRupiah($get('unit_price') ?? 0),
                                    ),
                                )),
                            Hidden::make('item_code'),
                            Hidden::make('item_name'),
                            Hidden::make('item_alt_code'),
                            Hidden::make('unit'),
                            Hidden::make('sub_total'),
                        ]),
                    Callout::make('Peringatan Harga di Bawah Modal')
                        ->warning()
                        ->visible(fn (Get $get): bool => app(InvoiceCalculatorService::class)->belowCostWarnings(self::formItems($get)) !== [])
                        ->description(fn (Get $get): string => implode('; ', app(InvoiceCalculatorService::class)->belowCostWarnings(self::formItems($get)))),
                ]),
            Section::make('Perhitungan, Pajak & Meterai')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    Select::make('discount_type')
                        ->label('Jenis Diskon')
                        ->options(['nominal' => 'Nominal (Rp)', 'percent' => 'Persen (%)'])
                        ->default('nominal')
                        ->live(),
                    TextInput::make('discount_value')
                        ->label('Nilai Diskon')
                        ->integer()
                        ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                        ->stripCharacters('.')
                        ->default(0)
                        ->minValue(0)
                        ->rules([
                            fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                if (($get('discount_type') ?? 'nominal') === 'percent' && (float) $value > 100) {
                                    $fail('Diskon persen tidak boleh lebih dari 100%.');
                                }
                            },
                        ])
                        ->dehydrateStateUsing(fn ($state): int => (int) ($state ?? 0))
                        ->live(onBlur: true),
                    Toggle::make('ppn_active')->label('PPN Aktif')->default($setting->default_ppn_active)->live(),
                    TextInput::make('ppn_rate')->label('Tarif PPN (%)')->numeric()->minValue(0)->maxValue(100)->default($setting->ppn_rate)->required()->live(onBlur: true),
                    Select::make('stamp_duty_override')
                        ->label('Area Meterai')
                        ->columnSpanFull()
                        ->options([
                            'auto' => 'Otomatis (Total > batas meterai)',
                            '1' => 'Selalu Tampilkan',
                            '0' => 'Sembunyikan',
                        ])
                        ->formatStateUsing(fn ($state): string => ($state === null || $state === 'auto') ? 'auto' : (filter_var($state, FILTER_VALIDATE_BOOLEAN) ? '1' : '0'))
                        ->dehydrateStateUsing(fn ($state) => match ($state) {
                            '1' => true,
                            '0' => false,
                            default => null,
                        })
                        ->default('auto'),
                    TextInput::make('signer_name')->label('Penandatangan')->default($setting->signer_name)->columnSpanFull(),
                    TextEntry::make('invoice_summary')
                        ->label('Ringkasan Tagihan')
                        ->columnSpanFull()
                        ->weight(FontWeight::SemiBold)
                        ->state(function (Get $get): string {
                            $totals = self::calculateFormTotals($get);

                            return 'Sub Total: '.FormatHelper::rupiah($totals['sub_total'])
                                .' | Diskon: '.FormatHelper::rupiah($totals['discount_amount'])
                                .' | DPP: '.FormatHelper::rupiah($totals['dpp'])
                                .' | PPN: '.FormatHelper::rupiah($totals['ppn_amount'])
                                .' | Total: '.FormatHelper::rupiah($totals['total']);
                        })
                        ->helperText(fn (Get $get): string => 'Terbilang: '.Terbilang::convert(self::calculateFormTotals($get)['total'])),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Faktur No.')->placeholder('(Draft)')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('date')->label('Tanggal')->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('customer_name')->label('Pelanggan')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('payment_type')
                    ->label('Bayar')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'credit' ? 'Kredit' : 'Cash'),
                Tables\Columns\TextColumn::make('due_date')
                    ->label('Jatuh Tempo')
                    ->formatStateUsing(fn ($state) => $state ? FormatHelper::dateIndonesian($state) : '-')
                    ->color(fn (Invoice $record) => $record->isOverdue() ? 'danger' : null),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))->alignEnd(),
                Tables\Columns\TextColumn::make('remaining')
                    ->label('Sisa Tagihan')
                    ->getStateUsing(fn (Invoice $record) => $record->status === 'terbit' ? FormatHelper::rupiah($record->remainingAmount()) : '-')
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Lunas?')
                    ->badge(fn (Invoice $record): bool => $record->status === 'terbit')
                    ->formatStateUsing(fn (string $state, Invoice $record): string => $record->status !== 'terbit' ? '-' : match ($state) {
                        'lunas' => 'Lunas',
                        'sebagian' => 'Sebagian',
                        default => 'Belum Lunas',
                    })
                    ->color(fn (string $state, Invoice $record): string => $record->status !== 'terbit' ? 'gray' : match ($state) {
                        'lunas' => 'success',
                        'sebagian' => 'warning',
                        default => 'danger',
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'void' ? 'Dibatalkan' : ucfirst($state))
                    ->color(fn (string $state) => match ($state) {
                        'terbit' => 'success',
                        'void' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status Dokumen')->options(['draft' => 'Draft', 'terbit' => 'Terbit', 'void' => 'Dibatalkan']),
                Filter::make('unpaid')
                    ->label('Piutang Belum Lunas')
                    ->query(fn (Builder $q) => $q->where('status', 'terbit')->where('payment_status', '!=', 'lunas')),
                Filter::make('overdue')
                    ->label('Lewat Jatuh Tempo')
                    ->query(fn (Builder $q) => $q->where('status', 'terbit')->where('payment_type', 'credit')->where('payment_status', '!=', 'lunas')->where('due_date', '<', today()->toDateString())),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    Action::make('pdf')
                        ->label('Cetak PDF')
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->url(fn (Invoice $record) => route('print.invoice', $record), shouldOpenInNewTab: true),
                    Action::make('issue')
                        ->label('Terbitkan')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn (Invoice $record) => $record->status === 'draft')
                        ->action(function (Invoice $record): void {
                            try {
                                app(DocumentTransitionService::class)->issueInvoice($record);
                                Notification::make()->title('Faktur diterbitkan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('pay')
                        ->label('Bayar')
                        ->icon('heroicon-o-banknotes')
                        ->color('primary')
                        ->visible(fn (Invoice $record) => $record->status === 'terbit' && $record->payment_status !== 'lunas')
                        ->form([
                            DatePicker::make('payment_date')->label('Tanggal Bayar')->default(today())->required(),
                            TextInput::make('amount')
                                ->label('Jumlah (Rp)')
                                ->integer()
                                ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                                ->stripCharacters('.')
                                ->minValue(1)
                                ->default(fn (Invoice $record) => $record->remainingAmount())
                                ->required(),
                            Select::make('method')
                                ->label('Metode')
                                ->options(['tunai' => 'Tunai', 'transfer' => 'Transfer'])
                                ->default('transfer')
                                ->required(),
                            Textarea::make('notes')->label('Catatan')->rows(2),
                        ])
                        ->action(function (Invoice $record, array $data): void {
                            try {
                                app(PaymentService::class)->recordPayment(
                                    $record,
                                    (int) $data['amount'],
                                    $data['payment_date'],
                                    $data['method'],
                                    $data['notes'] ?? null,
                                );
                                Notification::make()->title('Pembayaran dicatat')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('void')
                        ->label('Batalkan')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (Invoice $record) => $record->status === 'terbit')
                        ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                        ->action(function (Invoice $record, array $data): void {
                            try {
                                app(DocumentTransitionService::class)->voidInvoice($record, $data['reason']);
                                Notification::make()->title('Faktur dibatalkan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('copy_draft')
                        ->label('Salin sebagai Draft')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible(fn (Invoice $record): bool => $record->status === 'void')
                        ->action(function (Invoice $record) {
                            try {
                                $draft = app(DocumentTransitionService::class)->copyInvoiceAsDraft($record);
                                $notification = Notification::make()->title('Draft Faktur disalin')->success();
                                if ($draft->delivery_note_id) {
                                    $notification->body("Terhubung ke Surat Jalan {$draft->delivery_note_no} (item/qty terkunci, stok tidak dipotong ulang).");
                                } elseif ($record->delivery_note_id) {
                                    $notification->body('Relasi Surat Jalan lama dilepas karena sudah tidak aktif/terpakai — faktur ini berdiri sendiri.');
                                }
                                $notification->send();

                                return redirect(static::getUrl('edit', ['record' => $draft]));
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    DeleteAction::make(),
                ])->tooltip('Aksi'),
            ]);
    }

    public static function syncRecordTotals(Invoice $record): void
    {
        $record->load('items');

        $totals = app(InvoiceCalculatorService::class)->calculateTotals(
            $record->items->map(fn ($item): array => [
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
            ])->all(),
            $record->discount_type ?? 'nominal',
            (int) ($record->discount_value ?? 0),
            (bool) $record->ppn_active,
            (float) $record->ppn_rate,
        );

        foreach ($record->items->values() as $idx => $line) {
            $line->update(['sub_total' => $totals['line_subtotals'][$idx]]);
        }

        $record->update([
            'sub_total' => $totals['sub_total'],
            'discount_amount' => $totals['discount_amount'],
            'dpp' => $totals['dpp'],
            'ppn_amount' => $totals['ppn_amount'],
            'total' => $totals['total'],
        ]);
    }

    public static function saveAndPrintSummary(array $rawState): HtmlString
    {
        $customer = filled($rawState['customer_name'] ?? null) ? (string) $rawState['customer_name'] : '-';
        $items = array_filter($rawState['items'] ?? [], 'is_array');
        $lineCount = count($items);
        $ppnActive = (bool) ($rawState['ppn_active'] ?? Setting::current()->default_ppn_active);
        $ppnRate = (float) ($rawState['ppn_rate'] ?? Setting::current()->ppn_rate);
        $ppnLabel = $ppnActive
            ? 'Aktif ('.rtrim(rtrim(number_format($ppnRate, 2, ',', '.'), '0'), ',').'%)'
            : 'Nonaktif';

        $totals = app(InvoiceCalculatorService::class)->calculateTotals(
            self::normalizeItems($items),
            $rawState['discount_type'] ?? 'nominal',
            self::parseRupiah($rawState['discount_value'] ?? 0),
            $ppnActive,
            $ppnRate,
        );

        return new HtmlString(implode('<br>', [
            '<strong>Pelanggan:</strong> '.e($customer),
            '<strong>Jumlah baris:</strong> '.$lineCount.' barang',
            '<strong>Total:</strong> '.e(FormatHelper::rupiah($totals['total'])),
            '<strong>PPN:</strong> '.e($ppnLabel),
            '<br>Setelah terbit, faktur <strong>tidak bisa diedit</strong> (hanya bisa dibatalkan/void).',
        ]));
    }

    public static function parseRupiah(mixed $value): int
    {
        return is_string($value) ? (int) str_replace('.', '', $value) : (int) ($value ?? 0);
    }

    /**
     * `$get('items')` bypasses child `stripCharacters('.')` casts inside a Repeater.
     *
     * @param  array<int|string, array<string, mixed>>  $items
     * @return array<int|string, array<string, mixed>>
     */
    private static function normalizeItems(array $items): array
    {
        return array_map(fn (array $row): array => [
            ...$row,
            'unit_price' => self::parseRupiah($row['unit_price'] ?? 0),
        ], $items);
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    private static function formItems(Get $get): array
    {
        return self::normalizeItems($get('items') ?? []);
    }

    /**
     * @return array{sub_total: int, discount_amount: int, dpp: int, ppn_amount: int, total: int}
     */
    private static function calculateFormTotals(Get $get): array
    {
        return app(InvoiceCalculatorService::class)->calculateTotals(
            self::formItems($get),
            $get('discount_type') ?? 'nominal',
            self::parseRupiah($get('discount_value') ?? 0),
            (bool) ($get('ppn_active') ?? Setting::current()->default_ppn_active),
            (float) ($get('ppn_rate') ?? 11),
        );
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'view' => Pages\ViewInvoice::route('/{record}'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }
}
