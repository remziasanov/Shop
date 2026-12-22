<?php

declare(strict_types=1);

namespace App\Services\Feeds;

use App\Enums\AgeRestriction;
use App\Enums\FeedAdultMode;
use App\Enums\FeedCategoryMode;
use App\Enums\SalesMode;
use App\Enums\StorefrontSection;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Services\Access\AccessSet;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CategoryTree;
use App\Services\Sales\ProductActions;
use App\Settings\MarketingSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * What goes into the YML feed (FD-02, FD-03, FD-07): only what the «Гость» group sees (CG-15, NF-74).
 */
final class FeedEligibility
{
    public function __construct(
        private readonly CatalogAccess $access,
        private readonly CategoryTree $tree,
    ) {}

    public function group(): CustomerGroup
    {
        return $this->access->guestGroup();
    }

    public function accessSet(): AccessSet
    {
        return $this->access->guest();
    }

    /**
     * Why no feed can be built at all (the guest has no catalog or sees no prices), or null.
     *
     * @return 'no_catalog'|'no_prices'|null
     */
    public function blockReason(): ?string
    {
        $access = $this->accessSet();

        if (! $access->allowsSection(StorefrontSection::Catalog)) {
            return 'no_catalog';
        }

        return $access->showsPrices() ? null : 'no_prices';
    }

    /**
     * Active products of the visible categories of the guest, narrowed by the category filter of the settings.
     * Sales mode, price, stock, photo and age are checked per offer, their skips are counted.
     *
     * @return Builder<Product>
     */
    public function productQuery(): Builder
    {
        $query = Product::query()->active();
        $this->accessSet()->applyToProducts($query);

        $settings = app(MarketingSettings::class);

        if ($settings->feed_category_mode !== FeedCategoryMode::All) {
            $ids = $this->selectedCategoryIds($settings->feed_category_ids);
            $settings->feed_category_mode === FeedCategoryMode::Only
                ? $query->whereIn('products.category_id', $ids)
                : $query->whereNotIn('products.category_id', $ids);
        }

        return $query;
    }

    /**
     * Why the offer is left out, or null when it is published.
     */
    public function skipReason(ProductActions $actions, int $priceKopecks, ?AgeRestriction $age, bool $available, int $pictures): ?string
    {
        $settings = app(MarketingSettings::class);

        if (! in_array($actions->mode, [SalesMode::Cart, SalesMode::Reservation, SalesMode::Both], true)) {
            return 'sales_mode';
        }

        if ($priceKopecks <= 0) {
            return 'no_price';
        }

        if ($age === AgeRestriction::Age18 && $settings->feed_adult_mode === FeedAdultMode::Skip) {
            return 'adult';
        }

        if ($settings->feed_in_stock_only && ! $available) {
            return 'unavailable';
        }

        return $settings->feed_with_photo_only && $pictures === 0 ? 'no_photo' : null;
    }

    /**
     * The chosen categories with their subcategories (FD-02).
     *
     * @param  list<int>  $selected
     * @return list<int>
     */
    private function selectedCategoryIds(array $selected): array
    {
        $ids = [];

        foreach ($selected as $id) {
            if ($this->tree->node($id) !== null) {
                foreach ($this->tree->descendantIds($id) as $descendant) {
                    $ids[$descendant] = $descendant;
                }
            }
        }

        return array_values($ids);
    }
}
