<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes the catalog settings fields that only services write (the «migrated» and «a bundle exists» marks).
 *
 * Only the named rows are written, never `Settings::save()`: that rewrites the whole group from the object in memory,
 * which in a long-running worker can be older than what another process has stored. The row is written at once, so it
 * commits or rolls back together with the surrounding transaction; the cache and the shared object follow the commit.
 */
final class CatalogState
{
    /**
     * @param  array<string, mixed>  $fields  property => value
     */
    public function write(array $fields): void
    {
        app(CatalogSettings::class)->getRepository()->updatePropertiesPayload(CatalogSettings::group(), $fields);

        DB::afterCommit(function (): void {
            // The package forgets all groups at once only, so this one key is forgotten by hand (its form is
            // `SettingsCache::resolveCacheKey()`), before the object reads the stored rows again.
            $prefix = config('settings.cache.prefix');
            Cache::store(config('settings.cache.store'))->forget(($prefix ? $prefix.'.' : '').'settings.'.CatalogSettings::cacheKey());
            app(CatalogSettings::class)->refresh();
        });
    }
}
