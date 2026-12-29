<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Settings\IntegrationSettings;

/**
 * AR-01: the switches of the rules. Only reads cached settings.
 */
final class AutomationFeatures
{
    public function enabled(): bool
    {
        return app(IntegrationSettings::class)->automation_enabled;
    }

    /** The rules were switched on at least once (menu, maintenance, cleanup). */
    public function seen(): bool
    {
        return app(IntegrationSettings::class)->automation_seen;
    }
}
