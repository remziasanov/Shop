<?php

declare(strict_types=1);

namespace App\Services\Wishlist;

use App\Models\Customer;
use App\Models\Product;
use App\Models\WishlistItem;
use App\Settings\CatalogSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * WL-08: on sign-in the favorites of the `shop_wl` cookie move into the customer's list (up to the limit, duplicates
 * skipped) and the cookie is erased. Nothing goes back to a cookie on sign-out. Repeating the call changes nothing.
 */
final class WishlistMerger
{
    public function __construct(
        private readonly CatalogSettings $settings,
        private readonly WishlistCookie $cookie,
    ) {}

    public function merge(Customer $customer, Request $request): void
    {
        // A switched-off feature keeps the cookie for the day it is switched on again.
        if (! $this->settings->wishlist_enabled) {
            return;
        }

        $ids = $this->cookie->read($request);

        if ($ids === []) {
            return;
        }

        DB::transaction(function () use ($customer, $ids): void {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->value('id');

            $held = WishlistItem::query()->where('customer_id', $customer->id)->pluck('product_id')->all();
            $exists = array_flip(Product::query()->whereKey($ids)->pluck('id')->all());
            $new = array_values(array_filter($ids, fn (int $id): bool => isset($exists[$id]) && ! in_array($id, $held, true)));
            // The newest ones win the free places; they are inserted last, so they stay on top.
            $new = array_reverse(array_slice($new, 0, max(0, WishlistService::CUSTOMER_LIMIT - count($held))));

            if ($new !== []) {
                $now = now();
                WishlistItem::query()->insertOrIgnore(array_map(
                    fn (int $id): array => ['customer_id' => $customer->id, 'product_id' => $id, 'created_at' => $now],
                    $new,
                ));
            }
        });

        $this->cookie->forget($request);
    }
}
