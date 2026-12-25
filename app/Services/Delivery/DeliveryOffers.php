<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use Illuminate\Support\Facades\Cache;

/**
 * DL-11: the price the buyer was shown, kept on the server for an hour and bound to the session and the cart. The submit
 * takes it instead of asking a service again. Nothing of it comes from the request.
 */
final class DeliveryOffers
{
    public const SECONDS = 3600;

    /** A fallback is not asked again on every click of the form. */
    public const DEGRADED_REUSE_SECONDS = 120;

    public function put(int $cartId, string $method, string $fingerprint, DeliveryPrice $price): void
    {
        Cache::put($this->key($cartId, $method), ['for' => $fingerprint, 'at' => now()->getTimestamp(), 'price' => $price->toArray()], self::SECONDS);
    }

    /**
     * @return array{price: DeliveryPrice, age: int}|null the offer made for exactly this calculation
     */
    public function get(int $cartId, string $method, string $fingerprint): ?array
    {
        $offer = Cache::get($this->key($cartId, $method));

        if (! is_array($offer) || ! hash_equals($fingerprint, (string) ($offer['for'] ?? ''))) {
            return null;
        }

        $price = DeliveryPrice::fromArray((array) $offer['price']);

        return $price === null ? null : ['price' => $price, 'age' => now()->getTimestamp() - (int) $offer['at']];
    }

    private function key(int $cartId, string $method): string
    {
        return 'delivery:offer:'.sha1(session()->getId().'|'.$cartId.'|'.$method);
    }
}
