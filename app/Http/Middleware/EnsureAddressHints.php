<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Delivery\DeliveryFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AH-01, NF-131: the suggestion route exists only while the hints are on and only for a session that has opened a page
 * with address fields. Before the rate limit, so nothing is counted for a route that is not there.
 */
final class EnsureAddressHints
{
    public const SESSION_KEY = 'address_hints';

    public function __construct(private readonly DeliveryFeatures $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->features->hints() && $request->session()->get(self::SESSION_KEY) === true, 404);

        return $next($request);
    }
}
