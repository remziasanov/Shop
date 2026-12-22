<?php

declare(strict_types=1);

namespace App\Services\Wishlist;

use App\Models\Customer;
use App\Models\Product;
use App\Models\WishlistItem;
use App\Services\Access\CatalogAccess;
use App\Settings\CatalogSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * WL-08: on sign-in the favorites of the `shop_wl` cookie that the customer's group can see move into the customer's
 * list (up to the limit, duplicates skipped) and the cookie is erased. Nothing goes back to a cookie on sign-out. Repeating the call changes nothing.
 */
final class WishlistMerger
{
    public function __construct(
        private readonly CatalogSettings $settings,
        private readonly WishlistCookie $cookie,
        private readonly WishlistService $wishlist,
        private readonly CatalogAccess $catalog,
    ) {}

    /**
     * Whether a sign-in has something to merge: the feature is on and the cookie holds at least one id. Reads nothing
     * but the request and the settings and erases nothing.
     */
    public function pending(Request $request): bool
    {
        $raw = $request->cookie(WishlistCookie::NAME);

        return $raw !== null && ($this->cookie->parse($raw) ?? []) !== [] && $this->settings->wishlist_enabled;
    }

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
            // Only what the customer's group can see: a hand-edited cookie must not add hidden or inactive products.
            $exists = array_flip(Product::query()->visibleTo($this->catalog->forGroupId($customer->customer_group_id))->whereKey($ids)->pluck('id')->all());
            $new = array_values(array_filter($ids, fn (int $id): bool => isset($exists[$id]) && ! in_array($id, $held, true)));
            // The newest ones win the free places; they are inserted last, so they stay on top.
            $new = array_reverse(array_slice($new, 0, max(0, WishlistService::CUSTOMER_LIMIT - $this->wishlist->visibleCount($customer))));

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
