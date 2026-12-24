<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Settings\ReviewSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * RV-01: every review route answers 404 while reviews are off.
 */
class EnsureReviewsEnabled
{
    public function __construct(private readonly ReviewSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->settings->enabled, 404);

        return $next($request);
    }
}
