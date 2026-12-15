<?php

namespace App\Providers\Filament;

use App\Filament\Support\InitialsAvatarProvider;
use App\Filament\Widgets\CoverageByRegion;
use App\Filament\Widgets\OverviewStats;
use App\Http\Middleware\RequireTwoFactor;
use Filament\Enums\ThemeMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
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
 * The internal panel for admin, case officers, supervisors, delegates and
 * council. Arabic and right-to-left; every label comes from lang/ar.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            // Livewire's wire:navigate: a click swaps the content instead of
            // reloading the page, so the stylesheet, Alpine and Livewire stay
            // initialised. Nothing new is installed -- Livewire already drives
            // Filament. The field PWA is a plain route and is unaffected.
            ->spa()
            ->path('admin')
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
            /*
             | T-200 — «ما صغّرتها, بحيث يكون العرض أصغر من هيك والمعلومات
             | تكون واضحة», 1 November, over a screenshot of the files list
             | with the sidebar drawn round in red.
             |
             | Filament's own sidebar is 20rem — three hundred and twenty
             | pixels of mostly empty column beside a table of nine columns
             | that was being squeezed for them. Sixteen is the narrowest
             | that still holds the longest row in the navigation, «طلبات
             | المسار الصحي», without clipping it: fifteen was tried first
             | and cut it to «طلبات المسار ال…». The other four-and-a-half
             | rems go back to the files.
             |
             | `sidebarWidth()` is Filament's own setting, so the drawer on a
             | phone, the collapsed rail and the content offset all move with
             | it; a stylesheet override would have moved one of the three.
             */
            ->sidebarWidth('16rem')
            ->defaultThemeMode(ThemeMode::System)
            ->navigationGroups([
                NavigationGroup::make(__('sanabel.nav.beneficiaries')),
                NavigationGroup::make(__('sanabel.nav.assessment')),
                NavigationGroup::make(__('sanabel.nav.money')),
                NavigationGroup::make(__('sanabel.nav.modules')),
                // T-487
                NavigationGroup::make(__('sanabel.nav.volunteering')),
                NavigationGroup::make(__('sanabel.nav.content')),
                NavigationGroup::make(__('sanabel.nav.reference')),
                NavigationGroup::make(__('sanabel.nav.system')),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([Pages\Dashboard::class])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            // The numbers first, then the detail behind them.
            ->widgets([
                OverviewStats::class,
                CoverageByRegion::class,
            ])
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
