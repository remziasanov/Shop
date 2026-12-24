<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A receipt was refused (RC-03…RC-08); the message is a Russian text safe to show to the staff.
 */
final class ReceivingException extends SalesException
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public static function make(string $key, array $replace = []): self
    {
        return new self(__('receiving.errors.'.$key, $replace));
    }
}
