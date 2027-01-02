<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Avatars\InitialsAvatarProvider;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MySecurity;
use App\Filament\Pages\MyTelegram;
use App\Filament\Support\HelpSearchProvider;
use App\Filament\Support\PageHelp;
use App\Filament\Support\TwoFactorGraceBanner;
use App\Http\Middleware\EnsureStaffSecurity;
use App\Livewire\Admin\PriceRecalcBanner;
use App\Services\Users\StaffAppAuthentication;
use App\Support\ShopName;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path((string) config('shop.admin_path'))
            ->login(Login::class)
            ->passwordReset()
            // TF: the second step of the sign-in is Filament's; whether it is mandatory is decided by
            // EnsureStaffSecurity, not by `isRequired` (routes are cached on the server, D-372).
            ->multiFactorAuthentication([
                StaffAppAuthentication::make()->recoverable()->recoveryCodeCount(8),
            ])
            // Import/export results arrive in the bell (TZ section 9, D-037).
            // On the setup page of an overdue second step nothing else is loaded (TF-08).
            ->databaseNotifications(fn (): bool => ! request()->routeIs('filament.admin.pages.my-security'))
            // TG-07 (staff part of TS-02): the staff member links their own Telegram from the user menu.
            ->userMenuItems([
                Action::make('telegram')
                    ->label(fn (): string => __('telegram.staff.menu'))
                    ->url(fn (): string => MyTelegram::getUrl())
                    ->icon('heroicon-o-paper-airplane'),
                Action::make('security')
                    ->label(fn (): string => __('security.page.title'))
                    ->url(fn (): string => MySecurity::getUrl())
                    ->visible(fn (): bool => MySecurity::canAccess())
                    ->icon('heroicon-o-shield-check'),
            ])
            // D-204: no third-party avatar service.
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->brandName(fn (): string => $this->brandName())
            ->colors([
                'primary' => Color::Blue,
            ])
            // HN-11: records as before, plus settings pages, functions and help articles.
            ->globalSearch(HelpSearchProvider::class)
            // D-428: own theme, so the utilities of the shop's admin templates are compiled (built by Vite in CI).
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Order of groups per AD-03.
            ->navigationGroups([
                __('shop.navigation.sales'),
                __('shop.navigation.catalog'),
                __('shop.navigation.warehouse'),
                __('shop.navigation.prices'),
                __('promo_admin.navigation.group'),
                __('shop.navigation.content'),
                __('integrations.navigation.group'),
                __('shop.navigation.settings'),
                __('shop.navigation.system'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->pages([Dashboard::class])
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            // PR-05: price recalculation progress above the page content.
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): string => Blade::render('@livewire($banner)', ['banner' => PriceRecalcBanner::class]))
            // TF-07: the setup term of the second step (empty when it is off).
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): string => TwoFactorGraceBanner::render())
            // HN-07: «Как это работает» above the content of the settings pages.
            ->renderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, fn (array $scopes): string => PageHelp::render($scopes))
            // D-212: reload once when a tab left open during a deploy gets a 404 from its first Livewire update.
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('shared.livewire-reload-guard')->render())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            // TF-08: also on every Livewire update of the panel.
            ->authMiddleware([EnsureStaffSecurity::class], isPersistent: true);
    }

    private function brandName(): string
    {
        return ShopName::get();
    }
}
