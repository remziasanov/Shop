<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\CarrierService;
use App\Http\Controllers\Controller;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Destination;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Sales\CheckoutMethods;
use App\Support\AtomicRateLimiter;
use App\Support\ExternalAssets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PP-08: the points of the map, from the shop copy only; no delivery service is asked. Open to a session whose checkout
 * page showed the map, 30 requests a minute.
 */
class PickupPointsController extends Controller
{
    public const PER_MINUTE = 30;

    public function __invoke(Request $request, DeliveryFeatures $features, CheckoutMethods $methods, PickupPointSearch $search): JsonResponse
    {
        abort_unless($features->pickupMap() && $request->session()->has(ExternalAssets::MAP_SESSION_KEY), 404);
        abort_if(AtomicRateLimiter::hit('delivery:map:'.$request->session()->getId(), 60) > self::PER_MINUTE, 429);

        $method = $methods->delivery(is_string($request->query('method')) ? $request->query('method') : null);
        $destination = Destination::make($request->query('region'), $request->query('city'));

        abort_unless($method?->carrier?->service === CarrierService::Pickup && $destination !== null, 404);

        return response()->json(['points' => $search->mapPoints($method->carrier->carrier, $destination)], 200, ['X-Content-Type-Options' => 'nosniff']);
    }
}
