<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Catalog\CatalogState;
use App\Settings\CatalogSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * BN-01, BN-14: what the switches and the «a bundle was ever saved» mark allow. Settings only, no queries of its own.
 */
final class BundleFeatures
{
    public const MAX_ITEMS_LIMIT = 20;

    public const MIN_ITEMS_LIMIT = 2;

    public const MAX_PART_QTY = 99;

    public function __construct(private readonly CatalogSettings $settings) {}

    /**
     * Part 1 of stage 33: the switch cannot be turned on in the admin panel until the order editor and returns work
     * with bundle lines (part 2 returns true).
     */
    public static function switchAvailable(): bool
    {
        return false;
    }

    public function enabled(): bool
    {
        return $this->settings->bundles_enabled;
    }

    /**
     * Whether any bundle was ever saved: while false nothing looks for bundles (BN-14).
     */
    public function used(): bool
    {
        return $this->settings->bundles_used_at !== null;
    }

    /**
     * Whether bundles work: caches are maintained and, above all, a bundle may be sold. A bundle card is never sold
     * the way an ordinary product is: while this is false it is not sold at all.
     */
    public function active(): bool
    {
        return $this->enabled() && $this->used();
    }

    /**
     * Whether lists, the feed and the sitemap leave bundle cards out: switched off after use (BN-01), or switched on
     * with no mark, when none may be sold. Switched off and never used, queries are left as they were.
     */
    public function hidesBundles(): bool
    {
        return $this->enabled() ? ! $this->used() : $this->used();
    }

    public function showParts(): bool
    {
        return $this->settings->bundle_show_parts;
    }

    public function countsAsDiscounted(): bool
    {
        return $this->settings->bundle_counts_as_discounted;
    }

    public function maxItems(): int
    {
        return max(self::MIN_ITEMS_LIMIT, min($this->settings->bundle_max_items, self::MAX_ITEMS_LIMIT));
    }

    /**
     * Takes the bundle cards out of a query of units of stock: they are not units (BN-10). The query is left as it is
     * while no bundle exists.
     *
     * @param  Builder<Product>|\Illuminate\Database\Query\Builder  $query
     */
    public function excludeBundles(Builder|\Illuminate\Database\Query\Builder $query, string $column = 'kind'): void
    {
        if ($this->used()) {
            $query->where($column, '!=', ProductKind::Bundle->value);
        }
    }

    /**
     * Writes the mark alone; called inside the transaction that saves the first bundle, so both commit together.
     */
    public function markUsed(): void
    {
        if ($this->settings->bundles_used_at === null) {
            app(CatalogState::class)->write(['bundles_used_at' => now()->toIso8601String()]);
        }
    }
}
