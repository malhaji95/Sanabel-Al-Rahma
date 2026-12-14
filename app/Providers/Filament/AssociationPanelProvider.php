<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Inbox;
use App\Filament\Support\InitialsAvatarProvider;
use App\Http\Middleware\RequireTwoFactor;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * T-17 — the association panel. An association sees its own and referred cases
 * only; anything outside that scope is reachable only through the four-value
 * coordination lookup.
 */
class AssociationPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('association')
            // Livewire's wire:navigate: a click swaps the content instead of
            // reloading the page, so the stylesheet, Alpine and Livewire stay
            // initialised. Nothing new is installed -- Livewire already drives
            // Filament. The field PWA is a plain route and is unaffected.
            ->spa()
            ->path('association')
            // T-200 — the same narrowed sidebar as the admin panel.
            ->sidebarWidth('16rem')
            ->login()
            ->brandName(__('sanabel.app_name'))
            // The name-only version: a panel top bar is not room for the full lockup.
            ->brandLogo(config('brand.logo.wordmark'))
            ->brandLogoHeight('1.75rem')
            ->favicon(config('brand.icons.favicon'))
            ->colors([
                'primary' => Color::hex(config('brand.colors.primary')),
                'warning' => Color::hex(config('brand.colors.gold')),
            ])
            // Self-hosted, so the panels do not depend on an outside font host.
            // T-444 — a path, not asset(): this runs before TrustProxies, so
            // asset() here took the scheme of the proxy's plain-http hop.
            ->font(
                config('brand.font.family'),
                url: '/fonts/ibm-plex-sans-arabic.css',
                provider: LocalFontProvider::class,
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            /*
             | T-137 — the signed-in account's name in the bar, beside the
             | avatar Filament draws. The name itself sits inside the menu,
             | which is one click away on a screen somebody has open all day.
             */
            /*
             | T-179 — while the second factor is lifted from the server's
             | environment, every screen of every panel says so in red. See
             | the view for why it is drawn for everybody and not only for
             | the roles the gate is for.
             */
            ->renderHook(
                PanelsRenderHook::TOPBAR_BEFORE,
                fn (): View => view('filament.components.two-factor-off'),
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): View => view('filament.components.signed-in-as'),
            )
            ->discoverResources(in: app_path('Filament/Association/Resources'), for: 'App\\Filament\\Association\\Resources')
            ->discoverPages(in: app_path('Filament/Association/Pages'), for: 'App\\Filament\\Association\\Pages')
            // T-446 — every panel has an inbox behind its bell.
            ->pages([Pages\Dashboard::class, Inbox::class])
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
                RequireTwoFactor::class,
            ]);
    }
}
