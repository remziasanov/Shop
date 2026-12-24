<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Settings\WarehouseSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * IV-01: the pages of the stocktakes do not exist while the feature is off.
 */
final class EnsureStocktakingEnabled
{
    public function __construct(private readonly WarehouseSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->settings->stocktaking_enabled, 404);

        return $next($request);
    }
}
