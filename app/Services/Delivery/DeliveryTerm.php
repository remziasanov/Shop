<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/** The delivery term of a price, «1 день», «3–5 дней», «до 5 дней»; null when none is set. */
final class DeliveryTerm
{
    public static function format(?int $min, ?int $max): ?string
    {
        if ($min === null && $max === null) {
            return null;
        }

        if ($max === null || $min === $max) {
            $days = (int) ($max ?? $min);

            return trans_choice('delivery.term.days', $days, ['count' => $days]);
        }

        if ($min === null || $min === 0) {
            return trans_choice('delivery.term.up_to', $max, ['count' => $max]);
        }

        return trans_choice('delivery.term.range', $max, ['from' => $min, 'count' => $max]);
    }
}
