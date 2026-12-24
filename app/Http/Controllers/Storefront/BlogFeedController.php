<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Services\Blog\BlogFeedBuilder;
use App\Settings\ContentSettings;
use Illuminate\Http\Response;

/**
 * `/blog/rss.xml` (BL-20). No session, no cookie; 404 while the feed is off or there is nothing to list; in closed mode
 * 503 like the other storefront pages (StorefrontOpen).
 */
final class BlogFeedController
{
    public function __invoke(BlogFeedBuilder $builder, ContentSettings $settings): Response
    {
        abort_unless($settings->blog_rss_enabled, 404);

        $xml = $builder->build();
        abort_if($xml === null, 404);

        return response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=600']);
    }
}
