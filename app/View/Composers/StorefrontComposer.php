<?php

declare(strict_types=1);

namespace App\View\Composers;

use App\Enums\StorefrontSection;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Services\Access\ViewerContext;
use App\Services\Cart\QuickOrderAccess;
use App\Services\Catalog\CategoryNode;
use App\Services\Catalog\CategoryTree;
use App\Services\Consent\ConsentState;
use App\Services\Content\MenuService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\Membership;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Sales\CartAvailability;
use App\Services\Themes\ActiveTheme;
use App\Services\Wishlist\WishlistService;
use App\Settings\AppearanceSettings;
use App\Settings\CustomerSettings;
use App\Settings\GeneralSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Shares storefront settings with the layout and its partials (SF-01, SF-02, SF-04).
 */
class StorefrontComposer
{
    public function __construct(
        private readonly GeneralSettings $general,
        private readonly AppearanceSettings $appearance,
        private readonly CategoryTree $tree,
        private readonly CartAvailability $cartAvailability,
        private readonly MenuService $menus,
        private readonly ViewerContext $viewer,
        private readonly CustomerSettings $customers,
        private readonly CustomerNotificationService $notifications,
        private readonly ActiveTheme $activeTheme,
        private readonly WishlistService $wishlist,
        private readonly QuickOrderAccess $quickOrder,
    ) {}

    /** @var array<string, mixed>|null Data built once per request (the composer runs for every storefront view and partial). */
    private ?array $data = null;

    private ?Request $dataRequest = null;

    public function compose(View $view): void
    {
        $request = request();

        // RL-07, NF-67: the cards fragment prints no layout, so menus, the account block and the like are not built.
        if ($request->routeIs('products.cards')) {
            $view->with($this->cardData());

            return;
        }

        if ($this->data === null || $this->dataRequest !== $request) {
            $this->data = $this->build();
            $this->dataRequest = $request;
        }

        $view->with($this->data);
    }

    /**
     * What a product card needs from the shop (besides the theme).
     *
     * @return array<string, mixed>
     */
    private function cardData(): array
    {
        return [
            'wishlistEnabled' => $this->wishlist->enabled(),
            'mobileColumns' => $this->appearance->mobile_columns === 1 ? 1 : 2,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function build(): array
    {
        $phones = array_values(array_filter($this->general->phones, fn ($phone) => trim($phone) !== ''));

        $menus = $this->menus->all();
        $access = $this->viewer->access();
        $customer = $this->viewer->customer();
        $wishlist = $this->wishlist->enabled();

        $quickOrder = $this->quickOrder->allowed();

        return $this->cardData() + [
            // QO-01: the link of the cart and the cabinet; in the header only with the separate setting.
            'quickOrderLink' => $quickOrder,
            'quickOrderHeader' => $quickOrder && $this->quickOrder->inHeader(),
            // WL-01, WL-05: the heart buttons and `<html data-wl>`; the mode is never part of a cached fragment.
            'wishlistMode' => $wishlist ? ($customer !== null ? 'customer' : 'guest') : null,
            // Tells the script whose list its sessionStorage copy is; a marker, not a secret.
            'wishlistOwner' => $wishlist && $customer !== null ? substr(hash('sha256', 'wishlist:'.$customer->uuid), 0, 16) : null,
            'shopName' => $this->general->shop_name,
            'shopTagline' => $this->general->tagline,
            'shopLogoUrl' => $this->general->logo ? Storage::disk('public')->url($this->general->logo) : null,
            'shopFaviconUrl' => $this->general->favicon ? Storage::disk('public')->url($this->general->favicon) : null,
            'shopPhones' => $phones,
            'shopEmail' => $this->general->email,
            'shopAddress' => $this->general->address,
            'shopWorkingHours' => $this->general->working_hours,
            'shopFooterText' => $this->general->footer_text,
            // Kept for views that still read them; the source is the active theme (TH-05), not the legacy fields.
            'primaryColor' => $this->activeTheme->current()->colors['primary'],
            'accentColor' => $this->activeTheme->current()->colors['accent'],
            'searchQuery' => is_string(request()->query('q')) ? request()->query('q') : '',
            'menuCategories' => $this->headerMenu($menus['header']),
            'footerMenu' => $menus['footer'],
            'footerPrivacyLink' => $menus['privacy'],
            'footerConsentLink' => $menus['consent'],
            // CK-07: «Настройки cookie», only while the banner with categories works.
            'cookieSettingsUrl' => app(ConsentState::class)->choiceMode() ? route('cookie-settings', [], false) : null,
            'sellerDetails' => $menus['seller'],
            'socialLinks' => $this->socialLinks(),
            // MB-10: messenger buttons.
            'telegramBotUrl' => $this->telegramBotUrl(),
            'whatsappUrl' => $this->whatsappUrl(),
            'cartEnabled' => $this->cartAvailability->enabled(),
            // CG-04: the header search needs the search and catalog sections.
            'catalogEnabled' => $access->allowsSection(StorefrontSection::Catalog),
            'searchEnabled' => $access->allowsSection(StorefrontSection::Search) && $access->allowsSection(StorefrontSection::Catalog),
            // CA-19: «Войти» / «Личный кабинет» in the header and the bottom bar; hidden when registration is off.
            'accountLinks' => $this->customers->registration_enabled || $customer !== null,
            'accountCustomerName' => $customer?->name,
            // CA-18: unread cabinet notifications (one count query for a signed-in customer, nothing for a guest).
            'accountUnread' => $customer !== null ? $this->notifications->unreadCount($customer) : 0,
            'previewGroup' => $this->viewer->isPreview() ? $this->viewer->group()->name : null,
            // CO-05: null (and nothing read) for a visitor without memberships.
            'buyingAs' => $this->buyingAs($customer),
        ];
    }

    /**
     * CO-05: the companies the customer may buy for and the chosen one.
     *
     * @return array{current: int|null, options: array<int, string>}|null
     */
    private function buyingAs(?Customer $customer): ?array
    {
        $access = app(CompanyAccess::class);

        if (! $access->participates($customer) || $customer === null) {
            return null;
        }

        $options = array_map(fn (Membership $membership): string => $membership->name, $access->orderable($customer));

        return $options === [] ? null : ['current' => $access->acting($customer)?->companyId, 'options' => $options];
    }

    /**
     * Header menu (SF-01, AD-61): the configured items (a category item carries its children as the second level);
     * with no active items - the root categories with their children.
     *
     * @param  list<array{label: string, url: string, children: list<array{label: string, url: string}>}>  $items
     * @return list<array{name: string, url: string, children: list<array{name: string, url: string}>}>
     */
    private function headerMenu(array $items): array
    {
        if ($items === []) {
            return $this->menuCategories();
        }

        return array_map(fn (array $item): array => [
            'name' => $item['label'],
            'url' => $item['url'],
            'children' => array_map(fn (array $child): array => ['name' => $child['label'], 'url' => $child['url']], $item['children']),
        ], $items);
    }

    /**
     * Social and messenger links from the general settings (SF-02); only http(s) URLs.
     *
     * @return list<array{title: string, url: string}>
     */
    private function socialLinks(): array
    {
        $links = [];

        foreach ($this->general->social_links as $link) {
            $url = trim((string) ($link['url'] ?? ''));

            if (preg_match('#^https?://#i', $url) === 1 && MenuItem::isSafeUrl($url)) {
                $title = trim((string) ($link['title'] ?? ''));
                $links[] = ['title' => $title !== '' ? $title : (string) parse_url($url, PHP_URL_HOST), 'url' => $url];
            }
        }

        return $links;
    }

    /**
     * MB-10: link to the shop's Telegram bot, only when a bot username is configured (shop.telegram_bot_username).
     */
    private function telegramBotUrl(): ?string
    {
        $username = ltrim(trim((string) config('shop.telegram_bot_username')), '@');

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $username) === 1 ? 'https://t.me/'.$username : null;
    }

    /**
     * MB-10: the WhatsApp link, taken from the social links of the general settings (a wa.me / whatsapp.com address);
     * there is no separate number field.
     */
    private function whatsappUrl(): ?string
    {
        foreach ($this->socialLinks() as $link) {
            $host = strtolower((string) parse_url($link['url'], PHP_URL_HOST));

            if ($host === 'wa.me' || $host === 'whatsapp.com' || str_ends_with($host, '.whatsapp.com')) {
                return $link['url'];
            }
        }

        return null;
    }

    /**
     * Two-level category menu (SF-01): active categories only (a parent that is inactive hides its subtree).
     *
     * @return list<array{name: string, url: string, children: list<array{name: string, url: string}>}>
     */
    private function menuCategories(): array
    {
        $menu = [];
        $access = $this->viewer->access();

        // CG-13: no category links for a group without the catalog section or for categories it may not open.
        if (! $access->allowsSection(StorefrontSection::Catalog)) {
            return [];
        }

        foreach ($this->tree->roots() as $root) {
            if (! $root->isActive || ! $access->canSeeCategory($root->id)) {
                continue;
            }

            $menu[] = [
                'name' => $root->name,
                'url' => route('catalog.category', $root->slug),
                'children' => array_values(array_map(
                    fn (CategoryNode $child): array => ['name' => $child->name, 'url' => route('catalog.category', $child->slug)],
                    array_filter($root->children, fn (CategoryNode $child): bool => $child->isActive && $access->canSeeCategory($child->id)),
                )),
            ];
        }

        return $menu;
    }
}
