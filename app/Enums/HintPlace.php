<?php

declare(strict_types=1);

namespace App\Enums;

/** AH-01 «Где показывать». */
enum HintPlace: string
{
    case Checkout = 'checkout';
    case Account = 'account';
    case Admin = 'admin';

    /** The switch of `DeliverySettings`. */
    public function setting(): string
    {
        return 'hints_in_'.$this->value;
    }
}
