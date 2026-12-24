<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CustomerResource\Pages;
use App\Models\Customer;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use UnitEnum;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $modelLabel = 'Pelanggan';

    protected static ?string $pluralModelLabel = 'Pelanggan';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Data Pelanggan')
                ->columns(2)
                ->schema(self::formFields()),
        ]);
    }

    /**
     * @return array<int, Component>
     */
    public static function formFields(): array
    {
        return [
            TextInput::make('name')->label('Nama Pelanggan')->required()->maxLength(255),
            TextInput::make('phone')->label('Telepon')->maxLength(50),
            TextInput::make('npwp')->label('NPWP (Opsional)')->maxLength(50),
            Textarea::make('address')->label('Alamat (Tampil di Kepada Yth.)')->rows(3)->columnSpanFull(),
            Textarea::make('notes')->label('Catatan')->rows(2)->columnSpanFull(),
        ];
    }

    public static function selectField(string $addressField = 'customer_address'): Select
    {
        return Select::make('customer_id')
            ->label('Pelanggan')
            ->relationship('customer', 'name')
            ->searchable()
            ->searchDebounce(300)
            ->optionsLimit(50)
            ->required()
            ->reactive()
            ->createOptionForm(self::formFields())
            ->createOptionModalHeading('Tambah Pelanggan Baru')
            ->afterStateUpdated(function ($state, Set $set) use ($addressField): void {
                if ($state && ($c = Customer::find($state))) {
                    $set('customer_name', $c->name);
                    $set($addressField, $c->address);
                }
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('phone')->label('Telepon'),
                Tables\Columns\TextColumn::make('address')->label('Alamat')->limit(50),
                Tables\Columns\TextColumn::make('npwp')->label('NPWP')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make(),
                ])->tooltip('Aksi'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }
}
