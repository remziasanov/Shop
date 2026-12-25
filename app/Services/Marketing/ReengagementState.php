<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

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
            // After refresh(), which may cache what it has read. There is no per-class forget.
            app(SettingsCacheFactory::class)->build(ReengagementSettings::repository())->clear();
        });
    }
}
