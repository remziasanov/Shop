<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieCategory;
use App\Enums\CookieConsentButton;
use App\Enums\CookieConsentSource;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Analytics\TrafficSourceResolver;
use App\Support\StorefrontCookie;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * CK-06, CK-10: saves the choice of a visitor: the cookies to send (the choice itself and the removal of what was
 * refused), the journal line and what the script needs to start the counter.
 */
final class CookieConsentService
{
    public function __construct(
        private readonly ConsentState $state,
        private readonly CookieSettings $settings,
        private readonly CookieConsentJournal $journal,
        private readonly MetrikaConfig $metrika,
    ) {}

    /**
     * @return array{choice: CookieChoice, cookies: list<Cookie>}
     */
    public function save(CookieConsentButton $button, bool $analytics, bool $marketing, CookieConsentSource $source, Request $request): array
    {
        $choice = match ($button) {
            CookieConsentButton::All => new CookieChoice(true, true),
            CookieConsentButton::Necessary => new CookieChoice(false, false),
            CookieConsentButton::Save => new CookieChoice($analytics, $marketing),
        };
        $previous = $this->state->choice();
        $expires = now()->addDays($this->settings->choiceDays())->getTimestamp();
        $cookies = [
            StorefrontCookie::build(ConsentState::COOKIE, $choice->value(), $expires, false, request: $request),
            StorefrontCookie::build(ConsentState::UNTIL_COOKIE, (string) $expires, $expires, request: $request),
        ];

        $this->journal->record($choice, $previous, $button, $source, $request);

        return ['choice' => $choice, 'cookies' => [...$cookies, ...$this->removals($choice, $request)]];
    }

    /**
     * The counter for the reply to the script; null unless analytics are allowed and the counter may be printed.
     *
     * @return array{id: int, params: array<string, bool|string>, privateParams: array<string, bool|string>, ecommerce: bool}|null
     */
    public function counter(CookieChoice $choice): ?array
    {
        return $choice->analytics ? $this->metrika->startData() : null;
    }

    /**
     * Expired `Set-Cookie` headers of the refused categories, for the cookies the browser sent: the shop's own
     * `shop_src` and the listed counter cookies, for this host and its parent domain.
     *
     * @return list<Cookie>
     */
    private function removals(CookieChoice $choice, Request $request): array
    {
        $names = [];

        foreach ([CookieCategory::Analytics, CookieCategory::Marketing] as $category) {
            if ($choice->allows($category)) {
                continue;
            }

            $own = $category === CookieCategory::Analytics ? [TrafficSourceResolver::COOKIE] : [];

            foreach ([...$own, ...$this->settings->cleanupNames($category)] as $name) {
                if ($request->cookies->has($name)) {
                    $names[$name] = true;
                }
            }
        }

        $cookies = [];

        foreach (array_keys($names) as $name) {
            $expired = StorefrontCookie::build((string) $name, '', 1, false, request: $request);
            $cookies[] = $expired;

            foreach ($this->domains($request->getHost()) as $domain) {
                $cookies[] = $expired->withDomain($domain);
            }
        }

        return $cookies;
    }

    /**
     * @return list<string> the host and its parent domain; none for an IP address or a name without a dot
     */
    private function domains(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || ! str_contains($host, '.')) {
            return [];
        }

        $parts = explode('.', $host);

        return count($parts) > 2 ? [$host, implode('.', array_slice($parts, 1))] : [$host];
    }
}
