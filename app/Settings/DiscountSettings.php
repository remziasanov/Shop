<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\DiscountFloor;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Автоскидки» (NF-89, D-234). Off after an update; while `enabled` is false no rule is calculated.
 */
class DiscountSettings extends Settings
{
    /** DS-01. */
    public bool $enabled;

    // DS-11: the lowest price (a line comment keeps the enum cast).
    public DiscountFloor $floor;

    public static function group(): string
    {
        return 'discounts';
    }
}
