<?php

declare(strict_types=1);

namespace App\Livewire\Storefront\Concerns;

use App\Enums\CarrierService;
use App\Services\Access\ViewerContext;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Sales\DeliveryOption;
use App\Support\AtomicRateLimiter;
use App\Support\ExternalAssets;
use Livewire\Attributes\Locked;

/**
 * PP-07, PP-08: the list of pickup points under a pickup method. Every value of these properties comes from the browser:
 * the point is looked up again in the shop copy on each render and again by OrderService.
 */
trait PicksPickupPoint
{
    public string $pickupPointId = '';

    public string $pointSearch = '';

    /** Rows shown; grows by a portion through {@see showMorePoints()} only. */
    #[Locked]
    public int $pointLimit = PickupPointSearch::PAGE;

    public bool $mapOpen = false;

    public function updatedPointSearch(): void
    {
        $this->pointLimit = PickupPointSearch::PAGE;
    }

    public function showMorePoints(): void
    {
        $this->pointLimit = $this->rows($this->pointLimit + PickupPointSearch::PAGE);
    }

    public function changePickupPoint(): void
    {
        $this->pickupPointId = '';
    }

    /** PP-08: the script of the map is put on the page only after this. */
    public function openPickupMap(): void
    {
        if (app(DeliveryFeatures::class)->pickupMap()) {
            $this->mapOpen = true;
            // The points route answers only a session that opened the map of a checkout.
            session()->put(ExternalAssets::MAP_SESSION_KEY, now()->getTimestamp());
        }
    }

    public function closePickupMap(): void
    {
        $this->mapOpen = false;
    }

    /** Never trusted, even locked: between one portion and the most the list gives. */
    private function rows(int $wanted): int
    {
        return min(PickupPointSearch::MAX_LIMIT, max(PickupPointSearch::PAGE, $wanted));
    }

    /**
     * The view data of the block; null when the chosen method is not a pickup one.
     *
     * @return array<string, mixed>|null
     */
    private function pickupState(?DeliveryOption $method, ?Destination $destination, ?Parcel $parcel): ?array
    {
        $rule = $method?->carrier;

        if ($method === null || $rule === null || $rule->service !== CarrierService::Pickup) {
            return null;
        }

        $state = ['method' => $method->key, 'waiting' => $destination === null, 'chosen' => null, 'points' => [], 'more' => false, 'map' => null, 'mapOffered' => false];

        if ($destination === null) {
            return $state;
        }

        $search = app(PickupPointSearch::class);
        $features = app(DeliveryFeatures::class);
        $point = $this->pickupPointId === '' ? null : $search->find($this->pickupPointId, $rule->carrier, $destination);

        if ($point !== null && $search->unfit($point, $parcel) === null) {
            return ['chosen' => $point] + $state;
        }

        $this->pickupPointId = '';

        // A visitor cannot search without end.
        $typed = $this->pointSearch;

        if ($typed !== '' && AtomicRateLimiter::hit('delivery:points:'.request()->ip(), 60) > 60) {
            $typed = '';
        }

        // PP-11: the point of the last order comes first.
        $found = $search->list($rule->carrier, $destination, $typed, $this->rows($this->pointLimit), app(ViewerContext::class)->customer()?->last_pickup_point_id);
        $state['points'] = array_values($found['points']->map(fn ($p): array => ['point' => $p, 'unfit' => $search->unfit($p, $parcel)])->all());
        $state['more'] = $found['more'] && $this->rows($this->pointLimit) < PickupPointSearch::MAX_LIMIT;
        $state['mapOffered'] = $features->pickupMap();
        $state['map'] = $this->mapOpen && $features->pickupMap() ? [
            'script' => ExternalAssets::pickupMapUrl(),
            'points' => route('checkout.pickup-points', ['method' => $method->key, 'region' => $destination->regionCode, 'city' => $destination->city]),
        ] : null;

        return $state;
    }
}
