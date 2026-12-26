<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Settings\LoyaltySettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes the loyalty settings fields that only services write (the `*_used_at` marks): the named rows only, never
 * `Settings::save()`, which would rewrite the whole group from a possibly older object (as CatalogState).
 */
final class LoyaltyState
{
    /**
     * @param  array<string, mixed>  $fields  property => value
     */
    public function write(array $fields): void
    {
        app(LoyaltySettings::class)->getRepository()->updatePropertiesPayload(LoyaltySettings::group(), $fields);

        DB::afterCommit(function (): void {
            $prefix = config('settings.cache.prefix');
            Cache::store(config('settings.cache.store'))->forget(($prefix ? $prefix.'.' : '').'settings.'.LoyaltySettings::cacheKey());
            app(LoyaltySettings::class)->refresh();
        });
    }
}
