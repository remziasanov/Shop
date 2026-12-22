<?php

declare(strict_types=1);

namespace App\Services\Wishlist;

use App\Enums\StorefrontSection;
use App\Models\Customer;
use App\Models\Product;
use App\Models\WishlistItem;
use App\Services\Access\CatalogAccess;
use App\Services\Access\ViewerContext;
use App\Settings\CatalogSettings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;

/**
 * Favorites (WL-01…WL-07, D-220): a signed-in customer keeps them in `wishlist_items`, a guest in the `shop_wl` cookie.
 * Favorites hold the card (never a variant); what a visitor sees of them follows the visibility of the catalog for
 * their group (CG-13).
 */
final class WishlistService
{
    public const CUSTOMER_LIMIT = 200;

    public const PER_PAGE = 24;

    public function __construct(
        private readonly CatalogSettings $settings,
        private readonly ViewerContext $viewer,
        private readonly CatalogAccess $catalog,
        private readonly WishlistCookie $cookie,
    ) {}

    /**
     * Whether the current viewer has the feature: the switch of the shop (NF-68) and the catalog section of the group.
     */
    public function enabled(): bool
    {
        return $this->settings->wishlist_enabled && $this->viewer->access()->allowsSection(StorefrontSection::Catalog);
    }

    /**
     * The same as {@see enabled()} for the JSON state of a signed-in customer: the group is taken from the account
     * through the cached access set, so a warm cache costs no group query (NF-67).
     */
    public function enabledFor(?Customer $customer): bool
    {
        if ($customer === null) {
            return $this->enabled();
        }

        return $this->settings->wishlist_enabled && $this->catalog->forGroupId($customer->customer_group_id)->allowsSection(StorefrontSection::Catalog);
    }

    /**
     * Adds the product to the list of the viewer or removes it from there.
     *
     * @throws ModelNotFoundException the product to add is not visible to the viewer (answered like its direct link)
     * @throws WishlistLimitException
     */
    public function toggle(int $productId, Request $request): WishlistResult
    {
        $customer = $this->viewer->customer();

        return $customer !== null ? $this->toggleCustomer($customer, $productId) : $this->toggleGuest($productId, $request);
    }

    /**
     * Ids of the customer's favorites the customer can see right now, newest first. Two queries on warm caches
     * together with the sign-in (NF-67).
     *
     * @return list<int>
     */
    public function visibleIds(Customer $customer): array
    {
        $ids = $this->visibleItems($customer)
            ->orderByDesc('wishlist_items.created_at')
            ->orderByDesc('wishlist_items.id')
            ->pluck('products.id')
            ->all();

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * How many favorites of the customer the customer can see. The limit counts these only: rows of hidden or removed
     * products cannot be taken off the list by the customer, so they take no place in it.
     */
    public function visibleCount(Customer $customer): int
    {
        return $this->visibleItems($customer)->count();
    }

    /**
     * @return Builder<Product>
     */
    private function visibleItems(Customer $customer): Builder
    {
        return Product::query()
            ->visibleTo($this->catalog->forGroupId($customer->customer_group_id))
            ->join('wishlist_items', 'wishlist_items.product_id', '=', 'products.id')
            ->where('wishlist_items.customer_id', $customer->id);
    }

    /**
     * WL-06: the visible favorites, newest first, 24 per page. Ids of a guest the visitor cannot see are dropped from
     * the cookie; a customer keeps the rows (the product may come back).
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function page(Request $request): LengthAwarePaginator
    {
        $customer = $this->viewer->customer();

        if ($customer !== null) {
            return Product::query()
                ->storefront()
                ->join('wishlist_items', 'wishlist_items.product_id', '=', 'products.id')
                ->where('wishlist_items.customer_id', $customer->id)
                ->orderByDesc('wishlist_items.created_at')
                ->orderByDesc('wishlist_items.id')
                ->select('products.*')
                ->with('mainImage')
                ->paginate(self::PER_PAGE);
        }

        $stored = $this->cookie->read($request);
        $visible = [];

        if ($stored !== []) {
            $found = array_flip(Product::query()->storefront()->whereKey($stored)->pluck('id')->all());
            $visible = array_values(array_filter($stored, fn (int $id): bool => isset($found[$id])));

            if ($visible !== $stored) {
                $this->cookie->queue($visible, $request);
            }
        }

        $page = max(1, (int) Paginator::resolveCurrentPage());
        $ids = array_slice($visible, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $items = $ids === [] ? collect() : Product::query()->storefront()->whereKey($ids)->with('mainImage')->get()
            ->sortBy(fn (Product $product): int|false => array_search($product->id, $ids, true))
            ->values();

        return new Paginator($items, count($visible), self::PER_PAGE, $page, ['path' => Paginator::resolveCurrentPath()]);
    }

    private function toggleGuest(int $productId, Request $request): WishlistResult
    {
        $ids = $this->cookie->read($request);

        if (in_array($productId, $ids, true)) {
            $ids = array_values(array_diff($ids, [$productId]));
            $added = false;
        } else {
            $this->assertVisible($productId);

            if (count($ids) >= WishlistCookie::MAX_ITEMS) {
                throw new WishlistLimitException(count($ids));
            }

            array_unshift($ids, $productId);
            $added = true;
        }

        $this->cookie->queue($ids, $request);

        return new WishlistResult($ids, $added);
    }

    private function toggleCustomer(Customer $customer, int $productId): WishlistResult
    {
        $added = DB::transaction(function () use ($customer, $productId): bool {
            // Serializes parallel clicks of one customer, so the limit cannot be passed.
            Customer::query()->whereKey($customer->id)->lockForUpdate()->value('id');
            $own = WishlistItem::query()->where('customer_id', $customer->id);

            if ((clone $own)->where('product_id', $productId)->delete() > 0) {
                return false;
            }

            $this->assertVisible($productId);
            $count = $this->visibleCount($customer);

            if ($count >= self::CUSTOMER_LIMIT) {
                throw new WishlistLimitException($count);
            }

            WishlistItem::query()->create(['customer_id' => $customer->id, 'product_id' => $productId]);

            return true;
        });

        return new WishlistResult($this->visibleIds($customer), $added);
    }

    private function assertVisible(int $productId): void
    {
        if (! Product::query()->storefront()->whereKey($productId)->exists()) {
            throw (new ModelNotFoundException)->setModel(Product::class, [$productId]);
        }
    }
}
