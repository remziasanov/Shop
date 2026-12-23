<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * RP-22: a relative period of a saved view («the last 7 days» stays the last 7 days tomorrow).
 */
enum ViewPeriod: string
{
    case Today = 'today';
    case Week = '7d';
    case Month = '30d';
    case ThisMonth = 'month';

    public function label(): string
    {
        return __('table_views.period.'.$this->value);
    }

    /**
     * @return array{created_from: string, created_until: string}
     */
    public function dates(): array
    {
        $today = CarbonImmutable::today();
        $from = match ($this) {
            self::Today => $today,
            self::Week => $today->subDays(6),
            self::Month => $today->subDays(29),
            self::ThisMonth => $today->startOfMonth(),
        };

        return ['created_from' => $from->format('Y-m-d'), 'created_until' => $today->format('Y-m-d')];
    }

    /**
     * The relative period equal to the two dates, if any. An open end counts as today.
     */
    public static function detect(?string $from, ?string $until): ?self
    {
        if ($from === null) {
            return null;
        }

        foreach (self::cases() as $case) {
            $dates = $case->dates();

            if ($dates['created_from'] === substr($from, 0, 10) && ($until === null || $dates['created_until'] === substr($until, 0, 10))) {
                return $case;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
