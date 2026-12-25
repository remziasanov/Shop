<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-04: what is declared to a service as the value of a parcel. */
enum DeclaredValue: string
{
    case Items = 'items';
    case None = 'none';
}
