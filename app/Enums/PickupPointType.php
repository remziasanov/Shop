<?php

declare(strict_types=1);

namespace App\Enums;

/** PP-02: kind of a pickup point. */
enum PickupPointType: string
{
    case Office = 'office';
    case Locker = 'locker';
}
