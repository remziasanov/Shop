<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Variants\VariantLabel;

/**
 * The rows of «Жду поступления» in the customer account (BS-09). A product the group does not see any more keeps its
 * row (so it can be cancelled) but gets no link.
 */
final class WaitingList
{
    public function __construct(
        private readonly BackInStockService $service,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * @return list<array{id: int, name: string, variant: string|null, url: string|null, date: string, channel: string}>
     */
    public function rows(Customer $customer): array
    {
        $subscriptions = $this->service->ownedBy($customer)->waiting()->orderByDesc('id')->get();

        if ($subscriptions->isEmpty()) {
            return [];
        }

        $visible = Product::query()->storefront()->whereKey($subscriptions->pluck('product_id')->all())->pluck('slug', 'id');
        $names = Product::withTrashed()->whereKey($subscriptions->pluck('product_id')->all())->pluck('name', 'id');
        $variants = ProductVariant::withTrashed()->whereKey($subscriptions->pluck('variant_id')->filter()->all())->get();
        $labels = $this->labels->forMany($variants);
        $rows = [];

        foreach ($subscriptions as $subscription) {
            $slug = $visible[$subscription->product_id] ?? null;

            $rows[] = [
                'id' => $subscription->id,
                'name' => (string) ($names[$subscription->product_id] ?? ''),
                'variant' => $subscription->variant_id !== null ? ($labels[$subscription->variant_id] ?? null) : null,
                'url' => $slug !== null
                    ? route('product.show', $subscription->variant_id !== null ? ['slug' => $slug, 'variant' => $subscription->variant_id] : ['slug' => $slug], false)
                    : null,
                'date' => (string) $subscription->created_at?->format('d.m.Y'),
                'channel' => $subscription->channel->label(),
            ];
        }

        return $rows;
    }
}
