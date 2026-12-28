<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * «Каталог и фильтры» (FL-05, FL-11, FL-14, FL-16, FL-04, NF-68, BS-11): the characteristic filters and the switches of
 * the version 3.1 product features.
 */
class CatalogSettings extends Settings
{
    /** FL-05: configurable filters per category (the facet query budget is 10, FL-10). */
    public int $filters_max_per_category;

    /** FL-11: lifetime of the facets cache, minutes. */
    public int $facets_cache_minutes;

    /** FL-14: a single-value filter page goes to the sitemap from this number of products. */
    public int $seo_single_value_min_products;

    /** FL-16: the import creates characteristics that are missing in the dictionary. */
    public bool $create_attributes_on_import;

    /** FL-04: when the migration from the JSON characteristics finished (ISO 8601); null = not finished. Not edited by hand. */
    public ?string $attributes_migrated_at;

    /** VR-02: the most variants one card may have. */
    public int $max_variants_per_product;

    /** VR-16: the import creates options and option values that are missing in the dictionary. */
    public bool $create_options_on_import;

    /** WL, NF-68: favorites (the heart buttons, the page and the header icon). */
    public bool $wishlist_enabled;

    /** RL-01: the «С этим покупают» block of the product page. */
    public bool $bought_together_enabled;

    /** RL-04: similar products are picked automatically besides the manual links. */
    public bool $auto_similar_enabled;

    /** RL-07: «Вы недавно смотрели». */
    public bool $recently_viewed_enabled;

    /** RL-06: the «С этим покупают» block of the cart page. */
    public bool $cart_related_enabled;

    /** SR-04: retry an empty search in the other keyboard layout. */
    public bool $search_layout_fix_enabled;

    /** BS-11: «Сообщить о поступлении». */
    public bool $stock_subscriptions_enabled;

    /** BS-11: available stock from which subscribers are notified (1…1000). */
    public int $stock_subscription_threshold;

    /** BS-11: how long a subscription waits, days (30…365). */
    public int $stock_subscription_ttl_days;

    /** BS-11: messages per run of the sweep (10…500). */
    public int $stock_subscription_run_limit;

    /** BN-01: bundles (locked in the admin panel until the order editor and returns support them). */
    public bool $bundles_enabled;

    /** BT-01: «Купите вместе». */
    public bool $together_enabled;

    /** BN-03: the most rows one bundle may have (2…20). */
    public int $bundle_max_items;

    /** BN-25: the «В комплекте» block of the bundle page. */
    public bool $bundle_show_parts;

    /** BN-26: the bundles on the pages of their products. */
    public bool $bundle_show_on_parts;

    /** BN-21: a bundle with a benefit counts as a discounted product for promo codes and automatic discounts. */
    public bool $bundle_counts_as_discounted;

    /** BN-30: bundles in the product feed. */
    public bool $bundle_feed_enabled;

    /** BT-04: offers of the «Вместе дешевле» block (1…6). */
    public int $together_card_limit;

    /** BN-56: the buyer picks the variant of choosable rows. */
    public bool $bundle_choice_enabled;

    /** BN-61: `min` or `max`, the variant whose price counts in the sum of the composition. */
    public string $bundle_choice_price_base;

    /** BN-62: the first available variant is selected on the bundle page. */
    public bool $bundle_choice_preselect;

    /** BN-58: choosable rows of one bundle (1…5). */
    public int $bundle_choice_max_rows;

    /** BN-58: variants to choose from in one row (2…100). */
    public int $bundle_choice_max_variants;

    /** BN-14: when the first bundle was saved (ISO 8601); while null nothing looks for bundles. Not edited by hand. */
    public ?string $bundles_used_at;

    /**
     * Takes over a value stored by another process since this object was loaded. A value this process changed itself and
     * did not save (the demo seeder turns bundles on for its own writes) is left alone.
     */
    public function adoptStored(string $name, bool $value): void
    {
        $current = $this->{$name};

        if ($this->originalValues?->get($name) === $current) {
            $this->{$name} = $value;
            // The stored value is now the original one: the next change by another process is adopted too.
            $this->originalValues?->put($name, $value);
        }
    }

    public static function group(): string
    {
        return 'catalog';
    }
}
