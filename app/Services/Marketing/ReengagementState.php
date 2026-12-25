<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes the settings fields only services write (NF-115), after the commit of the surrounding transaction.
 *
 * Only the named properties are written, past `Settings::save()`: that rewrites the whole group (losing a change an
 * admin saved meanwhile) and fires `SettingsSaved`, which drops the home page, menu and cart caches of the storefront,
 * here up to every few minutes. The settings cache is forgotten rather than written, so it never keeps an older copy
 * (as IndexNowClient does).
 */
final class ReengagementState
{
    /**
     * @param  array<string, mixed>  $fields  property => value
     */
    public function write(array $fields): void
    {
        DB::afterCommit(function () use ($fields): void {
            $settings = app(ReengagementSettings::class);
            $settings->getRepository()->updatePropertiesPayload(ReengagementSettings::group(), $fields);
            $settings->refresh();
            // After refresh(), which may cache what it has read. The package forgets all groups at once only, so this
            // one key is forgotten by hand (its form is `SettingsCache::resolveCacheKey()`).
            $prefix = config('settings.cache.prefix');
            Cache::store(config('settings.cache.store'))
                ->forget(($prefix ? $prefix.'.' : '').'settings.'.ReengagementSettings::cacheKey());
        });
    }
}
