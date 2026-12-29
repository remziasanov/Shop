<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Settings\IntegrationSettings;

/**
 * IX-01: the switches of the exchange. Everything that is off asks the database nothing but the cached settings.
 */
final class ExchangeFeatures
{
    /** The section, the journal and the clean-up appear once the exchange was switched on. */
    public function seen(): bool
    {
        return app(IntegrationSettings::class)->exchange_seen;
    }

    public function enabled(): bool
    {
        return app(IntegrationSettings::class)->exchange_enabled;
    }

    public function importEnabled(): bool
    {
        $settings = app(IntegrationSettings::class);

        return $settings->exchange_enabled && $settings->exchange_import_enabled;
    }

    public function ordersEnabled(): bool
    {
        $settings = app(IntegrationSettings::class);

        return $settings->exchange_enabled && $settings->exchange_orders_enabled;
    }
}
