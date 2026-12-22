<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Settings\MarketingSettings;
use Illuminate\Http\Response;

/**
 * `/{key}.txt` (FD-16): the key file of IndexNow, also while the shop is closed. No session, no cookie.
 */
final class IndexNowKeyController
{
    public function __invoke(string $key, MarketingSettings $settings): Response
    {
        abort_unless($settings->indexnow_enabled && filled($settings->indexnow_key) && hash_equals((string) $settings->indexnow_key, $key), 404);

        return response($key, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
