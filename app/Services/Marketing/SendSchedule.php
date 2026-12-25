<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Settings\ReengagementSettings;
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
}
