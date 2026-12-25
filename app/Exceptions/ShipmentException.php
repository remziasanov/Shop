<?php

declare(strict_types=1);

namespace App\Exceptions;

/** SH-04: the checks before a service is asked; `errors` by form field. */
class ShipmentException extends SalesException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', array_values($errors)));
    }
}
