<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-04, SH-02: the contour of a delivery service. */
enum ShipmentEnvironment: string
{
    case Test = 'test';
    case Production = 'production';
}
