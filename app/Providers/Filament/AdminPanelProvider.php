<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Avatars\InitialsAvatarProvider;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MyTelegram;
use App\Livewire\Admin\PriceRecalcBanner;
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
            ->login()
            ->passwordReset()
            // Import/export results arrive in the bell (TZ section 9, D-037).
            ->databaseNotifications()
            // TG-07 (staff part of TS-02): the staff member links their own Telegram from the user menu.
            ->userMenuItems([
                Action::make('telegram')
                    ->label(fn (): string => __('telegram.staff.menu'))
                    ->url(fn (): string => MyTelegram::getUrl())
                    ->icon('heroicon-o-paper-airplane'),
            ])
            // D-204: no third-party avatar service.
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->brandName(fn (): string => $this->brandName())
            ->colors([
                'primary' => Color::Blue,
            ])
            // Order of groups per AD-03.
            ->navigationGroups([
                __('shop.navigation.sales'),
                __('shop.navigation.catalog'),
                __('shop.navigation.warehouse'),
                __('shop.navigation.prices'),
                __('promo_admin.navigation.group'),
                __('shop.navigation.content'),
                __('shop.navigation.settings'),
                __('shop.navigation.system'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->pages([Dashboard::class])
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            // PR-05: price recalculation progress above the page content.
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): string => Blade::render('@livewire($banner)', ['banner' => PriceRecalcBanner::class]))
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
            ]);
    }

    private function brandName(): string
    {
        return ShopName::get();
    }
}
