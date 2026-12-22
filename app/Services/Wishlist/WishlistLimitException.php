<?php

declare(strict_types=1);

namespace App\Services\Wishlist;

use RuntimeException;

/**
 * WL-04: the list of the visitor is full. The message is ready to be shown.
 */
final class WishlistLimitException extends RuntimeException
{
    public function __construct(int $count)
    {
        parent::__construct(trans_choice('wishlist.errors.limit', $count, ['count' => $count]));
    }
}
