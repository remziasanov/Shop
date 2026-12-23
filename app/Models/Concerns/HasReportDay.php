<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * The `day` of an aggregate row, kept as the string «Y-m-d» on every database (a `date` cast would store the time part
 * on SQLite and break equality and unique lookups).
 */
trait HasReportDay
{
    /**
     * @return Attribute<string, DateTimeInterface|string>
     */
    protected function day(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): string => substr((string) $value, 0, 10),
            set: fn (DateTimeInterface|string $value): string => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr($value, 0, 10),
        );
    }
}
