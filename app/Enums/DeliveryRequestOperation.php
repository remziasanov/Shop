<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-14: operation of a request to a delivery service. */
enum DeliveryRequestOperation: string
{
    case Check = 'check';
    case Token = 'token';
    case Quote = 'quote';
    case Points = 'points';
    case Create = 'create';
    case Info = 'info';
    case Label = 'label';
    case Cancel = 'cancel';
    case Track = 'track';
    case Hint = 'hint';
}
