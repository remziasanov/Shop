<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-05: how far a driver was checked; shown to the owner next to the service. */
enum DriverStatus: string
{
    case NotImplemented = 'not_implemented';
    case Unverified = 'unverified';
    case TestContour = 'test_contour';
    case Production = 'production';
    /** The built-in test service (DL-15). */
    case Fake = 'fake';

    public function label(): string
    {
        return __('delivery.driver_status.'.$this->value);
    }

    /** DL-05: the owner must tick «I will check the first orders» before it can be switched on. */
    public function needsAcceptance(): bool
    {
        return $this === self::Unverified;
    }
}
