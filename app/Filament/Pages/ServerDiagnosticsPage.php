<?php

namespace App\Filament\Pages;

use App\Services\ServerDiagnosticsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use UnitEnum;

class ServerDiagnosticsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $navigationLabel = 'Diagnostik Server';

    protected static ?string $title = 'Diagnostik Server';

    protected static string|UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 12;

    protected string $view = 'filament.pages.server-diagnostics-page';

    /** @var list<array{group: string, label: string, status: string, value: string, detail: string}> */
    public array $results = [];

    public bool $hasRun = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwner() ?? false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runDiagnostics')
                ->label('Jalankan Cek')
                ->icon('heroicon-o-play')
                ->action('runDiagnostics'),
        ];
    }

    public function runDiagnostics(): void
    {
        $this->results = app(ServerDiagnosticsService::class)->runAll();
        $this->hasRun = true;
    }
}
