<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Services\Seo\LlmsTxtBuilder;
use App\Settings\MarketingSettings;
use Illuminate\Http\Response;

/**
 * `/llms.txt` (FD-26). In closed mode it answers 503 like the other storefront pages (StorefrontOpen). No session, no cookie.
 */
final class LlmsTxtController
{
    public function __invoke(LlmsTxtBuilder $builder, MarketingSettings $settings): Response
    {
        abort_unless($settings->llms_enabled, 404);

        return response($builder->build(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
