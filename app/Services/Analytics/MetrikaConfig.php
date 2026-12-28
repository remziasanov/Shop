<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\CookieCategory;
use App\Services\Access\ViewerContext;
use App\Services\Consent\ConsentState;
use App\Services\Themes\ActiveTheme;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;
use App\Support\SecretAddress;
use App\Support\TelegramMode;
use Illuminate\Http\Request;

/**
 * AN-02, AN-03, AN-09: whether the Yandex Metrika counter belongs to a page and how it starts. No queries: the settings
 * are cached.
 */
final class MetrikaConfig
{
    public function __construct(
        private readonly MarketingSettings $settings,
        private readonly ConsentState $consent,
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
     * Whether add and remove events are worth building (the Livewire components). CK-08: never for a visitor whose
     * analytics are off.
     */
    public function tracksEcommerce(): bool
    {
        return $this->settings->metrika_ecommerce && $this->counterId() !== null && ! $this->consent->refused(CookieCategory::Analytics);
    }

    /**
     * The counter of one page.
     *
     * AN-10: a page whose address holds a UUID gets no counter unless it says the address is replaced before the counter
     * starts («Спасибо»). The order history of the account (addresses and links with UUIDs) is not counted.
     *
     * CK-08: nothing while the visitor's analytics are off (the choice mode, or a stored refusal). In the simple mode an
     * unanswered banner leaves the counter pending (AN-03).
     *
     * @return array{id: int, params: array<string, bool|string>, load: bool, ecommerce: bool}|null
     */
    public function forPage(Request $request, bool $addressReplaced = false): ?array
    {
        if ($this->consent->refused(CookieCategory::Analytics)) {
            return null;
        }

        $id = $this->counterId();

        if ($id === null || ! $this->belongs($request, $addressReplaced)) {
            return null;
        }

        return ['id' => $id, 'params' => $this->params($addressReplaced), 'load' => ! $this->awaitsConsent(), 'ecommerce' => $this->settings->metrika_ecommerce];
    }

    /**
     * CK-06: how the counter of this page would start, whatever the consent: null (no counter here), `normal`, or
     * `private` (the address is replaced first). The banner prints it, never the number of the counter.
     */
    public function pageKind(Request $request, bool $addressReplaced = false): ?string
    {
        if ($this->counterId() === null || ! $this->belongs($request, $addressReplaced)) {
            return null;
        }

        return $addressReplaced ? 'private' : 'normal';
    }

    /**
     * CK-06: what the script needs to start the counter right after the choice; null without a counter. The caller
     * answers only when the choice allows analytics.
     *
     * @return array{id: int, params: array<string, bool|string>, privateParams: array<string, bool|string>, ecommerce: bool}|null
     */
    public function startData(): ?array
    {
        $id = $this->counterId();

        return $id === null ? null : ['id' => $id, 'params' => $this->params(false), 'privateParams' => $this->params(true), 'ecommerce' => $this->settings->metrika_ecommerce];
    }

    private function belongs(Request $request, bool $addressReplaced): bool
    {
        if ($request->is('account/orders', 'account/orders/*')) {
            return false;
        }

        return $addressReplaced || ! SecretAddress::holdsUuid($request);
    }

    /**
     * @return array<string, bool|string>
     */
    private function params(bool $addressReplaced): array
    {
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

        return $params;
    }

    /**
     * AN-03: without a consent banner there is nothing to wait for.
     */
    private function awaitsConsent(): bool
    {
        return $this->settings->metrika_require_consent && ! $this->consent->allows(CookieCategory::Analytics);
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
