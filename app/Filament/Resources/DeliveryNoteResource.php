<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DeliveryNoteResource\Pages;
use App\Helpers\FormatHelper;
use App\Models\DeliveryNote;
use App\Models\Item;
use App\Models\Setting;
use App\Services\DocumentTransitionService;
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
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

class DeliveryNoteResource extends Resource
{
    protected static ?string $model = DeliveryNote::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    protected static ?string $modelLabel = 'Surat Jalan';

    protected static ?string $pluralModelLabel = 'Surat Jalan';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $form): Schema
    {
        $setting = Setting::current();

        return $form->schema([
            Section::make('Informasi Surat Jalan')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextInput::make('number')->label('No. Surat Jalan')->disabled()->placeholder('Otomatis saat Terbit'),
                    DatePicker::make('date')->label('Tanggal')->default(today())->required(),
                    CustomerResource::selectField('shipping_address'),
                    TextInput::make('reference_no')->label('Referensi (No. PO / No. Penawaran)')->maxLength(100),
                    TextInput::make('customer_name')->label('Nama Pelanggan (Cetakan)')->required()->maxLength(255),
                    TextInput::make('driver_name')->label('Nama Sopir')->maxLength(100),
                    Textarea::make('shipping_address')->label('Alamat Pengiriman')->rows(2),
                    TextInput::make('vehicle_number')->label('No. Kendaraan')->maxLength(50),
                    TextInput::make('signer_name')->label('Penandatangan')->default($setting->signer_name),
                    Textarea::make('notes')->label('Catatan')->rows(2),
                ]),
            Section::make('Daftar Barang')
                ->columnSpanFull()
                ->schema([
                    Repeater::make('items')
                        ->relationship()
                        ->label('')
                        ->table([
                            TableColumn::make('Barang')->markAsRequired(),
                            TableColumn::make('Jumlah')->markAsRequired()->width('140px')->alignEnd(),
                        ])
                        ->addActionLabel('Tambah Barang')
                        ->minItems(1)
                        ->schema([
                            Item::selectField(true)
                                ->reactive()
                                ->afterStateUpdated(function ($state, Set $set): void {
                                    if ($state && ($item = Item::find($state))) {
                                        $set('item_code', $item->code);
                                        $set('item_name', $item->name);
                                        $set('item_alt_code', $item->alt_code);
                                        $set('unit', $item->unit);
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
                                ]),
                            Hidden::make('item_code'),
                            Hidden::make('item_name'),
                            Hidden::make('item_alt_code'),
                            Hidden::make('unit'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withExists([
                'invoices as has_active_invoice' => fn (Builder $q): Builder => $q->where('status', '!=', 'void'),
            ]))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('No. Surat Jalan')->placeholder('(Draft)')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('date')->label('Tanggal')->formatStateUsing(fn ($state) => FormatHelper::dateIndonesian($state))->sortable(),
                Tables\Columns\TextColumn::make('customer_name')->label('Pelanggan')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('reference_no')->label('Referensi'),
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
            ->defaultSort('id', 'desc')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    Action::make('pdf')
                        ->label('Cetak PDF')
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->url(fn (DeliveryNote $record) => route('print.delivery-note', $record), shouldOpenInNewTab: true),
                    Action::make('issue')
                        ->label('Terbitkan')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn (DeliveryNote $record) => $record->status === 'draft')
                        ->action(function (DeliveryNote $record): void {
                            try {
                                app(DocumentTransitionService::class)->issueDeliveryNote($record);
                                Notification::make()->title('Surat Jalan diterbitkan & stok dikurangi')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('convert_inv')
                        ->label('→ Faktur')
                        ->icon('heroicon-o-document-currency-dollar')
                        ->color('primary')
                        ->requiresConfirmation()
                        ->visible(fn (DeliveryNote $record): bool => $record->status === 'terbit' && ! $record->hasActiveInvoice())
                        ->action(function (DeliveryNote $record) {
                            try {
                                $inv = app(DocumentTransitionService::class)->convertDeliveryNoteToInvoice($record);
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
                        ->visible(fn (DeliveryNote $record) => $record->status === 'terbit')
                        ->form([Textarea::make('reason')->label('Alasan Pembatalan')->required()])
                        ->action(function (DeliveryNote $record, array $data): void {
                            try {
                                app(DocumentTransitionService::class)->voidDeliveryNote($record, $data['reason']);
                                Notification::make()->title('Surat Jalan dibatalkan & stok dikembalikan')->success()->send();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    Action::make('copy_draft')
                        ->label('Salin sebagai Draft')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible(fn (DeliveryNote $record): bool => $record->status === 'void')
                        ->action(function (DeliveryNote $record) {
                            try {
                                $draft = app(DocumentTransitionService::class)->copyDeliveryNoteAsDraft($record);
                                Notification::make()->title('Draft Surat Jalan disalin')->success()->send();

                                return redirect(static::getUrl('edit', ['record' => $draft]));
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();
                            }
                        }),
                    DeleteAction::make(),
                ])->tooltip('Aksi'),
            ]);
    }

    public static function saveAndPrintSummary(array $rawState): HtmlString
    {
        $customer = filled($rawState['customer_name'] ?? null) ? (string) $rawState['customer_name'] : '-';
        $lineCount = count(array_filter($rawState['items'] ?? [], 'is_array'));

        return new HtmlString(implode('<br>', [
            '<strong>Pelanggan:</strong> '.e($customer),
            '<strong>Jumlah baris:</strong> '.$lineCount.' barang',
            '<br>Setelah terbit, surat jalan <strong>tidak bisa diedit</strong> (hanya bisa dibatalkan/void).',
        ]));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDeliveryNotes::route('/'),
            'create' => Pages\CreateDeliveryNote::route('/create'),
            'view' => Pages\ViewDeliveryNote::route('/{record}'),
            'edit' => Pages\EditDeliveryNote::route('/{record}/edit'),
        ];
    }
}
