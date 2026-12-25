<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Marketing\MarketingFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SG-01: the pages of segments do not exist while the feature is off.
 */
final class EnsureSegmentsEnabled
{
    public function __construct(private readonly MarketingFeatures $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->features->segments(), 404);

        return $next($request);
    }
}
