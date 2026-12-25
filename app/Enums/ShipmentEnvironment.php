<?php

declare(strict_types=1);

namespace App\Enums;

/** SH-02: the carrier environment a shipment was created in. */
enum ShipmentEnvironment: string
{
    case Test = 'test';
    case Production = 'production';
}
