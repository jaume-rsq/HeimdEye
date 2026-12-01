<?php

namespace App\Providers\Filament;

use App\Filament\Auth\DemoLogin;
use App\Filament\Resources\Actions\ActionResource;
use App\Filament\Resources\Checks\CheckResource;
use App\Http\Middleware\AuthenticateWithCloudflareAccess;
use App\Http\Middleware\LogInTemplateAdmin;
use App\Http\Middleware\RedirectStudentsToTheirPanel;
use App\Support\Demo;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('HeimdEye')
            ->brandLogo(fn () => view('filament.brand'))
            ->brandLogoHeight('1.75rem')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->sidebarCollapsibleOnDesktop()
            // Campaneta: avisos dels desplegaments (completat o límit assolit).
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            ->navigationGroups([
                NavigationGroup::make('Checks'),
                NavigationGroup::make('Accions'),
                // Els menys usats, plegats d'entrada (el navegador recorda si l'usuari els obre).
                NavigationGroup::make('Inventari')->collapsed(),
                NavigationGroup::make('Administració')->collapsed(),
                NavigationGroup::make('Ajuda')->collapsed(),
            ])
            ->navigationItems([
                NavigationItem::make('Nou check')
                    ->group('Checks')
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->url(fn () => CheckResource::getUrl('create'))
                    ->isActiveWhen(fn () => request()->routeIs(CheckResource::getRouteBaseName().'.create'))
                    ->sort(2),
                // La demo pública, en una pestanya nova (no a la mateixa demo).
                NavigationItem::make('Demo')
                    ->group('Ajuda')
                    ->icon(Heroicon::OutlinedPlayCircle)
                    ->url(fn () => config('heimdeye.demo.url'), shouldOpenInNewTab: true)
                    ->visible(fn () => filled(config('heimdeye.demo.url')) && ! Demo::enabled())
                    ->sort(2),
                NavigationItem::make('Nova acció')
                    ->group('Accions')
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->url(fn () => ActionResource::getUrl('create'))
                    ->isActiveWhen(fn () => request()->routeIs(ActionResource::getRouteBaseName().'.create'))
                    ->sort(2),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            // Sense escriptori: /admin porta a la primera entrada del menú (el leaderboard).
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.partials.native-controls'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('partials.favicons'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.partials.compact-sidebar'))
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => view('filament.demo-banner'))
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => view('filament.queue-warning'))
            ->renderHook(PanelsRenderHook::PAGE_END, fn () => view('filament.back-button'))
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
            ->middleware([AuthenticateWithCloudflareAccess::class, LogInTemplateAdmin::class], isPersistent: true)
            ->authMiddleware([
                RedirectStudentsToTheirPanel::class,
            ]);

        // A la demo s'entra amb un botó, sense contrasenya. Amb Cloudflare Access el login el fa
        // Google Workspace, i en mode plantilla s'entra directament com a administrador: no cal formulari.
        if (Demo::enabled()) {
            $panel->login(DemoLogin::class);
        } elseif (! in_array(config('heimdeye.auth.mode'), ['cloudflare', 'plantilla'], true)) {
            $panel->login();
        }

        return $panel;
    }
}
