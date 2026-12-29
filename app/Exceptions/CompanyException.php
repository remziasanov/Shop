<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A refused action on a company (CO-01…CO-10): the message is for the person who asked, `$field` is the form field.
 */
class CompanyException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'company')
    {
        parent::__construct($message);
    }
}
