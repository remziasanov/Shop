<?php

declare(strict_types=1);

namespace App\Services\Tags;

use App\Settings\IntegrationSettings;

/**
 * AR-01: the switch of the tags. Only reads cached settings.
 */
final class TagFeatures
{
    public function enabled(): bool
    {
        return app(IntegrationSettings::class)->tags_enabled;
    }
}
