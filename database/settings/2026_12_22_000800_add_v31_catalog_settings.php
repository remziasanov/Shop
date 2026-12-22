<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-68, BS-11: switches and limits of TZ section 35; everything is on after an update.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('catalog.wishlist_enabled', true);
        $this->migrator->add('catalog.bought_together_enabled', true);
        $this->migrator->add('catalog.auto_similar_enabled', true);
        $this->migrator->add('catalog.recently_viewed_enabled', true);
        $this->migrator->add('catalog.cart_related_enabled', true);
        $this->migrator->add('catalog.search_layout_fix_enabled', true);
        $this->migrator->add('catalog.stock_subscriptions_enabled', true);
        $this->migrator->add('catalog.stock_subscription_threshold', 1);
        $this->migrator->add('catalog.stock_subscription_ttl_days', 180);
        $this->migrator->add('catalog.stock_subscription_run_limit', 100);
    }

    public function down(): void
    {
        $this->migrator->delete('catalog.wishlist_enabled');
        $this->migrator->delete('catalog.bought_together_enabled');
        $this->migrator->delete('catalog.auto_similar_enabled');
        $this->migrator->delete('catalog.recently_viewed_enabled');
        $this->migrator->delete('catalog.cart_related_enabled');
        $this->migrator->delete('catalog.search_layout_fix_enabled');
        $this->migrator->delete('catalog.stock_subscriptions_enabled');
        $this->migrator->delete('catalog.stock_subscription_threshold');
        $this->migrator->delete('catalog.stock_subscription_ttl_days');
        $this->migrator->delete('catalog.stock_subscription_run_limit');
    }
};
