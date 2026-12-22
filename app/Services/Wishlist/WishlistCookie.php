<?php

declare(strict_types=1);

namespace App\Services\Wishlist;

use App\Support\StorefrontCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * The guest favorites cookie `shop_wl` (WL-03, D-220): product ids joined by dots, newest first. Written by the server
 * only, through {@see StorefrontCookie}; not HttpOnly and not encrypted, so the storefront script can read it.
 * resources/js/wishlist.js applies the same validity rules.
 */
final class WishlistCookie
{
    public const NAME = 'shop_wl';

    public const MAX_ITEMS = 50;

    public const MAX_LENGTH = 600;

    public const DAYS = 180;

    /** Longer digit runs are no ids (they would saturate at PHP_INT_MAX). */
    public const MAX_DIGITS = 18;

    /**
     * The ids of the request's cookie. A malformed or oversized value counts as empty and is erased.
     *
     * @return list<int>
     */
    public function read(Request $request): array
    {
        $raw = $request->cookie(self::NAME);

        if ($raw === null || $raw === '') {
            return [];
        }

        $ids = $this->parse($raw);

        if ($ids === null) {
            $this->forget($request);

            return [];
        }

        return $ids;
    }

    /**
     * @return list<int>|null null when the value is not a valid list
     */
    public function parse(mixed $raw): ?array
    {
        if (! is_string($raw) || strlen($raw) > self::MAX_LENGTH || preg_match('/\A[0-9.]*\z/', $raw) !== 1) {
            return null;
        }

        $parts = array_values(array_filter(explode('.', $raw), fn (string $part): bool => $part !== ''));

        if (count($parts) > self::MAX_ITEMS) {
            return null;
        }

        $parts = array_filter($parts, fn (string $part): bool => strlen($part) <= self::MAX_DIGITS);

        return array_values(array_unique(array_filter(array_map(intval(...), $parts), fn (int $id): bool => $id > 0)));
    }

    /**
     * Queues the new list (the 180 days start again); an empty list erases the cookie.
     *
     * @param  list<int>  $ids
     */
    public function queue(array $ids, Request $request): void
    {
        if ($ids === []) {
            $this->forget($request);

            return;
        }

        Cookie::queue(StorefrontCookie::make(
            self::NAME,
            implode('.', array_slice($ids, 0, self::MAX_ITEMS)),
            self::DAYS * 24 * 60,
            httpOnly: false,
            request: $request,
        ));
    }

    public function forget(Request $request): void
    {
        // Same attributes as the cookie itself, otherwise a partitioned cookie of the Mini App survives.
        Cookie::queue(StorefrontCookie::build(self::NAME, '', 1, httpOnly: false, request: $request));
    }
}
