<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CR-05: the date the payment term is counted from.
 */
enum CreditDueFrom: string
{
    case Completed = 'completed';
    case Created = 'created';
}
