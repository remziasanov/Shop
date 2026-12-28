<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-163: the cookie choice (CK) and accessibility (AX) settings. The defaults change nothing after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'legal.cookie_mode' => 'simple',
        'legal.cookie_choice_text' => 'Мы используем файлы cookie: необходимые — для работы сайта, аналитические и рекламные — только с вашего согласия. Проверить этот текст у юриста.',
        'legal.cookie_necessary_text' => 'Нужны для работы сайта: корзина, вход, выбранные настройки. Отключить нельзя. Проверить этот текст у юриста.',
        'legal.cookie_analytics_text' => 'Помогают понять, как посетители пользуются сайтом (например, счётчик посещаемости). Проверить этот текст у юриста.',
        'legal.cookie_marketing_text' => 'Нужны рекламным системам для показа рекламы вне сайта. Проверить этот текст у юриста.',
        'legal.cookie_choice_days' => 365,
        'legal.cookie_cleanup_names' => ['_ym_uid', '_ym_d', '_ym_isad', '_ym_visorc', '_ym_metrika_enabled'],
        'legal.cookie_journal_enabled' => false,
        'legal.cookie_journal_seen' => false,
        'legal.cookie_journal_days' => 365,
        'seo.head_code_category' => 'analytics',
        'seo.body_code_category' => 'analytics',
        'appearance.a11y_high_contrast' => false,
        'appearance.a11y_underline_links' => false,
        'appearance.a11y_strong_focus' => false,
        'appearance.a11y_slider_pause' => false,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add($name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->deleteIfExists($name);
        }
    }
};
