<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Enums\DeliveryKind;
use App\Filament\Pages\Settings\ManageGeneralSettings;
use App\Filament\Pages\Settings\ManageLegalSettings;
use App\Filament\Pages\Settings\ManageNotificationSettings;
use App\Filament\Pages\Settings\ManageSalesSettings;
use App\Filament\Pages\SystemStatus;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Pages\PageResource;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use App\Services\Content\DefaultPageTemplates;
use App\Services\Content\LegalPageStatus;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Sales\CheckoutMethods;
use App\Services\System\EnvironmentChecker;
use App\Services\System\Heartbeat;
use App\Services\Telegram\TelegramBotSetup;
use App\Services\Users\PermissionService;
use App\Settings\GeneralSettings;
use App\Settings\HelpSettings;
use App\Settings\LegalSettings;
use App\Settings\NotificationSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;

/**
 * The «Запуск магазина» checklist (HN-02, HN-03, D-430): a registry of steps in code, no table. The conditions reuse
 * the checks of «Состояние» and of the dashboard widgets.
 */
final class SetupChecklist
{
    /** The name a fresh install gets from the settings migration. */
    public const DEFAULT_SHOP_NAME = 'Магазин';

    /** The pages that are drafts after install (SF-70). */
    public const INFO_PAGE_SLUGS = ['o-kompanii', 'dostavka-i-oplata', 'kontakty'];

    /** How long «everything is done» is remembered, so a finished shop pays no queries (NF-184). */
    public const COMPLETE_TTL_SECONDS = 600;

    private const CACHE_PREFIX = 'help.checklist.complete.';

    public function __construct(
        private readonly PermissionService $permissions,
    ) {}

    /**
     * Every step, in display order.
     *
     * @return list<SetupStep>
     */
    public function steps(): array
    {
        return [
            $this->step('order_notifications', ['settings.notifications.update'],
                fn (): bool => app(EnvironmentChecker::class)->orderNotificationsReach(),
                fn (): ?bool => $this->notificationsQuick(),
                fn (): string => ManageNotificationSettings::getUrl()),
            $this->step('shop_contacts', ['settings.general.update'],
                fn (): bool => $this->hasContacts(),
                fn (): bool => $this->hasContacts(),
                fn (): string => ManageGeneralSettings::getUrl()),
            $this->step('seller_details', ['settings.legal.update'],
                fn (): bool => filled(app(LegalSettings::class)->seller_details),
                fn (): bool => filled(app(LegalSettings::class)->seller_details),
                fn (): string => ManageLegalSettings::getUrl()),
            $this->step('legal_pages', ['pages.view', 'pages.update'],
                fn (): bool => app(LegalPageStatus::class)->pendingTitles() === [],
                fn (): ?bool => null,
                fn (): string => PageResource::getUrl('index')),
            $this->step('info_pages', ['pages.view', 'pages.update'],
                fn (): bool => $this->infoPagesPublished(),
                fn (): ?bool => null,
                fn (): string => PageResource::getUrl('index')),
            $this->step('categories', ['categories.view', 'categories.create'],
                fn (): bool => Category::query()->where('is_active', true)->exists(),
                fn (): ?bool => null,
                fn (): string => CategoryResource::getUrl('index')),
            $this->step('products', ['products.view', 'products.create'],
                fn (): bool => Product::query()->where('is_active', true)->exists(),
                fn (): ?bool => null,
                fn (): string => ProductResource::getUrl('index')),
            $this->manual('delivery_methods', ['settings.sales.update'], fn (): string => ManageSalesSettings::getUrl(), fn (): array => $this->deliveryText()),
            $this->manual('payment_methods', ['settings.sales.update'], fn (): string => ManageSalesSettings::getUrl(), fn (): array => $this->paymentText()),
            $this->step('scheduler', ['system.view'],
                fn (): bool => ! app(Heartbeat::class)->isStale(5),
                fn (): bool => ! app(Heartbeat::class)->isStale(5),
                fn (): string => route('admin.help.cron')),
            $this->step('mail', ['system.view'],
                fn (): bool => app(EnvironmentChecker::class)->mailReady(),
                fn (): bool => app(EnvironmentChecker::class)->mailReady(),
                fn (): string => SystemStatus::getUrl()),
        ];
    }

    /**
     * @return list<string>
     */
    public function manualKeys(): array
    {
        return array_values(array_map(
            fn (SetupStep $step): string => $step->key,
            array_filter($this->steps(), fn (SetupStep $step): bool => $step->manual),
        ));
    }

    /**
     * Steps the staff member may carry out. Empty when none of them is about the shop's settings or server, so a
     * manager who may only edit pages or products sees no checklist (D-429).
     *
     * @return list<SetupStep>
     */
    public function visibleSteps(User $user): array
    {
        $steps = array_values(array_filter(
            $this->steps(),
            fn (SetupStep $step): bool => $this->permissions->allowsAll($user, $step->rights),
        ));

        foreach ($steps as $step) {
            if ($step->isShopStep()) {
                return $steps;
            }
        }

        return [];
    }

    /**
     * What the widget shows; null when it is off, hidden, has no step for the person, or everything is done.
     */
    public function state(User $user): ?ChecklistState
    {
        $settings = app(HelpSettings::class);

        if (! $settings->checklist_enabled || $settings->checklist_hidden) {
            return null;
        }

        $steps = $this->visibleSteps($user);

        if ($steps === []) {
            return null;
        }

        $key = self::CACHE_PREFIX.md5(implode(',', array_map(fn (SetupStep $step): string => $step->key, $steps)).'|'.implode(',', $settings->checklist_checked));
        $quickFailure = array_filter($steps, fn (SetupStep $step): bool => $step->quick() === false) !== [];

        if (! $quickFailure && Cache::get($key) === true) {
            return null;
        }

        $rows = array_map(fn (SetupStep $step): array => ['step' => $step, 'done' => $step->isDone()], $steps);
        $state = new ChecklistState($rows);

        if ($state->done() === $state->total()) {
            Cache::put($key, true, self::COMPLETE_TTL_SECONDS);

            return null;
        }

        return $state;
    }

    /**
     * @param  list<string>  $rights
     * @param  \Closure(): bool  $done
     * @param  \Closure(): ?bool  $quick
     * @param  \Closure(): string  $url
     */
    private function step(string $key, array $rights, \Closure $done, \Closure $quick, \Closure $url): SetupStep
    {
        return new SetupStep($key, $rights, false, $done, $quick, $url);
    }

    /**
     * @param  list<string>  $rights
     * @param  \Closure(): string  $url
     * @param  \Closure(): array{string, array<string, string>}  $text
     */
    private function manual(string $key, array $rights, \Closure $url, \Closure $text): SetupStep
    {
        $checked = fn (): bool => in_array($key, app(HelpSettings::class)->checklist_checked, true);

        return new SetupStep($key, $rights, true, $checked, $checked, $url, $text);
    }

    private function hasContacts(): bool
    {
        $general = app(GeneralSettings::class);
        $name = trim($general->shop_name);

        return $name !== '' && $name !== self::DEFAULT_SHOP_NAME
            && (array_filter($general->phones) !== [] || filled($general->email));
    }

    /** True or false without queries; null only when a personal Telegram message of a staff member could save it. */
    private function notificationsQuick(): ?bool
    {
        $mail = app(NotificationSettings::class);

        if (($mail->notify_shop_email && array_filter($mail->notify_emails) !== [])
            || ($mail->notify_shop_telegram && app(TelegramNotifier::class)->isEnabled())) {
            return true;
        }

        return app(TelegramBotSetup::class)->isConnected() ? null : false;
    }

    private function infoPagesPublished(): bool
    {
        $contents = Page::query()
            ->whereIn('slug', self::INFO_PAGE_SLUGS)
            ->where('is_active', true)
            ->pluck('content');

        return $contents->count() === count(self::INFO_PAGE_SLUGS)
            && $contents->every(fn (?string $content): bool => $this->isWritten((string) $content));
    }

    /** Own text (or a picture or video) instead of the template draft; empty paragraphs of the editor do not count. */
    private function isWritten(string $content): bool
    {
        $visible = html_entity_decode(strip_tags($content, ['img', 'video', 'iframe']), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return ! str_contains($content, DefaultPageTemplates::MARKER)
            && preg_replace('/[\s\x{00A0}]+/u', '', $visible) !== '';
    }

    /**
     * @return array{string, array<string, string>}
     */
    private function deliveryText(): array
    {
        $methods = [];
        $hidden = 0;

        $checkout = app(CheckoutMethods::class);

        foreach (app(SalesSettings::class)->delivery_methods as $method) {
            if (! ($method['is_active'] ?? false)) {
                continue;
            }

            // What the buyer is offered: a zones or carrier row whose function is off is hidden at checkout (DL-06).
            if (! $checkout->offers($method)) {
                $hidden++;

                continue;
            }

            $price = (int) ($method['price'] ?? 0);
            $kind = CheckoutMethods::kindOf($method);
            // Only a fixed row has a price of its own: the others take it from the zone tariff or the carrier answer.
            $text = '«'.$method['name'].'» — '.match ($kind) {
                DeliveryKind::Fixed => $price === 0 ? __('help.free') : Money::format($price),
                DeliveryKind::Zones => __('help.by_zones'),
                DeliveryKind::Carrier => __('help.by_carrier'),
            };
            $freeFrom = (int) ($method['free_from'] ?? 0);

            if ($freeFrom > 0 && ($kind !== DeliveryKind::Fixed || $price > 0)) {
                $text .= ', '.__('help.free_from', ['sum' => Money::format($freeFrom)]);
            }

            $methods[] = $text;
        }

        return match (true) {
            $methods !== [] => ['text', ['methods' => implode('; ', $methods)]],
            $hidden > 0 => ['text_hidden', []],
            default => ['text_none', []],
        };
    }

    /**
     * @return array{string, array<string, string>}
     */
    private function paymentText(): array
    {
        $names = [];

        foreach (app(SalesSettings::class)->payment_methods as $method) {
            if ($method['is_active'] ?? false) {
                $names[] = '«'.$method['name'].'»';
            }
        }

        return $names === [] ? ['text_none', []] : ['text', ['methods' => implode(', ', $names)]];
    }
}
