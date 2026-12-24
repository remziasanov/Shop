<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use RuntimeException;

/**
 * A refused stocktake operation; the message is a translated text for the staff member (IV-01…IV-12).
 */
final class StocktakeException extends RuntimeException
{
    public static function because(string $key, array $replace = []): self
    {
        return new self(__('stocktaking.errors.'.$key, $replace));
    }
}
