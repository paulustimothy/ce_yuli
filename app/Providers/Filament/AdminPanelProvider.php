<?php

namespace App\Providers\Filament;

use App\Models\Setting;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->profile()
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
            ])
            ->strictAuthorization()
            ->brandName(function (): string {
                try {
                    return Setting::current()->company_name ?: 'Sistem Stok & Faktur';
                } catch (\Throwable) {
                }

                return config('app.name', 'Sistem Stok & Faktur');
            })
            ->colors([
                'primary' => Color::Blue,
                'gray' => Color::Slate,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString('<style>.fi-ta-cell .fi-ta-placeholder,.fi-select-input-placeholder,input::placeholder,textarea::placeholder{color:var(--gray-600)}.dark .fi-ta-cell .fi-ta-placeholder{color:var(--gray-400)}.dark .fi-select-input-placeholder,.dark input::placeholder,.dark textarea::placeholder{color:var(--gray-400)}</style>'),
            )
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
            ->resourceCreatePageRedirect('index')
            ->resourceEditPageRedirect('index')
            ->navigationGroups([
                NavigationGroup::make('Penjualan'),
                NavigationGroup::make('Stok'),
                NavigationGroup::make('Master Data'),
                NavigationGroup::make('Laporan'),
                NavigationGroup::make('Sistem'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
