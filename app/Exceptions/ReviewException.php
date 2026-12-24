<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A refused review action with a message for the person (RV).
 */
final class ReviewException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
