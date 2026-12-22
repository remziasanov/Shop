<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Services\Feeds\YmlFeedBuilder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/feeds/yml.xml` (FD-11): the published file of the private disk. No session, no cookie; 404 while the feed is off or
 * not built yet. It never starts a build.
 */
final class FeedController
{
    public function __invoke(Request $request, YmlFeedBuilder $builder): Response
    {
        abort_unless($builder->enabled() && $builder->isPublished(), 404);

        $response = response()->file($builder->publishedPath(), [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=600',
        ]);

        // Sets 304 on a matching If-Modified-Since.
        $response->isNotModified($request);

        return $response;
    }
}
