<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Settings\MarketingSettings;

/**
 * The IndexNow key (FD-15): 32 hexadecimal characters, served as `/{key}.txt`. Not a secret. A new key lifts the pause.
 */
final class IndexNowKey
{
    public function ensure(): string
    {
        $settings = app(MarketingSettings::class);

        return filled($settings->indexnow_key) ? (string) $settings->indexnow_key : $this->regenerate();
    }

    public function regenerate(): string
    {
        $settings = app(MarketingSettings::class);
        $settings->indexnow_key = bin2hex(random_bytes(16));
        $settings->indexnow_paused_until = null;
        $settings->save();

        return (string) $settings->indexnow_key;
    }
}
