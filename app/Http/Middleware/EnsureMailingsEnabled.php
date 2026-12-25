<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Mailing;
use App\Services\Marketing\MarketingFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ML-13: the pages of mailings do not exist while the feature is off.
 */
final class EnsureMailingsEnabled
{
    public function __construct(private readonly MarketingFeatures $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->features->isEnabled(Mailing::kind()), 404);

        return $next($request);
    }
}
