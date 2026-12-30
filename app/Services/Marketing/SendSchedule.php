<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * ML-04: the hours and weekdays advertising messages may go out, in the application time zone.
 */
final class SendSchedule
{
    public function isOpen(?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $settings = app(ReengagementSettings::class);
        $time = $now->format('H:i');

        return in_array($now->dayOfWeekIso, array_map('intval', $settings->send_weekdays), true)
            && $time >= $settings->send_from && $time < $settings->send_to;
    }

    /**
     * When the last of the letters leaves: the open hours of the allowed weekdays from `$from`, with the hourly and the
     * daily limit. Letters already waiting in the queue are not counted.
     */
    public function finishAt(CarbonInterface $from, int $letters, int $perHour, int $perDay): CarbonImmutable
    {
        $settings = app(ReengagementSettings::class);
        $weekdays = array_map('intval', $settings->send_weekdays);
        $cursor = CarbonImmutable::instance($from);
        $perHour = max(1, $perHour);
        $perDay = max(1, $perDay);

        for ($day = 0; $day < 1000 && $letters > 0; $day++) {
            $date = $cursor->startOfDay();

            if (in_array($date->dayOfWeekIso, $weekdays, true)) {
                $start = $cursor->max($date->setTimeFromTimeString($settings->send_from));
                $close = $date->setTimeFromTimeString($settings->send_to);
                $capacity = $start->lt($close) ? min($perDay, (int) floor($start->diffInSeconds($close) * $perHour / 3600)) : 0;

                if ($letters <= $capacity) {
                    return $start->addSeconds((int) ceil($letters * 3600 / $perHour));
                }

                $letters -= $capacity;
            }

            $cursor = $date->addDay();
        }

        return $cursor;
    }
}
