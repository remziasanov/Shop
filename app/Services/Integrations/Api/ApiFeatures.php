<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Settings\IntegrationSettings;

/**
 * API-01: the switch of the API. Only reads cached settings, so a shop with the API off pays nothing.
 */
final class ApiFeatures
{
    public function enabled(): bool
    {
        return app(IntegrationSettings::class)->api_enabled;
    }

    /** The API was switched on at least once (menu, background steps and cleanup follow this mark, NF-175). */
    public function seen(): bool
    {
        return app(IntegrationSettings::class)->api_seen;
    }
}
