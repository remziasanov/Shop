<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\OutboundUrlProblem;
use RuntimeException;

/**
 * An outgoing address was refused. The message is translated and safe to show; it never holds the address.
 */
final class OutboundUrlException extends RuntimeException
{
    public function __construct(public readonly OutboundUrlProblem $problem)
    {
        parent::__construct($problem->message());
    }
}
