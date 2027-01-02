<?php

namespace App\Filament\Resources;

use App\Filament\Resources\QuotationResource\Pages;
use App\Helpers\FormatHelper;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Setting;
use App\Services\DocumentTransitionService;
use App\Services\InvoiceCalculatorService;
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
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\RawJs;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class QuotationResource extends Resource
{
    protected static ?string $model = Quotation::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    protected static ?string $modelLabel = 'Surat Penawaran';

    protected static ?string $pluralModelLabel = 'Surat Penawaran';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $form): Schema
    {
        $setting = Setting::current();

        return $form->schema([
            Section::make('Informasi Penawaran')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextInput::make('number')->label('No. Penawaran')->disabled()->placeholder('Otomatis saat disimpan'),
                    DatePicker::make('date')->label('Tanggal')->default(today())->required(),
                    DatePicker::make('valid_until')
                        ->label('Berlaku Sampai')
                        ->afterOrEqual('date')
                        ->validationMessages([
                            'after_or_equal' => 'Tanggal berlaku sampai tidak boleh lebih awal dari tanggal penawaran.',
                        ])
                        ->default(today()->addDays(14))
                        ->required(),
                    Select::make('payment_type')
                        ->label('Syarat Pembayaran')
                        ->options(['cash' => 'Cash', 'credit' => 'Kredit'])
                        ->default('cash')
                        ->required(),
                    CustomerResource::selectField('customer_address'),
                    TextInput::make('subject')->label('Perihal (Opsional)')->maxLength(255),
                    TextInput::make('customer_name')->label('Nama Pelanggan (Cetakan)')->required()->maxLength(255),
                    Textarea::make('customer_address')->label('Alamat Pelanggan (Cetakan)')->rows(2),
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
                        ->live()
                        ->schema([
                            Item::selectField(true, true)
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
                                        InvoiceResource::parseRupiah($get('unit_price') ?? 0),
                                    ),
                                )),
                            Hidden::make('item_code'),
                            Hidden::make('item_name'),
                            Hidden::make('item_alt_code'),
                            Hidden::make('unit'),
                            Hidden::make('sub_total'),
                        ]),
                ]),
            Section::make('Diskon, PPN & Syarat')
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
                    TextInput::make('signer_name')->label('Penandatangan')->default($setting->signer_name)->columnSpanFull(),
                    Textarea::make('terms')
                        ->label('Syarat & Ketentuan')
                        ->default($setting->default_quotation_terms)
                        ->rows(3)
                        ->columnSpanFull(),
                    TextEntry::make('summary_preview')
                        ->label('Ringkasan Total')
                        ->columnSpanFull()
                        ->weight(FontWeight::SemiBold)
                        ->state(function (Get $get): string {
                            // `$get('items')` bypasses child `stripCharacters('.')` casts inside a Repeater.
                            $items = array_map(fn (array $row): array => [
                                ...$row,
                                'unit_price' => is_string($row['unit_price'] ?? null)
                                    ? (int) str_replace('.', '', $row['unit_price'])
                                    : (int) ($row['unit_price'] ?? 0),
                            ], $get('items') ?? []);

                            $totals = app(InvoiceCalculatorService::class)->calculateTotals(
                                $items,
                                $get('discount_type') ?? 'nominal',
                                (int) ($get('discount_value') ?? 0),
                                (bool) ($get('ppn_active') ?? $setting->default_ppn_active),
                                (float) ($get('ppn_rate') ?? 11),
                            );

                            return 'Sub Total: '.FormatHelper::rupiah($totals['sub_total'])
                                .' | Diskon: '.FormatHelper::rupiah($totals['discount_amount'])
                                .' | PPN: '.FormatHelper::rupiah($totals['ppn_amount'])
                                .' | Total: '.FormatHelper::rupiah($totals['total']);
                        }),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withExists([
                'deliveryNotes as has_active_delivery_note' => fn (Builder $q): Builder => $q->where('status', '!=', 'void'),
                'invoices as has_active_invoice' => fn (Builder $q): Builder => $q->where('status', '!=', 'void'),
            ]))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('No. Penawaran')->placeholder('(Draft)')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('date')->label('Tanggal')->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('valid_until')->label('Berlaku s/d')->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state)),
                Tables\Columns\TextColumn::make('customer_name')->label('Pelanggan')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state) => FormatHelper::rupiah((int) $state))->alignEnd(),
                Tables\Columns\TextColumn::make('effective_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'void' ? 'Dibatalkan' : ucfirst($state))
                    ->color(fn (string $state) => match ($state) {
                        'terbit' => 'info',
                        'disetujui' => 'success',
                        'ditolak', 'kedaluwarsa' => 'warning',
                        'void' => 'danger',
                        default => 'gray',
                    }),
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
                        ->url(fn (Quotation $record) => route('print.quotation', $record), shouldOpenInNewTab: true),
                    Action::make('convert_sj')
                        ->label('→ Surat Jalan')
                        ->icon('heroicon-o-truck')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->visible(fn (Quotation $record): bool => in_array($record->effective_status, ['terbit', 'disetujui'], true) && ! $record->hasActiveConversion())
                        ->action(function (Quotation $record) {
                            try {
                                $dn = app(DocumentTransitionService::class)->convertQuotationToDeliveryNote($record);
                                Notification::make()->title('Surat Jalan Draft dibuat')->success()->send();

                                return redirect(DeliveryNoteResource::getUrl('edit', ['record' => $dn]));
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('convert_inv')
                        ->label('→ Faktur')
                        ->icon('heroicon-o-document-currency-dollar')
                        ->color('primary')
                        ->requiresConfirmation()
                        ->visible(fn (Quotation $record): bool => in_array($record->effective_status, ['terbit', 'disetujui'], true) && ! $record->hasActiveConversion())
                        ->action(function (Quotation $record) {
                            try {
                                $inv = app(DocumentTransitionService::class)->convertQuotationToInvoice($record);
                                Notification::make()->title('Faktur Draft dibuat')->success()->send();

                                return redirect(InvoiceResource::getUrl('edit', ['record' => $inv]));
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('void')
                        ->label('Batalkan')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (Quotation $record) => ! in_array($record->status, ['draft', 'void'], true))
                        ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                        ->action(function (Quotation $record, array $data): void {
                            try {
                                app(DocumentTransitionService::class)->voidQuotation($record, $data['reason']);
                                Notification::make()->title('Penawaran dibatalkan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('copy_draft')
                        ->label('Salin sebagai Draft')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible(fn (Quotation $record): bool => $record->status === 'void')
                        ->action(function (Quotation $record) {
                            try {
                                $draft = app(DocumentTransitionService::class)->copyQuotationAsDraft($record);
                                Notification::make()->title('Draft Penawaran disalin (klik Simpan untuk menerbitkan)')->success()->send();

                                return redirect(static::getUrl('edit', ['record' => $draft]));
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    DeleteAction::make(),
                ])->tooltip('Aksi'),
            ]);
    }

    public static function syncRecordTotals(Quotation $record): void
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

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListQuotations::route('/'),
            'create' => Pages\CreateQuotation::route('/create'),
            'view' => Pages\ViewQuotation::route('/{record}'),
            'edit' => Pages\EditQuotation::route('/{record}/edit'),
        ];
    }
}
