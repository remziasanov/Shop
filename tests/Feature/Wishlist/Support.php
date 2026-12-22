<?php

declare(strict_types=1);

use App\Services\Wishlist\WishlistCookie;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The next request carries these favorites in the (plain) guest cookie.
 *
 * @param  list<int>|string  $ids
 */
function wlWithCookie(TestCase $test, array|string $ids): TestCase
{
    return $test->withCredentials()->withUnencryptedCookie(WishlistCookie::NAME, is_array($ids) ? implode('.', $ids) : $ids);
}

/** The value of the `shop_wl` cookie the response sets; null when it sets none. */
function wlCookieValue(TestResponse $response): ?string
{
    return $response->getCookie(WishlistCookie::NAME, false)?->getValue();
}
