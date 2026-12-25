<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-06: what a carrier method delivers to. */
enum CarrierService: string
{
    case Pickup = 'pickup';
    case Courier = 'courier';
    case Post = 'post';
}
