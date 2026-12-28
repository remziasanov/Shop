<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\CookieCategory;
use App\Services\Consent\ConsentState;
use App\Settings\MarketingSettings;
use App\Support\StorefrontCookie;
use App\Support\TrustedHosts;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * AN-13, AN-15: finds the source of a visit and keeps the first one: in the session at once, after the cookie consent in
 * the long-lived cookie `shop_src` as well. Makes no queries (the settings are cached).
 */
final class TrafficSourceResolver
{
    public const SESSION_KEY = 'analytics.source';

    public const COOKIE = 'shop_src';

    private const COOKIE_DAYS = 90;

    /** AN-13: the search engines, host => source name. */
    private const SEARCH_ENGINES = [
        '/^(www\.|m\.)?(yandex\.(ru|com|by|kz|uz|com\.tr)|ya\.ru)$/' => 'yandex',
        '/^(www\.)?google\.([a-z]{2,3}|(com|co)\.[a-z]{2})$/' => 'google',
        '/^(www\.)?bing\.com$/' => 'bing',
        '/^(m\.)?go\.mail\.ru$/' => 'mail.ru',
        '/^(www\.)?duckduckgo\.com$/' => 'duckduckgo',
    ];

    public function __construct(
        private readonly MarketingSettings $settings,
        private readonly ConsentState $consent,
        private readonly Session $session,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->source_enabled;
    }

    /**
     * The source of this very request, null when it has none (a direct or internal visit).
     */
    public function detect(Request $request): ?TrafficSource
    {
        $referrer = $this->externalHost($request);
        $found = ['referrer_host' => $referrer, 'landing_path' => rawurldecode($request->getPathInfo()), 'source_seen_at' => now()->getTimestamp()];
        $source = TrafficSource::label($request->query('utm_source'));

        if ($source !== null) {
            // AN-17: the start address of the installed app is not a source, the channel shows it.
            if ($source === 'pwa') {
                return null;
            }

            foreach (TrafficSource::LABELS as $key) {
                $found[$key] = $request->query($key);
            }
        } elseif ($request->query('yclid') !== null && $request->query('yclid') !== '') {
            // The click id itself is not kept.
            $found['utm_source'] = 'yandex';
            $found['utm_medium'] = 'cpc';
        } elseif ($referrer !== null) {
            $engine = $this->engine($referrer);
            $found['utm_source'] = $engine ?? $referrer;
            $found['utm_medium'] = $engine !== null ? 'organic' : 'referral';
        } else {
            return null;
        }

        return TrafficSource::from($found);
    }

    /**
     * AN-16: what a new request records: the cookie (the first visit), otherwise the session.
     */
    public function current(Request $request): ?TrafficSource
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->fromCookie($request) ?? $this->fromSession();
    }

    /**
     * CK-10: the cookie is analytics; it is not read while the visitor keeps analytics off.
     */
    public function fromCookie(Request $request): ?TrafficSource
    {
        if ($this->consent->refused(CookieCategory::Analytics)) {
            return null;
        }

        $value = $request->cookie(self::COOKIE);

        return is_string($value) ? TrafficSource::decode($value) : null;
    }

    /**
     * AN-15: puts a found source into the session (never over an earlier one) and returns the cookie to send, if any.
     */
    public function remember(Request $request): ?Cookie
    {
        $refused = $this->consent->refused(CookieCategory::Analytics);

        if ($this->fromCookie($request) !== null) {
            return null;
        }

        // A cookie that cannot be decrypted (the key is kept with a null value) or parsed counts as empty and is erased.
        // A refused cookie is erased once the visitor has made that choice; an unanswered banner leaves it alone.
        $broken = $request->cookies->has(self::COOKIE) && (! $refused || $this->consent->choice() !== null);
        $source = $this->fromSession();

        if ($source === null && ($source = $this->detect($request)) !== null) {
            $this->session->put(self::SESSION_KEY, $source->toArray());
        }

        if ($source !== null && $this->consent->allows(CookieCategory::Analytics)) {
            return StorefrontCookie::make(self::COOKIE, $source->encode(), self::COOKIE_DAYS * 24 * 60, request: $request);
        }

        return $broken ? StorefrontCookie::build(self::COOKIE, '', 1, request: $request) : null;
    }

    private function fromSession(): ?TrafficSource
    {
        $values = $this->session->get(self::SESSION_KEY);

        return is_array($values) ? TrafficSource::from($values) : null;
    }

    /**
     * The host of an `http(s)` referrer of another site; own hosts (and their www. twins) do not count.
     */
    private function externalHost(Request $request): ?string
    {
        $parts = parse_url((string) $request->headers->get('referer'));

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $host = TrafficSource::host($parts['host'] ?? null);

        if ($host === null) {
            return null;
        }

        $own = [$request->getHost(), (string) TrustedHosts::canonical(), ...(array) config('shop.extra_hosts', [])];
        $bare = fn (string $value): string => preg_replace('/^www\./', '', rtrim(mb_strtolower(trim($value)), '.')) ?? $value;

        return in_array($bare($host), array_map(fn (mixed $value): string => $bare((string) $value), $own), true) ? null : $host;
    }

    private function engine(string $host): ?string
    {
        foreach (self::SEARCH_ENGINES as $pattern => $name) {
            if (preg_match($pattern, $host) === 1) {
                return $name;
            }
        }

        return null;
    }
}
