<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Settings\ContentSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CL-01: every collection address answers 404 while collections are off, without touching their tables.
 */
class EnsureCollectionsEnabled
{
    public function __construct(private readonly ContentSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->settings->collections_enabled, 404);

        return $next($request);
    }
}
