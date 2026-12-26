<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceBase;
use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Catalog\CatalogState;
use App\Settings\CatalogSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BN-01, BN-14: what the switches and the «a bundle was ever saved» mark allow. Settings only, no queries of its own.
 */
final class BundleFeatures
{
    /** BN-56: the switches a sale re-reads under its locks; the settings page locks them first, in the order of the names. */
    public const LOCKED_SWITCHES = ['bundle_choice_enabled', 'bundles_enabled'];

    public const MAX_ITEMS_LIMIT = 20;

    public const MIN_ITEMS_LIMIT = 2;

    public const MAX_PART_QTY = 99;

    public const MAX_CHOICE_ROWS_LIMIT = 5;

    public const MAX_CHOICE_VARIANTS_LIMIT = 100;

    public function __construct(private readonly CatalogSettings $settings) {}

    /**
     * The order editor and returns work with bundle lines (stage 33, part 2): the switch may be turned on.
     */
    public static function switchAvailable(): bool
    {
        return true;
    }

    /**
     * The order editor, reorder, import and the feed work with choosable rows (stage 33.1, part 2): the switch may be
     * turned on.
     */
    public static function choiceSwitchAvailable(): bool
    {
        return true;
    }

    /**
     * BN-56, BN-01: under the locks of a sale, before the switches decide it: reads them again, so that a sale which
     * waited for a lock while a switch was turned off is refused. A locking read sees the committed rows whatever the
     * snapshot of the transaction holds.
     */
    public function syncUnderLock(): void
    {
        $stored = DB::table('settings')->where('group', CatalogSettings::group())
            ->whereIn('name', self::LOCKED_SWITCHES)->orderBy('name')->sharedLock()->pluck('payload', 'name');

        foreach ($stored as $name => $payload) {
            $this->settings->adoptStored((string) $name, (bool) json_decode((string) $payload, true));
        }
    }

    public function enabled(): bool
    {
        return $this->settings->bundles_enabled;
    }

    /**
     * BN-56: whether choosable rows may be composed and sold: bundles are on and so is the switch of the choice.
     */
    public function choiceAllowed(): bool
    {
        return $this->enabled() && $this->settings->bundle_choice_enabled;
    }

    public function choicePriceBase(): BundleChoiceBase
    {
        return BundleChoiceBase::tryFrom($this->settings->bundle_choice_price_base) ?? BundleChoiceBase::Min;
    }

    public function choicePreselect(): bool
    {
        return $this->settings->bundle_choice_preselect;
    }

    public function choiceMaxRows(): int
    {
        return max(1, min($this->settings->bundle_choice_max_rows, self::MAX_CHOICE_ROWS_LIMIT));
    }

    public function choiceMaxVariants(): int
    {
        return max(2, min($this->settings->bundle_choice_max_variants, self::MAX_CHOICE_VARIANTS_LIMIT));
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
