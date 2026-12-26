<?php

namespace App\Filament\Pages;

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Services\BackupService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\RawJs;
use UnitEnum;

class CompanySettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Pengaturan Perusahaan';

    protected static ?string $title = 'Pengaturan Perusahaan';

    protected static string|UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 10;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', Setting::class) ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(Setting::current()->toArray());
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Section::make('Profil Perusahaan')
                    ->columns(2)
                    ->schema([
                        TextInput::make('company_name')->label('Nama Perusahaan')->required()->maxLength(255),
                        TextInput::make('company_tagline')->label('Tagline')->maxLength(255),
                        Textarea::make('company_address')->label('Alamat')->rows(2)->columnSpanFull(),
                        TextInput::make('company_city')->label('Kota (opsional, untuk Tanda Terima)')->maxLength(100),
                        TextInput::make('company_phone')->label('Telepon')->maxLength(50),
                        TextInput::make('company_email')->label('Email')->email()->maxLength(100),
                        TextInput::make('company_npwp')->label('NPWP (Opsional)')->maxLength(50),
                        FileUpload::make('logo_path')
                            ->label('Logo Perusahaan (PNG/JPG maks 2 MB)')
                            ->image()
                            ->acceptedFileTypes(['image/png', 'image/jpeg'])
                            ->maxSize(2048)
                            ->directory('logos')
                            ->disk('public'),
                        Toggle::make('show_logo_on_print')
                            ->label('Tampilkan Logo di Cetakan')
                            ->helperText('Nonaktif secara default agar cetakan identik dengan contoh faktur.'),
                    ]),
                Section::make('Rekening Bank & Penandatangan')
                    ->columns(2)
                    ->schema([
                        TextInput::make('bank_name')->label('Nama Bank')->maxLength(100),
                        TextInput::make('bank_account_number')->label('No. Rekening')->maxLength(100),
                        TextInput::make('bank_account_name')->label('Atas Nama')->maxLength(255),
                        TextInput::make('signer_name')->label('Nama Penandatangan (Hormat kami)')->maxLength(255),
                    ]),
                Section::make('Parameter Pajak, Stok & Kertas')
                    ->columns(3)
                    ->schema([
                        TextInput::make('ppn_rate')->label('Tarif PPN (%)')->numeric()->minValue(0)->maxValue(100)->required()->default(11),
                        Toggle::make('default_ppn_active')
                            ->label('PPN aktif secara default')
                            ->helperText('Nilai awal PPN pada form Faktur dan Penawaran baru.')
                            ->default(true),
                        TextInput::make('stamp_duty_threshold')
                            ->label('Batas Meterai (Rp)')
                            ->integer()
                            ->mask(RawJs::make('$money($input, \',\', \'.\', 0)'))
                            ->stripCharacters('.')
                            ->minValue(0)
                            ->required()
                            ->default(5000000),
                        TextInput::make('default_credit_days')->label('Tempo Kredit Default (Hari)')->numeric()->minValue(0)->required()->default(30),
                        Select::make('paper_size')
                            ->label('Ukuran Kertas Cetak')
                            ->options([
                                'A4' => 'A4 (Portrait)',
                                'Letter' => 'Letter (Portrait)',
                                'A5' => 'A5 (Landscape)',
                                'HalfLetter' => 'Continuous Form 9.5" × 5.5" (Area Cetak 8.5" × 5.5")',
                            ])
                            ->required(),
                        Toggle::make('allow_negative_stock')
                            ->label('Izinkan Stok Minus')
                            ->helperText('Default mati: penjualan ditolak bila stok kurang.'),
                        Textarea::make('default_quotation_terms')
                            ->label('Syarat & Ketentuan Default Penawaran')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
                Section::make('Format Penomoran Dokumen')
                    ->description('Nomor reset setiap tahun. Nomor awal dipakai saat counter tahun baru belum berjalan.')
                    ->schema([
                        Grid::make(3)->schema([
                            TextInput::make('invoice_prefix')->label('Prefix Faktur')->maxLength(20)->dehydrateStateUsing(fn (?string $state): string => $state ?? ''),
                            TextInput::make('invoice_digits')->label('Jumlah Digit Faktur')->numeric()->minValue(1)->maxValue(10)->required(),
                            TextInput::make('invoice_start_number')->label('Nomor Awal Faktur')->numeric()->minValue(1)->required(),
                        ]),
                        Grid::make(3)->schema([
                            TextInput::make('delivery_note_prefix')->label('Prefix Surat Jalan')->maxLength(20)->dehydrateStateUsing(fn (?string $state): string => $state ?? ''),
                            TextInput::make('delivery_note_digits')->label('Jumlah Digit Surat Jalan')->numeric()->minValue(1)->maxValue(10)->required(),
                            TextInput::make('delivery_note_start_number')->label('Nomor Awal Surat Jalan')->numeric()->minValue(1)->required(),
                        ]),
                        Grid::make(3)->schema([
                            TextInput::make('quotation_prefix')->label('Prefix Penawaran')->maxLength(20)->dehydrateStateUsing(fn (?string $state): string => $state ?? ''),
                            TextInput::make('quotation_digits')->label('Jumlah Digit Penawaran')->numeric()->minValue(1)->maxValue(10)->required(),
                            TextInput::make('quotation_start_number')->label('Nomor Awal Penawaran')->numeric()->minValue(1)->required(),
                        ]),
                        Grid::make(3)->schema([
                            TextInput::make('stock_in_prefix')->label('Prefix Stok Masuk')->maxLength(20)->dehydrateStateUsing(fn (?string $state): string => $state ?? ''),
                            TextInput::make('stock_in_digits')->label('Jumlah Digit Stok Masuk')->numeric()->minValue(1)->maxValue(10)->required(),
                            TextInput::make('stock_in_start_number')->label('Nomor Awal Stok Masuk')->numeric()->minValue(1)->required(),
                        ]),
                    ]),
                Section::make('Pengaturan Backup Otomatis')
                    ->columns(2)
                    ->schema([
                        TextInput::make('backup_time')
                            ->label('Jam Backup (HH:MM)')
                            ->placeholder('17:30')
                            ->regex('/^(?:[01]\d|2[0-3]):[0-5]\d$/')
                            ->validationMessages([
                                'regex' => 'Jam backup harus berformat HH:MM yang valid (00:00 sampai 23:59).',
                            ])
                            ->required(),
                        TextInput::make('backup_keep_count')
                            ->label('Jumlah Backup Disimpan')
                            ->helperText('Minimal 3 backup terbaru selalu dipertahankan.')
                            ->numeric()
                            ->minValue(3)
                            ->required(),
                        TextInput::make('backup_max_total_mb')
                            ->label('Batas Total Ukuran Folder Backup (MB)')
                            ->helperText('Default 300 MB. Jika terlampaui, backup terlama dihapus (tetap menyisakan minimal 3 backup terbaru).')
                            ->numeric()
                            ->minValue(10)
                            ->default(300)
                            ->required(),
                        TextInput::make('backup_extra_path')
                            ->label('Folder Salinan Tambahan (opsional)')
                            ->helperText('Catatan: folder ini tetap berada di akun hosting yang sama sehingga BUKAN pengganti salinan di luar hosting. Tetap unduh backup ke perangkat/penyimpanan lain.')
                            ->maxLength(255)
                            ->rules([
                                fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                    $error = BackupService::validateExtraPath((string) $value);
                                    if ($error !== null) {
                                        $fail($error);
                                    }
                                },
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testPrint')
                ->label('Cetak Uji')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(route('print.test-invoice'), shouldOpenInNewTab: true),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Simpan Pengaturan')
                                ->icon('heroicon-o-check')
                                ->submit('save'),
                        ])->alignment(Alignment::End),
                    ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $setting = Setting::current();
        $before = $setting->getAttributes();
        $setting->update($state);
        $after = $setting->fresh()?->getAttributes() ?? [];

        $ignoredFields = [
            'updated_at',
            'created_at',
            'last_backup_at',
            'last_backup_status',
            'last_backup_message',
            'backup_last_size_pruned_at',
        ];
        $changes = [];
        foreach (array_keys($state) as $field) {
            if (in_array($field, $ignoredFields, true) || preg_match('/secret|password|token|key/i', (string) $field) === 1) {
                continue;
            }

            $oldVal = $before[$field] ?? null;
            $newVal = $after[$field] ?? null;
            if ((string) $oldVal !== (string) $newVal) {
                $changes[$field] = ['old' => $oldVal, 'new' => $newVal];
            }
        }

        ActivityLog::record('pengaturan', 'Memperbarui pengaturan perusahaan', $setting, ['changes' => $changes]);

        Notification::make()
            ->title('Pengaturan berhasil disimpan')
            ->success()
            ->send();
    }
}
