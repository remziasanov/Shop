<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

/**
 * FL-04: «nothing to migrate» equals «migrated». The flag `catalog.attributes_migrated_at` used to be set only by the
 * JSON migrator, so a brand-new (or v2-only) shop kept it null and the storefront never showed attribute filters.
 * It is set here when no product keeps characteristics ONLY in JSON (the same rule as
 * AttributeMigrationState::isPending(); the JSON check is inlined so that the migration does not depend on application
 * classes). Shops that still hold v1 JSON-only products keep null and the banner (D-217).
 */
return new class extends SettingsMigration
{
    private const SCAN_CHUNK = 500;

    public function up(): void
    {
        if ($this->hasJsonOnlyProducts()) {
            return;
        }

        // An already set flag keeps its value.
        $this->migrator->update('catalog.attributes_migrated_at', fn (?string $value): string => $value ?? now()->toIso8601String());

        // Settings migrations do not touch the settings cache: a warm cache would keep the null flag (and a save of
        // any catalog setting would write it back) until the cache is cleared.
        foreach (app(SettingsCacheFactory::class)->all() as $cache) {
            $cache->clear();
        }
    }

    /**
     * Intentionally irreversible: the flag only records that nothing was left to migrate. Nulling it on rollback
     * would switch the storefront attribute filters off for a shop whose data is fine.
     */
    public function down(): void {}

    /**
     * Portable on SQLite and MySQL 5.7/8.0: anti-join on the indexed column, JSON decoded in PHP.
     */
    private function hasJsonOnlyProducts(): bool
    {
        $found = false;

        DB::table('products')
            ->whereNotNull('attributes')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('product_attribute_values')->whereColumn('product_attribute_values.product_id', 'products.id'))
            ->select(['products.id', 'products.attributes'])
            ->chunkById(self::SCAN_CHUNK, function ($rows) use (&$found): bool {
                foreach ($rows as $row) {
                    $decoded = is_string($row->attributes) ? json_decode($row->attributes, true) : $row->attributes;

                    if (is_array($decoded) && $decoded !== []) {
                        $found = true;

                        return false;
                    }
                }

                return true;
            }, 'products.id', 'id');

        return $found;
    }
};
