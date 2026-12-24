<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\URL;

/**
 * The addresses of review messages: the signed page of a guest's order (RV-04), the signed refusal of reminders
 * (RV-27) and the reviews block of a product.
 */
final class ReviewLinks
{
    /** RV-04: days after completion the signed link of an order works. */
    public const ORDER_LINK_DAYS = 90;

    public static function product(Product $product): string
    {
        return route('product.show', $product->slug).'#reviews';
    }

    public static function order(Order $order): string
    {
        $until = ($order->completed_at ?? now())->copy()->addDays(self::ORDER_LINK_DAYS);

        return URL::temporarySignedRoute('reviews.order', $until, ['uuid' => $order->uuid]);
    }

    public static function unsubscribe(Order $order): string
    {
        return URL::signedRoute('reviews.unsubscribe', ['uuid' => $order->uuid]);
    }
}
