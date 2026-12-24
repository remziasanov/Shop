<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Settings\WarehouseSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SJ-10, RC-01: the admin routes of a warehouse feature answer 404 while its switch is off. The parameter is the name
 * of the settings property, e.g. `journal_enabled`.
 */
class RequireWarehouseFeature
{
    public function __construct(private readonly WarehouseSettings $settings) {}

    public function handle(Request $request, Closure $next, string $switch): Response
    {
        abort_unless($this->settings->{$switch} === true, 404);

        return $next($request);
    }
}
