<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Access\ViewerContext;
use App\Services\Themes\ActiveTheme;
use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;
use App\Support\TelegramMode;
use App\View\Composers\CookieBannerComposer;
use Illuminate\Http\Request;

/**
 * AN-02, AN-03, AN-09: whether the Yandex Metrika counter belongs to a page and how it starts. No queries: the settings
 * are cached.
 */
final class MetrikaConfig
{
    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    public function __construct(
        private readonly MarketingSettings $settings,
        private readonly LegalSettings $legal,
        private readonly ActiveTheme $theme,
        private readonly ViewerContext $viewer,
    ) {}

    /**
     * The counter of the shop for this visitor, null when none may be printed (switched off, not production, a preview,
     * the Mini App without its setting).
     */
    public function counterId(): ?int
    {
        $id = (string) $this->settings->metrika_counter_id;

        if (! $this->settings->metrika_enabled || preg_match('/^\d{1,12}$/D', $id) !== 1 || (int) $id === 0) {
            return null;
        }

        if (! app()->environment('production') && ! config('shop.metrika_any_environment')) {
            return null;
        }

        if ($this->theme->isPreview() || $this->viewer->isPreview() || (TelegramMode::active() && ! $this->settings->metrika_miniapp)) {
            return null;
        }

        return (int) $id;
    }

    /**
     * Whether add and remove events are worth building (the Livewire components).
     */
    public function tracksEcommerce(): bool
    {
        return $this->settings->metrika_ecommerce && $this->counterId() !== null;
    }

    /**
     * The counter of one page.
     *
     * AN-10: a page whose address holds a UUID gets no counter unless it says the address is replaced before the counter
     * starts («Спасибо»). The order history of the account (addresses and links with UUIDs) is not counted.
     *
     * @return array{id: int, params: array<string, bool|string>, load: bool, ecommerce: bool}|null
     */
    public function forPage(Request $request, bool $addressReplaced = false): ?array
    {
        $id = $this->counterId();

        if ($id === null || $request->is('account/orders', 'account/orders/*')) {
            return null;
        }

        if (! $addressReplaced && preg_match(self::UUID, $request->getPathInfo()) === 1) {
            return null;
        }

        $params = [
            'clickmap' => true,
            'trackLinks' => true,
            'accurateTrackBounce' => true,
            'webvisor' => $this->settings->metrika_webvisor,
        ];

        // «Спасибо» holds a link with a one-time Telegram token and the data of the request: no link tracking, click map or
        // Webvisor there (the CSS classes of the link are a second layer only).
        if ($addressReplaced) {
            $params = [...$params, 'clickmap' => false, 'trackLinks' => false, 'webvisor' => false];
        }

        if ($this->settings->metrika_ecommerce) {
            $params['ecommerce'] = 'dataLayer';
        }

        return ['id' => $id, 'params' => $params, 'load' => ! $this->awaitsConsent($request), 'ecommerce' => $this->settings->metrika_ecommerce];
    }

    /**
     * AN-03: without a consent banner there is nothing to wait for.
     */
    private function awaitsConsent(Request $request): bool
    {
        return $this->settings->metrika_require_consent
            && $this->legal->cookie_banner_enabled
            && trim($this->legal->cookie_banner_text) !== ''
            && $request->cookie(CookieBannerComposer::COOKIE) === null;
    }

    /**
     * AN-10: pages with the buyer's data, whose content Webvisor must not record.
     */
    public static function hidesContent(Request $request): bool
    {
        return $request->is('account', 'account/*', 'checkout', 'order/*', 'tg/me', 'tg/phone');
    }

    /**
     * AN-01: the counter was pasted by hand (SF-84), so it would count twice.
     */
    public static function pastedByHand(SeoSettings $seo): bool
    {
        return str_contains($seo->head_code.$seo->body_code, 'mc.yandex.ru/metrika');
    }
}
