<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Settings\IntegrationSettings;

/**
 * WH-01: the switches of the webhooks. Only reads cached settings, so a shop with the function off pays nothing.
 */
final class WebhookFeatures
{
    public function enabled(): bool
    {
        return app(IntegrationSettings::class)->webhooks_enabled;
    }

    /** The function was switched on at least once (menu, maintenance and cleanup follow this mark, NF-175). */
    public function seen(): bool
    {
        return app(IntegrationSettings::class)->webhooks_seen;
    }
}
