<?php

declare(strict_types=1);

namespace App\Enums;

/** WD-03: the level of the inheritance chain a weight or a size came from. */
enum MeasureSource: string
{
    case Variant = 'variant';
    case Product = 'product';
    case Category = 'category';
    case Settings = 'settings';

    /** A value nobody measured for this unit. */
    public function isDefault(): bool
    {
        return $this === self::Category || $this === self::Settings;
    }
}
