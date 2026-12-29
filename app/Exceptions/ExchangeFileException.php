<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * IX-03, IX-07: an exchange file cannot be fetched or read. The message is a translation key of
 * `integrations.exchange.errors`, never the text of a server or parser error (IX-10).
 */
final class ExchangeFileException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function key(): string
    {
        return 'integrations.exchange.errors.'.$this->reason;
    }
}
