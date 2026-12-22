<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-73, FD-02, FD-15, FD-26, AN-01, AN-15: «Продвижение». Only remembering the source and llms.txt are on after an update.
 */
return new class extends SettingsMigration
{
    private const DEFAULTS = [
        'feed_enabled' => false,
        'feed_category_mode' => 'all',
        'feed_category_ids' => [],
        'feed_in_stock_only' => true,
        'feed_with_photo_only' => true,
        'feed_adult_mode' => 'skip',
        'feed_interval_hours' => 6,
        'feed_delivery' => true,
        'feed_pickup' => true,
        'feed_sales_notes' => null,
        'feed_company_name' => null,
        'indexnow_enabled' => false,
        'indexnow_key' => null,
        'indexnow_paused_until' => null,
        'indexnow_last_response_at' => null,
        'indexnow_last_response_code' => null,
        'llms_enabled' => true,
        'llms_intro' => null,
        'metrika_enabled' => false,
        'metrika_counter_id' => null,
        'metrika_ecommerce' => true,
        'metrika_webvisor' => false,
        'metrika_miniapp' => true,
        'metrika_require_consent' => true,
        'source_enabled' => true,
    ];

    public function up(): void
    {
        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add('marketing.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->delete('marketing.'.$name);
        }
    }
};
