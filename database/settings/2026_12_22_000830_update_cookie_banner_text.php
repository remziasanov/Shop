<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

/**
 * NF-78: the default cookie banner text mentions visit statistics, naming no service. A text the owner has edited stays as it is.
 */
return new class extends SettingsMigration
{
    private const OLD = 'Мы используем cookie, чтобы сайт работал лучше.';

    private const NEW = 'Мы используем файлы cookie для работы корзины и, с вашего согласия, для статистики посещений.';

    public function up(): void
    {
        $this->migrator->update('legal.cookie_banner_text', fn (mixed $text): mixed => $text === self::OLD ? self::NEW : $text);
        $this->forgetSettingsCache();
    }

    public function down(): void
    {
        $this->migrator->update('legal.cookie_banner_text', fn (mixed $text): mixed => $text === self::NEW ? self::OLD : $text);
        $this->forgetSettingsCache();
    }

    /**
     * Settings migrations do not touch the settings cache: a warm cache would keep showing the old text (as D-217).
     */
    private function forgetSettingsCache(): void
    {
        foreach (app(SettingsCacheFactory::class)->all() as $cache) {
            $cache->clear();
        }
    }
};
