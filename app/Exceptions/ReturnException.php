<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A return was refused (RT-02…RT-13); the message is a Russian text safe to show to the staff.
 */
final class ReturnException extends SalesException
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public static function make(string $key, array $replace = []): self
    {
        return new self(__('returns.errors.'.$key, $replace));
    }
}
