<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Services\Promo\PromoLinkResolver;
use App\Settings\ReengagementSettings;

/**
 * ML-18: where a link of a mailing may lead: a page of the shop (a relative path or an address on the host of APP_URL)
 * or an https address on one of the allowed external hosts. Nothing else, so there is no open redirect.
 */
final class MailingUrls
{
    /**
     * The canonical destination: the path of a page of the shop, or the absolute external address; null when refused.
     */
    public function normalize(string $url): ?string
    {
        if ($url === '' || strlen($url) > PromoLinkResolver::MAX_URL || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return null;
        }

        if ($url[0] === '/') {
            return $this->isPage($url) ? $url : null;
        }

        $parts = $this->parts($url);

        if ($parts === null) {
            return null;
        }

        $own = $this->parts((string) config('app.url'), strict: false);

        if ($own !== null && $parts['host'] === $own['host'] && $parts['port'] === $own['port']) {
            // The scheme of APP_URL itself, or https.
            if ($parts['scheme'] !== 'https' && $parts['scheme'] !== $own['scheme']) {
                return null;
            }

            // A shop in a folder of the host: the folder is part of APP_URL, not of the page.
            $folder = rtrim($own['path'], '/');
            $path = $parts['path'];

            if ($folder !== '' && ($path === $folder || str_starts_with($path, $folder.'/'))) {
                $path = substr($path, strlen($folder));
            }

            $path = ($path === '' ? '/' : $path).$parts['rest'];

            return $this->isPage($path) ? $path : null;
        }

        return $this->isAllowedExternal($url) ? $url : null;
    }

    /** A path of the shop; `/%5c…` is the written form of `/\…`, which leads to another host (NF-120). */
    private function isPage(string $path): bool
    {
        return PromoLinkResolver::isInternalPath($path) && preg_match('~^/(?:%5c|%2f)~i', $path) !== 1;
    }

    public function isAllowedExternal(string $url): bool
    {
        if (strlen($url) > PromoLinkResolver::MAX_URL || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }

        $parts = $this->parts($url);

        return $parts !== null && $parts['scheme'] === 'https' && $parts['port'] === null
            && in_array($parts['host'], array_map('strtolower', app(ReengagementSettings::class)->allowed_link_hosts), true);
    }

    /** The absolute address of a normalized destination. */
    public function absolute(string $destination): string
    {
        return str_starts_with($destination, '/') ? rtrim((string) config('app.url'), '/').$destination : $destination;
    }

    /**
     * An address with a plain ASCII host and no user part; the default port of its scheme counts as none.
     *
     * @return array{scheme: string, host: string, port: int|null, path: string, rest: string}|null
     */
    private function parts(string $url, bool $strict = true): ?array
    {
        if (preg_match('~^(https?)://([^/?#]*)([^?#]*)(.*)$~si', $url, $m) !== 1) {
            return null;
        }

        $scheme = strtolower($m[1]);

        if (($strict && preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $m[2]) !== 1) || str_contains($m[2], '@')) {
            return null;
        }

        [$host, $port] = array_pad(explode(':', $m[2], 2), 2, null);
        $port = $port === null || (int) $port === ($scheme === 'https' ? 443 : 80) ? null : (int) $port;

        return ['scheme' => $scheme, 'host' => strtolower($host), 'port' => $port, 'path' => $m[3], 'rest' => $m[4]];
    }
}
